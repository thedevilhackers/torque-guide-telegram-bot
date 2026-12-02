<?php

declare(strict_types=1);

namespace Gateway;

/**
 * Referral program: every customer has a personal link. When a new customer arrives through it and makes their first
 * top-up of at least referral.min_amount, both get bonus credit in MagnusBilling:
 *   the friend:   referral.friend_percent of that top-up's credit (welcome bonus)
 *   the referrer: referral.percent of it
 * each capped at referral.max_bonus. Abuse rules: no self-referral, only customers who never paid before, accounts
 * younger than referral.max_account_age_days (when MagnusBilling says), at most referral.max_per_month rewards per
 * referrer in 30 days. Every reward is idempotent and logged; admins are told.
 *
 * Milestone: once the friend's paid top-ups reach referral.milestone_amount in total, the referrer also gets
 * referral.milestone_bonus credit, once per friend (e.g. 15 credit when the friend has topped up 100).
 */
final class Referrals
{
    /** @var App */
    private $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    public function enabled(): bool
    {
        return !empty($this->app->config['referral']['enabled']);
    }

    private function cfg(string $key, $default = null)
    {
        return $this->app->config['referral'][$key] ?? $default;
    }

    private function t(string $table): string
    {
        return $this->app->db()->table($table);
    }

    // -------------------------------------------------------------------- links

    /** The customer's referral code, created on first use. */
    public function codeFor(string $username): string
    {
        $db = $this->app->db();
        $row = $db->one('SELECT code FROM ' . $this->t('ref_codes') . ' WHERE username = ?', [strtolower($username)]);
        if ($row !== null) {
            return (string) $row['code'];
        }
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        for ($try = 0; $try < 5; $try++) {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            try {
                $db->insert('ref_codes', ['code' => $code, 'username' => strtolower($username), 'display' => $username, 'created_at' => time()]);
                return $code;
            } catch (\PDOException $e) {
                $row = $db->one('SELECT code FROM ' . $this->t('ref_codes') . ' WHERE username = ?', [strtolower($username)]);
                if ($row !== null) {
                    return (string) $row['code'];
                }
            }
        }
        throw new \RuntimeException('Could not create a referral code.');
    }

    /**
     * @return array{code:string, web:string, telegram:string}
     */
    public function links(string $username): array
    {
        $code = $this->codeFor($username);
        $bot = ltrim((string) ($this->app->config['telegram']['bot_username'] ?? ''), '@');

        return [
            'code' => $code,
            'web' => $this->app->baseUrl() . '/?ref=' . $code,
            'telegram' => $bot !== '' && $this->app->telegramEnabled() ? 'https://t.me/' . $bot . '?start=r_' . $code : '',
        ];
    }

    public static function normalizeCode(string $code): string
    {
        $code = strtoupper(trim($code));

        return preg_match('/^[A-Z2-9]{6,12}$/', $code) ? $code : '';
    }

    public function referrerFor(string $code): ?string
    {
        $code = self::normalizeCode($code);
        if ($code === '') {
            return null;
        }
        $row = $this->app->db()->one('SELECT display FROM ' . $this->t('ref_codes') . ' WHERE code = ?', [$code]);

        return $row !== null ? (string) $row['display'] : null;
    }

    /**
     * @return array{friends:int, rewarded:int, earned:float}
     */
    public function stats(string $username): array
    {
        $row = $this->app->db()->one(
            'SELECT COUNT(*) AS friends, SUM(CASE WHEN status = ? OR milestone_status = ? THEN 1 ELSE 0 END) AS rewarded,
                    SUM(CASE WHEN status = ? THEN referrer_bonus ELSE 0 END) + SUM(CASE WHEN milestone_status = ? THEN milestone_bonus ELSE 0 END) AS earned
             FROM ' . $this->t('referrals') . ' WHERE referrer = ?',
            ['rewarded', 'paid', 'rewarded', 'paid', strtolower($username)]
        );

        return ['friends' => (int) ($row['friends'] ?? 0), 'rewarded' => (int) ($row['rewarded'] ?? 0), 'earned' => (float) ($row['earned'] ?? 0)];
    }

    // ------------------------------------------------------------ attach & pay

