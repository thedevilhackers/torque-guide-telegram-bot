<?php

declare(strict_types=1);

namespace Gateway;

/**
 * MagnusBilling admin operations used by the Telegram admin commands:
 * look up SIP accounts, change their caller ID, turn WebRTC on or off, add or remove credit, and credit an order by hand.
 * Every change is written to the gateway log with the admin who made it.
 */
final class AdminTools
{
    /** @var App */
    private $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    /**
     * Finds SIP accounts by SIP username, or all SIP accounts of a MagnusBilling username.
     *
     * @return array<int,array<string,mixed>>
     */
    public function findSipAccounts(string $query): array
    {
        $query = $this->app->payments()->normalizeUsername($query);
        $magnus = $this->app->magnus();

        try {
            $sip = $magnus->findSip($query);
            if ($sip !== null) {
                return [$sip];
            }
            $user = $magnus->findUser($query);

            return $user !== null && isset($user['id']) ? $magnus->sipAccountsForUser((int) $user['id']) : [];
        } catch (\Throwable $e) {
            throw $this->billingError($e);
        }
    }

    /**
     * Caller ID as MagnusBilling stores it: digits, optionally starting with +.
     */
    public function normalizeCallerId(string $raw): string
    {
        $callerId = (string) preg_replace('/[\s().\-]/', '', $raw);
        if (!preg_match('/^\+?\d{3,20}$/', $callerId)) {
            throw new UserError('invalid_callerid', 'Caller ID must be 3 to 20 digits, optionally starting with +.');
        }

        return $callerId;
    }

    /**
     * @param array<string,mixed> $sip
     * @return array{sip:array<string,mixed>, slow:bool} the SIP account after the change
     */
    public function setCallerId(array $sip, string $callerId, string $actor, string $logMessage = 'Admin changed caller ID'): array
    {
        $callerId = $this->normalizeCallerId($callerId);
        $magnus = $this->app->magnus();
        $slow = false;

        try {
            $magnus->updateRecord('sip', (int) $sip['id'], ['callerid' => $callerId]);
        } catch (\Throwable $e) {
            // The reply may be lost or late although the change was saved: check before reporting an error.
            $check = null;
            try {
                $check = $magnus->findSip((string) $sip['name']);
            } catch (\Throwable $ignored) {
            }
            if ($check === null || (string) ($check['callerid'] ?? '') !== $callerId) {
                throw $this->billingError($e);
            }
            $slow = true;
        }

        try {
            $updated = $magnus->findSip((string) $sip['name']) ?? array_merge($sip, ['callerid' => $callerId]);
        } catch (\Throwable $e) {
            $updated = array_merge($sip, ['callerid' => $callerId]);
        }
        $this->app->log('info', $logMessage, [
            'sip' => $sip['name'], 'old' => $sip['callerid'] ?? null, 'new' => $callerId, 'admin' => $actor, 'slow_reply' => $slow,
        ]);

        return ['sip' => $updated, 'slow' => $slow];
    }

