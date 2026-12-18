<?php

declare(strict_types=1);

namespace Gateway;

/**
 * Telegram users of the bot and their links to MagnusBilling accounts.
 *
 * Accounts are linked only through single-use links, so nobody can attach themselves to someone else's account:
 *   t.me/<bot>?start=l_<token>  invite created by an admin or by the logged-in customer in the panel
 *   t.me/<bot>?start=a_<token>  sign-up activation: created for a new account that is logged in, and only
 *                               accepted from the Telegram username the customer gave when signing up
 */
final class Customers
{
    public const INVITE_TTL = 7 * 86400;

    /** @var App */
    private $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    private function t(string $name): string
    {
        return $this->app->db()->table($name);
    }

    /**
     * Records a private chat that talked to the bot (for "everyone who used the bot" messages).
     *
     * @param array<string,mixed> $from Telegram "from" object
     */
    public function touch(string $chatId, array $from): void
    {
        $db = $this->app->db();
        $now = time();
        $username = isset($from['username']) ? substr((string) $from['username'], 0, 64) : null;
        $name = isset($from['first_name']) ? substr((string) $from['first_name'], 0, 100) : null;
        $updated = $db->run(
            'UPDATE ' . $this->t('tg_users') . ' SET tg_username = COALESCE(?, tg_username), first_name = COALESCE(?, first_name), last_seen = ?, blocked = 0 WHERE chat_id = ?',
            [$username, $name, $now, $chatId]
        );
        if ($updated === 0 && $db->one('SELECT chat_id FROM ' . $this->t('tg_users') . ' WHERE chat_id = ?', [$chatId]) === null) {
            $db->insert('tg_users', [
                'chat_id' => $chatId,
                'tg_username' => $username,
                'first_name' => $name,
                'first_seen' => $now,
                'last_seen' => $now,
                'blocked' => 0,
            ]);
        }
    }

    public function createInvite(string $magnusUsername, string $actor): string
    {
        $token = bin2hex(random_bytes(8));
        $this->app->db()->insert('invites', [
            'token' => $token,
            'magnus_username' => $magnusUsername,
            'created_by' => substr($actor, 0, 100),
            'created_at' => time(),
            'expires_at' => time() + self::INVITE_TTL,
        ]);
        $this->app->log('info', 'Telegram invite created', ['user' => $magnusUsername, 'admin' => $actor]);

        return $token;
    }

    public function inviteLink(string $token): string
    {
        $bot = ltrim((string) $this->app->config['telegram']['bot_username'], '@');

        return 'https://t.me/' . $bot . '?start=l_' . $token;
    }

    /**
     * Links $chatId to the invite's account. Returns the MagnusBilling username, or null if the
     * invite is unknown, used or expired.
     */
    public function redeemInvite(string $token, string $chatId): ?string
    {
        if (!preg_match('/^[a-f0-9]{16}$/', $token)) {
            return null;
        }
        $db = $this->app->db();
        $claimed = $db->run(
            'UPDATE ' . $this->t('invites') . " SET used_by = ?, used_at = ? WHERE token = ? AND kind = 'link' AND used_by IS NULL AND expires_at >= ?",
            [$chatId, time(), $token, time()]
        );
        if ($claimed === 0) {
            return null;
        }
        $invite = $db->one('SELECT magnus_username FROM ' . $this->t('invites') . ' WHERE token = ?', [$token]);
        $username = (string) ($invite['magnus_username'] ?? '');
        $this->link($chatId, $username);

        return $username;
    }

    public function link(string $chatId, string $magnusUsername): void
    {
        $this->touch($chatId, []);
        $this->app->db()->run(
            'UPDATE ' . $this->t('tg_users') . ' SET magnus_username = ?, linked_at = ? WHERE chat_id = ?',
            [$magnusUsername, time(), $chatId]
        );
        $this->app->log('info', 'Telegram linked to account', ['user' => $magnusUsername, 'chat' => $chatId]);
    }

    // ------------------------------------------------------- sign-up activation

    /**
     * Activation link for a new account; only the newest one of an account works.
     */
    public function createActivation(string $magnusUsername, string $tgUsername): string
    {
        $db = $this->app->db();
        $db->run(
            'UPDATE ' . $this->t('invites') . " SET expires_at = ? WHERE magnus_username = ? AND kind = 'activate' AND used_by IS NULL",
            [time() - 1, $magnusUsername]
        );
        $token = bin2hex(random_bytes(8));
        $db->insert('invites', [
            'token' => $token,
            'magnus_username' => $magnusUsername,
            'created_by' => 'signup',
            'created_at' => time(),
            'expires_at' => time() + self::INVITE_TTL,
            'kind' => 'activate',
            'tg_username' => substr($tgUsername, 0, 64),
        ]);
        $this->app->log('info', 'Telegram activation link created', ['user' => $magnusUsername, 'telegram' => $tgUsername]);

        return $token;
    }

    public function activationLink(string $token): string
    {
        $bot = ltrim((string) $this->app->config['telegram']['bot_username'], '@');

        return 'https://t.me/' . $bot . '?start=a_' . $token;
    }

    /**
     * An unused, unexpired activation link.
     *
     * @return array{magnus_username:string, tg_username:string}|null
     */
    public function activation(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{16}$/', $token)) {
            return null;
        }
        $row = $this->app->db()->one(
            'SELECT magnus_username, tg_username FROM ' . $this->t('invites') . " WHERE token = ? AND kind = 'activate' AND used_by IS NULL AND expires_at >= ?",
            [$token, time()]
        );