    /**
     * Notes that $user (a MagnusBilling row) came through $code, when a payment is started.
     * Invalid or unfair cases are ignored silently: the payment itself always goes ahead.
     */
    public function attach(string $code, array $user): void
    {
        if (!$this->enabled()) {
            return;
        }
        $referrer = $this->referrerFor($code);
        $friend = (string) ($user['username'] ?? '');
        if ($referrer === null || $friend === '' || strcasecmp($referrer, $friend) === 0) {
            return;
        }
        $db = $this->app->db();
        if ($db->one('SELECT 1 FROM ' . $this->t('referrals') . ' WHERE friend = ?', [strtolower($friend)]) !== null) {
            return; // already referred once
        }
        $paid = $db->one('SELECT 1 FROM ' . $db->table('orders') . " WHERE LOWER(username) = LOWER(?) AND status = 'credited'", [$friend]);
        if ($paid !== null) {
            return; // not a new customer
        }
        $maxAge = (int) $this->cfg('max_account_age_days', 30);
        $created = strtotime((string) ($user['creationdate'] ?? ''));
        if ($maxAge > 0 && $created !== false && $created > 0 && $created < time() - $maxAge * 86400) {
            return; // an existing account
        }
        try {
            $db->insert('referrals', [
                'id' => bin2hex(random_bytes(8)),
                'code' => self::normalizeCode($code),
                'referrer' => strtolower($referrer),
                'friend' => strtolower($friend),
                'status' => 'pending',
                'created_at' => time(),
            ]);
            $this->app->log('info', 'Referral noted', ['referrer' => $referrer, 'friend' => $friend]);
        } catch (\PDOException $e) {
            // friend is unique: a parallel payment noted it first
        }
    }

    /**
     * Called once an order is credited. Pays the bonuses on the friend's first qualifying top-up.
     */
    public function onCredited(array $order): void
    {
        if (!$this->enabled()) {
            return;
        }
        $this->firstTopup($order);
        $this->milestone($order);
    }

    /**
     * The rules for customers, as short HTML sentences, e.g. "When their top-ups reach €100 in total, you get 15 credit."
     *
     * @return string[]
     */
    public function rules(): array
    {
        $r = $this->app->config['referral'];
        $payments = $this->app->payments();
        $percent = static function ($value): string {
            return rtrim(rtrim(number_format((float) $value, 2), '0'), '.') . '%';
        };
        $out = [];
        $parts = [];
        if ((float) ($r['percent'] ?? 0) > 0) {
            $parts[] = 'you get <b>' . self::e($percent($r['percent'])) . '</b> of it as credit';
        }
        if ((float) ($r['friend_percent'] ?? 0) > 0) {
            $parts[] = 'they get <b>' . self::e($percent($r['friend_percent'])) . '</b> extra';
        }
        if ($parts !== []) {
            $out[] = 'When a friend tops up ' . self::e($payments->money($r['min_amount'] ?? 0)) . ' or more for the first time, ' . implode(' and ', $parts) . '.';
        }
        if ($this->milestoneOn()) {
            $out[] = 'When ' . ($parts !== [] ? 'their' : 'a friend\'s') . ' top-ups reach ' . self::e($payments->money($r['milestone_amount'], true))
                . ' in total, you get <b>' . self::e(self::credit((float) $r['milestone_bonus'])) . ' credit</b>' . ($parts !== [] ? ' more' : '') . '.';
        }

        return $out;
    }

    public function milestoneOn(): bool
    {
        return (float) $this->cfg('milestone_bonus', 0) > 0 && (float) $this->cfg('milestone_amount', 0) > 0;
    }

    /** "15" or "15.50". */
    public static function credit(float $value): string
    {
        return floor($value) == $value ? number_format($value, 0) : number_format($value, 2);
    }

