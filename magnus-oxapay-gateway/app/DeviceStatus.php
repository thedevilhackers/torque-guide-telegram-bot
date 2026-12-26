<?php

declare(strict_types=1);

namespace Gateway;

/**
 * The desk phone's admin screens (unitycarrier-esp32-phone): a secret link that answers with who is in the customer
 * panel, calls running and recent, money today, sign-ups waiting, and the support chats waiting, as simple
 * "key=value" lines. When the admin allows it, the phone can also answer a support chat with a saved message.
 *
 * An admin makes the link in the panel (🔐 Security → 📟 Desk phone status). Only a hash of it is stored; making a
 * new link stops the old one, and "Turn off" stops it altogether.
 */
final class DeviceStatus
{
    private const KEY = 'device_status';

    /** @var App */
    private $app;

    /** @var MagnusDb|null */
    private $magnus;

    public function __construct(App $app, ?MagnusDb $magnus = null)
    {
        $this->app = $app;
        $this->magnus = $magnus;
    }

    /** @return array{by:string, at:int, used:int, reply:bool}|null */
    public function info(): ?array
    {
        $row = json_decode((string) $this->app->db()->kvGet(self::KEY), true);
        if (!is_array($row) || empty($row['hash'])) {
            return null;
        }

        return ['by' => (string) ($row['by'] ?? ''), 'at' => (int) ($row['at'] ?? 0), 'used' => (int) ($row['used'] ?? 0),
            'reply' => !empty($row['reply'])];
    }

    /**
     * Makes a new link (the old one stops working) and returns its secret, shown once.
     *
     * @param bool $reply the phone may answer support chats with saved messages
     */
    public function create(string $admin, bool $reply = false): string
    {
        $token = bin2hex(random_bytes(24));
        $this->app->db()->kvSet(self::KEY, (string) json_encode(['hash' => hash('sha256', $token), 'by' => $admin, 'at' => time(), 'used' => 0,
            'reply' => $reply]));
        $this->app->log('info', 'Admin made a desk phone status link', ['admin' => $admin, 'replies' => $reply ? 'allowed' : 'no']);

        return $token;
    }

    public function off(string $admin): void
    {
        $this->app->db()->kvSet(self::KEY, null);
        $this->app->log('info', 'Admin turned off the desk phone status link', ['admin' => $admin]);
    }

    public function url(string $token): string
    {
        return $this->app->baseUrl() . '/panel/device.php?k=' . $token;
    }

