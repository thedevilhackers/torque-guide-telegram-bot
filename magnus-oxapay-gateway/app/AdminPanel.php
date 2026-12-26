<?php

declare(strict_types=1);

namespace Gateway;

/**
 * The admin side of the panel add-on, for MagnusBilling admins (user type 1) logged in to the panel:
 *
 *   📊 Dashboard   customers by status, sign-ups, calls, minutes, revenue, top-ups, support waiting
 *   👥 Customers   search and filter, activate pending accounts, block/unblock, add or remove credit
 *   💬 Inbox       support conversations from the panel and Telegram, answered from here
 *   📣 Send        a message to one customer, all customers (panel announcement and/or Telegram),
 *                  customers with low balance, or everyone who used the bot; saved messages to pick in one click
 *   📞 Calls       every customer's calls with filters, failure reasons and totals
 *   🧾 Activity    what admins changed, from the panel and the bot
 *
 * Everything respects the admin's MagnusBilling group: seeing customers needs "read" on Users, calls and recordings
 * "read" on CDR, the activity list "read" on Log Users; blocking needs "update" on Users, credit "create" on Refills.
 * Reads come straight from the MagnusBilling database; changes go through the MagnusBilling API.
 */
final class AdminPanel
{
    public const PAGE = 25;

    private const STATUS = [1 => 'active', 2 => 'pending', 0 => 'blocked'];

    /** @var App */
    private $app;

    /** @var MagnusDb */
    private $magnus;

    /** @var string */
    private $admin;

    /** @var array<string,string> */
    private $actions;

    /** @var array<string,int>|null lower-case username => linked Telegram chats */
    private $linked;

    /** @var array<string,array<string,mixed>>|null lower-case username => panel presence (Presence::seenSince) */
    private $seen;

    /** @var array<int,string> MagnusBilling user id => last panel login (pkg_log), filled by loadLogins() */
    private $logins = [];

    /** MagnusBilling's log line for a successful panel login (pkg_log, id_log_actions 1). */
    private const LOGIN_LINE = 'Username Login on the panel%';

    /**
     * @param array<string,string> $actions MagnusBilling permissions of the admin's group (MagnusSession actions)
     */
    public function __construct(App $app, MagnusDb $magnus, string $admin, array $actions)
    {
        $this->app = $app;
        $this->magnus = $magnus;
        $this->admin = $admin;
        $this->actions = $actions;
    }

    /**
     * Whether the admin's MagnusBilling group allows $letter (c r u d) on $module.
     * A panel that keeps no permissions in the session counts as allowed: only admins get here at all.
     */
    public function can(string $module, string $letter): bool
    {
        if ($this->actions === []) {
            return true;
        }

        return strpos((string) ($this->actions[$module] ?? ''), $letter) !== false;
    }

    private function need(string $module, string $letter, string $what): void
    {
        if (!$this->can($module, $letter)) {
            throw new UserError('forbidden', 'Your admin group in MagnusBilling may not ' . $what . '.', 403);
        }
    }

    /** @return array{block:bool, credit:bool, users:bool, calls:bool, activity:bool, sip:bool} what the page may offer */
    public function permissions(): array
    {
        return [
            'block' => $this->can('user', 'u'),
            'credit' => $this->can('refill', 'c'),
            'users' => $this->can('user', 'r'),
            'calls' => $this->can('call', 'r'),
            'activity' => $this->can('logusers', 'r'),
            'sip' => $this->can('sip', 'u'),
        ];
    }

    // -------------------------------------------------------------- dashboard

    /**
     * @return array<string,mixed>
     */
    public function dashboard(): array
    {
        $pdo = $this->magnus->pdo();
        $log = new CallLog($this->app, $this->magnus);
        $today = $log->date();
        $weekAgo = date('Y-m-d', (int) strtotime($today . ' -6 days')) . ' 00:00:00';

        $users = ['total' => 0, 'active' => 0, 'pending' => 0, 'blocked' => 0, 'balance' => 0.0];
        foreach ($this->rows('SELECT u.active, COUNT(*) AS n, COALESCE(SUM(u.credit), 0) AS credit' . $this->customers() . ' GROUP BY u.active') as $row) {
            $status = self::STATUS[(int) $row['active']] ?? 'blocked';
            $users[$status] += (int) $row['n'];
            $users['total'] += (int) $row['n'];
            $users['balance'] += (float) $row['credit'];
        }
        $users['balance'] = round($users['balance'], 2);
        $users['new_today'] = (int) $this->value('SELECT COUNT(*)' . $this->customers() . ' AND u.creationdate >= ?', [$today . ' 00:00:00']);
        $users['new_week'] = (int) $this->value('SELECT COUNT(*)' . $this->customers() . ' AND u.creationdate >= ?', [$weekAgo]);
        $threshold = $this->lowThreshold();
        $users['low'] = (int) $this->value('SELECT COUNT(*)' . $this->customers() . ' AND u.active = 1 AND u.credit < ?', [$threshold]);
        $users['low_threshold'] = $threshold;
        $users['linked'] = count($this->app->customers()->linkedAccounts());
        try {
            $stmt = $pdo->prepare('SELECT COUNT(DISTINCT id_user) FROM pkg_cdr WHERE starttime >= ?');
            $stmt->execute([$weekAgo]);
            $users['callers_week'] = (int) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            $users['callers_week'] = null;
        }

        $pending = array_map([$this, 'customerRow'], $this->rows('SELECT u.*' . $this->customers() . ' AND u.active = 2 ORDER BY u.id DESC LIMIT 5'));

        $calls = null;
        try {
            if (!$this->can('call', 'r')) {
                throw new UserError('forbidden', 'No CDR rights.', 403);
            }
            $countries = $log->countriesToday();
            $calls = [
                'periods' => $log->periods('', true),
                'daily' => $log->daily(14),
                'live' => $log->liveCount(),
                'top' => $log->topCustomersToday(5),
                'countries' => array_slice($countries['countries'], 0, 6),
            ];
        } catch (UserError $e) {
            // This admin group may not see calls: the call sections are left out.
        } catch (\Throwable $e) {
            $this->app->log('warning', 'Admin dashboard: call records unavailable', ['error' => $e->getMessage()]);
        }

        $payments = $this->app->payments();
        $db = $this->app->db();
        $start = (int) strtotime('today');
        $topToday = $payments->totalsBetween($start, time() + 1);
        $topWeek = $payments->totalsSince($start - 6 * 86400);
        $attention = (int) ($db->one('SELECT COUNT(*) AS c FROM ' . $db->table('orders')
            . " WHERE status IN ('credit_failed', 'review', 'underpaid', 'crediting')")['c'] ?? 0);

        return [
            'date' => $today,
            'users' => $users,
            'pending' => $pending,
            'calls' => $calls,
            'topups' => [
                'today' => ['count' => (int) $topToday['count'], 'amount' => $payments->money($topToday['amount'])],
                'week' => ['count' => (int) $topWeek['count'], 'amount' => $payments->money($topWeek['amount'])],
                'attention' => $attention,
            ],
            'support' => ['waiting' => $this->app->support()->waiting()],
            'telegram' => $this->app->telegramEnabled(),
            'online' => $this->can('user', 'r') ? $this->online() : null,
            'can' => $this->permissions(),
        ];
    }

