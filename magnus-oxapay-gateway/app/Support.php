<?php

declare(strict_types=1);

namespace Gateway;

/**
 * Support conversations, shared by the customer panel (💬 Support), the admin panel (💬 Inbox) and the bot (🆘 Support).
 *
 * One thread per MagnusBilling account (its username in lower case), or per Telegram chat that is not linked to an
 * account ("tg:<chat id>"). Messages from customers are "in", answers from the team are "out". A customer can write
 * in the panel or in Telegram and sees the whole conversation in both; the team can answer from the panel or from
 * the ↩️ Reply button in Telegram.
 */
final class Support
{
    /** Longest message, in characters (Telegram allows 4096 with our header). */
    public const MAX = 3000;

    public const PAGE = 40;

    /** @var App */
    private $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    /**
     * Id that sorts by time: 13 digits of milliseconds, a 3-hex counter (several ids in the same millisecond keep
     * their order) and 5 random hex characters (ids made by different processes never clash).
     */
    public static function newId(): string
    {
        static $lastMs = 0;
        static $counter = 0;
        $ms = (int) floor(microtime(true) * 1000);
        if ($ms <= $lastMs) {
            $ms = $lastMs;
            if (++$counter > 0xfff) {
                $ms++;
                $counter = 0;
            }
        } else {
            $counter = 0;
        }
        $lastMs = $ms;

        return sprintf('%013d%03x', $ms, $counter) . substr(bin2hex(random_bytes(3)), 0, 5);
    }

    /** Thread of a MagnusBilling account. */
    public static function key(string $username): string
    {
        return strtolower(trim($username));
    }

    /** Thread of a Telegram chat: its account's when linked, its own otherwise. */
    public function keyForChat(string $chatId): string
    {
        $username = $this->app->customers()->linkedUsername($chatId);

        return $username !== null ? self::key($username) : 'tg:' . $chatId;
    }

    public static function isChatKey(string $thread): bool
    {
        return strpos($thread, 'tg:') === 0;
    }

    /**
     * Checks and tidies a message typed by a person.
     */
    public static function clean(string $text): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
        $text = (string) preg_replace("/\n{4,}/", "\n\n\n", $text);
        $length = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
        if ($text === '' || $length > self::MAX) {
            throw new UserError('invalid_message', 'Write a message of 1 to ' . self::MAX . ' characters.');
        }