    /**
     * A customer changes the caller ID of one of their own SIP lines (panel or bot). Only when an admin allowed it
     * for the account; at most 10 changes an hour; the admins are told in Telegram.
     *
     * @param array<string,mixed> $user MagnusBilling user (id, username)
     * @param string $line the SIP line's id or name
     * @param string $via  "panel" or "bot"
     * @return array{sip:array<string,mixed>, old:string, slow:bool}
     */
    public function customerSetCallerId(array $user, string $line, string $callerId, string $via): array
    {
        $username = (string) $user['username'];
        if (!$this->app->customers()->callerIdAccess($username)) {
            throw new UserError('not_allowed', 'Changing the caller ID is not turned on for your account. Ask support if you need it.', 403);
        }
        $callerId = $this->normalizeCallerId($callerId);
        $sip = null;
        foreach ($this->app->magnus()->sipAccountsForUser((int) $user['id']) as $row) {
            if ((string) ($row['id'] ?? '') === $line || strcasecmp((string) ($row['name'] ?? ''), $line) === 0) {
                $sip = $row;
                break;
            }
        }
        if ($sip === null || $line === '') {
            throw new UserError('not_found', 'That SIP line is not on your account.', 404);
        }
        $old = (string) ($sip['callerid'] ?? '');
        if ($old === $callerId) {
            throw new UserError('same_callerid', 'That is already the caller ID of ' . $sip['name'] . '.');
        }
        if (!$this->app->db()->rateLimit('cid_change:' . strtolower($username), 10, 3600)) {
            throw new UserError('rate_limited', 'You changed the caller ID several times. Please wait an hour and try again.', 429);
        }
        $result = $this->setCallerId($sip, $callerId, 'customer (' . $via . ')', 'Customer changed caller ID');
        if ($this->app->telegramEnabled()) {
            $html = '📞 Customer <code>' . Web::e($username) . '</code> changed the caller ID of SIP <code>' . Web::e((string) $sip['name'])
                . '</code> in the ' . ($via === 'bot' ? 'bot' : 'panel') . ': <code>' . Web::e($old !== '' ? $old : '-') . '</code> → <code>' . Web::e($callerId) . '</code>';
            foreach ((array) $this->app->config['telegram']['admin_chat_ids'] as $chat) {
                try {
                    $this->app->bot()->sendTo((string) $chat, $html);
                } catch (\Throwable $e) {
                }
            }
        }

        return ['sip' => $result['sip'], 'old' => $old, 'slow' => $result['slow']];
    }

    /** Codecs a browser can use with MagnusBilling's Webphone ("all" includes them). */
    private const BROWSER_CODECS = ['opus', 'alaw', 'ulaw', 'g722', 'all'];

    public const WEBRTC_UNSUPPORTED = 'This MagnusBilling has no WebRTC setting on SIP accounts. It comes with MagnusBilling 8 (SIP Users → WebRTC).';

    /**
     * The WebRTC (browser calling) setting of a SIP account, or null when this MagnusBilling has none.
     *
     * @param array<string,mixed> $sip
     */
    public static function webrtcOn(array $sip): ?bool
    {
        if (!array_key_exists('webrtc', $sip)) {
            return null;
        }

        return strtolower(trim((string) $sip['webrtc'])) === 'yes';
    }

    /**
     * The codec list with alaw and ulaw added when none of the codecs works in a browser (e.g. only g729),
     * or null when it needs no change. An empty list means MagnusBilling's default codecs: left alone.
     */
    public static function browserCodecs(string $allow): ?string
    {
        $codecs = array_values(array_unique(array_filter(array_map('trim', explode(',', strtolower($allow))), 'strlen')));
        if ($codecs === [] || array_intersect($codecs, self::BROWSER_CODECS) !== []) {
            return null;
        }

        return implode(',', array_merge($codecs, ['alaw', 'ulaw']));
    }

    /**
     * Turns WebRTC on or off for a SIP account (MagnusBilling 8 then rewrites its Asterisk settings). Turning it on
     * also adds alaw/ulaw when the account has no codec a browser can use.
     *
     * @param array<string,mixed> $sip
     * @return array{sip:array<string,mixed>, codecs:?string, slow:bool} codecs: the new codec list, if it changed
     */
    public function setWebrtc(array $sip, bool $on, string $actor): array
    {
        if (self::webrtcOn($sip) === null) {
            throw new UserError('webrtc_unsupported', self::WEBRTC_UNSUPPORTED);
        }
        $fields = ['webrtc' => $on ? 'yes' : 'no'];
        $codecs = $on ? self::browserCodecs((string) ($sip['allow'] ?? '')) : null;
        if ($codecs !== null) {
            $fields['allow'] = $codecs;
        }
        $magnus = $this->app->magnus();
        $slow = false;

        try {
            $magnus->updateRecord('sip', (int) $sip['id'], $fields);
        } catch (\Throwable $e) {
            // The reply may be lost or late although the change was saved: check before reporting an error.
            $check = null;
            try {
                $check = $magnus->findSip((string) $sip['name']);
            } catch (\Throwable $ignored) {
            }
            if ($check === null || self::webrtcOn($check) !== $on) {
                throw $this->billingError($e);
            }
            $slow = true;
        }

        try {
            $updated = $magnus->findSip((string) $sip['name']);
        } catch (\Throwable $e) {
            $updated = null;
        }
        if ($updated !== null && self::webrtcOn($updated) !== $on) {
            throw new UserError('webrtc_not_saved', 'MagnusBilling did not save the WebRTC setting of SIP ' . $sip['name']
                . '. Check it in MagnusBilling → SIP Users.', 502);
        }
        $this->app->log('info', 'Admin turned WebRTC ' . ($on ? 'on' : 'off'), [
            'sip' => $sip['name'], 'codecs' => $codecs, 'admin' => $actor, 'slow_reply' => $slow,
        ]);

        return ['sip' => $updated ?? array_merge($sip, $fields), 'codecs' => $codecs, 'slow' => $slow];
    }