    /**
     * Who is in the customer panel right now: customers (with their account) and admins.
     *
     * @return array{customers:list<array<string,mixed>>, admins:list<array<string,mixed>>, today:int, window:int}
     */
    public function online(): array
    {
        $this->need('user', 'r', 'see customers');
        $presence = $this->app->presence();
        $rows = $presence->online();
        $customers = [];
        $admins = [];
        $names = [];
        foreach ($rows as $row) {
            if ($row['admin']) {
                $admins[] = ['username' => $row['username'], 'since' => $row['since'], 'last_seen' => $row['last_seen'], 'ip' => $row['ip'], 'device' => $row['device']];
            } else {
                $names[] = strtolower($row['username']);
            }
        }
        if ($names !== []) {
            $accounts = [];
            $found = $this->rows('SELECT u.*' . $this->customers() . ' AND LOWER(u.username) IN (' . implode(',', array_fill(0, count($names), '?')) . ')', $names);
            $this->loadLogins(array_column($found, 'id'));
            foreach ($found as $account) {
                $accounts[strtolower((string) $account['username'])] = $this->customerRow($account);
            }
            foreach ($rows as $row) {
                $key = strtolower($row['username']);
                if (!$row['admin'] && isset($accounts[$key])) {
                    $customers[] = $accounts[$key] + ['since' => $row['since'], 'last_seen' => $row['last_seen'], 'ip' => $row['ip'], 'device' => $row['device']];
                }
            }
        }

        return ['customers' => $customers, 'admins' => $admins, 'today' => $presence->counts()['today'], 'window' => Presence::ONLINE];
    }

    // -------------------------------------------------------------- customers

    /**
     * WHERE parts for the customer list and its CSV, or null when the filter matches nobody.
     *
     * @return array{0:string, 1:list<mixed>}|null
     */
    private function listWhere(string $filter, string $search): ?array
    {
        $where = '';
        $params = [];
        switch ($filter) {
            case 'online':
                $online = [];
                foreach ($this->app->presence()->online() as $row) {
                    if (!$row['admin']) {
                        $online[] = strtolower($row['username']);
                    }
                }
                if ($online === []) {
                    return null;
                }
                $where = ' AND LOWER(u.username) IN (' . implode(',', array_fill(0, count($online), '?')) . ')';
                $params = $online;
                break;
            case 'active':
                $where = ' AND u.active = 1';
                break;
            case 'pending':
                $where = ' AND u.active = 2';
                break;
            case 'blocked':
                $where = ' AND (u.active = 0 OR u.active IS NULL)';
                break;
            case 'low':
                $where = ' AND u.active = 1 AND u.credit < ?';
                $params[] = $this->lowThreshold();
                break;
            case 'new':
                $where = ' AND u.creationdate >= ?';
                $params[] = date('Y-m-d', (int) strtotime((new CallLog($this->app, $this->magnus))->date() . ' -6 days')) . ' 00:00:00';
                break;
            case 'linked':
                $linked = array_slice(array_keys($this->app->customers()->linkedAccounts()), 0, 2000);
                if ($linked === []) {
                    return null;
                }
                $where = ' AND LOWER(u.username) IN (' . implode(',', array_fill(0, count($linked), '?')) . ')';
                $params = array_merge($params, $linked);
                break;
        }
        $search = trim($search);
        if ($search !== '') {
            $like = Support::like(substr($search, 0, 60));
            $where .= " AND (u.username LIKE ? ESCAPE '!' OR u.firstname LIKE ? ESCAPE '!' OR u.lastname LIKE ? ESCAPE '!'"
                . " OR u.email LIKE ? ESCAPE '!' OR u.phone LIKE ? ESCAPE '!')";
            array_push($params, $like, $like, $like, $like, $like);
        }

        return [$where, $params];
    }

    /**
     * @param string $filter all, active, pending, blocked, low, linked, new or online
     * @return array{customers:list<array<string,mixed>>, total:int, page:int, more:bool, low_threshold:float, can:array{block:bool,credit:bool}}
     */
    public function customersList(string $filter, string $search, int $page): array
    {
        $this->need('user', 'r', 'see customers');
        $query = $this->listWhere($filter, $search);
        if ($query === null) {
            return ['customers' => [], 'total' => 0, 'page' => 0, 'more' => false, 'low_threshold' => $this->lowThreshold(), 'can' => $this->permissions()];
        }
        [$where, $params] = $query;
        $page = max(0, min(10000, $page));
        $total = (int) $this->value('SELECT COUNT(*)' . $this->customers() . $where, $params);
        $rows = $this->rows('SELECT u.*' . $this->customers() . $where . ' ORDER BY u.id DESC LIMIT ' . (self::PAGE + 1) . ' OFFSET ' . ($page * self::PAGE), $params);
        $this->loadLogins(array_column(array_slice($rows, 0, self::PAGE), 'id'));

        return [
            'customers' => array_map([$this, 'customerRow'], array_slice($rows, 0, self::PAGE)),
            'total' => $total,
            'page' => $page,
            'more' => count($rows) > self::PAGE,
            'low_threshold' => $this->lowThreshold(),
            'can' => $this->permissions(),
        ];
    }

