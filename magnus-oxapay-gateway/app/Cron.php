<?php

declare(strict_types=1);

namespace Gateway;

/**
 * Scheduled jobs, run every 5 minutes by cron:  php bin/cli.php cron
 *
 * - re-checks unpaid OxaPay orders (a missed webhook still gets credited)
 * - low-balance alerts to customers who linked Telegram
 * - fraud guard: spending limits, expensive calls, too many calls at once (app/FraudGuard.php)
 * - daily report to admins at telegram.report_hour
 * - health alerts when MagnusBilling or OxaPay stop answering (and when they are back)
 * - Telegram messages of panel broadcasts that are still waiting (app/Outbox.php)
 */
final class Cron
{
    /** @var App */
    private $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    /**
     * @return string[] what was done, for the command line
     */
    public function run(): array
    {
        $out = [];
        $jobs = [
            'orders' => function (): string {
                return $this->app->payments()->syncOpenOrders() . ' open orders re-checked';
            },
            'health' => function (): string {
                return $this->health();
            },
            'fraud' => function (): string {
                return $this->app->fraudGuard()->run();
            },
            'low_balance' => function (): string {
                return $this->lowBalance();
            },
            'report' => function (): string {
                return $this->dailyReport();
            },
            'outbox' => function (): string {
                // Telegram messages from panel broadcasts whose page was closed before they were all sent.
                $outbox = $this->app->outbox();
                $sent = $outbox->run(2000, 150.0);
                $pruned = random_int(1, 50) === 1 ? $outbox->prune(30) : 0;

                return $sent . ' queued Telegram messages sent' . ($pruned > 0 ? ', ' . $pruned . ' old batches removed' : '');
            },
        ];
        foreach ($jobs as $name => $job) {
            try {
                $out[] = $name . ': ' . $job();
            } catch (\Throwable $e) {
                $this->app->log('error', 'Scheduled job failed', ['job' => $name, 'error' => $e->getMessage()]);
                $out[] = $name . ': failed - ' . $e->getMessage();
            }
        }

        return $out;
    }

    private function telegram(): bool
    {
        return $this->app->telegramEnabled();
    }

    /**
     * Telegram alert when a linked account's balance drops below its alert level: the level the customer chose in
     * the panel, else payments.low_balance. Once per drop; again after the balance went back up.
     * Every linked account is checked (straight from MagnusBilling's database); without database access, 150 a run
     * through the API, taking turns.
     */
    public function lowBalance(): string
    {
        $default = (float) ($this->app->config['payments']['low_balance'] ?? 0);
        if (!$this->telegram()) {
            return 'off';
        }
        $db = $this->app->db();
        $customers = $this->app->customers();
        $levels = [];
        foreach ($db->all('SELECT k, v FROM ' . $db->table('kv') . " WHERE k LIKE 'lowbal_level:%'") as $row) {
            $levels[substr((string) $row['k'], 13)] = (float) $row['v'];
        }
        if ($default <= 0 && array_filter($levels) === []) {
            return 'off';
        }
        $linked = array_keys($customers->linkedAccounts());
        $balances = $this->balances($linked);

        $alerted = 0;
        foreach ($balances as $key => $user) {
            $level = $levels[$key] ?? $default;
            $credit = (float) $user['credit'];
            $flag = 'lowbal:' . $key;
            if ($level <= 0 || $credit >= $level || (int) ($user['active'] ?? 1) !== 1) {
                if ($db->kvGet($flag) !== null) {
                    $db->kvSet($flag, null);
                }
                continue;
            }
            if ($db->kvGet($flag) !== null) {
                continue;
            }
            $db->kvSet($flag, number_format($credit, 2, '.', ''));
            foreach ($customers->chatsForUsername((string) $user['username']) as $chat) {
                try {
                    $this->app->bot()->lowBalanceAlert($chat, (string) $user['username'], $credit);
                    $alerted++;
                } catch (\Throwable $e) {
                    if (preg_match('/blocked|deactivated|chat not found|Forbidden/i', $e->getMessage())) {
                        $customers->markBlocked($chat);
                    }
                }
            }
        }

        return count($balances) . ' linked accounts checked, ' . $alerted . ' alerts sent';
    }

