<?php

declare(strict_types=1);

namespace Gateway;

/**
 * Saved messages: ready-made texts admins pick with one click in the panel (Send message tab and Inbox replies).
 *
 * Each has a title, a text and optionally the audience it is meant for (user, all, low, bot), which the Send
 * form selects when the message is picked. The texts may contain placeholders, filled in when they are listed:
 *
 *   {pay}    the top-up page          {panel}  the customer panel
 *   {bot}    the Telegram bot link    {site}   the site name
 *
 * A set of common messages is added the first time; admins can change or delete them like their own.
 */
final class Templates
{
    public const MAX = 60;
    public const TITLE = 60;
    public const AUDIENCES = ['', 'user', 'all', 'low', 'bot'];

    private const DEFAULTS = [
        ['💰 Low balance', 'low', "Your balance is running low. Top up now so your calls keep going: {pay}"],
        ['🛠 Maintenance', 'all', "Planned maintenance tonight from 02:00 to 03:00 (server time). Calls may drop for a few minutes. Thank you for your patience."],
        ['⚠️ Route problem', 'all', "Some routes have a temporary problem. We are working on it and will update you soon."],
        ['✅ Service restored', 'all', "Everything is working normally again. If you still have trouble calling, message us and we will help."],
        ['📲 Connect Telegram', 'all', "Connect your account to our Telegram bot to get payment messages and low-balance alerts, and to top up from your phone: {bot}"],
        ['👋 Welcome', 'user', "Welcome! Your account is active. Your SIP details are in the customer panel: {panel}\nIf you need help, just reply here."],
        ['👀 Checking it', 'user', "Thanks for your message. We are checking it now and will reply here shortly."],
        ['📞 Call details', 'user', "Please send the number you called and the time of the call, so we can check it for you."],
        ['🔧 Fixed', 'user', "This is fixed now. Please try again and tell us if anything is still wrong."],
        ['💳 How to top up', 'user', "You can top up with crypto here: {pay}\nOr in our Telegram bot: {bot}"],
    ];

    /** @var App */
    private $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    /**
     * Every saved message, in order, with the placeholders filled in (text) and as saved (raw).
     *
     * @return list<array{id:string, title:string, audience:string, raw:string, text:string, by:string, time:int}>
     */
    public function all(): array
    {
        $this->seed();
        $rows = $this->app->db()->all('SELECT id, title, audience, body, created_by, updated_at FROM ' . $this->table()
            . ' ORDER BY position, id');
        $values = $this->values();

        return array_map(static function (array $row) use ($values): array {
            return [
                'id' => (string) $row['id'],
                'title' => (string) $row['title'],
                'audience' => (string) $row['audience'],
                'raw' => (string) $row['body'],
                'text' => strtr((string) $row['body'], $values),
                'by' => (string) ($row['created_by'] ?? ''),
                'time' => (int) $row['updated_at'],
            ];
        }, $rows);
    }

    /**
     * Adds a saved message ($id '') or changes one.
     *
     * @return array<string,mixed> the saved message as all() lists it
     */
    public function save(string $id, string $title, string $text, string $audience, string $admin): array
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));
        if ($title === '' || mb_strlen($title) > self::TITLE) {
            throw new UserError('invalid_title', 'Give it a name of up to ' . self::TITLE . ' characters.');
        }
        $text = Support::clean($text);
        if (!in_array($audience, self::AUDIENCES, true)) {
            throw new UserError('bad_request', 'Unknown audience.');
        }
        $db = $this->app->db();
        $now = time();
        $this->seed();
        if ($id === '') {
            if ((int) ($db->one('SELECT COUNT(*) AS c FROM ' . $this->table())['c'] ?? 0) >= self::MAX) {
                throw new UserError('too_many', 'You can keep up to ' . self::MAX . ' saved messages. Delete one you no longer use first.');
            }
            $id = Support::newId();
            $position = (int) ($db->one('SELECT MAX(position) AS p FROM ' . $this->table())['p'] ?? 0) + 1;
            $db->insert('templates', ['id' => $id, 'title' => $title, 'audience' => $audience, 'body' => $text, 'position' => $position,
                'created_by' => $admin, 'created_at' => $now, 'updated_at' => $now]);
        } else {
            if ($db->one('SELECT id FROM ' . $this->table() . ' WHERE id = ?', [$id]) === null) {
                throw new UserError('not_found', 'That saved message is gone. Refresh the page.', 404);
            }
            $db->run('UPDATE ' . $this->table() . ' SET title = ?, audience = ?, body = ?, created_by = ?, updated_at = ? WHERE id = ?',
                [$title, $audience, $text, $admin, $now, $id]);
        }
        foreach ($this->all() as $template) {
            if ($template['id'] === $id) {
                return $template;
            }
        }

        throw new UserError('not_found', 'That saved message is gone. Refresh the page.', 404);
    }

    public function delete(string $id): bool
    {
        return $this->app->db()->run('DELETE FROM ' . $this->table() . ' WHERE id = ?', [$id]) > 0;
    }

    /**
     * The values of the placeholders.
     *
     * @return array<string,string>
     */
    public function values(): array
    {
        $config = $this->app->config;
        $base = rtrim($this->app->baseUrl(), '/');
        if (substr($base, -6) === '/panel') { // called from the panel add-on without site.base_url set
            $base = substr($base, 0, -6);
        }
        $bot = ltrim((string) ($config['telegram']['bot_username'] ?? ''), '@');
        $panel = $this->app->panelLoginUrl();

        return [
            '{pay}' => $base !== '' ? $base . '/' : 'the top-up page',
            '{panel}' => $panel !== '' ? $panel : 'the customer panel',
            '{bot}' => $bot !== '' ? 'https://t.me/' . $bot : 'our Telegram bot',
            '{site}' => (string) ($config['site']['name'] ?? ''),
        ];
    }

    /** Adds the common messages once, so deleting them sticks. */
    private function seed(): void
    {
        $db = $this->app->db();
        if ($db->kvGet('templates:seeded') !== null) {
            return;
        }
        $db->transaction(function () use ($db): void {
            if ($db->kvGet('templates:seeded') !== null) {
                return;
            }
            $now = time();
            foreach (self::DEFAULTS as $i => [$title, $audience, $body]) {
                $db->insert('templates', ['id' => Support::newId(), 'title' => $title, 'audience' => $audience, 'body' => $body,
                    'position' => $i + 1, 'created_by' => '', 'created_at' => $now, 'updated_at' => $now]);
            }
            $db->kvSet('templates:seeded', '1');
        });
    }

    private function table(): string
    {
        return $this->app->db()->table('templates');
    }
}