    /**
     * Activates a pending account, or blocks / unblocks one.
     *
     * @param string $status active or blocked
     * @return array<string,mixed> the customer after the change
     */
    public function setStatus(int $id, string $status): array
    {
        $this->need('user', 'u', 'change customer accounts');
        if (!in_array($status, ['active', 'blocked'], true)) {
            throw new UserError('bad_request', 'Unknown status.');
        }
        $before = $this->customer($id);
        $value = $status === 'active' ? 1 : 0;
        try {
            $this->app->magnus()->updateRecord('user', $id, ['active' => $value]);
        } catch (\Throwable $e) {
            $this->app->log('error', 'Panel admin could not change an account', ['user' => $before['username'], 'error' => $e->getMessage()]);
            throw new UserError('billing_error', 'MagnusBilling did not accept the change: ' . $e->getMessage(), 502);
        }
        $after = $this->customer($id);
        if (($status === 'active') !== ($after['status'] === 'active')) {
            throw new UserError('not_confirmed', 'MagnusBilling did not save the change. Please check the account in MagnusBilling.', 502);
        }
        $this->app->log('info', 'Panel admin ' . ($status === 'active' ? ($before['status'] === 'pending' ? 'activated' : 'unblocked') : 'blocked') . ' an account',
            ['user' => $after['username'], 'admin' => $this->admin]);
        if ($before['status'] === 'pending' && $status === 'active' && $this->app->telegramEnabled()) {
            $url = $this->app->panelLoginUrl();
            foreach ($this->app->customers()->chatsForUsername($after['username']) as $chat) {
                try {
                    $this->app->telegram()->sendMessage($chat, '✅ Your account <code>' . Web::e($after['username']) . '</code> is active. You can log in'
                        . ($url !== '' ? ' at ' . Web::e($url) : ' to the panel') . ' now.');
                } catch (\Throwable $e) {
                }
            }
        }

        return $after;
    }

    /**
     * Turns a customer's call records (calls, prices, failed calls, recordings) on or off in the panel and in the bot.
     *
     * @return array<string,mixed> the customer after the change
     */
    public function setCallRecords(int $id, bool $on): array
    {
        $this->need('user', 'u', 'change customer accounts');
        $customer = $this->customer($id);
        $name = (string) $customer['username'];
        $customers = $this->app->customers();
        if ($customers->cdrAccess($name) !== $on) {
            $customers->setCdrAccess($name, $on, 'panel:' . $this->admin);
            if ($on && $this->app->telegramEnabled()) {
                foreach ($customers->chatsForUsername($name) as $chat) {
                    try {
                        $this->app->telegram()->sendMessage($chat, '📜 <b>Call records are on</b> for your account <code>' . Web::e($name) . '</code>.'
                            . "\nYou can now see your calls and their prices in the customer panel, and under 📞 My calls here.");
                    } catch (\Throwable $e) {
                    }
                }
            }
        }

        return $this->customer($id);
    }

    // ------------------------------------------------- clear balances of inactive accounts

    /** Accounts changed per request while clearing balances; the page asks for the next ones until done. */
    private const CLEAR_BATCH = 15;
    private const CLEAR_MAX = 5000;

    /**
     * Which accounts "set balances to 0" takes, only positive balances:
     *   blocked  blocked (inactive) accounts
     *   idle     no calls and no top-ups for $days days (and older than that)
     *   nologin  as idle, and also not logged in to the panel in that time (MagnusBilling's login log and this
     *            panel's own visits). Customers who call are never taken, even if they never log in.
     *
     * @return array{where:string, params:list<string>, note:string}
     */
    private function clearFilter(string $kind, int $days): array
    {
        if ($kind === 'blocked') {
            return ['where' => ' AND u.credit > 0 AND (u.active = 0 OR u.active IS NULL)', 'params' => [], 'note' => 'balance cleared, inactive account'];
        }
        if ($kind !== 'idle' && $kind !== 'nologin') {
            throw new UserError('bad_request', 'Choose which accounts.');
        }
        if ($days < 7 || $days > 3650) {
            throw new UserError('bad_request', 'Choose between 7 and 3650 days.');
        }
        $cutoff = date('Y-m-d', (int) strtotime((new CallLog($this->app, $this->magnus))->date() . ' -' . $days . ' days')) . ' 00:00:00';

        // lastuse is when the account last called; the call records and top-ups are checked too, to be safe.
        $where = ' AND u.credit > 0 AND u.creationdate < ? AND (u.lastuse IS NULL OR u.lastuse < ?)'
            . ' AND NOT EXISTS (SELECT 1 FROM pkg_cdr c WHERE c.id_user = u.id AND c.starttime >= ?)'
            . ' AND NOT EXISTS (SELECT 1 FROM pkg_refill r WHERE r.id_user = u.id AND r.credit > 0 AND r.date >= ?)';
        $params = [$cutoff, $cutoff, $cutoff, $cutoff];
        if ($kind === 'idle') {
            return ['where' => $where, 'params' => $params, 'note' => 'balance cleared, no calls for ' . $days . ' days'];
        }

        // The login log must reach back far enough, or everyone would look like they never logged in.
        try {
            $first = (string) $this->value('SELECT MIN(date) FROM pkg_log WHERE id_log_actions = 1');
        } catch (\Throwable $e) {
            throw new UserError('no_history', 'MagnusBilling\'s login history could not be read, so this choice is not available.', 409);
        }
        if ($first === '' || $first > $cutoff) {
            throw new UserError('no_history', 'MagnusBilling\'s login history only starts on ' . ($first !== '' ? substr($first, 0, 10) : 'today')
                . ', so it cannot tell yet who has not logged in for ' . $days . ' days. Choose a shorter time or "No calls and no top-ups".', 409);
        }
        $where .= ' AND NOT EXISTS (SELECT 1 FROM pkg_log l WHERE l.id_user = u.id AND l.id_log_actions = 1 AND l.date >= ? AND l.description LIKE ?)';
        array_push($params, $cutoff, self::LOGIN_LINE);
        $visited = array_keys(array_filter($this->app->presence()->seenSince((int) strtotime($cutoff)), static function (array $row): bool {
            return !$row['admin'];
        }));
        if ($visited !== []) {
            $where .= ' AND LOWER(u.username) NOT IN (' . implode(',', array_fill(0, count($visited), '?')) . ')';
            $params = array_merge($params, array_map('strval', $visited));
        }

        return ['where' => $where, 'params' => $params, 'note' => 'balance cleared, no login or calls for ' . $days . ' days'];
    }

    /**
     * The accounts whose balance would be set to 0, the 50 largest balances first.
     *
     * @return array{kind:string, days:int, count:int, total:float, customers:list<array<string,mixed>>}
     */
    public function clearPreview(string $kind, int $days): array
    {
        $this->need('refill', 'c', 'change balances');
        $filter = $this->clearFilter($kind, $days);
        $sum = $this->rows('SELECT COUNT(*) AS n, SUM(u.credit) AS total' . $this->customers() . $filter['where'], $filter['params'])[0] ?? [];
        $rows = $this->rows('SELECT u.*' . $this->customers() . $filter['where'] . ' ORDER BY u.credit DESC, u.id LIMIT 50', $filter['params']);
        $this->loadLogins(array_column($rows, 'id'));

        return [
            'kind' => $kind,
            'days' => $kind === 'blocked' ? 0 : $days,
            'count' => (int) ($sum['n'] ?? 0),
            'total' => round((float) ($sum['total'] ?? 0), 2),
            'customers' => array_map([$this, 'customerRow'], $rows),
        ];
    }

