<?php

declare(strict_types=1);

namespace Gateway;

/**
 * Recent call records for admins, read from the MagnusBilling database:
 * answered calls (pkg_cdr) and failed calls (pkg_cdr_failed), with who made them and which country they went to.
 *
 * Only the columns every MagnusBilling version has are required. The destination name (pkg_prefix), the trunk
 * (pkg_trunk) and the hangup cause are shown when they are there.
 */
final class CallLog
{
    public const PAGE = 10;

    /** Most calls read for the "by country" summary. */
    public const SUMMARY_MAX = 20000;

    /** pkg_cdr_failed.terminatecauseid (the Asterisk dial status). */
    private const STATUS = [
        1 => 'Answered', 2 => 'Busy', 3 => 'No answer', 4 => 'Cancelled by caller', 5 => 'Congestion (route failed)',
        6 => 'Unavailable (no route or trunk down)', 7 => 'Do not call', 8 => 'Torture', 9 => 'Invalid number',
    ];

    /** Common Q.850 hangup causes. */
    private const CAUSE = [
        1 => 'number does not exist', 3 => 'no route', 16 => 'normal hang-up', 17 => 'busy', 18 => 'no response',
        19 => 'no answer', 20 => 'phone off', 21 => 'call rejected', 22 => 'number changed', 27 => 'destination out of order',
        28 => 'invalid number format', 29 => 'facility rejected', 31 => 'normal', 34 => 'no circuit available',
        38 => 'network out of order', 41 => 'temporary failure', 42 => 'switch congestion', 44 => 'channel not available',
        47 => 'resource unavailable', 50 => 'not subscribed', 52 => 'outgoing calls barred', 54 => 'incoming calls barred',
        57 => 'not authorised', 58 => 'not available', 63 => 'service not available', 65 => 'not implemented',
        66 => 'channel type not implemented', 69 => 'facility not implemented', 79 => 'service not implemented',
        88 => 'incompatible destination', 95 => 'invalid message', 102 => 'timeout', 111 => 'protocol error',
        127 => 'interworking error',
    ];

    /** @var MagnusDb */
    private $magnus;

    public function __construct(App $app, ?MagnusDb $magnus = null)
    {
        $this->magnus = $magnus ?? new MagnusDb($app);
    }

