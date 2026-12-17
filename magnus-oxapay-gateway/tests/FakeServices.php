<?php

declare(strict_types=1);

/**
 * In-memory fakes for MagnusBilling, OxaPay and Telegram, plugged in through Gateway\Http::setTransport().
 * The MagnusBilling fake verifies signatures exactly like MagnusBilling's ApiAccess component.
 */
final class FakeServices
{
    public const MAGNUS_URL = 'http://magnus.test/mbilling';
    public const MAGNUS_KEY = 'test-api-key-123456';
    public const MAGNUS_SECRET = 'test-api-secret-abcdef';
    public const OXAPAY_KEY = 'OXA-MERCHANT-KEY-TEST';

    /** @var array<int,array<string,mixed>> */
    public $users = [
        7 => ['id' => 7, 'username' => 'alice', 'credit' => 1.5, 'mix_monitor_format' => 'gsm'],
        8 => ['id' => 8, 'username' => '100234', 'credit' => 0, 'mix_monitor_format' => 'gsm'],
    ];
    /** @var array<int,array<string,mixed>> */
    public $refills = [];
    /** @var array<int,array<string,mixed>> */
    public $sips = [
        21 => ['id' => 21, 'id_user' => 7, 'name' => 'alice', 'callerid' => '15550001', 'cid_number' => '15550001', 'idUserusername' => 'alice',
            'webrtc' => 'no', 'allow' => 'g729,alaw', 'record_call' => 0],
        22 => ['id' => 22, 'id_user' => 7, 'name' => 'alice2', 'callerid' => '15550002', 'cid_number' => '15550002', 'idUserusername' => 'alice',
            'webrtc' => 'no', 'allow' => 'g729,alaw', 'record_call' => 0],
        23 => ['id' => 23, 'id_user' => 8, 'name' => '100234', 'callerid' => '100234', 'cid_number' => '100234', 'idUserusername' => '100234',
            'webrtc' => 'no', 'allow' => 'g729', 'record_call' => 0],
    ];
    /** @var array<int,array<string,mixed>> */
    public $plans = [1 => ['id' => 1, 'name' => 'Standard'], 2 => ['id' => 2, 'name' => 'Premium']];
    /** @var array<int,array<string,mixed>> call records (pkg_cdr) */
    public $calls = [];
    /** @var array<int,array<string,mixed>> calls in progress (pkg_call_online) */
    public $liveCalls = [];
    /** MagnusBilling setting "API allow multiple user/email" (default 0). */
    public $apiAllowSameEmail = false;
    /** @var bool user updates fail (MagnusBilling refuses the save) */
    public $failMagnusUpdate = false;
    /** @var \PDO|null a MagnusBilling-like database kept in step with saves and refills, as the real API does */
    public $mirror = null;
    /** @var callable|null called with (user id, offer id) when a user's Offer is changed */
    public $onOfferChange = null;

    /** Chats the bot has never talked to (setMyCommands for them fails). */
    public $unknownChats = [];

    /** Telegram chats that blocked the bot. */
    public $blockedChats = [];

    /** Permissions of the API key, like pkg_api.action. */
    public $apiActions = 'cru';
    /** @var array<string,array<string,mixed>> */
    public $invoices = [];
    /** @var array<int,array<string,mixed>> */
    public $telegram = [];
    /** @var array<int,array<string,mixed>> */
    public $magnusCalls = [];

    /** Requests MagnusBilling's SqlInject filter would have flagged (3 = server IP banned). */
    public $sqlInjectStrikes = 0;

    public $magnusDown = false;
    public $oxapayDown = false;
    /** MagnusBilling refuses password changes (e.g. an admin account). */
    public $refusePassword = false;

    /** Simulates a refill that is saved by MagnusBilling but whose reply is lost. */
    public $loseNextRefillReply = false;
    /** Simulates a refill request that times out before MagnusBilling saved anything. */
    public $timeoutBeforeRefill = false;
    /** Simulates a SIP update that is saved but whose reply is lost. */
    public $loseNextSipReply = false;
    /** MagnusBilling answers "success" to a SIP save but keeps the WebRTC setting as it was. */
    public $ignoreWebrtc = false;