    /**
     * Starts setting the balances to 0 for the accounts the admin checked ($expect of them), and does the first ones.
     *
     * @return array<string,mixed> progress, see clearMore()
     */
    public function clearStart(string $kind, int $days, int $expect): array
    {
        $this->need('refill', 'c', 'change balances');
        $filter = $this->clearFilter($kind, $days);
        $ids = array_map('intval', array_column($this->rows('SELECT u.id' . $this->customers() . $filter['where']
            . ' ORDER BY u.id LIMIT ' . (self::CLEAR_MAX + 1), $filter['params']), 'id'));
        if ($ids === []) {
            throw new UserError('nobody', 'No account matches any more. Nothing was changed.');
        }
        if (count($ids) > self::CLEAR_MAX) {
            throw new UserError('too_many', 'More than ' . self::CLEAR_MAX . ' accounts match. Choose a longer time first.');
        }
        if (count($ids) !== $expect) {
            throw new UserError('changed', 'The list changed since you checked it: ' . count($ids) . ' accounts match now. Press Check again.', 409);
        }
        if (!$this->app->db()->rateLimit('panel_clear:' . strtolower($this->admin), 5, 3600)) {
            throw new UserError('rate_limited', 'Balances were cleared several times in the last hour. Please wait a while.', 429);
        }
        $job = bin2hex(random_bytes(8));
        $this->app->db()->kvSet('clear:' . $job, (string) json_encode([
            'kind' => $kind, 'days' => $days, 'admin' => $this->admin, 'ids' => $ids, 'next' => 0, 'done' => 0, 'skipped' => 0, 'removed' => 0.0,
        ]));
        $this->app->log('info', 'Panel admin started clearing balances', ['kind' => $kind, 'days' => $days, 'accounts' => count($ids), 'admin' => $this->admin]);

        return $this->clearMore($job);
    }

    /**
     * Sets the next balances of a started run to 0. Each account is checked again first (still matching, still a
     * positive balance) and is changed at most once, even if the page asks twice.
     *
     * @return array{job:string, total:int, next:int, done:int, skipped:int, removed:float, finished:bool, cleared:list<array<string,mixed>>}
     */
    public function clearMore(string $job): array
    {
        $this->need('refill', 'c', 'change balances');
        $db = $this->app->db();
        $raw = preg_match('/^[0-9a-f]{16}$/', $job) ? $db->kvGet('clear:' . $job) : null;
        $state = $raw !== null ? json_decode($raw, true) : null;
        if (!is_array($state) || ($state['admin'] ?? '') !== $this->admin) {
            throw new UserError('not_found', 'This run is finished or was started by another admin. Press Check again.', 404);
        }
        $filter = $this->clearFilter((string) $state['kind'], (int) $state['days']);
        $ids = $state['ids'];
        $cleared = [];
        $end = min(count($ids), (int) $state['next'] + self::CLEAR_BATCH);
        $save = function () use (&$state, $db, $job): void {
            $db->kvSet('clear:' . $job, $state['next'] >= count($state['ids']) ? null : (string) json_encode($state));
        };
        for ($i = (int) $state['next']; $i < $end; $i++) {
            $id = (int) $ids[$i];
            $rows = $this->rows('SELECT u.*' . $this->customers() . ' AND u.id = ?' . $filter['where'], array_merge([$id], $filter['params']));
            $credit = $rows !== [] ? round((float) $rows[0]['credit'], 4) : 0.0;
            if ($credit <= 0) {
                $state['skipped']++;
                $state['next'] = $i + 1;
                continue;
            }
            // Claim the account for this run, so two requests can never take its balance twice.
            $claim = 'clear:' . $job . ':' . $id;
            try {
                $db->insert('rate_limits', ['rkey' => $claim, 'window_start' => time(), 'hits' => 1]);
            } catch (\Throwable $e) {
                $state['skipped']++;
                $state['next'] = $i + 1;
                continue;
            }
            $username = (string) $rows[0]['username'];
            try {
                $this->app->adminTools()->adjustCredit(['id' => $id, 'username' => $username], '-' . number_format($credit, 4, '.', ''),
                    $filter['note'], $this->admin, 'Panel admin');
            } catch (UserError $e) {
                if ($e->errorCode !== 'not_confirmed') { // not_confirmed: it may have gone through, so never retry that one
                    $db->run('DELETE FROM ' . $db->table('rate_limits') . ' WHERE rkey = ?', [$claim]);
                }
                $state['next'] = $e->errorCode === 'not_confirmed' ? $i + 1 : $i;
                $save();
                throw new UserError($e->errorCode, 'Stopped at ' . $username . ': ' . $e->getMessage() . ' ' . $state['done'] . ' balances were set to 0 before that.', $e->httpStatus);
            }
            $state['done']++;
            $state['removed'] = round((float) $state['removed'] + $credit, 4);
            $state['next'] = $i + 1;
            $cleared[] = ['username' => $username, 'amount' => $credit, 'status' => self::STATUS[(int) ($rows[0]['active'] ?? 0)] ?? 'blocked'];
        }
        $save();
        $finished = $state['next'] >= count($ids);
        if ($finished) {
            $this->app->log('info', 'Panel admin cleared balances', ['kind' => $state['kind'], 'days' => $state['days'], 'cleared' => $state['done'],
                'skipped' => $state['skipped'], 'removed' => $state['removed'], 'admin' => $this->admin]);
        }

        return [
            'job' => $job,
            'total' => count($ids),
            'next' => (int) $state['next'],
            'done' => (int) $state['done'],
            'skipped' => (int) $state['skipped'],
            'removed' => round((float) $state['removed'], 2),
            'finished' => $finished,
            'cleared' => $cleared,
        ];
    }

    /**
     * Adds (positive) or removes (negative) credit through a MagnusBilling refill.
     *
     * @return array{customer:array<string,mixed>, slow:bool}
     */
    public function credit(int $id, string $amount, string $note): array
    {
        $this->need('refill', 'c', 'add credit');
        $customer = $this->customer($id);
        if (!$this->app->db()->rateLimit('panel_credit:' . strtolower($this->admin), 30, 600)) {
            throw new UserError('rate_limited', 'Too many credit changes. Please wait a few minutes.', 429);
        }
        $result = $this->app->adminTools()->adjustCredit(['id' => $id, 'username' => $customer['username']], $amount, $note, $this->admin, 'Panel admin');

        return ['customer' => $this->customer($id), 'slow' => $result['slow']];
    }

