<?php

declare(strict_types=1);

namespace Gateway;

/**
 * Who is using the customer panel right now.
 *
 * Every page and action of a logged-in account (and a small heartbeat the open page sends each minute) updates one
 * row per account: when the visit started, when it was last seen, the IP address and the kind of device. An account
 * counts as online while it was seen in the last 3 minutes and did not press Log out. Only a short device label is
 * kept, never the whole browser string.
 */
final class Presence
{
    /** Seen within this many seconds = online. The open page sends a heartbeat every 60 seconds. */
    public const ONLINE = 180;

    /** Write at most this often per account, so the heartbeat stays cheap. */
    private const WRITE_EVERY = 50;

    /** A gap longer than this starts a new visit. */
    private const NEW_VISIT = 900;

    /** @var App */
    private $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private function t(): string
    {
        return $this->app->db()->table('panel_seen');
    }

    /**
     * @param array{id_user:int, username:string, is_admin:bool} $session
     */
    public function touch(array $session, string $ip, string $agent, ?int $now = null): void
    {
        $now = $now ?? time();
        $key = strtolower($session['username']);
        $db = $this->app->db();
        $row = $db->one('SELECT since, last_seen, left_at FROM ' . $this->t() . ' WHERE ukey = ?', [$key]);
        $values = [
            'username' => substr($session['username'], 0, 100),
            'id_user' => (int) $session['id_user'],
            'is_admin' => $session['is_admin'] ? 1 : 0,
            'ip' => substr($ip, 0, 45),
            'device' => self::device($agent),
        ];
        if ($row === null) {
            try {
                $db->insert('panel_seen', ['ukey' => $key, 'since' => $now, 'last_seen' => $now, 'left_at' => 0] + $values);
            } catch (\PDOException $e) {
                // Two requests at once: the other one wrote the row.
            }
            return;
        }
        $left = (int) $row['left_at'] > 0;
        if (!$left && $now - (int) $row['last_seen'] < self::WRITE_EVERY) {
            return;
        }
        $since = $left || $now - (int) $row['last_seen'] > self::NEW_VISIT ? $now : (int) $row['since'];
        $db->run(
            'UPDATE ' . $this->t() . ' SET username = ?, id_user = ?, is_admin = ?, ip = ?, device = ?, since = ?, last_seen = ?, left_at = 0 WHERE ukey = ?',
            [$values['username'], $values['id_user'], $values['is_admin'], $values['ip'], $values['device'], $since, $now, $key]
        );
    }

    /** The account pressed Log out: no longer online. */
    public function leave(string $username, ?int $now = null): void
    {
        $this->app->db()->run('UPDATE ' . $this->t() . ' SET left_at = ? WHERE ukey = ?', [$now ?? time(), strtolower($username)]);
    }

    /**
     * Accounts online now, the most recently started visit first.
     *
     * @return list<array{username:string, id_user:int, admin:bool, since:int, last_seen:int, ip:string, device:string}>
     */
    public function online(?int $now = null): array
    {
        $now = $now ?? time();

        return array_map([self::class, 'row'], $this->app->db()->all(
            'SELECT * FROM ' . $this->t() . ' WHERE last_seen >= ? AND left_at = 0 ORDER BY since DESC LIMIT 500',
            [$now - self::ONLINE]
        ));
    }

    /**
     * Everyone seen since $since (lower-case username => row), for the customer list.
     *
     * @return array<string, array{username:string, id_user:int, admin:bool, since:int, last_seen:int, ip:string, device:string, online:bool}>
     */
    public function seenSince(int $since, ?int $now = null): array
    {
        $now = $now ?? time();
        $out = [];
        foreach ($this->app->db()->all('SELECT * FROM ' . $this->t() . ' WHERE last_seen >= ?', [$since]) as $row) {
            $out[strtolower((string) $row['username'])] = self::row($row) + [
                'online' => (int) $row['last_seen'] >= $now - self::ONLINE && (int) $row['left_at'] === 0,
            ];
        }

        return $out;
    }

    /** @return array{online:int, admins:int, today:int} */
    public function counts(?int $now = null): array
    {
        $now = $now ?? time();
        $out = ['online' => 0, 'admins' => 0, 'today' => 0];
        foreach ($this->online($now) as $row) {
            $out[$row['admin'] ? 'admins' : 'online']++;
        }
        $out['today'] = (int) ($this->app->db()->one(
            'SELECT COUNT(*) AS c FROM ' . $this->t() . ' WHERE last_seen >= ? AND is_admin = 0',
            [(int) strtotime('today', $now)]
        )['c'] ?? 0);

        return $out;
    }

    /**
     * "Chrome · Windows", "Safari · iPhone", "Telegram · Android": enough to recognise a device, nothing more.
     */
    public static function device(string $agent): string
    {
        $ua = substr($agent, 0, 500);
        $browser = 'Browser';
        foreach ([
            'Telegram' => '/Telegram/i', 'Edge' => '/Edg(e|A|iOS)?\//', 'Opera' => '/OPR\/|Opera/', 'Samsung Internet' => '/SamsungBrowser/',
            'Firefox' => '/Firefox\/|FxiOS/', 'Chrome' => '/Chrome\/|CriOS/', 'Safari' => '/Safari\//',
        ] as $name => $pattern) {
            if (preg_match($pattern, $ua)) {
                $browser = $name;
                break;
            }
        }
        $system = '';
        foreach ([
            'iPhone' => '/iPhone/', 'iPad' => '/iPad/', 'Android' => '/Android/', 'Windows' => '/Windows/',
            'Mac' => '/Macintosh|Mac OS X/', 'ChromeOS' => '/CrOS/', 'Linux' => '/Linux/',
        ] as $name => $pattern) {
            if (preg_match($pattern, $ua)) {
                $system = $name;
                break;
            }
        }

        return $system !== '' ? $browser . ' · ' . $system : $browser;
    }

    /**
     * @param array<string,mixed> $row
     * @return array{username:string, id_user:int, admin:bool, since:int, last_seen:int, ip:string, device:string}
     */
    private static function row(array $row): array
    {
        return [
            'username' => (string) $row['username'],
            'id_user' => (int) $row['id_user'],
            'admin' => (int) $row['is_admin'] === 1,
            'since' => (int) $row['since'],
            'last_seen' => (int) $row['last_seen'],
            'ip' => (string) ($row['ip'] ?? ''),
            'device' => (string) ($row['device'] ?? ''),
        ];
    }
}