    /**
     * Fixed bonus for the referrer once the friend's paid top-ups reach referral.milestone_amount (once per friend).
     */
    private function milestone(array $order): void
    {
        if (!$this->milestoneOn()) {
            return;
        }
        $db = $this->app->db();
        $friend = strtolower((string) $order['username']);
        $ref = $db->one('SELECT * FROM ' . $this->t('referrals') . " WHERE friend = ? AND milestone_status = '' AND status <> 'rejected'", [$friend]);
        if ($ref === null) {
            return;
        }
        $target = (float) $this->cfg('milestone_amount');
        $paid = $db->one('SELECT COALESCE(SUM(amount), 0) AS total FROM ' . $db->table('orders') . " WHERE LOWER(username) = ? AND status = 'credited'", [$friend]);
        $total = (float) ($paid['total'] ?? 0);
        if ($total + 0.000001 < $target) {
            return;
        }
        $recent = $db->one(
            'SELECT COUNT(*) AS n FROM ' . $this->t('referrals') . " WHERE referrer = ? AND milestone_status = 'paid' AND milestone_at > ?",
            [(string) $ref['referrer'], time() - 30 * 86400]
        );
        if ((int) ($recent['n'] ?? 0) >= (int) $this->cfg('max_per_month', 20)) {
            $db->run('UPDATE ' . $this->t('referrals') . " SET milestone_status = 'rejected', note = ? WHERE id = ? AND milestone_status = ''",
                ['milestone: monthly limit reached', $ref['id']]);
            return;
        }
        // Claim it: only one process pays a milestone.
        if ($db->run('UPDATE ' . $this->t('referrals') . " SET milestone_status = 'paying', milestone_order = ? WHERE id = ? AND milestone_status = ''",
            [(string) $order['id'], $ref['id']]) !== 1) {
            return;
        }
        $bonus = round((float) $this->cfg('milestone_bonus'), 2);
        $money = $this->app->payments()->money($target, true);
        try {
            $referrer = $this->app->payments()->lookupUser((string) $ref['referrer']);
            if ($referrer === null) {
                throw new \RuntimeException('referrer account not found');
            }
            $this->app->magnus()->addCredit((int) $referrer['id'], number_format($bonus, 2, '.', ''),
                'Referral bonus: ' . $order['username'] . ' topped up ' . $money . ', referral #' . $ref['id']);
            $db->run('UPDATE ' . $this->t('referrals') . " SET milestone_status = 'paid', milestone_bonus = ?, milestone_at = ? WHERE id = ?",
                [$bonus, time(), $ref['id']]);
        } catch (\Throwable $e) {
            $db->run('UPDATE ' . $this->t('referrals') . " SET milestone_status = 'failed', note = ? WHERE id = ?",
                [substr('milestone: ' . $e->getMessage(), 0, 500), $ref['id']]);
            $this->app->log('error', 'Referral milestone bonus failed', ['referral' => $ref['id'], 'error' => $e->getMessage()]);
            $this->tellAdmins('🚨 <b>Referral bonus failed</b>: ' . self::e(self::credit($bonus)) . ' credit for <code>' . self::e((string) $ref['referrer'])
                . '</code> (friend <code>' . self::e((string) $order['username']) . '</code> reached ' . self::e($money) . '): ' . self::e($e->getMessage())
                . '. Add it by hand with /addcredit.');
            return;
        }
        $this->app->log('info', 'Referral milestone rewarded', ['referral' => $ref['id'], 'bonus' => $bonus]);
        $this->tell($this->app->customers()->chatsForUsername((string) $ref['referrer']),
            '🎁 <b>Referral bonus</b>' . "\nYour friend <code>" . self::e((string) $order['username']) . '</code> has topped up ' . self::e($money)
            . ' in total. <b>+' . self::e(self::credit($bonus)) . '</b> credit was added to <code>' . self::e((string) $ref['referrer']) . '</code>. Thank you!');
        $this->tellAdmins('🎁 Referral: <code>' . self::e((string) $order['username']) . '</code> (invited by <code>' . self::e((string) $ref['referrer'])
            . '</code>) reached ' . self::e($money) . ' in top-ups. Bonus: ' . self::e(self::credit($bonus)) . ' credit.');
    }