    /**
     * How many of a customer's SIP lines record their calls (MagnusBilling: SIP Users → Record call),
     * or null when there are no lines or MagnusBilling does not show the setting.
     *
     * @param array<int,array<string,mixed>> $sips
     * @return array{on:int, total:int}|null
     */
    public static function recordingState(array $sips): ?array
    {
        if ($sips === [] || !array_key_exists('record_call', $sips[0])) {
            return null;
        }
        $on = 0;
        foreach ($sips as $sip) {
            $on += (int) ($sip['record_call'] ?? 0) === 1 ? 1 : 0;
        }

        return ['on' => $on, 'total' => count($sips)];
    }

    /**
     * Turns call recording on or off for every SIP line of a customer. Turning it on also switches the customer's
     * recording format from GSM to WAV when $wav is true (no MP3 converter on the server), so the files play on phones.
     *
     * @param array<string,mixed> $user MagnusBilling user row
     * @return array{lines:int, changed:int, format:?string, format_failed:bool}
     *         format: the new recording format, if it was changed
     */
    public function setRecording(array $user, bool $on, bool $wav, string $actor): array
    {
        $magnus = $this->app->magnus();
        $value = $on ? 1 : 0;
        try {
            $sips = $magnus->sipAccountsForUser((int) $user['id']);
        } catch (\Throwable $e) {
            throw $this->billingError($e);
        }
        if (self::recordingState($sips) === null) {
            throw new UserError('recording_unsupported', $sips === []
                ? 'Account ' . $user['username'] . ' has no SIP lines.'
                : 'MagnusBilling does not show the recording setting of SIP lines (SIP Users → Record call).');
        }
        $changed = 0;
        foreach ($sips as $sip) {
            if ((int) ($sip['record_call'] ?? 0) === $value) {
                continue;
            }
            try {
                $magnus->updateRecord('sip', (int) $sip['id'], ['record_call' => $value]);
            } catch (\Throwable $e) {
                // A lost reply is checked below.
                $this->app->log('warning', 'Recording change: MagnusBilling reply', ['sip' => $sip['name'] ?? '', 'error' => $e->getMessage()]);
                if (stripos($e->getMessage(), 'invalid API action') !== false) {
                    throw $this->billingError($e);
                }
            }
            $changed++;
        }
        try {
            $after = self::recordingState($magnus->sipAccountsForUser((int) $user['id']));
        } catch (\Throwable $e) {
            throw $this->billingError($e);
        }
        if ($after === null || $after['on'] !== ($on ? $after['total'] : 0)) {
            throw new UserError('recording_not_saved', 'MagnusBilling did not save the recording setting of every SIP line of '
                . $user['username'] . ' (' . ($after['on'] ?? 0) . ' of ' . ($after['total'] ?? count($sips)) . ' record now). Check them in MagnusBilling → SIP Users.', 502);
        }

        $format = null;
        $formatFailed = false;
        $current = strtolower(trim((string) ($user['mix_monitor_format'] ?? '')));
        if ($on && $wav && array_key_exists('mix_monitor_format', $user) && in_array($current, ['', 'gsm', 'wav49'], true)) {
            try {
                $magnus->updateRecord('user', (int) $user['id'], ['mix_monitor_format' => 'wav']);
                $check = $magnus->findUser((string) $user['username']);
                if ($check !== null && strtolower((string) ($check['mix_monitor_format'] ?? '')) === 'wav') {
                    $format = 'wav';
                } else {
                    $formatFailed = true;
                }
            } catch (\Throwable $e) {
                $formatFailed = true;
                $this->app->log('warning', 'Recording format not changed', ['user' => $user['username'], 'error' => $e->getMessage()]);
            }
        }
        $this->app->log('info', 'Admin turned call recording ' . ($on ? 'on' : 'off'), [
            'user' => $user['username'], 'lines' => $after['total'], 'changed' => $changed, 'format' => $format, 'admin' => $actor,
        ]);

        return ['lines' => $after['total'], 'changed' => $changed, 'format' => $format, 'format_failed' => $formatFailed];
    }