    /**
     * Latest calls, newest first.
     *
     * @param bool   $failed   failed calls (pkg_cdr_failed) instead of answered ones (pkg_cdr)
     * @param string $username only this customer's calls ('' for everyone)
     * @param int    $before   only calls older than this record id (the next page; 0 for the newest)
     * @return array{found:bool, username:string, calls:list<array<string,mixed>>, more:bool}
     *         found is false when $username is not a customer. Each call: id, time, username, sip, number,
     *         country (Countries::lookup or null), destination, seconds, cost, trunk, uniqueid (for the recording),
     *         status (failed calls only)
     */
    public function recent(bool $failed, string $username = '', int $before = 0, int $limit = self::PAGE): array
    {
        $pdo = $this->magnus->pdo();
        $where = [];
        $params = [];
        $username = trim($username);
        if ($username !== '') {
            $user = $this->userId($pdo, $username);
            if ($user === null) {
                return ['found' => false, 'username' => $username, 'calls' => [], 'more' => false];
            }
            [$userId, $username] = $user;
            $where[] = 'id_user = ?';
            $params[] = $userId;
        }
        if ($before > 0) {
            $where[] = 'id < ?';
            $params[] = $before;
        }
        $limit = max(1, min(50, $limit));
        $stmt = $pdo->prepare('SELECT * FROM ' . ($failed ? 'pkg_cdr_failed' : 'pkg_cdr')
            . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT ' . ($limit + 1));
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        $users = $this->names($pdo, 'SELECT id, username AS name FROM pkg_user', array_column($rows, 'id_user'));
        $destinations = $this->names($pdo, 'SELECT id, destination AS name FROM pkg_prefix', array_column($rows, 'id_prefix'));
        $trunks = $this->names($pdo, 'SELECT id, trunkcode AS name FROM pkg_trunk', array_column($rows, 'id_trunk'));

        $calls = [];
        foreach ($rows as $row) {
            $number = (string) ($row['calledstation'] ?? '');
            $call = [
                'id' => (int) $row['id'],
                'time' => (string) ($row['starttime'] ?? ''),
                'username' => $users[(int) ($row['id_user'] ?? 0)] ?? ('#' . (int) ($row['id_user'] ?? 0)),
                'sip' => trim((string) ($row['src'] ?? '')),
                'number' => $number,
                'country' => Countries::lookup($number),
                'destination' => trim($destinations[(int) ($row['id_prefix'] ?? 0)] ?? ''),
                'seconds' => (int) ($row['sessiontime'] ?? 0),
                'cost' => (float) ($row['sessionbill'] ?? 0),
                'trunk' => trim($trunks[(int) ($row['id_trunk'] ?? 0)] ?? ''),
                'uniqueid' => trim((string) ($row['uniqueid'] ?? '')),
            ];
            if ($failed) {
                $call['status'] = self::failure((int) ($row['terminatecauseid'] ?? 0), (int) ($row['hangupcause'] ?? 0));
            }
            $calls[] = $call;
        }

        return ['found' => true, 'username' => $username, 'calls' => $calls, 'more' => $more];
    }

    /**
     * One answered call by its record id, only if it belongs to $username (when given).
     *
     * @return array<string,mixed>|null the call as in recent()
     */
    public function answered(int $id, string $username = ''): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $pdo = $this->magnus->pdo();
        $sql = 'SELECT * FROM pkg_cdr WHERE id = ?';
        $params = [$id];
        if (trim($username) !== '') {
            $user = $this->userId($pdo, $username);
            if ($user === null) {
                return null;
            }
            $sql .= ' AND id_user = ?';
            $params[] = $user[0];
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $users = $this->names($pdo, 'SELECT id, username AS name FROM pkg_user', [$row['id_user'] ?? 0]);
        $destinations = $this->names($pdo, 'SELECT id, destination AS name FROM pkg_prefix', [$row['id_prefix'] ?? 0]);
        $number = (string) ($row['calledstation'] ?? '');

        return [
            'id' => (int) $row['id'],
            'time' => (string) ($row['starttime'] ?? ''),
            'username' => $users[(int) ($row['id_user'] ?? 0)] ?? '',
            'sip' => trim((string) ($row['src'] ?? '')),
            'number' => $number,
            'country' => Countries::lookup($number),
            'destination' => trim($destinations[(int) ($row['id_prefix'] ?? 0)] ?? ''),
            'seconds' => (int) ($row['sessiontime'] ?? 0),
            'cost' => (float) ($row['sessionbill'] ?? 0),
            'uniqueid' => trim((string) ($row['uniqueid'] ?? '')),
        ];
    }

    /**
     * Today's totals (by the database clock, like the call records).
     *
     * @return array{date:string, answered:int, seconds:int, cost:float, failed:int}
     */
    public function today(string $username = ''): array
    {
        $pdo = $this->magnus->pdo();
        $date = $this->todayDate($pdo);
        $userWhere = '';
        $params = [$date . ' 00:00:00'];
        if (trim($username) !== '') {
            $user = $this->userId($pdo, $username);
            if ($user === null) {
                return ['date' => $date, 'answered' => 0, 'seconds' => 0, 'cost' => 0.0, 'failed' => 0];
            }
            $userWhere = ' AND id_user = ?';
            $params[] = $user[0];
        }
        $stmt = $pdo->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(sessiontime), 0) AS secs, COALESCE(SUM(sessionbill), 0) AS cost
            FROM pkg_cdr WHERE starttime >= ?' . $userWhere);
        $stmt->execute($params);
        $answered = $stmt->fetch();
        $failed = 0;
        try {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM pkg_cdr_failed WHERE starttime >= ?' . $userWhere);
            $stmt->execute($params);
            $failed = (int) $stmt->fetchColumn();
        } catch (\Throwable $e) {
        }

        return ['date' => $date, 'answered' => (int) $answered['n'], 'seconds' => (int) $answered['secs'],
            'cost' => (float) $answered['cost'], 'failed' => $failed];
    }