    /**
     * One customer (user type 3) by id.
     *
     * @return array<string,mixed>
     */
    public function customer(int $id): array
    {
        $rows = $this->rows('SELECT u.*' . $this->customers() . ' AND u.id = ?', [$id]);
        if ($rows === []) {
            throw new UserError('not_found', 'Customer not found.', 404);
        }

        return $this->customerRow($rows[0]);
    }

    /**
     * @return array<string,mixed>|null
     */
    public function customerByUsername(string $username): ?array
    {
        $rows = $this->rows('SELECT u.*' . $this->customers() . ' AND LOWER(u.username) = LOWER(?)', [trim($username)]);

        return $rows === [] ? null : $this->customerRow($rows[0]);
    }

    /**
     * Everything about one customer for the customer card: the account, plan, SIP lines (with whether a phone is
     * connected), the latest balance changes, call totals and the admins' private notes.
     *
     * @return array<string,mixed>
     */
    public function customerCard(int $id): array
    {
        $this->need('user', 'r', 'see customers');
        $rows = $this->rows('SELECT u.*' . $this->customers() . ' AND u.id = ?', [$id]);
        if ($rows === []) {
            throw new UserError('not_found', 'Customer not found.', 404);
        }
        $this->loadLogins([$id]);
        $customer = $this->customerRow($rows[0]);
        $username = (string) $customer['username'];

        $plan = '';
        try {
            $plan = (string) $this->value('SELECT name FROM pkg_plan WHERE id = ?', [(int) ($rows[0]['id_plan'] ?? 0)]);
        } catch (\Throwable $e) {
        }
        $lines = [];
        try {
            foreach ($this->rows('SELECT name, callerid, regseconds, ipaddr, useragent FROM pkg_sip WHERE id_user = ? ORDER BY id LIMIT 20', [$id]) as $row) {
                $online = (int) ($row['regseconds'] ?? 0) > time();
                $lines[] = [
                    'name' => (string) $row['name'],
                    'callerid' => (string) ($row['callerid'] ?? ''),
                    'online' => $online,
                    'ip' => $online ? (string) ($row['ipaddr'] ?? '') : '',
                    'phone' => $online ? substr((string) ($row['useragent'] ?? ''), 0, 60) : '',
                ];
            }
        } catch (\Throwable $e) {
        }
        $refills = [];
        try {
            foreach ($this->rows('SELECT date, credit, description FROM pkg_refill WHERE id_user = ? ORDER BY id DESC LIMIT 8', [$id]) as $row) {
                $refills[] = ['date' => substr((string) $row['date'], 0, 16), 'amount' => round((float) $row['credit'], 4), 'note' => substr((string) ($row['description'] ?? ''), 0, 120)];
            }
        } catch (\Throwable $e) {
        }
        $calls = null;
        if ($this->can('call', 'r')) {
            try {
                $calls = (new CallLog($this->app, $this->magnus))->periods($username, true);
            } catch (\Throwable $e) {
            }
        }
        $presence = $this->seen[strtolower($username)] ?? null;

        return [
            'customer' => $customer,
            'plan' => $plan,
            'lines' => $lines,
            'refills' => $refills,
            'calls' => $calls,
            'panel' => $presence === null ? null : ['since' => $presence['since'], 'last_seen' => $presence['last_seen'], 'ip' => $presence['ip'], 'device' => $presence['device'], 'online' => $presence['online']],
            'note' => $this->note($username),
            'can' => $this->permissions(),
        ];
    }

    /**
     * Lets a customer change the caller ID of their own SIP lines (panel and bot), or locks it again.
     *
     * @return array<string,mixed> the customer after the change
     */
    public function setCallerIdAccess(int $id, bool $on): array
    {
        $this->need('user', 'u', 'change customer accounts');
        $customer = $this->customer($id);
        $customers = $this->app->customers();
        $customers->setCallerIdAccess((string) $customer['username'], $on, 'panel:' . $this->admin);
        if ($on && $this->app->telegramEnabled()) {
            foreach ($customers->chatsForUsername((string) $customer['username']) as $chat) {
                try {
                    $this->app->bot()->sendTo($chat, '📞 <b>You can now change your caller ID</b> for account <code>' . Web::e((string) $customer['username'])
                        . "</code>.\nIn the customer panel open ☎️ SIP lines, or here tap 👤 My account → 📞 Change caller ID.");
                } catch (\Throwable $e) {
                }
            }
        }

        return $this->customer($id);
    }

    /**
     * An admin changes the caller ID of one of a customer's SIP lines from the customer card.
     *
     * @return array{name:string, callerid:string, slow:bool}
     */
    public function sipCallerId(int $id, string $line, string $callerId): array
    {
        $this->need('sip', 'u', 'change SIP accounts');
        $customer = $this->customer($id);
        if (!$this->app->db()->rateLimit('panel_cid_admin:' . strtolower($this->admin), 60, 600)) {
            throw new UserError('rate_limited', 'Too many changes. Please wait a few minutes.', 429);
        }
        $sip = null;
        foreach ($this->app->magnus()->sipAccountsForUser($id) as $row) {
            if (strcasecmp((string) ($row['name'] ?? ''), $line) === 0) {
                $sip = $row;
                break;
            }
        }
        if ($sip === null || $line === '') {
            throw new UserError('not_found', 'That SIP line is not on ' . $customer['username'] . '\'s account.', 404);
        }
        $result = $this->app->adminTools()->setCallerId($sip, $callerId, $this->admin);

        return ['name' => (string) $result['sip']['name'], 'callerid' => (string) ($result['sip']['callerid'] ?? ''), 'slow' => $result['slow']];
    }

    /** @return array{text:string, by:string, at:int}|null */
    private function note(string $username): ?array
    {
        $note = json_decode((string) $this->app->db()->kvGet('note:' . strtolower($username)), true);

        return is_array($note) && ($note['text'] ?? '') !== '' ? ['text' => (string) $note['text'], 'by' => (string) ($note['by'] ?? ''), 'at' => (int) ($note['at'] ?? 0)] : null;
    }

