<?php

declare(strict_types=1);

namespace Gateway;

/**
 * Telegram messages to many chats (panel broadcasts), sent a few at a time so no web request runs for minutes:
 * the admin's page keeps asking for the next few while it shows the progress, and the 5-minute cron job sends
 * whatever is left if the page was closed.
 *
 * Each chat is claimed before sending (queued → sending), so two senders never send the same message twice.
 */
final class Outbox
{
    /** Telegram allows about 30 messages per second; stay well under it. */
    private const PAUSE_US = 40000;

    /** @var App */
    private $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    /**
     * @param string[] $chats
     * @param array<string,mixed> $markup Telegram reply_markup, or []
     * @return string the batch id
     */
    public function queue(array $chats, string $html, array $markup, string $label, string $admin): string
    {
        $chats = array_values(array_unique(array_filter(array_map('strval', $chats), static function (string $chat): bool {
            return (bool) preg_match('/^-?\d{1,20}$/', $chat);
        })));
        $db = $this->app->db();
        $batch = Support::newId();
        $now = time();
        $db->transaction(function () use ($db, $batch, $chats, $html, $markup, $label, $admin, $now): void {
            $db->insert('outbox_batches', [
                'id' => $batch,
                'label' => substr($label, 0, 200),
                'html' => $html,
                'markup' => $markup !== [] ? (string) json_encode($markup) : null,
                'total' => count($chats),
                'created_by' => substr($admin, 0, 100),
                'created_at' => $now,
            ]);
            foreach ($chats as $i => $chat) {
                $db->insert('outbox', [
                    'id' => $batch . sprintf('%07d', $i),
                    'batch' => $batch,
                    'chat_id' => $chat,
                    'status' => 'queued',
                    'updated_at' => $now,
                ]);
            }
        });

        return $batch;
    }

    /**
     * Sends queued messages until $max are done or $seconds have passed.
     *
     * @param string $batch only this batch ('' = any)
     * @return int how many were handled (sent or failed)
     */
    public function run(int $max, float $seconds, string $batch = ''): int
    {
        if (!$this->app->telegramEnabled()) {
            return 0;
        }
        $db = $this->app->db();
        $table = $db->table('outbox');
        $start = microtime(true);
        $done = 0;
        $batches = [];
        // Messages stuck in "sending" for 10 minutes (the sender died) are tried again.
        $db->run("UPDATE {$table} SET status = 'queued' WHERE status = 'sending' AND updated_at < ?", [time() - 600]);

        while ($done < $max && microtime(true) - $start < $seconds) {
            $params = [];
            $sql = "SELECT id, batch, chat_id FROM {$table} WHERE status = 'queued'";
            if ($batch !== '') {
                $sql .= ' AND batch = ?';
                $params[] = $batch;
            }
            $rows = $db->all($sql . ' ORDER BY id LIMIT ' . min(20, $max - $done), $params);
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                if ($done >= $max || microtime(true) - $start >= $seconds) {
                    break 2;
                }
                if ($db->run("UPDATE {$table} SET status = 'sending', updated_at = ? WHERE id = ? AND status = 'queued'", [time(), $row['id']]) !== 1) {
                    continue; // another sender took it
                }
                $id = (string) $row['batch'];
                if (!isset($batches[$id])) {
                    $batches[$id] = $db->one('SELECT html, markup FROM ' . $db->table('outbox_batches') . ' WHERE id = ?', [$id]);
                }
                $status = 'sent';
                $error = null;
                try {
                    if ($batches[$id] === null) {
                        throw new \RuntimeException('message removed');
                    }
                    $markup = json_decode((string) $batches[$id]['markup'], true);
                    $this->app->telegram()->sendMessage((string) $row['chat_id'], (string) $batches[$id]['html'],
                        is_array($markup) ? ['reply_markup' => $markup] : []);
                } catch (\Throwable $e) {
                    $status = 'failed';
                    $error = substr($e->getMessage(), 0, 300);
                    if (preg_match('/blocked|deactivated|chat not found|Forbidden/i', $e->getMessage())) {
                        $this->app->customers()->markBlocked((string) $row['chat_id']);
                    }
                }
                $db->run("UPDATE {$table} SET status = ?, error = ?, updated_at = ? WHERE id = ?", [$status, $error, time(), $row['id']]);
                $done++;
                usleep(self::PAUSE_US);
            }
        }

        return $done;
    }

    /**
     * @return array{total:int, sent:int, failed:int, waiting:int, done:bool}
     */
    public function progress(string $batch): array
    {
        $db = $this->app->db();
        $counts = ['queued' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0];
        foreach ($db->all('SELECT status, COUNT(*) AS c FROM ' . $db->table('outbox') . ' WHERE batch = ? GROUP BY status', [$batch]) as $row) {
            $counts[(string) $row['status']] = (int) $row['c'];
        }
        $waiting = $counts['queued'] + $counts['sending'];

        return [
            'total' => array_sum($counts),
            'sent' => $counts['sent'],
            'failed' => $counts['failed'],
            'waiting' => $waiting,
            'done' => $waiting === 0,
        ];
    }

    /**
     * Latest batches, for the admin panel.
     *
     * @return list<array<string,mixed>>
     */
    public function recent(int $limit = 5): array
    {
        $db = $this->app->db();
        $out = [];
        foreach ($db->all('SELECT id, label, total, created_by, created_at FROM ' . $db->table('outbox_batches') . ' ORDER BY id DESC LIMIT '
            . max(1, min(20, $limit))) as $row) {
            $out[] = ['id' => (string) $row['id'], 'label' => (string) $row['label'], 'by' => (string) ($row['created_by'] ?? ''),
                'time' => (int) $row['created_at']] + $this->progress((string) $row['id']);
        }

        return $out;
    }

    /** Deletes finished batches older than $days. */
    public function prune(int $days = 30): int
    {
        $db = $this->app->db();
        $old = array_column($db->all('SELECT id FROM ' . $db->table('outbox_batches') . ' WHERE created_at < ?', [time() - $days * 86400]), 'id');
        foreach ($old as $id) {
            $db->run('DELETE FROM ' . $db->table('outbox') . ' WHERE batch = ?', [$id]);
            $db->run('DELETE FROM ' . $db->table('outbox_batches') . ' WHERE id = ?', [$id]);
        }

        return count($old);
    }
}
