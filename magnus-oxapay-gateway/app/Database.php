<?php

declare(strict_types=1);

namespace Gateway;

/**
 * PDO wrapper. Works with SQLite (default) and MySQL/MariaDB.
 * Tables are created automatically on first use.
 */
final class Database
{
    /** @var \PDO */
    private $pdo;
    /** @var string */
    private $prefix;
    /** @var string */
    private $driver;

    public function __construct(array $config)
    {
        $dsn = (string) ($config['dsn'] ?? '');
        if ($dsn === '') {
            throw new \RuntimeException('database.dsn is not configured.');
        }
        if (strpos($dsn, 'sqlite:') === 0) {
            $path = substr($dsn, 7);
            if ($path !== '' && $path !== ':memory:' && !is_dir(dirname($path))) {
                @mkdir(dirname($path), 0770, true);
            }
        }

        $this->pdo = new \PDO($dsn, $config['username'] ?? null, $config['password'] ?? null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        $this->driver = (string) $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $this->prefix = (string) preg_replace('/[^A-Za-z0-9_]/', '', (string) ($config['prefix'] ?? 'oxg_'));

        if ($this->driver === 'sqlite') {
            $this->pdo->exec('PRAGMA busy_timeout = 5000');
            $this->pdo->exec('PRAGMA journal_mode = WAL');
        }

        $this->migrate();
    }

    /**
     * Small key/value store for scheduled-job state (last report date, health status, alerts sent...).
     */
    public function kvGet(string $key): ?string
    {
        $row = $this->one('SELECT v FROM ' . $this->table('kv') . ' WHERE k = ?', [$key]);

        return $row === null ? null : (string) $row['v'];
    }

    public function kvSet(string $key, ?string $value): void
    {
        if ($value === null) {
            $this->run('DELETE FROM ' . $this->table('kv') . ' WHERE k = ?', [$key]);
            return;
        }
        $this->run('REPLACE INTO ' . $this->table('kv') . ' (k, v, updated_at) VALUES (?, ?, ?)', [$key, $value, time()]);
    }

    public function table(string $name): string
    {
        return $this->prefix . $name;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function one(string $sql, array $params = []): ?array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function all(string $sql, array $params = []): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return $statement->fetchAll();
    }

    /**
     * @return int affected rows
     */
    public function run(string $sql, array $params = []): int
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return $statement->rowCount();
    }