    /**
     * Saves the admins' private note on a customer (empty text deletes it). Customers never see it.
     *
     * @return array{text:string, by:string, at:int}|null
     */
    public function saveNote(int $id, string $text): ?array
    {
        $this->need('user', 'u', 'change customer accounts');
        $customer = $this->customer($id);
        $text = trim((string) preg_replace('/[^\P{C}\n\t]/u', '', str_replace("\r", '', $text)));
        if (strlen($text) > 2000) {
            throw new UserError('too_long', 'Keep the note under 2000 characters.');
        }
        if (!$this->app->db()->rateLimit('panel_note:' . strtolower($this->admin), 60, 600)) {
            throw new UserError('rate_limited', 'Too many changes. Please wait a few minutes.', 429);
        }
        $key = 'note:' . strtolower((string) $customer['username']);
        $this->app->db()->kvSet($key, $text === '' ? null : (string) json_encode(['text' => $text, 'by' => $this->admin, 'at' => time()], JSON_UNESCAPED_UNICODE));
        $this->app->log('info', $text === '' ? 'Panel admin deleted a customer note' : 'Panel admin saved a customer note', ['user' => $customer['username'], 'admin' => $this->admin]);

        return $this->note((string) $customer['username']);
    }

    /**
     * The customer list as CSV rows (header first), at most 20000 customers.
     *
     * @return \Generator<int, list<string>>
     */
    public function exportCustomers(string $filter, string $search): \Generator
    {
        $this->need('user', 'r', 'see customers');
        yield ['Username', 'Name', 'Email', 'Phone', 'Status', 'Balance', 'Created', 'Last call', 'Last login', 'Telegram', 'Call records', 'In panel now'];
        $query = $this->listWhere($filter, $search);
        if ($query === null) {
            return;
        }
        [$where, $params] = $query;
        for ($offset = 0; $offset < 20000; $offset += 500) {
            $rows = $this->rows('SELECT u.*' . $this->customers() . $where . ' ORDER BY u.id LIMIT 500 OFFSET ' . $offset, $params);
            $this->loadLogins(array_column($rows, 'id'));
            foreach ($rows as $row) {
                $c = $this->customerRow($row);
                yield [$c['username'], $c['name'], $c['email'], $c['phone'], $c['status'], number_format((float) $c['credit'], 2, '.', ''),
                    $c['created'], $c['last_call'], $c['last_login'], $c['telegram'] > 0 ? 'yes' : 'no', $c['cdr'] ? 'on' : 'off', $c['online'] ? 'yes' : 'no'];
            }
            if (count($rows) < 500) {
                return;
            }
        }
    }

    // ------------------------------------------------------------ desk phone

    /** @return array{on:bool, by?:string, at?:int, used?:int} the desk phone status link, if one is on */
    public function deviceStatus(): array
    {
        $this->need('user', 'r', 'see customers');
        $info = (new DeviceStatus($this->app, $this->magnus))->info();

        return ['on' => $info !== null] + ($info ?? []);
    }

    /**
     * Makes a new desk phone status link (the old one stops working). The link is shown only now.
     *
     * @param bool $reply the phone may answer support chats with saved messages
     * @return array{on:bool, url:string, by:string, at:int, used:int, reply:bool}
     */
    public function deviceCreate(bool $reply = false): array
    {
        $this->need('user', 'r', 'see customers');
        if (!$this->app->db()->rateLimit('panel_device:' . strtolower($this->admin), 10, 3600)) {
            throw new UserError('rate_limited', 'Too many links made. Please wait an hour.', 429);
        }
        $status = new DeviceStatus($this->app, $this->magnus);
        $token = $status->create($this->admin, $reply);

        return ['on' => true, 'url' => $status->url($token)] + (array) $status->info();
    }

    /** @return array{on:bool} */
    public function deviceOff(): array
    {
        $this->need('user', 'r', 'see customers');
        (new DeviceStatus($this->app, $this->magnus))->off($this->admin);

        return ['on' => false];
    }

    // --------------------------------------------------------------- activity

    /**
     * What admins changed (from the panel and the bot), newest first, 50 at a time.
     *
     * @return array{entries:list<array<string,mixed>>, more:bool}
     */
    public function activity(string $search, int $before): array
    {
        $this->need('logusers', 'r', 'see the activity list');
        $db = $this->app->db();
        $where = ' WHERE 1 = 1';
        $params = [];
        $search = trim($search);
        if ($search !== '') {
            $like = Support::like(substr($search, 0, 60));
            $where .= " AND (actor LIKE ? ESCAPE '!' OR target LIKE ? ESCAPE '!' OR action LIKE ? ESCAPE '!')";
            array_push($params, $like, $like, $like);
        }
        if ($before > 0) {
            $where .= ' AND at < ?';
            $params[] = $before;
        }
        $rows = $db->all('SELECT at, actor, action, target, detail FROM ' . $db->table('audit') . $where . ' ORDER BY at DESC, id DESC LIMIT 51', $params);
        $entries = [];
        foreach (array_slice($rows, 0, 50) as $row) {
            $detail = [];
            foreach ((array) json_decode((string) ($row['detail'] ?? ''), true) as $key => $value) {
                if (is_scalar($value) && (string) $value !== '' && (string) $value !== (string) ($row['target'] ?? '')) {
                    $detail[] = str_replace('_', ' ', (string) $key) . ': ' . (is_bool($value) ? ($value ? 'yes' : 'no') : substr((string) $value, 0, 80));
                }
            }
            $entries[] = [
                'at' => (int) $row['at'],
                'actor' => (string) $row['actor'],
                'action' => (string) $row['action'],
                'target' => (string) ($row['target'] ?? ''),
                'detail' => implode(' · ', array_slice($detail, 0, 6)),
            ];
        }

        return ['entries' => $entries, 'more' => count($rows) > 50];
    }

    // ------------------------------------------------------------------ inbox

    /**
     * @return array{threads:list<array<string,mixed>>, waiting:int}
     */
    public function inbox(bool $waiting, string $search): array
    {
        $support = $this->app->support();

        return ['threads' => $support->threads($waiting, $search, 50), 'waiting' => $support->waiting()];
    }

    /**
     * One conversation, marked as read, with the customer's account when there is one.
     *
     * @return array<string,mixed>
     */
    public function conversation(string $thread, string $before): array
    {
        $thread = $this->checkThread($thread);
        $support = $this->app->support();
        $page = $support->thread($thread, $before);
        if ($before === '') {
            $support->markRead($thread, 'in');
        }
        $customer = Support::isChatKey($thread) ? null : $this->customerByUsername($thread);

        return $page + [
            'thread' => $thread,
            'customer' => $customer,
            'telegram' => count($support->chats($thread)),
        ];
    }