    public function check(string $token): bool
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
            return false;
        }
        $db = $this->app->db();
        $row = json_decode((string) $db->kvGet(self::KEY), true);
        if (!is_array($row) || empty($row['hash']) || !hash_equals((string) $row['hash'], hash('sha256', $token))) {
            return false;
        }
        if (time() - (int) ($row['used'] ?? 0) > 300) {
            $row['used'] = time();
            $db->kvSet(self::KEY, (string) json_encode($row));
        }

        return true;
    }

    /**
     * @return array{online:int, admins:int, today:int, live:int|null, calls_today:int, minutes_today:int, support:int,
     *               updated:string, visitors:list<array{user:string, device:string, minutes:int}>}
     */
    public function snapshot(): array
    {
        $info = $this->info();
        $presence = $this->app->presence();
        $now = time();
        $customers = [];
        $admins = 0;
        foreach ($presence->online($now) as $row) {
            if ($row['admin']) {
                $admins++;
                continue;
            }
            $customers[] = [
                'user' => $row['username'],
                'device' => str_replace(' · ', '/', $row['device']),
                'minutes' => (int) floor(($now - $row['since']) / 60),
            ];
        }
        $live = null;
        $calls = 0;
        $minutes = 0;
        $revenue = null;
        $profit = null;
        $recent = [];
        $payments = $this->app->payments();
        try {
            $log = new CallLog($this->app, $this->magnus);
            $live = $log->liveCount();
            $today = $log->periods('', true)['today'] ?? [];
            $calls = (int) ($today['answered'] ?? 0);
            $minutes = (int) round(((int) ($today['seconds'] ?? 0)) / 60);
            $revenue = $payments->money($today['cost'] ?? 0);
            $profit = isset($today['profit']) ? $payments->money($today['profit']) : null;
            foreach ($log->recent(false, '', 0, 8)['calls'] as $call) {
                $recent[] = [
                    'time' => substr((string) $call['time'], 11, 5),
                    'user' => (string) $call['username'],
                    'number' => (string) $call['number'],
                    'seconds' => (int) $call['seconds'],
                    'cost' => $payments->money($call['cost']),
                    'country' => (string) ($call['country']['name'] ?? ''),
                ];
            }
        } catch (\Throwable $e) {
            // No call records here: the call numbers stay empty.
        }
        $liveCalls = [];
        try {
            foreach ($this->app->magnus()->liveCalls(8) as $call) {
                $liveCalls[] = [
                    'sip' => (string) ($call['sip_account'] ?? ''),
                    'number' => (string) ($call['ndiscado'] ?? ''),
                    'seconds' => (int) ($call['duration'] ?? 0),
                    'status' => (string) ($call['status'] ?? ''),
                ];
            }
        } catch (\Throwable $e) {
        }
        $start = (int) strtotime('today');
        $topups = $payments->totalsBetween($start, time() + 1);
        $db = $this->app->db();
        $paid = $db->one('SELECT username, amount, currency, credited_at FROM ' . $db->table('orders')
            . " WHERE status = 'credited' ORDER BY credited_at DESC LIMIT 1");
        $support = [];
        foreach ($this->app->support()->threads(true, '', 6) as $t) {
            $last = $t['last'] ?? null;
            $support[] = [
                'thread' => $t['thread'],
                'name' => $t['name'],
                'minutes' => $last ? (int) floor(($now - (int) $last['time']) / 60) : 0,
                'text' => $last ? (string) $last['text'] : '',
                'unread' => (int) $t['unread'],
            ];
        }
        // Message ids are time-ordered text: the phone only checks whether this one changed.
        $lastIn = (string) ($db->one('SELECT MAX(id) AS m FROM ' . $db->table('messages') . " WHERE direction = 'in'")['m'] ?? '');
        [$pending, $low] = $this->accountCounts();
        $templates = [];
        if ($info !== null && $info['reply']) {
            foreach ((new Templates($this->app))->all() as $t) {
                if (self::forOne($t['audience']) && count($templates) < 8) {
                    $templates[] = ['id' => $t['id'], 'title' => $t['title']];
                }
            }
        }

        return [
            'online' => count($customers),
            'admins' => $admins,
            'today' => $presence->counts($now)['today'],
            'live' => $live,
            'calls_today' => $calls,
            'minutes_today' => $minutes,
            'support' => $this->app->support()->waiting(),
            'updated' => date('H:i', $now),
            'revenue_today' => $revenue,
            'profit_today' => $profit,
            'topups_today' => (int) $topups['count'],
            'topups_amount' => $payments->money($topups['amount']),
            'pending' => $pending,
            'low' => $low,
            'last_paid' => (int) ($paid['credited_at'] ?? 0),
            'last_paid_text' => $paid ? (string) $paid['username'] . ' ' . $payments->money($paid['amount'], false, (string) $paid['currency']) : '',
            'support_last' => $lastIn,
            'reply' => $info !== null && $info['reply'] ? 1 : 0,
            'visitors' => array_slice($customers, 0, 8),
            'support_threads' => $support,
            'live_calls' => $liveCalls,
            'recent_calls' => $recent,
            'templates' => $templates,
        ];
    }

    /** @return array{0:int|null, 1:int|null} sign-ups waiting for activation, active customers with a low balance */
    private function accountCounts(): array
    {
        try {
            $pdo = ($this->magnus ?? new MagnusDb($this->app))->pdo();
            $from = ' FROM pkg_user u JOIN pkg_group_user g ON g.id = u.id_group WHERE g.id_user_type = 3';
            $pending = (int) $pdo->query('SELECT COUNT(*)' . $from . ' AND u.active = 2')->fetchColumn();
            $threshold = (float) ($this->app->config['payments']['low_balance'] ?? 0);
            $stmt = $pdo->prepare('SELECT COUNT(*)' . $from . ' AND u.active = 1 AND u.credit < ?');
            $stmt->execute([$threshold > 0 ? $threshold : 1.0]);

            return [$pending, (int) $stmt->fetchColumn()];
        } catch (\Throwable $e) {
            return [null, null];
        }
    }

    /**
     * One support conversation for the phone: the latest messages, the name, and the customer's phone number for
     * calling back (when the account has one).
     *
     * @return array{thread:string, name:string, phone:string, messages:list<array{from:string, time:string, author:string, text:string}>}
     */
    public function conversation(string $thread): array
    {
        $thread = $this->checkThread($thread);
        $page = $this->app->support()->thread($thread, '', 8);
        $messages = [];
        foreach ($page['messages'] as $m) {
            $messages[] = ['from' => $m['from'] === 'customer' ? 'in' : 'out', 'time' => date('H:i', (int) $m['time']),
                'author' => (string) $m['author'], 'text' => (string) $m['text']];
        }
        $name = $thread;
        $phone = '';
        if (Support::isChatKey($thread)) {
            foreach ($this->app->support()->threads(false, $thread, 1) as $t) {
                $name = $t['name'];
            }
        } else {
            try {
                $pdo = ($this->magnus ?? new MagnusDb($this->app))->pdo();
                $stmt = $pdo->prepare('SELECT phone FROM pkg_user WHERE LOWER(username) = ?');
                $stmt->execute([$thread]);
                $phone = trim((string) $stmt->fetchColumn());
            } catch (\Throwable $e) {
            }
        }

        return ['thread' => $thread, 'name' => $name, 'phone' => $phone, 'messages' => $messages];
    }

    /**
     * Answers a support chat with a saved message, when the link allows it. Goes to the panel and the customer's
     * Telegram, like a reply from the admin panel.
     */
    public function reply(string $thread, string $templateId): void
    {
        $info = $this->info();
        if ($info === null || !$info['reply']) {
            throw new UserError('not_allowed', 'This link may not reply. Make a link that allows replies in the admin panel.', 403);
        }
        $thread = $this->checkThread($thread);
        $text = null;
        foreach ((new Templates($this->app))->all() as $t) {
            if ($t['id'] === $templateId && self::forOne($t['audience'])) {
                $text = $t['text'];
            }
        }
        if ($text === null) {
            throw new UserError('not_found', 'That saved message no longer exists.', 404);
        }
        if (!$this->app->db()->rateLimit('device_reply', 30, 600)) {
            throw new UserError('rate_limited', 'Too many replies. Please wait a few minutes.', 429);
        }
        $who = 'Desk phone (' . $info['by'] . ')';
        $this->app->support()->reply($thread, $text, $who, 'panel');
        $this->app->log('info', 'Desk phone answered a support chat with a saved message', ['user' => $thread, 'template' => $templateId, 'admin' => $who]);
    }

    /** Saved messages for one customer ("One customer", or no audience set); never the broadcast ones. */
    private static function forOne(string $audience): bool
    {
        return $audience === 'user' || $audience === '';
    }

    private function checkThread(string $thread): string
    {
        $thread = strtolower(trim($thread));
        if (!preg_match('/^(tg:-?\d{1,20}|[a-z0-9][a-z0-9_.@+-]{0,99})$/', $thread)) {
            throw new UserError('bad_request', 'Unknown conversation.');
        }
        $db = $this->app->db();
        if ($db->one('SELECT 1 AS x FROM ' . $db->table('messages') . ' WHERE thread = ? LIMIT 1', [$thread]) === null) {
            throw new UserError('not_found', 'Unknown conversation.', 404);
        }

        return $thread;
    }

    /**
     * The "key=value" lines the phone reads. Lists repeat their key: c (customer in the panel), s (support chat
     * waiting), l (live call), r (recent call), t (saved message the phone may send).
     */
    public static function text(array $data): string
    {
        $clean = static function ($value, int $max = 80): string {
            $v = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[\x00-\x08\x0b-\x1f|=]/', '', (string) $value)));

            return function_exists('mb_substr') ? mb_substr($v, 0, $max) : substr($v, 0, $max);
        };
        $out = "ok=1\n";
        foreach (['online', 'admins', 'today', 'live', 'calls_today', 'minutes_today', 'support', 'updated', 'revenue_today', 'profit_today',
                  'topups_today', 'topups_amount', 'pending', 'low', 'last_paid', 'last_paid_text', 'support_last', 'reply'] as $key) {
            if (array_key_exists($key, $data) || in_array($key, ['online', 'admins', 'today', 'live', 'calls_today', 'minutes_today', 'support', 'updated'], true)) {
                $out .= $key . '=' . $clean($data[$key] ?? '') . "\n";
            }
        }
        foreach ($data['visitors'] ?? [] as $v) {
            $out .= 'c=' . $clean($v['user']) . '|' . $clean($v['device']) . '|' . (int) $v['minutes'] . "\n";
        }
        foreach ($data['support_threads'] ?? [] as $v) {
            $out .= 's=' . $clean($v['thread']) . '|' . $clean($v['name'], 40) . '|' . (int) $v['minutes'] . '|' . (int) $v['unread'] . '|' . $clean($v['text'], 70) . "\n";
        }
        foreach ($data['live_calls'] ?? [] as $v) {
            $out .= 'l=' . $clean($v['sip']) . '|' . $clean($v['number']) . '|' . (int) $v['seconds'] . '|' . $clean($v['status'], 20) . "\n";
        }
        foreach ($data['recent_calls'] ?? [] as $v) {
            $out .= 'r=' . $clean($v['time']) . '|' . $clean($v['user']) . '|' . $clean($v['number']) . '|' . (int) $v['seconds'] . '|' . $clean($v['cost']) . '|' . $clean($v['country'], 30) . "\n";
        }
        foreach ($data['templates'] ?? [] as $v) {
            $out .= 't=' . $clean($v['id']) . '|' . $clean($v['title'], 40) . "\n";
        }

        return $out;
    }

    /** One conversation as lines: name, phone, then m=in|out|time|author|text per message. */
    public static function conversationText(array $c): string
    {
        $clean = static function ($value, int $max = 300): string {
            $v = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[\x00-\x08\x0b-\x1f|=]/', '', (string) $value)));

            return function_exists('mb_substr') ? mb_substr($v, 0, $max) : substr($v, 0, $max);
        };
        $out = "ok=1\nthread=" . $clean($c['thread'], 110) . "\nname=" . $clean($c['name'], 60) . "\nphone=" . $clean($c['phone'], 30) . "\n";
        foreach ($c['messages'] as $m) {
            $out .= 'm=' . ($m['from'] === 'in' ? 'in' : 'out') . '|' . $clean($m['time'], 5) . '|' . $clean($m['author'], 40) . '|' . $clean($m['text']) . "\n";
        }

        return $out;
    }
}