    /**
     * @return string signed amount with up to 4 decimals, e.g. "25" or "-3.5"
     */
    public function parseCreditAmount(string $raw): string
    {
        $text = str_replace(',', '.', trim($raw));
        if (!preg_match('/^[+-]?\d{1,7}(\.\d{1,4})?$/', $text) || (float) $text == 0.0) {
            throw new UserError('invalid_amount', 'Enter a non-zero amount such as 25, 2.50 or -10.');
        }

        return Payments::formatCredit((float) $text);
    }

    /**
     * Adds (positive) or removes (negative) credit through a MagnusBilling refill.
     *
     * @param array<string,mixed> $user MagnusBilling user row
     * @return array{user:array<string,mixed>, slow:bool} the user row after the change (with the new credit)
     */
    public function adjustCredit(array $user, string $amount, string $note, string $actor, string $via = 'Telegram admin'): array
    {
        $amount = $this->parseCreditAmount($amount);
        $note = trim((string) preg_replace('/[^\p{L}\p{N} .,:#_\-\/]/u', '', $note));
        // A unique reference lets us find this refill again if MagnusBilling answers late.
        $ref = 'adm-' . bin2hex(random_bytes(4));
        $description = substr($via . ' ' . $actor . ': ' . ($note !== '' ? $note : 'manual credit'), 0, 180) . ' #' . $ref;
        if (!MagnusBilling::isSafeValue($description)) {
            $description = 'Manual credit via ' . $via . ' #' . $ref;
        }
        $magnus = $this->app->magnus();
        $slow = false;

        try {
            $refill = $magnus->addCredit((int) $user['id'], $amount, $description);
        } catch (\Throwable $e) {
            // MagnusBilling saves the refill and balance, then emails the customer before replying.
            // A slow mail server makes the reply time out although the change is done: check first.
            $refill = null;
            try {
                $refill = $magnus->findRefillContaining($ref);
            } catch (\Throwable $ignored) {
            }
            if ($refill === null) {
                $this->app->log('error', 'Admin credit change not confirmed', ['user' => $user['username'], 'amount' => $amount, 'ref' => $ref, 'error' => $e->getMessage()]);
                throw new UserError(
                    'not_confirmed',
                    'MagnusBilling did not confirm the change (' . $e->getMessage() . '). Check the balance with 👤 Account before trying again, so it is not applied twice.',
                    504
                );
            }
            $slow = true;
        }

        try {
            $after = $magnus->findUser((string) $user['username']) ?? $user;
        } catch (\Throwable $e) {
            $after = $user;
        }
        $this->app->log('info', 'Admin adjusted credit', [
            'user' => $user['username'], 'amount' => $amount, 'note' => $note, 'admin' => $actor,
            'refill' => $refill['id'] ?? null, 'ref' => $ref, 'balance' => $after['credit'] ?? null, 'slow_reply' => $slow,
        ]);

        return ['user' => $after, 'slow' => $slow];
    }