    /**
     * The percentage bonuses on the friend's first qualifying top-up.
     */
    private function firstTopup(array $order): void
    {
        $db = $this->app->db();
        $ref = $db->one('SELECT * FROM ' . $this->t('referrals') . " WHERE friend = ? AND status = 'pending'", [strtolower((string) $order['username'])]);
        if ($ref === null || (float) $order['amount'] < (float) $this->cfg('min_amount', 10)) {
            return;
        }
        $recent = $db->one(
            'SELECT COUNT(*) AS n FROM ' . $this->t('referrals') . " WHERE referrer = ? AND status = 'rewarded' AND rewarded_at > ?",
            [(string) $ref['referrer'], time() - 30 * 86400]
        );
        if ((int) ($recent['n'] ?? 0) >= (int) $this->cfg('max_per_month', 20)) {
            $db->run('UPDATE ' . $this->t('referrals') . " SET status = 'rejected', note = ? WHERE id = ?", ['monthly limit reached', $ref['id']]);
            return;
        }
        // Claim it: only one process pays a referral.
        if ($db->run('UPDATE ' . $this->t('referrals') . " SET status = 'paying', order_id = ? WHERE id = ? AND status = 'pending'", [(string) $order['id'], $ref['id']]) !== 1) {
            return;
        }

        $credit = (float) $order['credit'];
        $max = (float) $this->cfg('max_bonus', 20);
        $friendBonus = round(min($credit * (float) $this->cfg('friend_percent', 5) / 100, $max), 2);
        $referrerBonus = round(min($credit * (float) $this->cfg('percent', 5) / 100, $max), 2);
        $magnus = $this->app->magnus();
        $done = [];
        try {
            if ($friendBonus > 0) {
                $magnus->addCredit((int) $order['magnus_user_id'], number_format($friendBonus, 2, '.', ''), 'Welcome bonus, referral #' . $ref['id']);
                $done[] = 'friend';
            }
            $referrer = $this->app->payments()->lookupUser((string) $ref['referrer']);
            if ($referrer === null) {
                throw new \RuntimeException('referrer account not found');
            }
            if ($referrerBonus > 0) {
                $magnus->addCredit((int) $referrer['id'], number_format($referrerBonus, 2, '.', ''), 'Referral bonus for ' . $order['username'] . ', referral #' . $ref['id']);
                $done[] = 'referrer';
            }
            $db->run('UPDATE ' . $this->t('referrals') . " SET status = 'rewarded', friend_bonus = ?, referrer_bonus = ?, rewarded_at = ? WHERE id = ?",
                [$friendBonus, $referrerBonus, time(), $ref['id']]);
        } catch (\Throwable $e) {
            $note = 'paid: ' . ($done === [] ? 'nothing' : implode(', ', $done)) . '; error: ' . $e->getMessage();
            $db->run('UPDATE ' . $this->t('referrals') . " SET status = 'failed', note = ? WHERE id = ?", [substr($note, 0, 500), $ref['id']]);
            $this->app->log('error', 'Referral bonus failed', ['referral' => $ref['id'], 'note' => $note]);
            $this->tellAdmins('🚨 <b>Referral bonus failed</b> for <code>' . self::e((string) $ref['referrer']) . '</code> → <code>'
                . self::e((string) $order['username']) . '</code> (' . self::e($note) . "). Add the missing bonus by hand with /addcredit.");
            return;
        }
        $this->app->log('info', 'Referral rewarded', ['referral' => $ref['id'], 'friend_bonus' => $friendBonus, 'referrer_bonus' => $referrerBonus]);
        $this->tell($this->app->customers()->chatsForUsername((string) $ref['referrer']),
            '🎁 <b>Referral bonus</b>' . "\nYour friend <code>" . self::e((string) $order['username']) . '</code> made their first top-up. <b>+'
            . self::e(number_format($referrerBonus, 2)) . '</b> credit was added to <code>' . self::e((string) $ref['referrer']) . '</code>. Thank you!');
        $friendChats = $this->app->customers()->chatsForUsername((string) $order['username']);
        if (!empty($order['tg_chat_id'])) {
            $friendChats[] = (string) $order['tg_chat_id'];
        }
        $this->tell(array_unique($friendChats), '🎁 <b>Welcome bonus</b>' . "\n<b>+" . self::e(number_format($friendBonus, 2))
            . '</b> extra credit was added to <code>' . self::e((string) $order['username']) . '</code> because a friend invited you.');
        $this->tellAdmins('🎁 Referral: <code>' . self::e((string) $ref['referrer']) . '</code> invited <code>' . self::e((string) $order['username'])
            . '</code>. Bonuses: ' . self::e(number_format($referrerBonus, 2)) . ' / ' . self::e(number_format($friendBonus, 2)) . '.');
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function recent(int $limit = 8): array
    {
        return $this->app->db()->all('SELECT * FROM ' . $this->t('referrals') . ' ORDER BY created_at DESC LIMIT ' . max(1, $limit));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param string[] $chats
     */
    private function tell(array $chats, string $html): void
    {
        if (!$this->app->telegramEnabled()) {
            return;
        }
        foreach ($chats as $chat) {
            try {
                $this->app->bot()->sendTo((string) $chat, $html);
            } catch (\Throwable $e) {
            }
        }
    }

    private function tellAdmins(string $html): void
    {
        if ($this->app->telegramEnabled() && !empty($this->app->config['telegram']['notify_admins'])) {
            $this->tell(array_map('strval', (array) $this->app->config['telegram']['admin_chat_ids']), $html);
        }
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
