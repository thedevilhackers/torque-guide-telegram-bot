<?php

declare(strict_types=1);

namespace Gateway;

/**
 * The desk phone's live admin screen (unitycarrier-esp32-phone): a secret, read-only link that answers with who is
 * in the customer panel, calls running and support waiting, as simple "key=value" lines.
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

    /** @return array{by:string, at:int, used:int}|null */
    public function info(): ?array
    {
        $row = json_decode((string) $this->app->db()->kvGet(self::KEY), true);
        if (!is_array($row) || empty($row['hash'])) {
            return null;
        }

        return ['by' => (string) ($row['by'] ?? ''), 'at' => (int) ($row['at'] ?? 0), 'used' => (int) ($row['used'] ?? 0)];
    }

    /** Makes a new link (the old one stops working) and returns its secret, shown once. */
    public function create(string $admin): string
    {
        $token = bin2hex(random_bytes(24));
        $this->app->db()->kvSet(self::KEY, (string) json_encode(['hash' => hash('sha256', $token), 'by' => $admin, 'at' => time(), 'used' => 0]));
        $this->app->log('info', 'Admin made a desk phone status link', ['admin' => $admin]);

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
        try {
            $log = new CallLog($this->app, $this->magnus);
            $live = $log->liveCount();
            $today = $log->periods('', false)['today'] ?? [];
            $calls = (int) ($today['answered'] ?? 0);
            $minutes = (int) round(((int) ($today['seconds'] ?? 0)) / 60);
        } catch (\Throwable $e) {
            // No call records here: the call numbers stay empty.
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
            'visitors' => array_slice($customers, 0, 8),
        ];
    }

    /** The "key=value" lines the phone reads. */
    public static function text(array $data): string
    {
        $clean = static function ($value): string {
            return trim((string) preg_replace('/[\x00-\x1f|=]/', '', (string) $value));
        };
        $out = "ok=1\n";
        foreach (['online', 'admins', 'today', 'live', 'calls_today', 'minutes_today', 'support', 'updated'] as $key) {
            $out .= $key . '=' . $clean($data[$key] ?? '') . "\n";
        }
        foreach ($data['visitors'] ?? [] as $v) {
            $out .= 'c=' . $clean($v['user']) . '|' . $clean($v['device']) . '|' . (int) $v['minutes'] . "\n";
        }

        return $out;
    }
}