    public function insert(string $table, array $row): void
    {
        $columns = array_keys($row);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->table($table),
            implode(', ', $columns),
            implode(', ', array_fill(0, count($columns), '?'))
        );
        $this->run($sql, array_values($row));
    }

    /**
     * Runs $fn in one transaction (many inserts at once are much faster this way).
     *
     * @return mixed what $fn returns
     */
    public function transaction(callable $fn)
    {
        if ($this->pdo->inTransaction()) {
            return $fn();
        }
        $this->pdo->beginTransaction();
        try {
            $result = $fn();
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return $result;
    }

    /**
     * Fixed-window rate limiter. Returns false when $key exceeded $limit hits within $window seconds.
     */
    public function rateLimit(string $key, int $limit, int $window): bool
    {
        $table = $this->table('rate_limits');
        $now = time();
        $row = $this->one("SELECT window_start, hits FROM {$table} WHERE rkey = ?", [$key]);

        if ($row === null || (int) $row['window_start'] <= $now - $window) {
            $this->run("REPLACE INTO {$table} (rkey, window_start, hits) VALUES (?, ?, 1)", [$key, $now]);
            if (random_int(1, 50) === 1) {
                $this->run("DELETE FROM {$table} WHERE window_start < ?", [$now - 86400]);
            }
            return true;
        }
        if ((int) $row['hits'] >= $limit) {
            return false;
        }
        $this->run("UPDATE {$table} SET hits = hits + 1 WHERE rkey = ?", [$key]);

        return true;
    }

    private function addColumn(string $table, string $column, string $definition): void
    {
        try {
            $this->pdo->query('SELECT ' . $column . ' FROM ' . $this->table($table) . ' LIMIT 1');
        } catch (\PDOException $e) {
            $this->pdo->exec('ALTER TABLE ' . $this->table($table) . ' ADD COLUMN ' . $column . ' ' . $definition);
        }
    }

    private function migrate(): void
    {
        $suffix = $this->driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';

        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table('orders') . ' (
            id VARCHAR(32) NOT NULL PRIMARY KEY,
            username VARCHAR(100) NOT NULL,
            magnus_user_id BIGINT NOT NULL,
            amount DECIMAL(14,2) NOT NULL,
            currency VARCHAR(10) NOT NULL,
            credit DECIMAL(16,4) NOT NULL,
            bonus_percent DECIMAL(6,2) NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL,
            source VARCHAR(20) NOT NULL,
            tg_chat_id VARCHAR(32) NULL,
            email VARCHAR(190) NULL,
            reference VARCHAR(100) NULL,
            return_url VARCHAR(500) NULL,
            track_id VARCHAR(64) NULL UNIQUE,
            payment_url VARCHAR(500) NULL,
            provider_status VARCHAR(30) NULL,
            refill_id VARCHAR(32) NULL,
            last_error VARCHAR(1000) NULL,
            ip VARCHAR(45) NULL,
            created_at BIGINT NOT NULL,
            updated_at BIGINT NOT NULL,
            expires_at BIGINT NULL,
            checked_at BIGINT NULL,
            credited_at BIGINT NULL
        )' . $suffix);

        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table('tg_sessions') . ' (
            chat_id VARCHAR(32) NOT NULL PRIMARY KEY,
            state VARCHAR(30) NOT NULL,
            data TEXT NULL,
            updated_at BIGINT NOT NULL
        )' . $suffix);

        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table('tg_users') . ' (
            chat_id VARCHAR(32) NOT NULL PRIMARY KEY,
            tg_username VARCHAR(64) NULL,
            first_name VARCHAR(100) NULL,
            magnus_username VARCHAR(100) NULL,
            linked_at BIGINT NULL,
            first_seen BIGINT NOT NULL,
            last_seen BIGINT NOT NULL,
            blocked INTEGER NOT NULL DEFAULT 0
        )' . $suffix);

        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table('invites') . ' (
            token VARCHAR(32) NOT NULL PRIMARY KEY,
            magnus_username VARCHAR(100) NOT NULL,
            created_by VARCHAR(100) NULL,
            created_at BIGINT NOT NULL,
            expires_at BIGINT NOT NULL,
            used_by VARCHAR(32) NULL,
            used_at BIGINT NULL
        )' . $suffix);

        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table('kv') . ' (
            k VARCHAR(150) NOT NULL PRIMARY KEY,
            v VARCHAR(1000) NULL,
            updated_at BIGINT NOT NULL
        )' . $suffix);

        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table('promos') . ' (
            code VARCHAR(40) NOT NULL PRIMARY KEY,
            percent DECIMAL(6,2) NOT NULL,
            max_uses INTEGER NOT NULL DEFAULT 0,
            uses INTEGER NOT NULL DEFAULT 0,
            expires_at BIGINT NULL,
            active INTEGER NOT NULL DEFAULT 1,
            created_by VARCHAR(100) NULL,
            created_at BIGINT NOT NULL
        )' . $suffix);

        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table('manual_payments') . ' (
            id VARCHAR(16) NOT NULL PRIMARY KEY,
            chat_id VARCHAR(32) NOT NULL,
            username VARCHAR(100) NOT NULL,
            amount DECIMAL(14,2) NOT NULL,
            currency VARCHAR(10) NOT NULL,
            reference VARCHAR(40) NOT NULL,
            status VARCHAR(20) NOT NULL,
            order_id VARCHAR(32) NULL,
            decided_by VARCHAR(100) NULL,
            created_at BIGINT NOT NULL,
            decided_at BIGINT NULL
        )' . $suffix);

        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table('settings') . ' (
            skey VARCHAR(100) NOT NULL PRIMARY KEY,
            svalue TEXT NOT NULL,
            updated_at BIGINT NOT NULL,
            updated_by VARCHAR(100) NULL
        )' . $suffix);

        // Columns added after the first release.
        $this->addColumn('orders', 'promo_code', 'VARCHAR(40) NULL');
        $this->addColumn('orders', 'kind', "VARCHAR(10) NOT NULL DEFAULT 'topup'");
        $this->addColumn('orders', 'offer_id', 'INTEGER NULL');
        $this->addColumn('orders', 'offer_label', 'VARCHAR(100) NULL');
        $this->addColumn('orders', 'bundle_action', 'VARCHAR(10) NULL');

        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table('rate_limits') . ' (
            rkey VARCHAR(150) NOT NULL PRIMARY KEY,
            window_start BIGINT NOT NULL,
            hits INTEGER NOT NULL
        )' . $suffix);

        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table('fraud_limits') . ' (
            username VARCHAR(100) NOT NULL PRIMARY KEY,
            daily_limit DECIMAL(14,4) NOT NULL,
            updated_by VARCHAR(100) NULL,
            updated_at BIGINT NOT NULL
        )' . $suffix);

        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table('ref_codes') . ' (
            code VARCHAR(16) NOT NULL PRIMARY KEY,
            username VARCHAR(100) NOT NULL UNIQUE,
            display VARCHAR(100) NOT NULL,
            created_at BIGINT NOT NULL
        )' . $suffix);

        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table('referrals') . ' (
            id VARCHAR(24) NOT NULL PRIMARY KEY,
            code VARCHAR(16) NOT NULL,
            referrer VARCHAR(100) NOT NULL,
            friend VARCHAR(100) NOT NULL UNIQUE,
            status VARCHAR(20) NOT NULL,
            order_id VARCHAR(32) NULL,
            friend_bonus DECIMAL(14,4) NULL,
            referrer_bonus DECIMAL(14,4) NULL,
            created_at BIGINT NOT NULL,
            rewarded_at BIGINT NULL,
            note VARCHAR(500) NULL
        )' . $suffix);

        // Sign-up activation links (kind 'activate') carry the Telegram username the customer gave.
        $this->addColumn('invites', 'kind', "VARCHAR(10) NOT NULL DEFAULT 'link'");
        $this->addColumn('invites', 'tg_username', 'VARCHAR(64) NULL');

        // Referral milestone: a fixed bonus once the friend's top-ups reach referral.milestone_amount.
        $this->addColumn('referrals', 'milestone_status', "VARCHAR(10) NOT NULL DEFAULT ''");
        $this->addColumn('referrals', 'milestone_bonus', 'DECIMAL(14,4) NULL');
        $this->addColumn('referrals', 'milestone_order', 'VARCHAR(32) NULL');
        $this->addColumn('referrals', 'milestone_at', 'BIGINT NULL');

        // Support conversations (panel 💬 Support and the bot's 🆘 Support): one thread per account
        // (lower-case MagnusBilling username) or per Telegram chat with no account ("tg:<chat id>").
        // direction "in" = from the customer, "out" = from the team. Ids sort by time (see Support::newId).
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table('messages') . ' (
            id VARCHAR(24) NOT NULL PRIMARY KEY,
            thread VARCHAR(110) NOT NULL,
            direction VARCHAR(4) NOT NULL,
            channel VARCHAR(10) NOT NULL,
            body TEXT NOT NULL,
            author VARCHAR(100) NULL,
            created_at BIGINT NOT NULL,
            read_at BIGINT NULL
        )' . $suffix);

        // Announcements shown at the top of every customer's panel until they expire or the customer closes them.
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table('notices') . ' (
            id VARCHAR(24) NOT NULL PRIMARY KEY,
            body TEXT NOT NULL,
            created_by VARCHAR(100) NULL,
            created_at BIGINT NOT NULL,
            expires_at BIGINT NOT NULL
        )' . $suffix);

        // Saved messages admins pick in the panel (Templates).
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table('templates') . ' (
            id VARCHAR(24) NOT NULL PRIMARY KEY,
            title VARCHAR(100) NOT NULL,
            audience VARCHAR(10) NOT NULL,
            body TEXT NOT NULL,
            position INTEGER NOT NULL,
            created_by VARCHAR(100) NULL,
            created_at BIGINT NOT NULL,
            updated_at BIGINT NOT NULL
        )' . $suffix);

        // Telegram messages sent in the background (panel broadcasts), a few at a time.
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table('outbox_batches') . ' (
            id VARCHAR(24) NOT NULL PRIMARY KEY,
            label VARCHAR(200) NOT NULL,
            html TEXT NOT NULL,
            markup TEXT NULL,
            total INTEGER NOT NULL,
            created_by VARCHAR(100) NULL,
            created_at BIGINT NOT NULL
        )' . $suffix);
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table('outbox') . ' (
            id VARCHAR(40) NOT NULL PRIMARY KEY,
            batch VARCHAR(24) NOT NULL,
            chat_id VARCHAR(32) NOT NULL,
            status VARCHAR(10) NOT NULL,
            error VARCHAR(300) NULL,
            updated_at BIGINT NOT NULL
        )' . $suffix);
        // Who is in the customer panel right now (Presence): one row per account.
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table('panel_seen') . ' (
            ukey VARCHAR(100) NOT NULL PRIMARY KEY,
            username VARCHAR(100) NOT NULL,
            id_user INTEGER NOT NULL,
            is_admin INTEGER NOT NULL,
            since BIGINT NOT NULL,
            last_seen BIGINT NOT NULL,
            left_at BIGINT NOT NULL,
            ip VARCHAR(45) NULL,
            device VARCHAR(60) NULL
        )' . $suffix);
        // What admins changed, from the panel and the bot (the panel's 🧾 Activity tab).
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->table('audit') . ' (
            id VARCHAR(24) NOT NULL PRIMARY KEY,
            at BIGINT NOT NULL,
            actor VARCHAR(100) NOT NULL,
            action VARCHAR(200) NOT NULL,
            target VARCHAR(100) NULL,
            detail TEXT NULL
        )' . $suffix);
        if ($this->kvGet('schema:audit_idx') === null) {
            try {
                $this->pdo->exec('CREATE INDEX ' . $this->table('audit') . '_at ON ' . $this->table('audit') . ' (at)');
            } catch (\PDOException $e) {
                // already there
            }
            $this->kvSet('schema:audit_idx', '1');
        }
        if ($this->kvGet('schema:support_idx') === null) {
            foreach (['messages' => 'thread', 'outbox' => 'status'] as $table => $column) {
                try {
                    $this->pdo->exec('CREATE INDEX ' . $this->table($table) . '_' . $column . ' ON ' . $this->table($table) . ' (' . $column . ')');
                } catch (\PDOException $e) {
                    // already there
                }
            }
            $this->kvSet('schema:support_idx', '1');
        }

        // MySQL: settings values were VARCHAR(500); bank details and the bot description can be longer.
        if ($this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' && $this->kvGet('schema:settings_text') === null) {
            $this->pdo->exec('ALTER TABLE ' . $this->table('settings') . ' MODIFY svalue TEXT NOT NULL');
            $this->kvSet('schema:settings_text', '1');
        }
    }
}