    /**
     * Today's calls by country, busiest first.
     *
     * @return array{date:string, capped:bool, countries:list<array{flag:string,name:string,answered:int,seconds:int,cost:float,failed:int}>}
     */
    public function countriesToday(): array
    {
        $pdo = $this->magnus->pdo();
        $date = $this->todayDate($pdo);
        $countries = [];
        $add = static function (string $number, array $values) use (&$countries): void {
            $country = Countries::lookup($number);
            $key = $country['name'] ?? 'Other';
            if (!isset($countries[$key])) {
                $countries[$key] = ['flag' => $country['flag'] ?? '❔', 'name' => $key, 'answered' => 0, 'seconds' => 0, 'cost' => 0.0, 'failed' => 0];
            }
            foreach ($values as $field => $value) {
                $countries[$key][$field] += $value;
            }
        };
        $stmt = $pdo->prepare('SELECT calledstation, sessiontime, sessionbill FROM pkg_cdr WHERE starttime >= ? LIMIT ' . self::SUMMARY_MAX);
        $stmt->execute([$date . ' 00:00:00']);
        $n = 0;
        foreach ($stmt as $row) {
            $n++;
            $add((string) $row['calledstation'], ['answered' => 1, 'seconds' => (int) $row['sessiontime'], 'cost' => (float) $row['sessionbill']]);
        }
        $capped = $n >= self::SUMMARY_MAX;
        try {
            $stmt = $pdo->prepare('SELECT calledstation FROM pkg_cdr_failed WHERE starttime >= ? LIMIT ' . self::SUMMARY_MAX);
            $stmt->execute([$date . ' 00:00:00']);
            $n = 0;
            foreach ($stmt as $row) {
                $n++;
                $add((string) $row['calledstation'], ['failed' => 1]);
            }
            $capped = $capped || $n >= self::SUMMARY_MAX;
        } catch (\Throwable $e) {
        }
        usort($countries, static function (array $a, array $b): int {
            return [$b['answered'], $b['failed'], $a['name']] <=> [$a['answered'], $a['failed'], $b['name']];
        });

        return ['date' => $date, 'capped' => $capped, 'countries' => array_values($countries)];
    }

    /** "Busy · cause 17: busy" from the dial status and the Q.850 hangup cause. */
    public static function failure(int $status, int $cause): string
    {
        $text = self::STATUS[$status] ?? ($status > 0 ? 'Failed (' . $status . ')' : 'Failed');
        if ($cause > 0 && $cause !== 16) {
            $text .= ' · cause ' . $cause . (isset(self::CAUSE[$cause]) ? ': ' . self::CAUSE[$cause] : '');
        }

        return $text;
    }

    // ------------------------------------------------------------------ helpers

    /** @return array{0:int,1:string}|null id and exact username */
    private function userId(\PDO $pdo, string $username): ?array
    {
        $stmt = $pdo->prepare('SELECT id, username FROM pkg_user WHERE username = ?');
        $stmt->execute([trim($username)]);
        $row = $stmt->fetch();

        return $row ? [(int) $row['id'], (string) $row['username']] : null;
    }

    /**
     * id => name for the given ids. Empty when the table or column is missing (older MagnusBilling versions).
     *
     * @param array<int,mixed> $ids
     * @return array<int,string>
     */
    private function names(\PDO $pdo, string $select, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }
        try {
            $stmt = $pdo->prepare($select . ' WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $stmt->execute($ids);
            $names = [];
            foreach ($stmt->fetchAll() as $row) {
                $names[(int) $row['id']] = (string) $row['name'];
            }

            return $names;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Today's date by the database clock (the call records use it), or this server's clock. */
    private function todayDate(\PDO $pdo): string
    {
        try {
            $now = (string) $pdo->query('SELECT NOW()')->fetchColumn();
            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $now, $m)) {
                return $m[0];
            }
        } catch (\Throwable $e) {
        }

        return date('Y-m-d');
    }
}