        return $text;
    }

    // ------------------------------------------------------------------ store

    /**
     * @param string $direction "in" (customer) or "out" (team)
     * @param string $channel   panel, telegram or broadcast
     * @return array<string,mixed> the saved message
     */
    public function add(string $thread, string $direction, string $body, string $channel, string $author = ''): array
    {
        $thread = trim($thread);
        if ($thread === '' || strlen($thread) > 110 || !in_array($direction, ['in', 'out'], true)) {
            throw new \InvalidArgumentException('Invalid support message.');
        }
        $row = [
            'id' => self::newId(),
            'thread' => $thread,
            'direction' => $direction,
            'channel' => substr($channel, 0, 10),
            'body' => $body,
            'author' => $author !== '' ? substr($author, 0, 100) : null,
            'created_at' => time(),
            'read_at' => null,
        ];
        $this->app->db()->insert('messages', $row);
        if ($direction === 'out') {
            $this->markRead($thread, 'in'); // the team answered: the customer's messages are dealt with
        }

        return $row;
    }

    /**
     * Messages of one thread, oldest first.
     *
     * @param string $before only messages older than this id (the previous page)
     * @return array{messages:list<array<string,mixed>>, more:bool}
     */
    public function thread(string $thread, string $before = '', int $limit = self::PAGE): array
    {
        $db = $this->app->db();
        $limit = max(1, min(100, $limit));
        $params = [$thread];
        $sql = 'SELECT * FROM ' . $db->table('messages') . ' WHERE thread = ?';
        if ($before !== '') {
            $sql .= ' AND id < ?';
            $params[] = $before;
        }
        $rows = $db->all($sql . ' ORDER BY id DESC LIMIT ' . ($limit + 1), $params);
        $more = count($rows) > $limit;

        return ['messages' => array_map([self::class, 'view'], array_reverse(array_slice($rows, 0, $limit))), 'more' => $more];
    }

    /**
     * Marks the other side's messages as read. $direction is the direction of the messages being read:
     * "in" when the team opens a thread, "out" when the customer does.
     */
    public function markRead(string $thread, string $direction): int
    {
        $db = $this->app->db();

        return $db->run('UPDATE ' . $db->table('messages') . ' SET read_at = ? WHERE thread = ? AND direction = ? AND read_at IS NULL',
            [time(), $thread, $direction]);
    }

    public function unread(string $thread, string $direction): int
    {
        $db = $this->app->db();

        return (int) ($db->one('SELECT COUNT(*) AS c FROM ' . $db->table('messages') . ' WHERE thread = ? AND direction = ? AND read_at IS NULL',
            [$thread, $direction])['c'] ?? 0);
    }

    /**
     * Conversations for the team's inbox, the latest first. Only threads where the customer wrote at least once
     * (a message sent to many customers does not fill the inbox).
     *
     * @param bool $waiting only threads with customer messages nobody answered yet
     * @return list<array{thread:string, username:string, chat:string, unread:int, total:int, last:array<string,mixed>}>
     */
    public function threads(bool $waiting = false, string $search = '', int $limit = 30): array
    {
        $db = $this->app->db();
        $table = $db->table('messages');
        $params = [];
        $where = '';
        $search = strtolower(trim($search));
        if ($search !== '') {
            $where = " WHERE thread LIKE ? ESCAPE '!'";
            $params[] = self::like($search);
        }
        $rows = $db->all(
            'SELECT thread, MAX(id) AS last_id, COUNT(*) AS total,
                SUM(CASE WHEN direction = \'in\' AND read_at IS NULL THEN 1 ELSE 0 END) AS unread,
                SUM(CASE WHEN direction = \'in\' THEN 1 ELSE 0 END) AS incoming
             FROM ' . $table . $where . ' GROUP BY thread
             HAVING SUM(CASE WHEN direction = \'in\' THEN 1 ELSE 0 END) > 0'
            . ($waiting ? ' AND SUM(CASE WHEN direction = \'in\' AND read_at IS NULL THEN 1 ELSE 0 END) > 0' : '')
            . ' ORDER BY last_id DESC LIMIT ' . max(1, min(100, $limit)),
            $params
        );
        if ($rows === []) {
            return [];
        }
        $last = [];
        $ids = array_column($rows, 'last_id');
        foreach ($db->all('SELECT * FROM ' . $table . ' WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $message) {
            $last[(string) $message['id']] = self::view($message);
        }
        $names = $this->chatNames(array_filter(array_column($rows, 'thread'), [self::class, 'isChatKey']));

        $threads = [];
        foreach ($rows as $row) {
            $thread = (string) $row['thread'];
            $chat = self::isChatKey($thread) ? substr($thread, 3) : '';
            $threads[] = [
                'thread' => $thread,
                'username' => $chat === '' ? $thread : '',
                'chat' => $chat,
                'name' => $chat !== '' ? ($names[$chat] ?? 'Telegram chat ' . $chat) : $thread,
                'unread' => (int) $row['unread'],
                'total' => (int) $row['total'],
                'last' => $last[(string) $row['last_id']] ?? null,
            ];
        }

        return $threads;
    }

    /** Conversations with customer messages nobody answered yet. */
    public function waiting(): int
    {
        $db = $this->app->db();

        return (int) ($db->one('SELECT COUNT(DISTINCT thread) AS c FROM ' . $db->table('messages') . " WHERE direction = 'in' AND read_at IS NULL")['c'] ?? 0);
    }

    // --------------------------------------------------------------- delivery

    /**
     * A customer wrote in the panel: saved, and sent to the admins in Telegram with a ↩️ Reply button.
     *
     * @return array<string,mixed> the saved message
     */
    public function fromCustomer(string $username, string $text): array
    {
        $text = self::clean($text);
        if (!$this->app->db()->rateLimit('panel_support:' . self::key($username), 8, 600)) {
            throw new UserError('rate_limited', 'You have sent several messages. Please wait a few minutes for our reply.', 429);
        }
        $message = $this->add(self::key($username), 'in', $text, 'panel', $username);
        if ($this->app->telegramEnabled()) {
            $html = '🆘 <b>Support message</b> from the panel · account <code>' . Web::e($username) . "</code>\n\n" . Web::e($text);
            $extra = strlen($username) <= 50
                ? ['reply_markup' => ['inline_keyboard' => [[['text' => '↩️ Reply', 'callback_data' => 'adm:replyu:' . $username]]]]]
                : [];
            $this->app->eachAdminChat(function (string $chat) use ($html, $extra): void {
                $this->app->telegram()->sendMessage($chat, $html, $extra);
            });
        }

        return self::view($message);
    }

    /**
     * The team answers a conversation: saved (the customer sees it in the panel) and sent to the customer's
     * Telegram when it is linked.
     *
     * @return array{message:array<string,mixed>, telegram:int} telegram: chats it was delivered to
     */
    public function reply(string $thread, string $text, string $admin, string $channel = 'panel'): array
    {
        $text = self::clean($text);
        $message = $this->add($thread, 'out', $text, $channel, $admin);
        $sent = $this->deliver($thread, "💬 <b>Support</b>\n\n" . Web::e($text),
            ['reply_markup' => ['inline_keyboard' => [[['text' => '↩️ Reply', 'callback_data' => 'sup']]]]]);
        $this->app->log('info', 'Support reply sent', ['thread' => $thread, 'admin' => $admin, 'via' => $channel, 'telegram' => $sent]);

        return ['message' => self::view($message), 'telegram' => $sent];
    }

    /**
     * Telegram chats of a thread: the account's linked chats, or the chat itself.
     *
     * @return string[]
     */
    public function chats(string $thread): array
    {
        if (self::isChatKey($thread)) {
            return [substr($thread, 3)];
        }

        return $this->app->customers()->chatsForUsername($thread);
    }

    /**
     * @return int how many chats got it
     */
    private function deliver(string $thread, string $html, array $extra): int
    {
        if (!$this->app->telegramEnabled()) {
            return 0;
        }
        $sent = 0;
        foreach ($this->chats($thread) as $chat) {
            try {
                $this->app->telegram()->sendMessage($chat, $html, $extra);
                $sent++;
            } catch (\Throwable $e) {
                if (preg_match('/blocked|deactivated|chat not found|Forbidden/i', $e->getMessage())) {
                    $this->app->customers()->markBlocked($chat);
                }
                $this->app->log('warning', 'Support message not delivered in Telegram', ['chat' => $chat, 'error' => $e->getMessage()]);
            }
        }

        return $sent;
    }

    // ---------------------------------------------------------------- notices

    /**
     * An announcement shown at the top of every customer's panel.
     *
     * @return array<string,mixed>
     */
    public function addNotice(string $text, string $admin, int $days): array
    {
        $text = self::clean($text);
        $days = max(1, min(90, $days));
        $row = ['id' => self::newId(), 'body' => $text, 'created_by' => substr($admin, 0, 100), 'created_at' => time(), 'expires_at' => time() + $days * 86400];
        $this->app->db()->insert('notices', $row);

        return self::noticeView($row);
    }

    /**
     * Announcements still running, the newest first; for a customer only the ones they did not close.
     *
     * @return list<array<string,mixed>>
     */
    public function notices(string $username = ''): array
    {
        $db = $this->app->db();
        $closed = $username !== '' ? (string) $db->kvGet('notice_closed:' . self::key($username)) : '';
        $params = [time()];
        $sql = 'SELECT * FROM ' . $db->table('notices') . ' WHERE expires_at > ?';
        if ($closed !== '') {
            $sql .= ' AND id > ?';
            $params[] = $closed;
        }

        return array_map([self::class, 'noticeView'], $db->all($sql . ' ORDER BY id DESC LIMIT 5', $params));
    }

    /** The customer closed the announcements up to $id. */
    public function closeNotices(string $username, string $id): void
    {
        if (preg_match('/^\d{13}[0-9a-f]{8}$/', $id)) {
            $db = $this->app->db();
            $current = (string) $db->kvGet('notice_closed:' . self::key($username));
            if (strcmp($id, $current) > 0) {
                $db->kvSet('notice_closed:' . self::key($username), $id);
            }
        }
    }

    public function removeNotice(string $id): bool
    {
        $db = $this->app->db();

        return $db->run('DELETE FROM ' . $db->table('notices') . ' WHERE id = ?', [$id]) > 0;
    }

    // ---------------------------------------------------------------- helpers

    /** "%text%" for LIKE ... ESCAPE '!' (works the same in MySQL and SQLite). */
    public static function like(string $text): string
    {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text) . '%';
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function view(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'from' => (string) $row['direction'] === 'in' ? 'customer' : 'support',
            'via' => (string) $row['channel'],
            'text' => (string) $row['body'],
            'author' => (string) ($row['author'] ?? ''),
            'time' => (int) $row['created_at'],
            'read' => $row['read_at'] !== null,
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function noticeView(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'text' => (string) $row['body'],
            'by' => (string) ($row['created_by'] ?? ''),
            'time' => (int) $row['created_at'],
            'expires' => (int) $row['expires_at'],
        ];
    }

    /**
     * Telegram names of chats that have no account.
     *
     * @param array<int,string> $threads "tg:<chat>" keys
     * @return array<string,string> chat id => "@username" or first name
     */
    private function chatNames(array $threads): array
    {
        $chats = array_values(array_map(static function (string $thread): string {
            return substr($thread, 3);
        }, $threads));
        if ($chats === []) {
            return [];
        }
        $db = $this->app->db();
        $names = [];
        foreach ($db->all('SELECT chat_id, tg_username, first_name FROM ' . $db->table('tg_users') . ' WHERE chat_id IN ('
            . implode(',', array_fill(0, count($chats), '?')) . ')', $chats) as $row) {
            $name = (string) ($row['tg_username'] ?? '') !== '' ? '@' . $row['tg_username'] : trim((string) ($row['first_name'] ?? ''));
            $names[(string) $row['chat_id']] = $name !== '' ? $name : 'Telegram chat ' . $row['chat_id'];
        }

        return $names;
    }
}