        return $row === null ? null : ['magnus_username' => (string) $row['magnus_username'], 'tg_username' => (string) ($row['tg_username'] ?? '')];
    }

    /** Marks the activation link used by $chatId. False if someone else used it first or it expired. */
    public function claimActivation(string $token, string $chatId): bool
    {
        return $this->app->db()->run(
            'UPDATE ' . $this->t('invites') . " SET used_by = ?, used_at = ? WHERE token = ? AND kind = 'activate' AND used_by IS NULL AND expires_at >= ?",
            [$chatId, time(), $token, time()]
        ) > 0;
    }

    /** Makes a claimed activation link usable again (the account could not be activated). */
    public function releaseActivation(string $token): void
    {
        $this->app->db()->run('UPDATE ' . $this->t('invites') . " SET used_by = NULL, used_at = NULL WHERE token = ? AND kind = 'activate'", [$token]);
    }

    public function linkedUsername(string $chatId): ?string
    {
        $row = $this->app->db()->one('SELECT magnus_username FROM ' . $this->t('tg_users') . ' WHERE chat_id = ?', [$chatId]);
        $name = (string) ($row['magnus_username'] ?? '');

        return $name !== '' ? $name : null;
    }

    /**
     * Whether an admin turned on detailed call records (answered and failed calls, recordings) in this customer's bot.
     */
    public function cdrAccess(string $magnusUsername): bool
    {
        return $this->app->db()->kvGet('cdr_access:' . strtolower(trim($magnusUsername))) === '1';
    }

    public function setCdrAccess(string $magnusUsername, bool $on, string $actor): void
    {
        $this->app->db()->kvSet('cdr_access:' . strtolower(trim($magnusUsername)), $on ? '1' : null);
        $this->app->log('info', 'Admin turned customer call records ' . ($on ? 'on' : 'off'), ['user' => $magnusUsername, 'admin' => $actor]);
    }

    /**
     * Whether an admin lets this customer change the caller ID of their own SIP lines (panel and bot).
     */
    public function callerIdAccess(string $magnusUsername): bool
    {
        return $this->app->db()->kvGet('cid_access:' . strtolower(trim($magnusUsername))) === '1';
    }

    public function setCallerIdAccess(string $magnusUsername, bool $on, string $actor): void
    {
        $this->app->db()->kvSet('cid_access:' . strtolower(trim($magnusUsername)), $on ? '1' : null);
        $this->app->log('info', 'Admin ' . ($on ? 'allowed' : 'locked') . ' caller ID changes by the customer', ['user' => $magnusUsername, 'admin' => $actor]);
    }

    public function unlink(string $chatId): void
    {
        $this->app->db()->run('UPDATE ' . $this->t('tg_users') . ' SET magnus_username = NULL, linked_at = NULL WHERE chat_id = ?', [$chatId]);
    }

    /**
     * @return string[] chat IDs linked to a MagnusBilling account
     */
    public function chatsForUsername(string $magnusUsername): array
    {
        $rows = $this->app->db()->all(
            'SELECT chat_id FROM ' . $this->t('tg_users') . ' WHERE LOWER(magnus_username) = LOWER(?) AND blocked = 0',
            [$magnusUsername]
        );

        return array_map(static function (array $row): string {
            return (string) $row['chat_id'];
        }, $rows);
    }

    /**
     * Accounts with at least one linked Telegram chat that still receives messages.
     *
     * @return array<string,int> lower-case username => number of chats
     */
    public function linkedAccounts(): array
    {
        $out = [];
        foreach ($this->app->db()->all('SELECT LOWER(magnus_username) AS u, COUNT(*) AS c FROM ' . $this->t('tg_users')
            . ' WHERE magnus_username IS NOT NULL AND blocked = 0 GROUP BY LOWER(magnus_username)') as $row) {
            $out[(string) $row['u']] = (int) $row['c'];
        }

        return $out;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function linked(int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));

        return $this->app->db()->all(
            'SELECT * FROM ' . $this->t('tg_users') . ' WHERE magnus_username IS NOT NULL ORDER BY linked_at DESC LIMIT ' . $limit
        );
    }

    /**
     * Chat IDs for a broadcast: "linked" customers, or "all" private chats that used the bot
     * (including customers who paid through it before this list existed).
     *
     * @return string[]
     */
    public function audience(string $type): array
    {
        $db = $this->app->db();
        $where = $type === 'linked' ? 'magnus_username IS NOT NULL AND blocked = 0' : 'blocked = 0';
        $ids = array_map(static function (array $row): string {
            return (string) $row['chat_id'];
        }, $db->all('SELECT chat_id FROM ' . $this->t('tg_users') . ' WHERE ' . $where));

        if ($type !== 'linked') {
            $blocked = array_map(static function (array $row): string {
                return (string) $row['chat_id'];
            }, $db->all('SELECT chat_id FROM ' . $this->t('tg_users') . ' WHERE blocked = 1'));
            foreach ($db->all('SELECT DISTINCT tg_chat_id FROM ' . $this->t('orders') . " WHERE tg_chat_id IS NOT NULL AND tg_chat_id <> ''") as $row) {
                $id = (string) $row['tg_chat_id'];
                if (strpos($id, '-') !== 0 && !in_array($id, $blocked, true)) {
                    $ids[] = $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    public function markBlocked(string $chatId): void
    {
        $this->app->db()->run('UPDATE ' . $this->t('tg_users') . ' SET blocked = 1 WHERE chat_id = ?', [$chatId]);
    }

    /**
     * @return array{users:int, linked:int}
     */
    public function counts(): array
    {
        return [
            'users' => count($this->audience('all')),
            'linked' => count($this->audience('linked')),
        ];
    }
}