    /**
     * @return array{message:array<string,mixed>, telegram:int}
     */
    public function reply(string $thread, string $text): array
    {
        $thread = $this->checkThread($thread);
        if (!$this->app->db()->rateLimit('panel_reply:' . strtolower($this->admin), 60, 600)) {
            throw new UserError('rate_limited', 'Too many messages. Please wait a few minutes.', 429);
        }
        if (!Support::isChatKey($thread) && $this->customerByUsername($thread) === null) {
            throw new UserError('not_found', 'Customer not found.', 404);
        }

        return $this->app->support()->reply($thread, $text, $this->admin, 'panel');
    }

    private function checkThread(string $thread): string
    {
        $thread = strtolower(trim($thread));
        if (!preg_match('/^(tg:-?\d{1,20}|[a-z0-9][a-z0-9_.@+-]{0,99})$/', $thread)) {
            throw new UserError('bad_request', 'Unknown conversation.');
        }

        return $thread;
    }

    // ------------------------------------------------------------- broadcast

    /**
     * Who each kind of message would reach.
     *
     * @return array<string,mixed>
     */
    public function audiences(): array
    {
        $customers = $this->app->customers();
        $linked = $customers->linkedAccounts();
        $threshold = $this->lowThreshold();
        $low = $this->lowBalanceUsernames();
        $lowChats = 0;
        foreach ($low as $username) {
            $lowChats += $linked[strtolower($username)] ?? 0;
        }

        return [
            'all' => ['panel' => (int) $this->value('SELECT COUNT(*)' . $this->customers() . ' AND u.active = 1'), 'telegram' => count($customers->audience('linked'))],
            'low' => ['panel' => count($low), 'telegram' => $lowChats, 'threshold' => $threshold],
            'bot' => ['telegram' => count($customers->audience('all'))],
            'telegram' => $this->app->telegramEnabled(),
            'notices' => $this->app->support()->notices(),
            'recent' => $this->app->outbox()->recent(5),
            'templates' => $this->app->templates()->all(),
        ];
    }

    /**
     * Sends a message.
     *
     * @param string $audience user (one customer), all (all customers), low (low balance) or bot (everyone who used the bot)
     * @param bool   $panel    show it in the customer panel (announcement for "all", conversation message otherwise)
     * @param bool   $telegram send it in Telegram too
     * @param int    $days     how long an announcement stays up
     * @return array<string,mixed> panel: customers who see it in the panel; batch / progress: the Telegram sending
     */
    public function send(string $audience, string $username, string $text, bool $panel, bool $telegram, int $days): array
    {
        $text = Support::clean($text);
        if (!$this->app->db()->rateLimit('panel_send:' . strtolower($this->admin), 20, 600)) {
            throw new UserError('rate_limited', 'Too many messages. Please wait a few minutes.', 429);
        }
        $telegram = $telegram && $this->app->telegramEnabled();
        $support = $this->app->support();
        $customers = $this->app->customers();
        $site = (string) $this->app->config['site']['name'];
        $html = '📣 <b>' . Web::e($site) . "</b>\n\n" . Web::e($text);
        $result = ['panel' => 0, 'notice' => false, 'telegram' => 0, 'batch' => null, 'progress' => null];

        switch ($audience) {
            case 'user':
                $customer = $this->customerByUsername($username);
                if ($customer === null) {
                    throw new UserError('not_found', 'No customer with the username ' . trim($username) . '.', 404);
                }
                $sent = $support->reply(Support::key($customer['username']), $text, $this->admin, 'panel');
                $result['panel'] = 1;
                $result['telegram'] = $sent['telegram'];
                $this->app->log('info', 'Panel admin messaged a customer', ['user' => $customer['username'], 'admin' => $this->admin]);
                return $result;

            case 'all':
                if (!$panel && !$telegram) {
                    throw new UserError('bad_request', 'Choose where to send it: the panel, Telegram, or both.');
                }
                if ($panel) {
                    $support->addNotice($text, $this->admin, $days);
                    $result['notice'] = true;
                    $result['panel'] = (int) $this->value('SELECT COUNT(*)' . $this->customers() . ' AND u.active = 1');
                }
                $chats = $telegram ? $customers->audience('linked') : [];
                break;

            case 'low':
                if (!$panel && !$telegram) {
                    throw new UserError('bad_request', 'Choose where to send it: the panel, Telegram, or both.');
                }
                $usernames = $this->lowBalanceUsernames();
                if ($usernames === []) {
                    throw new UserError('nobody', 'No active customer is below ' . number_format($this->lowThreshold(), 2) . ' right now.');
                }
                if ($panel) {
                    $this->app->db()->transaction(function () use ($support, $usernames, $text): void {
                        foreach ($usernames as $name) {
                            $support->add(Support::key($name), 'out', $text, 'broadcast', $this->admin);
                        }
                    });
                    $result['panel'] = count($usernames);
                }
                $chats = [];
                if ($telegram) {
                    foreach ($usernames as $name) {
                        $chats = array_merge($chats, $customers->chatsForUsername($name));
                    }
                }
                break;

            case 'bot':
                if (!$this->app->telegramEnabled()) {
                    throw new UserError('telegram_off', 'Telegram is not turned on.', 503);
                }
                $chats = $customers->audience('all');
                break;

            default:
                throw new UserError('bad_request', 'Choose who gets the message.');
        }

        $label = ['all' => 'All customers', 'low' => 'Low balance', 'bot' => 'Everyone who used the bot'][$audience];
        if ($chats !== []) {
            $outbox = $this->app->outbox();
            $batch = $outbox->queue($chats, $html, [], $label . ': ' . self::excerpt($text), $this->admin);
            $outbox->run(15, 4.0, $batch);
            $result['batch'] = $batch;
            $result['progress'] = $outbox->progress($batch);
            $result['telegram'] = $result['progress']['total'];
        } elseif ($audience === 'bot') {
            throw new UserError('nobody', 'Nobody has used the bot yet.');
        }
        $this->app->log('info', 'Panel admin sent a message', ['audience' => $audience, 'panel' => $result['panel'],
            'telegram' => $result['telegram'], 'admin' => $this->admin]);

        return $result;
    }

    /**
     * Sends the next few Telegram messages of a batch.
     *
     * @return array{total:int, sent:int, failed:int, waiting:int, done:bool}
     */
    public function sendMore(string $batch): array
    {
        if (!preg_match('/^\d{13}[0-9a-f]{8}$/', $batch)) {
            throw new UserError('bad_request', 'Unknown message.');
        }
        $outbox = $this->app->outbox();
        $outbox->run(25, 8.0, $batch);

        return $outbox->progress($batch);
    }

    // --------------------------------------------------------- saved messages

    /**
     * @return array<string,mixed> templates: the saved messages; placeholders: what each placeholder becomes
     */
    public function templates(): array
    {
        $templates = $this->app->templates();

        return ['templates' => $templates->all(), 'placeholders' => $templates->values()];
    }