    private $nextTrack = 100000;

    public function __invoke(string $method, string $url, array $headers, ?string $body): array
    {
        if (strpos($url, self::MAGNUS_URL) === 0) {
            return $this->magnus($url, $headers, (string) $body);
        }
        if (strpos($url, 'https://api.oxapay.test/v1/') === 0) {
            return $this->oxapay($method, substr($url, strlen('https://api.oxapay.test/v1/')), $headers, $body);
        }
        if (strpos($url, 'https://api.telegram.org/bot') === 0) {
            $methodName = substr($url, strrpos($url, '/') + 1);
            $params = json_decode((string) $body, true);
            if ($methodName === 'setMyCommands' && in_array((string) ($params['scope']['chat_id'] ?? ''), $this->unknownChats, true)) {
                return ['status' => 400, 'body' => json_encode(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'])];
            }
            if (in_array($methodName, ['sendMessage', 'sendDocument', 'sendAudio'], true) && in_array((string) ($params['chat_id'] ?? ''), $this->blockedChats, true)) {
                return ['status' => 403, 'body' => json_encode(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'])];
            }
            if (in_array($methodName, ['sendMessage', 'sendDocument', 'sendAudio'], true) && in_array((string) ($params['chat_id'] ?? ''), $this->unknownChats, true)) {
                return ['status' => 400, 'body' => json_encode(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'])];
            }
            // Uploaded files: note their size and first bytes (temporary files are deleted after sending).
            foreach ((array) $params as $key => $value) {
                if (is_array($value) && isset($value['file'])) {
                    $params[$key]['size'] = (int) @filesize((string) $value['file']);
                    $params[$key]['head'] = (string) @file_get_contents((string) $value['file'], false, null, 0, 4);
                }
            }
            $this->telegram[] = ['method' => $methodName, 'params' => $params];
            return ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => $methodName === 'getMe' ? ['username' => 'test_bot'] : true])];
        }
        throw new RuntimeException('Unexpected request to ' . $url);
    }

    public function oxapayStatus(string $trackId, string $status): void
    {
        $this->invoices[$trackId]['status'] = $status;
    }

    /** Builds a signed OxaPay webhook body for an invoice. */
    public function webhook(string $trackId, string $status, string $key = self::OXAPAY_KEY): array
    {
        $invoice = $this->invoices[$trackId];
        $body = json_encode([
            'track_id' => $trackId,
            'status' => $status,
            'type' => 'invoice',
            'amount' => $invoice['amount'],
            'currency' => $invoice['currency'],
            'order_id' => $invoice['order_id'],
            'date' => time(),
        ]);

        return [$body, hash_hmac('sha512', $body, $key)];
    }

    private static function header(array $headers, string $name): ?string
    {
        foreach ($headers as $line) {
            [$key, $value] = array_map('trim', explode(':', $line, 2));
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    private function magnus(string $url, array $headers, string $body): array
    {
        if ($this->magnusDown) {
            throw new RuntimeException('Request to magnus.test failed: Connection refused');
        }

        // --- Same check as MagnusBilling's ApiAccess::checkAuthentication()
        parse_str($body, $post);
        if (self::header($headers, 'Key') !== self::MAGNUS_KEY) {
            return ['status' => 200, 'body' => 'invalid API access'];
        }
        $sign = hash_hmac('sha512', http_build_query($post, '', '&'), self::MAGNUS_SECRET);
        if (self::header($headers, 'Sign') !== $sign) {
            return ['status' => 200, 'body' => 'invalid API access'];
        }
        if (empty($post['nonce'])) {
            return ['status' => 200, 'body' => 'missing nonce'];
        }
        $path = substr($url, strlen(self::MAGNUS_URL));
        if ($path !== '/index.php/' . $post['module'] . '/' . $post['action']) {
            return ['status' => 404, 'body' => 'route mismatch'];
        }
        $this->magnusCalls[] = $post;

        // --- Same idea as MagnusBilling's SqlInject::sanitize(): flag and, after 3 hits, ban the caller.
        if ($this->sqlInjectStrikes > 2) {
            return ['status' => 200, 'body' => 'banned'];
        }
        $blocked = ['update ', 'select ', ' set ', ' table ', 'schema', 'concat', 'create ', 'print', 'echo ', 'while',
            'eval', 'assert', 'unlink', 'mkdir', 'copy', 'rename', 'prepare', 'alert', 'src=', '<img', 'console'];
        $scan = [];
        array_walk_recursive($post, function ($value) use (&$scan) { $scan[] = (string) $value; });
        if (isset($post['filter'])) {
            $decoded = json_decode((string) $post['filter'], true);
            array_walk_recursive($decoded, function ($value) use (&$scan) { $scan[] = (string) $value; });
        }
        foreach ($scan as $value) {
            foreach ($blocked as $word) {
                if (strpos(strtolower($value), $word) !== false || strlen($value) > 1000) {
                    $this->sqlInjectStrikes++;
                    return self::json(['rows' => [], 'count' => 0, 'success' => false, 'errors' => 'Invalid request parameters.']);
                }
            }
        }

        $filters = isset($post['filter']) ? json_decode((string) $post['filter'], true) : [];

        $needed = $post['action'] === 'read' ? 'r' : ((string) ($post['id'] ?? '0') === '0' ? 'c' : 'u');
        if (strpos($this->apiActions, $needed) === false) {
            return ['status' => 200, 'body' => 'invalid API action'];
        }

        if ($post['module'] === 'call' && $post['action'] === 'read') {
            $rows = array_values(array_filter($this->calls, static function ($call) use ($filters) {
                foreach ((array) $filters as $f) {
                    if ($f['field'] === 'id_user' && (int) $call['id_user'] !== (int) $f['value']) {
                        return false;
                    }
                }
                return true;
            }));
            return self::json(['rows' => array_slice(array_reverse($rows), 0, (int) $post['limit']), 'count' => count($rows)]);
        }

        if ($post['module'] === 'callOnLine' && $post['action'] === 'read') {
            return self::json(['rows' => $this->liveCalls, 'count' => count($this->liveCalls)]);
        }

        if ($post['module'] === 'user' && $post['action'] === 'save' && empty($post['createUser']) && (int) $post['id'] > 0) {
            $id = (int) $post['id'];
            if ($this->failMagnusUpdate) {
                return self::json(['success' => false, 'errors' => 'Database is busy']);
            }
            foreach (['active', 'id_plan', 'id_offer'] as $field) {
                if (isset($post[$field])) {
                    $this->users[$id][$field] = (int) $post[$field];
                    if ($this->mirror !== null && $field === 'active') {
                        $this->mirror->prepare('UPDATE pkg_user SET active = ? WHERE id = ?')->execute([(int) $post[$field], $id]);
                    }
                }
            }
            if (isset($post['mix_monitor_format'])) {
                $this->users[$id]['mix_monitor_format'] = (string) $post['mix_monitor_format'];
            }
            if (isset($post['password'])) {
                if ($this->refusePassword) {
                    return self::json(['success' => false, 'errors' => 'You are not allowed to edit this field']);
                }
                $this->users[$id]['password'] = (string) $post['password'];
            }
            if (isset($post['id_offer']) && $this->onOfferChange !== null) {
                ($this->onOfferChange)($id, (int) $post['id_offer']); // like MagnusBilling's UserController
            }
            return self::json(['success' => true, 'rows' => [$this->users[$id]], 'msg' => 'Operation was successful.']);
        }

        if ($post['module'] === 'plan' && $post['action'] === 'read') {
            return self::json(['rows' => array_values($this->plans), 'count' => count($this->plans)]);
        }

        if ($post['module'] === 'user' && $post['action'] === 'save' && !empty($post['createUser'])) {
            // Same checks as MagnusBilling's ApiAccess::createUser().
            if (!$this->apiAllowSameEmail) {
                foreach ($this->users as $user) {
                    if ((string) ($user['email'] ?? '') === (string) $post['email']) {
                        return self::json(['success' => false, 'errors' => 'This email already in use']);
                    }
                }
            }
            $username = isset($post['username']) ? (string) $post['username'] : (string) (70000 + count($this->users));
            foreach ($this->users as $user) {
                if (strcasecmp((string) $user['username'], $username) === 0) {
                    return self::json(['success' => false, 'errors' => 'This username already in use']);
                }
            }
            $id = max(array_keys($this->users)) + 1;
            $password = isset($post['password']) ? (string) $post['password'] : 'Gen' . substr(md5((string) $id), 0, 7);
            $this->users[$id] = ['id' => $id, 'username' => $username, 'credit' => 0, 'email' => (string) $post['email'],
                'password' => $password, 'id_plan' => (int) ($post['id_plan'] ?? 1)];
            $sipId = max(array_keys($this->sips)) + 1;
            $this->sips[$sipId] = ['id' => $sipId, 'id_user' => $id, 'name' => $username, 'callerid' => $username,
                'cid_number' => $username, 'idUserusername' => $username, 'secret' => $password, 'webrtc' => 'no', 'allow' => 'g729,alaw,ulaw', 'record_call' => 0];
            return self::json(['success' => true, 'data' => $this->users[$id]]);
        }

        if ($post['module'] === 'sip' && $post['action'] === 'read') {
            $rows = array_values(array_filter($this->sips, static function ($sip) use ($filters) {
                foreach ((array) $filters as $f) {
                    if ($f['field'] === 'name' && strcasecmp((string) $sip['name'], (string) $f['value']) !== 0) {
                        return false;
                    }
                    if ($f['field'] === 'id_user' && $f['type'] === 'numeric' && (int) $sip['id_user'] !== (int) $f['value']) {
                        return false;
                    }
                }
                return true;
            }));
            return self::json(['rows' => $rows, 'count' => count($rows)]);
        }

        if ($post['module'] === 'sip' && $post['action'] === 'save' && (int) $post['id'] > 0) {
            if (!isset($this->sips[(int) $post['id']])) {
                return self::json(['success' => false, 'msg' => 'Record not found.']);
            }
            // SipController::beforeSave copies callerid to cid_number.
            if (isset($post['callerid'])) {
                $this->sips[(int) $post['id']]['callerid'] = $post['callerid'];
                $this->sips[(int) $post['id']]['cid_number'] = $post['callerid'];
            }
            if (isset($post['secret'])) {
                $this->sips[(int) $post['id']]['secret'] = $post['secret'];
            }
            // Only MagnusBilling 8 has the webrtc column; older versions ignore unknown fields.
            if (isset($post['webrtc']) && array_key_exists('webrtc', $this->sips[(int) $post['id']]) && !$this->ignoreWebrtc) {
                $this->sips[(int) $post['id']]['webrtc'] = $post['webrtc'];
            }
            if (isset($post['allow'])) {
                $this->sips[(int) $post['id']]['allow'] = $post['allow'];
            }
            if (isset($post['record_call'])) {
                $this->sips[(int) $post['id']]['record_call'] = (int) $post['record_call'];
            }
            if ($this->loseNextSipReply) {
                $this->loseNextSipReply = false;
                throw new RuntimeException('Request to magnus.test failed: Operation timed out after 120000 milliseconds with 0 bytes received');
            }
            return self::json(['success' => true, 'rows' => [$this->sips[(int) $post['id']]], 'msg' => 'Operation was successful.']);
        }

        if ($post['module'] === 'user' && $post['action'] === 'read') {
            $rows = array_values(array_filter($this->users, static function ($user) use ($filters) {
                foreach ((array) $filters as $f) {
                    if ($f['field'] === 'username' && $f['comparison'] === 'eq' && strcasecmp((string) $user['username'], (string) $f['value']) !== 0) {
                        return false;
                    }
                }
                return true;
            }));
            return self::json(['rows' => array_slice($rows, 0, (int) $post['limit']), 'count' => count($rows)]);
        }

        if ($post['module'] === 'refill' && $post['action'] === 'read') {
            $rows = array_values(array_filter($this->refills, static function ($refill) use ($filters) {
                foreach ((array) $filters as $f) {
                    if ($f['field'] === 'description' && $f['comparison'] === 'ct' && stripos($refill['description'], (string) $f['value']) === false) {
                        return false;
                    }
                }
                return true;
            }));
            return self::json(['rows' => $rows, 'count' => count($rows)]);
        }

        if ($post['module'] === 'refill' && $post['action'] === 'save' && (string) $post['id'] === '0') {
            if ($this->timeoutBeforeRefill) {
                $this->timeoutBeforeRefill = false;
                throw new RuntimeException('Request to magnus.test failed: Operation timed out after 120000 milliseconds with 0 bytes received');
            }
            $userId = (int) $post['id_user'];
            if (!isset($this->users[$userId])) {
                return self::json(['success' => false, 'rows' => [], 'errors' => 'id_user invalid']);
            }
            $old = $this->users[$userId]['credit'];
            $this->users[$userId]['credit'] = round($old + (float) $post['credit'], 4);
            if ($this->mirror !== null) {
                $this->mirror->prepare('UPDATE pkg_user SET credit = ? WHERE id = ?')->execute([$this->users[$userId]['credit'], $userId]);
            }
            $refill = [
                'id' => count($this->refills) + 1,
                'id_user' => $userId,
                'credit' => (float) $post['credit'],
                'description' => $post['description'] . ', Old credit ' . round($old, 2),
                'payment' => (int) $post['payment'],
            ];
            $this->refills[] = $refill;
            if ($this->loseNextRefillReply) {
                $this->loseNextRefillReply = false;
                throw new RuntimeException('Request to magnus.test failed: Operation timed out');
            }
            return self::json(['success' => true, 'rows' => [$refill], 'msg' => 'Operation was successful.']);
        }

        return self::json(['success' => false, 'errors' => 'unsupported in fake']);
    }

    private function oxapay(string $method, string $path, array $headers, ?string $body): array
    {
        if ($this->oxapayDown) {
            return ['status' => 503, 'body' => json_encode(['status' => 503, 'message' => 'Service unavailable', 'error' => ['message' => 'maintenance']])];
        }
        if (self::header($headers, 'merchant_api_key') !== self::OXAPAY_KEY) {
            return ['status' => 401, 'body' => json_encode(['status' => 401, 'message' => 'Invalid merchant API key', 'error' => []])];
        }

        if ($method === 'POST' && $path === 'payment/invoice') {
            $data = json_decode((string) $body, true);
            foreach (['amount', 'currency', 'callback_url', 'return_url', 'order_id'] as $required) {
                if (!isset($data[$required])) {
                    return ['status' => 400, 'body' => json_encode(['status' => 400, 'message' => "missing {$required}"])];
                }
            }
            $track = (string) $this->nextTrack++;
            $this->invoices[$track] = $data + ['status' => 'Waiting', 'track_id' => $track];
            return self::json(['data' => [
                'track_id' => $track,
                'payment_url' => 'https://pay.oxapay.com/123/' . $track,
                'expired_at' => time() + 3600,
                'date' => time(),
            ], 'message' => 'Operation completed successfully!', 'error' => new stdClass(), 'status' => 200, 'version' => '1.0.0']);
        }

        if ($method === 'GET' && $path === 'payment/accepted-currencies') {
            return self::json(['data' => ['list' => ['USDT', 'BTC', 'ETH']], 'status' => 200]);
        }

        if ($method === 'GET' && strpos($path, 'payment/') === 0) {
            $track = substr($path, 8);
            if (!isset($this->invoices[$track])) {
                return ['status' => 404, 'body' => json_encode(['status' => 404, 'message' => 'Not found'])];
            }
            $invoice = $this->invoices[$track];
            return self::json(['data' => [
                'track_id' => $track,
                'type' => 'invoice',
                'amount' => $invoice['amount'],
                'currency' => $invoice['currency'],
                'status' => strtolower($invoice['status']),
                'order_id' => $invoice['order_id'],
            ], 'message' => 'ok', 'status' => 200]);
        }

        return ['status' => 404, 'body' => json_encode(['status' => 404, 'message' => 'Not found'])];
    }

    private static function json(array $data): array
    {
        return ['status' => 200, 'body' => json_encode($data)];
    }
}