    /**
     * Balance and status of these accounts (lower-case usernames), keyed the same way.
     *
     * @param string[] $usernames
     * @return array<string, array{username:string, credit:float, active:int}>
     */
    private function balances(array $usernames): array
    {
        $out = [];
        if ($usernames === []) {
            return $out;
        }
        try {
            $pdo = (new MagnusDb($this->app))->pdo();
            foreach (array_chunk($usernames, 500) as $chunk) {
                $stmt = $pdo->prepare('SELECT username, credit, active FROM pkg_user WHERE LOWER(username) IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
                $stmt->execute($chunk);
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                    $out[strtolower((string) $row['username'])] = ['username' => (string) $row['username'], 'credit' => (float) $row['credit'], 'active' => (int) $row['active']];
                }
            }

            return $out;
        } catch (\Throwable $e) {
            // No database access from here: ask the API, 150 accounts a run, taking turns.
        }
        $db = $this->app->db();
        sort($usernames);
        $start = (int) $db->kvGet('lowbal_offset');
        if ($start >= count($usernames)) {
            $start = 0;
        }
        $batch = array_slice($usernames, $start, 150);
        $db->kvSet('lowbal_offset', (string) ($start + count($batch)));
        foreach ($batch as $username) {
            $user = $this->app->magnus()->findUser($username);
            if ($user !== null) {
                $out[strtolower($username)] = ['username' => (string) $user['username'], 'credit' => (float) ($user['credit'] ?? 0), 'active' => (int) ($user['active'] ?? 1)];
            }
        }

        return $out;
    }

    public function dailyReport(bool $force = false): string
    {
        $hour = (int) ($this->app->config['telegram']['report_hour'] ?? 9);
        if (!$this->telegram() || ($hour < 0 && !$force)) {
            return 'off';
        }
        $db = $this->app->db();
        $today = date('Y-m-d');
        if (!$force && ((int) date('G') < $hour || $db->kvGet('report:last') === $today)) {
            return 'not due';
        }
        $db->kvSet('report:last', $today);
        $this->app->bot()->dailyReport();

        return 'sent';
    }

    public function health(): string
    {
        $checks = [
            'MagnusBilling' => function (): void {
                $this->app->magnus()->read('user', [], 1);
            },
            'OxaPay' => function (): void {
                $this->app->oxapay()->acceptedCurrencies();
            },
        ];
        $db = $this->app->db();
        $states = [];
        foreach ($checks as $service => $check) {
            $key = 'health:' . strtolower($service);
            $failures = (int) ($db->kvGet($key . ':fails') ?? 0);
            $alerted = $db->kvGet($key . ':alerted') === '1';
            try {
                $check();
                $db->kvSet($key . ':fails', null);
                if ($alerted) {
                    $db->kvSet($key . ':alerted', null);
                    $this->alert('✅ <b>' . $service . ' is answering again.</b>');
                }
                $states[] = $service . ' ok';
            } catch (\Throwable $e) {
                $failures++;
                $db->kvSet($key . ':fails', (string) $failures);
                $db->kvSet($key . ':error', substr($e->getMessage(), 0, 500));
                if ($failures >= 2 && !$alerted) {
                    $db->kvSet($key . ':alerted', '1');
                    $this->alert('🚨 <b>' . $service . " is not answering</b>\n" . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')
                        . "\nPayments are kept and retried automatically. I will tell you when it is back.");
                }
                $states[] = $service . ' failing (' . $failures . ')';
            }
        }

        return implode(', ', $states);
    }

    private function alert(string $html): void
    {
        if ($this->telegram()) {
            $this->app->bot()->broadcastAdmins($html);
        }
    }
}