    /**
     * Adds ($id '') or changes a saved message.
     *
     * @return array<string,mixed> the saved message
     */
    public function saveTemplate(string $id, string $title, string $text, string $audience): array
    {
        if (!$this->app->db()->rateLimit('panel_template:' . strtolower($this->admin), 60, 600)) {
            throw new UserError('rate_limited', 'Too many changes. Please wait a few minutes.', 429);
        }
        if ($id !== '' && !preg_match('/^[0-9a-f]{1,24}$/', $id)) {
            throw new UserError('bad_request', 'Unknown saved message.');
        }
        $saved = $this->app->templates()->save($id, $title, $text, $audience, $this->admin);
        $this->app->log('info', $id === '' ? 'Panel admin added a saved message' : 'Panel admin changed a saved message',
            ['title' => $saved['title'], 'admin' => $this->admin]);

        return $saved;
    }

    public function deleteTemplate(string $id): void
    {
        if (!preg_match('/^[0-9a-f]{1,24}$/', $id) || !$this->app->templates()->delete($id)) {
            throw new UserError('not_found', 'That saved message is already gone.', 404);
        }
        $this->app->log('info', 'Panel admin deleted a saved message', ['id' => $id, 'admin' => $this->admin]);
    }

    public function removeNotice(string $id): void
    {
        if (!$this->app->support()->removeNotice($id)) {
            throw new UserError('not_found', 'That announcement is already gone.', 404);
        }
        $this->app->log('info', 'Panel admin removed an announcement', ['id' => $id, 'admin' => $this->admin]);
    }

    // ------------------------------------------------------------------ calls

    /**
     * @return array<string,mixed>
     */
    public function calls(bool $failed, string $username, int $before, string $number): array
    {
        $this->need('call', 'r', 'see call records');
        $log = new CallLog($this->app, $this->magnus);
        $page = $log->recent($failed, $username, max(0, $before), 25, $number);
        $recordings = [];
        if (!$failed) {
            $byUser = [];
            foreach ($page['calls'] as $call) {
                $byUser[$call['username']][] = $call['uniqueid'];
            }
            foreach ($byUser as $name => $ids) {
                foreach (array_keys($this->app->recordings()->find((string) $name, $ids)) as $uniqueid) {
                    $recordings[$name . '|' . $uniqueid] = true;
                }
            }
        }
        foreach ($page['calls'] as &$call) {
            $call['recording'] = isset($recordings[$call['username'] . '|' . $call['uniqueid']]);
            unset($call['uniqueid']);
        }
        unset($call);
        if ($before === 0) {
            $page['periods'] = $log->periods($page['found'] ? $page['username'] : '', true);
            $page['live'] = $log->liveCount($page['found'] ? $page['username'] : '');
        }

        return $page;
    }

    // ---------------------------------------------------------------- helpers

    /** FROM/WHERE for customer accounts (MagnusBilling user type 3), ending in a WHERE so callers can add "AND ...". */
    private function customers(): string
    {
        return ' FROM pkg_user u JOIN pkg_group_user g ON g.id = u.id_group WHERE g.id_user_type = 3';
    }

    private function lowThreshold(): float
    {
        $low = (float) ($this->app->config['payments']['low_balance'] ?? 0);

        return $low > 0 ? $low : 1.0;
    }

    /** @return string[] active customers below the low-balance line (at most 5000) */
    private function lowBalanceUsernames(): array
    {
        return array_map(static function (array $row): string {
            return (string) $row['username'];
        }, $this->rows('SELECT u.username' . $this->customers() . ' AND u.active = 1 AND u.credit < ? ORDER BY u.id LIMIT 5000', [$this->lowThreshold()]));
    }

    /**
     * @param array<string,mixed> $row pkg_user row
     * @return array<string,mixed>
     */
    private function customerRow(array $row): array
    {
        if ($this->linked === null) {
            $this->linked = $this->app->customers()->linkedAccounts();
        }
        $date = static function ($value): string {
            $value = (string) $value;

            return $value === '' || strpos($value, '0000') === 0 ? '' : substr($value, 0, 16);
        };
        $username = (string) $row['username'];
        if ($this->seen === null) {
            try {
                $this->seen = $this->app->presence()->seenSince(time() - 400 * 86400);
            } catch (\Throwable $e) {
                $this->seen = [];
            }
        }
        $seen = $this->seen[strtolower($username)] ?? null;

        return [
            'id' => (int) $row['id'],
            'username' => $username,
            'name' => trim((string) ($row['firstname'] ?? '') . ' ' . (string) ($row['lastname'] ?? '')),
            'email' => (string) ($row['email'] ?? ''),
            'phone' => (string) ($row['phone'] ?? ''),
            'credit' => round((float) ($row['credit'] ?? 0), 2),
            'status' => self::STATUS[(int) ($row['active'] ?? 0)] ?? 'blocked',
            'created' => $date($row['creationdate'] ?? ''),
            'last_call' => $date($row['lastuse'] ?? ''),
            'telegram' => $this->linked[strtolower($username)] ?? 0,
            'cdr' => $this->app->customers()->cdrAccess($username),
            'cid' => $this->app->customers()->callerIdAccess($username),
            'last_login' => $this->logins[(int) $row['id']] ?? '',
            'online' => !empty($seen['online']),
            'seen' => (int) ($seen['last_seen'] ?? 0),
        ];
    }

    /**
     * Fills the last panel login (MagnusBilling's login log) of these accounts, for customerRow().
     *
     * @param array<int|string> $ids
     */
    private function loadLogins(array $ids): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return;
        }
        try {
            foreach ($this->rows('SELECT id_user, MAX(date) AS d FROM pkg_log WHERE id_log_actions = 1 AND description LIKE ? AND id_user IN ('
                . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY id_user', array_merge([self::LOGIN_LINE], $ids)) as $row) {
                $this->logins[(int) $row['id_user']] = substr((string) $row['d'], 0, 16);
            }
        } catch (\Throwable $e) {
            // No login log on this MagnusBilling: the column stays empty.
        }
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function rows(string $sql, array $params = []): array
    {
        $stmt = $this->magnus->pdo()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /** @return mixed */
    private function value(string $sql, array $params = [])
    {
        $stmt = $this->magnus->pdo()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn();
    }

    private static function excerpt(string $text): string
    {
        $text = (string) preg_replace('/\s+/', ' ', $text);

        return function_exists('mb_strimwidth') ? mb_strimwidth($text, 0, 60, '…') : substr($text, 0, 60);
    }
}
