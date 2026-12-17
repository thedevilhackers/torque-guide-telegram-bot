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
     * @param string $number   only calls to numbers containing these digits ('' for all)
     * @return array{found:bool, username:string, calls:list<array<string,mixed>>, more:bool}
     *         found is false when $username is not a customer. Each call: id, time, username, sip, number,
     *         country (Countries::lookup or null), destination, seconds, cost, trunk, uniqueid (for the recording),
     *         status (failed calls only)
     */
    public function recent(bool $failed, string $username = '', int $before = 0, int $limit = self::PAGE, string $number = ''): array
    {
        $pdo = $this->magnus->pdo();
        $where = [];
        $params = [];
        $number = (string) preg_replace('/\D/', '', $number);
        if ($number !== '') {
            $where[] = 'calledstation LIKE ?';
            $params[] = '%' . substr($number, 0, 20) . '%';
        }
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

    /**
     * Totals for today, the last 7 days and the last 30 days (by the database clock).
     *
     * @param bool $profit also the profit (sessionbill - buycost), for admins
     * @return array{today:array<string,mixed>, week:array<string,mixed>, month:array<string,mixed>}
     *         each: answered, seconds, cost, failed, profit (null unless asked for and known)
     */
    public function periods(string $username = '', bool $profit = false): array
    {
        $pdo = $this->magnus->pdo();
        $today = $this->todayDate($pdo);
        $userId = null;
        if (trim($username) !== '') {
            $user = $this->userId($pdo, $username);
            $userId = $user === null ? -1 : $user[0];
        }
        $out = [];
        foreach (['today' => 0, 'week' => 6, 'month' => 29] as $name => $days) {
            $from = date('Y-m-d', (int) strtotime($today . ' -' . $days . ' days')) . ' 00:00:00';
            $out[$name] = $this->totals($pdo, $from, $userId, $profit);
        }

        return $out;
    }

    /**
     * @return array{answered:int, seconds:int, cost:float, failed:int, profit:float|null}
     */
    private function totals(\PDO $pdo, string $from, ?int $userId, bool $profit): array
    {
        $where = ' WHERE starttime >= ?' . ($userId !== null ? ' AND id_user = ?' : '');
        $params = $userId !== null ? [$from, $userId] : [$from];
        $stmt = $pdo->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(sessiontime), 0) AS secs, COALESCE(SUM(sessionbill), 0) AS cost FROM pkg_cdr' . $where);
        $stmt->execute($params);
        $row = $stmt->fetch();
        $out = ['answered' => (int) $row['n'], 'seconds' => (int) $row['secs'], 'cost' => round((float) $row['cost'], 4), 'failed' => 0, 'profit' => null];
        try {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM pkg_cdr_failed' . $where);
            $stmt->execute($params);
            $out['failed'] = (int) $stmt->fetchColumn();
        } catch (\Throwable $e) {
        }
        if ($profit) {
            try {
                $stmt = $pdo->prepare('SELECT COALESCE(SUM(sessionbill), 0) - COALESCE(SUM(buycost), 0) FROM pkg_cdr' . $where);
                $stmt->execute($params);
                $out['profit'] = round((float) $stmt->fetchColumn(), 4);
            } catch (\Throwable $e) {
                // no buycost column
            }
        }

        return $out;
    }

    /**
     * Answered calls per day for the last $days days, oldest first (days with no calls included).
     *
     * @return list<array{date:string, answered:int, seconds:int, cost:float}>
     */
    public function daily(int $days = 14, string $username = ''): array
    {
        $pdo = $this->magnus->pdo();
        $days = max(1, min(62, $days));
        $today = $this->todayDate($pdo);
        $from = date('Y-m-d', (int) strtotime($today . ' -' . ($days - 1) . ' days'));
        $where = ' WHERE starttime >= ?';
        $params = [$from . ' 00:00:00'];
        if (trim($username) !== '') {
            $user = $this->userId($pdo, $username);
            $where .= ' AND id_user = ?';
            $params[] = $user === null ? -1 : $user[0];
        }
        $stmt = $pdo->prepare('SELECT DATE(starttime) AS d, COUNT(*) AS n, COALESCE(SUM(sessiontime), 0) AS secs, COALESCE(SUM(sessionbill), 0) AS cost
            FROM pkg_cdr' . $where . ' GROUP BY DATE(starttime)');
        $stmt->execute($params);
        $byDate = [];
        foreach ($stmt->fetchAll() as $row) {
            $byDate[substr((string) $row['d'], 0, 10)] = $row;
        }
        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = date('Y-m-d', (int) strtotime($today . ' -' . $i . ' days'));
            $row = $byDate[$date] ?? null;
            $out[] = ['date' => $date, 'answered' => (int) ($row['n'] ?? 0), 'seconds' => (int) ($row['secs'] ?? 0), 'cost' => round((float) ($row['cost'] ?? 0), 4)];
        }

        return $out;
    }

    /**
     * Customers who spent the most today.
     *
     * @return list<array{username:string, answered:int, seconds:int, cost:float}>
     */
    public function topCustomersToday(int $limit = 5): array
    {
        $pdo = $this->magnus->pdo();
        $stmt = $pdo->prepare('SELECT id_user, COUNT(*) AS n, COALESCE(SUM(sessiontime), 0) AS secs, COALESCE(SUM(sessionbill), 0) AS cost
            FROM pkg_cdr WHERE starttime >= ? GROUP BY id_user ORDER BY cost DESC, n DESC LIMIT ' . max(1, min(20, $limit)));
        $stmt->execute([$this->todayDate($pdo) . ' 00:00:00']);
        $rows = $stmt->fetchAll();
        $names = $this->names($pdo, 'SELECT id, username AS name FROM pkg_user', array_column($rows, 'id_user'));

        return array_map(static function (array $row) use ($names): array {
            return ['username' => $names[(int) $row['id_user']] ?? ('#' . (int) $row['id_user']), 'answered' => (int) $row['n'],
                'seconds' => (int) $row['secs'], 'cost' => round((float) $row['cost'], 4)];
        }, $rows);
    }

    /** Calls going on now (pkg_call_online), or null when the table is not there. */
    public function liveCount(string $username = ''): ?int
    {
        $pdo = $this->magnus->pdo();
        try {
            if (trim($username) !== '') {
                $user = $this->userId($pdo, $username);
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM pkg_call_online WHERE id_user = ?');
                $stmt->execute([$user === null ? -1 : $user[0]]);

                return (int) $stmt->fetchColumn();
            }

            return (int) $pdo->query('SELECT COUNT(*) FROM pkg_call_online')->fetchColumn();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Answered calls of the last $days days for a CSV download, newest first.
     *
     * @return \Generator<array<string,mixed>> as in recent()
     */
    public function export(string $username, int $days = 30, int $max = 20000): \Generator
    {
        $pdo = $this->magnus->pdo();
        $from = date('Y-m-d', (int) strtotime($this->todayDate($pdo) . ' -' . max(0, min(92, $days) - 1) . ' days')) . ' 00:00:00';
        $where = ' WHERE starttime >= ?';
        $params = [$from];
        if (trim($username) !== '') {
            $user = $this->userId($pdo, $username);
            if ($user === null) {
                return;
            }
            $where .= ' AND id_user = ?';
            $params[] = $user[0];
        }
        $stmt = $pdo->prepare('SELECT * FROM pkg_cdr' . $where . ' ORDER BY id DESC LIMIT ' . max(1, min(100000, $max)));
        $stmt->execute($params);
        $users = [];
        $destinations = [];
        foreach ($stmt as $row) {
            $idUser = (int) ($row['id_user'] ?? 0);
            $idPrefix = (int) ($row['id_prefix'] ?? 0);
            if (!isset($users[$idUser])) {
                $users[$idUser] = $this->names($pdo, 'SELECT id, username AS name FROM pkg_user', [$idUser])[$idUser] ?? ('#' . $idUser);
            }
            if ($idPrefix > 0 && !isset($destinations[$idPrefix]) && count($destinations) < 5000) {
                $destinations[$idPrefix] = $this->names($pdo, 'SELECT id, destination AS name FROM pkg_prefix', [$idPrefix])[$idPrefix] ?? '';
            }
            $number = (string) ($row['calledstation'] ?? '');
            $country = Countries::lookup($number);
            yield [
                'time' => (string) ($row['starttime'] ?? ''),
                'username' => $users[$idUser],
                'sip' => trim((string) ($row['src'] ?? '')),
                'number' => $number,
                'country' => (string) ($country['name'] ?? ''),
                'destination' => trim($destinations[$idPrefix] ?? ''),
                'seconds' => (int) ($row['sessiontime'] ?? 0),
                'cost' => (float) ($row['sessionbill'] ?? 0),
            ];
        }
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

    /** Today's date (Y-m-d) by the database clock, like the call records. */
    public function date(): string
    {
        return $this->todayDate($this->magnus->pdo());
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