    /**
     * Username rules of MagnusBilling: 4-20 characters, starts with a letter or digit, no spaces.
     */
    public function normalizeNewUsername(string $raw): string
    {
        $username = trim($raw);
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.\-]{3,19}$/', $username) || !MagnusBilling::isSafeValue($username)) {
            throw new UserError('invalid_username', 'Use 4 to 20 letters, digits, dot, dash or underscore, starting with a letter or digit.');
        }

        return $username;
    }

    public function normalizeNewPassword(string $raw): string
    {
        $password = trim($raw);
        if (!preg_match('/^[^\s\'"]{6,30}$/', $password) || !MagnusBilling::isSafeValue($password)) {
            throw new UserError('invalid_password', 'Use 6 to 30 characters without spaces or quotes.');
        }
        if (in_array($password, ['123456', '12345678', '012345'], true)) {
            throw new UserError('invalid_password', 'That password is too simple.');
        }

        return $password;
    }

    /**
     * Gives a customer a new password for the customer panel (web login). Their SIP password does not change.
     *
     * @param string|null $password null for a new random one
     * @return string the new password
     */
    public function resetPanelPassword(array $user, ?string $password, string $actor): string
    {
        $new = $password === null ? self::randomPassword() : $this->normalizeNewPassword($password);
        if (strcasecmp($new, (string) $user['username']) === 0) {
            throw new UserError('invalid_password', 'The password cannot be the same as the username.');
        }
        try {
            $this->app->magnus()->updateRecord('user', (int) $user['id'], ['password' => $new]);
        } catch (\Throwable $e) {
            throw $this->billingError($e);
        }
        $this->app->log('info', 'Panel password reset', ['user' => (string) $user['username'], 'by' => $actor]); // never the password

        return $new;
    }

    /** 12 characters that are easy to read and type (no 0/O, 1/l/I). */
    public static function randomPassword(int $length = 12): string
    {
        $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz';
        $digits = '23456789';
        $all = $letters . $digits;
        do {
            $password = '';
            for ($i = 0; $i < $length; $i++) {
                $password .= $all[random_int(0, strlen($all) - 1)];
            }
        } while (!preg_match('/\d/', $password) || !preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password));

        return $password;
    }

    public function normalizeEmail(string $raw): string
    {
        $email = trim($raw);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100 || !MagnusBilling::isSafeValue($email)) {
            throw new UserError('invalid_email', 'That does not look like an email address.');
        }

        return $email;
    }

    /**
     * Creates a MagnusBilling customer (with its SIP account).
     *
     * @return array{id:int, username:string, password:string}
     */
    public function createCustomer(?string $username, ?string $password, string $email, ?int $planId, string $actor): array
    {
        $fields = ['email' => $email];
        if ($username !== null) {
            $fields['username'] = $this->normalizeNewUsername($username);
        }
        if ($password !== null) {
            $fields['password'] = $this->normalizeNewPassword($password);
        }
        if ($planId !== null && $planId > 0) {
            $fields['id_plan'] = $planId;
        }

        try {
            $user = $this->app->magnus()->createUser($fields);
        } catch (\Throwable $e) {
            if (stripos($e->getMessage(), 'email already in use') !== false) {
                throw new UserError(
                    'email_in_use',
                    'MagnusBilling needs a different email: another account already uses ' . ($email === '' ? 'an empty email' : $email)
                    . '. Send the customer\'s own email, or allow it in MagnusBilling: Settings > Configuration > "API allow multiple user/email" = 1.',
                    409
                );
            }
            if (stripos($e->getMessage(), 'username already in use') !== false) {
                throw new UserError('username_in_use', 'That username already exists in MagnusBilling. Choose another one.', 409);
            }
            throw $this->billingError($e);
        }

        $created = [
            'id' => (int) ($user['id'] ?? 0),
            'username' => (string) ($user['username'] ?? ($fields['username'] ?? '')),
            'password' => (string) ($user['password'] ?? ($fields['password'] ?? '')),
        ];
        $this->app->log('info', 'Admin created a customer', ['user' => $created['username'], 'plan' => $planId, 'admin' => $actor]);

        return $created;
    }

    private function billingError(\Throwable $e): \Throwable
    {
        if ($e instanceof UserError) {
            return $e;
        }
        $this->app->log('error', 'Admin action failed', ['error' => $e->getMessage()]);
        if (stripos($e->getMessage(), 'invalid API action') !== false) {
            return new UserError('missing_permission', 'The MagnusBilling API key has no update permission yet. Run install.sh again to grant it.', 503);
        }

        return new UserError('billing_error', 'MagnusBilling: ' . $e->getMessage(), 502);
    }
}
