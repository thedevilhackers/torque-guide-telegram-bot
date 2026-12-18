<?php

declare(strict_types=1);

namespace Gateway;

/**
 * More bot features, kept apart from TelegramBot for readability:
 *
 * Customers: 🆘 support chat, 🏦 bank transfer with receipt, 🎟 promo codes, 📞 call history, low-balance alerts.
 * Admins:    support replies, bank transfer approval, block/unblock, new SIP password, WebRTC on/off, change plan,
 *            live calls, promo code management, daily report, view-only admins.
 */
trait BotExtras
{
    /** Admin buttons that view-only admins may use. */
    private static $viewerCommands = ['panel', 'recent', 'stats', 'order', 'account', 'find', 'findu', 'sip', 'live',
        'linked', 'calls', 'cust', 'banks', 'promos', 'settings', 'botprofile', 'fraud', 'ref', 'bundles', 'cdr', 'cdrf', 'cdrc'];

    // ------------------------------------------------------------ public hooks

    public function sendTo(string $chatId, string $html, array $extra = []): void
    {
        $this->say($chatId, $html, $extra);
    }

    /**
     * Sends to every admin and view-only admin.
     */
    public function broadcastAdmins(string $html, array $extra = []): void
    {
        $chats = array_unique(array_map('strval', array_merge(
            (array) $this->app->config['telegram']['admin_chat_ids'],
            (array) ($this->app->config['telegram']['viewer_chat_ids'] ?? [])
        )));
        foreach ($chats as $chat) {
            try {
                $this->say($chat, $html, $extra);
            } catch (\Throwable $e) {
                $this->app->log('warning', 'Admin message failed', ['chat' => $chat, 'error' => $e->getMessage()]);
            }
        }
    }

    public function lowBalanceAlert(string $chatId, string $username, float $credit): void
    {
        $this->say(
            $chatId,
            "⚠️ <b>Low balance</b>\nAccount <code>" . self::e($username) . '</code> has <b>' . self::e(number_format($credit, 2))
            . '</b> credit left. Tap an amount to top up now:',
            $this->quickTopupKeyboard($username)
        );
    }

    /**
     * One-tap top-up buttons: each one creates the payment straight away (callback qt:<amount>:<username>).
     *
     * @param string|null $again amount of the last payment, shown first as "same again"
     */
    private function quickTopupKeyboard(string $username, ?string $again = null): array
    {
        if (strlen($username) > 56 || !preg_match('/^[\x21-\x7e]+$/', $username)) {
            return [];
        }
        $pay = $this->app->config['payments'];
        $amounts = [];
        foreach ((array) $pay['presets'] as $preset) {
            $preset = (float) $preset;
            if ($preset >= (float) $pay['min_amount'] && $preset <= (float) $pay['max_amount']) {
                $amounts[] = $preset;
            }
        }
        $rows = [];
        if ($again !== null && (float) $again >= (float) $pay['min_amount'] && (float) $again <= (float) $pay['max_amount']) {
            $rows[] = [['text' => '⚡ ' . $this->payments()->money($again, true) . ' again', 'callback_data' => 'qt:' . self::amountKey($again) . ':' . $username]];
        }
        $row = [];
        foreach (array_slice($amounts, 0, 3) as $amount) {
            $row[] = ['text' => '💳 ' . $this->payments()->money($amount, true), 'callback_data' => 'qt:' . self::amountKey($amount) . ':' . $username];
        }
        if ($row !== []) {
            $rows[] = $row;
        }
        $rows[] = [['text' => 'Other amount', 'callback_data' => 'usr:' . $username]];

        return ['reply_markup' => ['inline_keyboard' => $rows]];
    }

    /** Short amount for callback data: 25, 12.5 */
    private static function amountKey($amount): string
    {
        return rtrim(rtrim(number_format((float) $amount, 2, '.', ''), '0'), '.');
    }

    /**
     * A one-tap top-up button was pressed.
     */
    private function quickTopup(string $chatId, string $data): void
    {
        $parts = explode(':', $data, 3);
        if (count($parts) !== 3 || !preg_match('/^\d{1,7}(\.\d{1,2})?$/', $parts[1])) {
            return;
        }
        if (!$this->app->db()->rateLimit('tg_quick:' . $chatId, 10, 600)) {
            $this->say($chatId, 'You have started several payments in a short time. Please wait a few minutes.');
            return;
        }
        $this->clearSession($chatId);
        $this->createPayment($chatId, $parts[2], $parts[1]);
    }

    public function dailyReport(): void
    {
        $payments = $this->payments();
        $db = $this->app->db();
        $todayStart = (int) strtotime('today');
        $yesterday = $payments->totalsBetween($todayStart - 86400, $todayStart);
        $today = $payments->totalsBetween($todayStart, time() + 1);
        $week = $payments->totalsSince(time() - 7 * 86400);
        $attention = (int) ($db->one(
            'SELECT COUNT(*) AS c FROM ' . $db->table('orders') . " WHERE status IN ('credit_failed', 'review', 'underpaid', 'crediting')"
        )['c'] ?? 0);
        $banks = (int) ($db->one('SELECT COUNT(*) AS c FROM ' . $db->table('manual_payments') . " WHERE status = 'waiting'")['c'] ?? 0);
        $low = $db->all('SELECT k, v FROM ' . $db->table('kv') . " WHERE k LIKE 'lowbal:%' ORDER BY updated_at DESC LIMIT 5");
        $counts = $this->app->customers()->counts();
        $health = [];
        foreach (['magnusbilling' => 'MagnusBilling', 'oxapay' => 'OxaPay'] as $key => $label) {
            $health[] = $label . ' ' . ($db->kvGet('health:' . $key . ':alerted') === '1' ? '🚨' : '✅');
        }

        $lines = [
            '📊 <b>Daily report</b> · ' . date('d M Y'),
            'Yesterday: <b>' . $yesterday['count'] . '</b> top-ups · <b>' . self::e($payments->money($yesterday['amount'])) . '</b>',
            'Today so far: ' . $today['count'] . ' · ' . self::e($payments->money($today['amount'])),
            'Last 7 days: ' . $week['count'] . ' · ' . self::e($payments->money($week['amount'])),
            'Linked customers: ' . $counts['linked'] . ' · bot users: ' . $counts['users'],
        ];
        if ($attention > 0) {
            $lines[] = '⚠️ Orders needing attention: <b>' . $attention . '</b> (open 📋 Recent orders)';
        }
        if ($banks > 0) {
            $lines[] = '🏦 Bank transfers waiting: <b>' . $banks . '</b>';
        }
        if ($low !== []) {
            $lines[] = '🪫 Low balance: ' . self::e(implode(', ', array_map(static function (array $row): string {
                return substr((string) $row['k'], 7) . ' (' . $row['v'] . ')';
            }, $low)));
        }
        $lines[] = 'Health: ' . implode(' · ', $health);
        $this->broadcastAdmins(implode("\n", $lines), ['reply_markup' => ['inline_keyboard' => [[['text' => '🛠 Admin panel', 'callback_data' => 'adm:panel']]]]]);
    }

    // ---------------------------------------------------------------- support

    private function startSupport(string $chatId): void
    {
        $this->setSession($chatId, 'support', []);
        $this->say($chatId, "🆘 <b>Support</b>\nWrite your message for our team. You can also send a photo or a file.", $this->cancelKeyboard());
    }

    /**
     * Customer message (text or media) for the support team.
     */
    private function forwardSupport(string $chatId, array $message): void
    {
        if (!$this->app->db()->rateLimit('support:' . $chatId, 6, 600)) {
            $this->say($chatId, 'You have sent several messages. Please wait a few minutes for our reply.');
            return;
        }
        $this->clearSession($chatId);
        $linked = $this->app->customers()->linkedUsername($chatId);
        // Saved in the conversation, so the team sees it in the panel's 💬 Inbox and the customer in the panel's 💬 Support.
        try {
            $support = $this->app->support();
            $kind = isset($message['photo']) ? 'Photo' : (isset($message['document']) ? 'File' : (isset($message['voice']) ? 'Voice message' : 'Attachment'));
            $body = isset($message['text']) ? (string) $message['text']
                : '📎 ' . $kind . ' (sent in Telegram)' . (isset($message['caption']) ? "\n" . (string) $message['caption'] : '');
            $support->add($support->keyForChat($chatId), 'in', $body, 'telegram', $this->actor);
        } catch (\Throwable $e) {
            $this->app->log('warning', 'Support message not saved', ['chat' => $chatId, 'error' => $e->getMessage()]);
        }
        $header = '🆘 <b>Support message</b> from ' . self::e($this->actor) . ($linked !== null ? ' · account <code>' . self::e($linked) . '</code>' : '');
        $buttons = ['reply_markup' => ['inline_keyboard' => [[['text' => '↩️ Reply', 'callback_data' => 'adm:reply:' . $chatId]]]]];
        foreach ((array) $this->app->config['telegram']['admin_chat_ids'] as $admin) {
            try {
                if (isset($message['text'])) {
                    $this->say((string) $admin, $header . "\n\n" . self::e((string) $message['text']), $buttons);
                } else {
                    $this->say((string) $admin, $header);
                    $this->tg()->call('copyMessage', ['chat_id' => $admin, 'from_chat_id' => $chatId, 'message_id' => $message['message_id']] + $buttons);
                }
            } catch (\Throwable $e) {
                $this->app->log('warning', 'Support forward failed', ['chat' => $admin, 'error' => $e->getMessage()]);
            }
        }
        $this->say($chatId, '✅ Sent to our team. We will reply here.');
    }

    // ---------------------------------------------------------- bank transfer

    private function bankEnabled(): bool
    {
        return trim((string) ($this->app->config['payments']['bank_instructions'] ?? '')) !== '';
    }

    private function startBank(string $chatId): void
    {
        if (!$this->bankEnabled()) {
            $this->say($chatId, 'Bank transfer is not available. Please pay with crypto.');
            return;
        }
        $session = $this->getSession($chatId);
        $username = (string) ($session['data']['username'] ?? ($this->app->customers()->linkedUsername($chatId) ?? ''));
        if ($username === '') {
            $this->startTopup($chatId, null, null);
            return;
        }
        $pay = $this->app->config['payments'];
        $this->setSession($chatId, 'bank_amount', ['username' => $username]);
        $this->say($chatId, '🏦 <b>Bank transfer</b> for <code>' . self::e($username) . "</code>\nHow much will you transfer? ("
            . self::e($this->payments()->money($pay['min_amount'])) . ' – ' . self::e($this->payments()->money($pay['max_amount'])) . ')', $this->cancelKeyboard());
    }

    private function bankAmount(string $chatId, array $data, string $text): void
    {
        $amount = $this->payments()->parseAmount($text);
        $reference = 'UC-' . strtoupper(bin2hex(random_bytes(3)));
        $this->setSession($chatId, 'bank_receipt', ['username' => $data['username'], 'amount' => $amount, 'reference' => $reference]);
        $this->say($chatId, implode("\n", [
            '🏦 <b>Transfer ' . self::e($this->payments()->money($amount)) . '</b>',
            self::e((string) $this->app->config['payments']['bank_instructions']),
            '',
            'Reference: <code>' . self::e($reference) . '</code>',
            'After paying, send a <b>photo or PDF of the receipt</b> here.',
        ]), $this->cancelKeyboard());
    }

    private function bankReceipt(string $chatId, array $data, array $message): void
    {
        if (!isset($message['photo']) && !isset($message['document'])) {
            $this->say($chatId, 'Please send a <b>photo or PDF</b> of the transfer receipt, or tap Cancel.', $this->cancelKeyboard());
            return;
        }
        $id = bin2hex(random_bytes(6));
        $this->app->db()->insert('manual_payments', [
            'id' => $id,
            'chat_id' => $chatId,
            'username' => (string) $data['username'],
            'amount' => (string) $data['amount'],
            'currency' => (string) $this->app->config['payments']['currency'],
            'reference' => (string) $data['reference'],
            'status' => 'waiting',
            'created_at' => time(),
        ]);
        $this->clearSession($chatId);
        $caption = "🏦 <b>Bank transfer to check</b>\nAccount <code>" . self::e((string) $data['username']) . '</code> · <b>'
            . self::e($this->payments()->money($data['amount'])) . '</b> · ref <code>' . self::e((string) $data['reference']) . "</code>\nFrom " . self::e($this->actor);
        $buttons = ['reply_markup' => ['inline_keyboard' => [[
            ['text' => '✅ Approve', 'callback_data' => 'adm:bankok:' . $id],
            ['text' => '❌ Reject', 'callback_data' => 'adm:bankno:' . $id],
        ]]]];
        foreach ((array) $this->app->config['telegram']['admin_chat_ids'] as $admin) {
            try {
                $this->tg()->call('copyMessage', [
                    'chat_id' => $admin, 'from_chat_id' => $chatId, 'message_id' => $message['message_id'],
                    'caption' => $caption, 'parse_mode' => 'HTML',
                ] + $buttons);
            } catch (\Throwable $e) {
                $this->app->log('warning', 'Receipt forward failed', ['chat' => $admin, 'error' => $e->getMessage()]);
            }
        }
        $this->app->log('info', 'Bank transfer receipt received', ['id' => $id, 'user' => $data['username'], 'amount' => $data['amount']]);
        $this->say($chatId, '✅ Receipt received. We will add the credit as soon as we have checked the transfer, and tell you here.');
    }

    private function bankDecision(string $chatId, string $id, bool $approve): void
    {
        $row = $this->app->db()->one('SELECT * FROM ' . $this->app->db()->table('manual_payments') . ' WHERE id = ?', [$id]);
        if ($row === null || $row['status'] !== 'waiting') {
            $this->say($chatId, 'That transfer was already handled.');
            return;
        }
        $money = $this->payments()->money($row['amount'], false, (string) $row['currency']);
        $this->askConfirm(
            $chatId,
            ($approve ? '✅ Approve' : '❌ Reject') . ' the bank transfer of <b>' . self::e($money) . '</b> for <code>' . self::e((string) $row['username'])
            . '</code> (ref <code>' . self::e((string) $row['reference']) . '</code>)?' . ($approve ? "\nThe credit is added right away." : ''),
            ['type' => $approve ? 'bank_approve' : 'bank_reject', 'id' => $id]
        );
    }

    private function sendBankList(string $chatId): void
    {
        $rows = $this->app->db()->all('SELECT * FROM ' . $this->app->db()->table('manual_payments') . " WHERE status = 'waiting' ORDER BY created_at DESC LIMIT 10");
        if (!$this->bankEnabled() && $rows === []) {
            $this->say($chatId, 'Bank transfer is off. Turn it on under ⚙️ Settings → 🏦 Bank details.');
            return;
        }
        if ($rows === []) {
            $this->say($chatId, 'No bank transfers waiting.');
            return;
        }
        $lines = ['🏦 <b>Bank transfers waiting</b>'];
        $buttons = [];
        foreach ($rows as $row) {
            $money = $this->payments()->money($row['amount'], false, (string) $row['currency']);
            $lines[] = date('d M H:i', (int) $row['created_at']) . ' · <code>' . self::e((string) $row['username']) . '</code> · ' . self::e($money) . ' · ' . self::e((string) $row['reference']);
            $buttons[] = [
                ['text' => '✅ ' . $row['username'] . ' ' . $money, 'callback_data' => 'adm:bankok:' . $row['id']],
                ['text' => '❌ Reject', 'callback_data' => 'adm:bankno:' . $row['id']],
            ];
        }
        $this->say($chatId, implode("\n", $lines) . "\n\nThe receipts were sent to you when they arrived.", ['reply_markup' => ['inline_keyboard' => $buttons]]);
    }

    // ------------------------------------------------------------- promo code

    private function startPromo(string $chatId): void
    {
        $session = $this->getSession($chatId);
        if ($session['state'] !== 'await_amount') {
            $this->say($chatId, 'Start with 💳 Top up, then tap 🎟 Promo code.');
            return;
        }
        $this->setSession($chatId, 'await_promo', $session['data']);
        $this->say($chatId, '🎟 Send your <b>promo code</b>.', $this->cancelKeyboard());
    }

    private function acceptPromo(string $chatId, array $data, string $text): void
    {
        $promo = $this->app->promos()->validate($text);
        $this->askAmount($chatId, (string) $data['username'], (string) $promo['code'], (float) $promo['percent']);
    }

    // ---------------------------------------------------------- call history

    private function sendCalls(string $chatId, string $username, bool $admin): void
    {
        $user = $this->payments()->lookupUser($username);
        if ($user === null) {
            $this->say($chatId, 'Account not found.');
            return;
        }
        try {
            $calls = $this->app->magnus()->calls((int) $user['id'], 10);
        } catch (\Throwable $e) {
            $this->app->log('warning', 'Call history failed', ['user' => $username, 'error' => $e->getMessage()]);
            $this->say($chatId, 'Call history is unavailable right now.');
            return;
        }
        if ($calls === []) {
            $this->say($chatId, 'No calls yet on <code>' . self::e((string) $user['username']) . '</code>.');
            return;
        }
        $lines = ['📞 <b>Latest calls</b> · <code>' . self::e((string) $user['username']) . '</code>'];
        $spent = 0.0;
        foreach ($calls as $call) {
            $seconds = (int) ($call['sessiontime'] ?? 0);
            $cost = (float) ($call['sessionbill'] ?? 0);
            $spent += $cost;
            $lines[] = self::e(substr((string) ($call['starttime'] ?? ''), 5, 11)) . ' · ' . self::e((string) ($call['calledstation'] ?? ''))
                . ' · ' . sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60) . ' · ' . self::e(number_format($cost, 4));
        }
        $lines[] = 'Total of these calls: <b>' . self::e(number_format($spent, 2)) . '</b>';
        $this->say($chatId, implode("\n", $lines), $admin && strlen((string) $user['username']) <= 50
            ? ['reply_markup' => ['inline_keyboard' => [[['text' => '« Account', 'callback_data' => 'adm:account:' . $user['username']]]]]]
            : []);
    }

    // ------------------------------------------------------- panel password

    /** Resets per account per day. */
    private static $passwordResetsPerDay = 5;

    /**
     * 🔑 Panel password: linked customers get a new password for the customer panel (forgot it, or want a new one).
     * Their SIP password is not changed. Also opened by /password and the link t.me/<bot>?start=pw.
     */
    private function sendPasswordMenu(string $chatId): void
    {
        $user = $this->passwordUser($chatId);
        if ($user === null) {
            return;
        }
        $url = $this->app->panelLoginUrl();
        $this->say($chatId, '🔑 <b>Panel password</b> · <code>' . self::e((string) $user['username']) . "</code>\n"
            . 'Forgot your password, or want a new one? This changes the password you use to log in to the customer panel'
            . ($url !== '' ? ' at ' . self::e($url) : '') . ".\n"
            . 'Your SIP login and your phones keep working as they are.', ['reply_markup' => ['inline_keyboard' => [
                [['text' => '🎲 Make a new password', 'callback_data' => 'pw:new']],
                [['text' => '✏️ Choose my own', 'callback_data' => 'pw:own']],
            ]]]);
    }

    private function onPasswordButton(string $chatId, string $data): void
    {
        if ($data === 'pw') {
            $this->sendPasswordMenu($chatId);
            return;
        }
        $user = $this->passwordUser($chatId);
        if ($user === null) {
            return;
        }
        if ($data === 'pw:own') {
            $this->setSession($chatId, 'cust_pw', ['username' => (string) $user['username']]);
            $this->say($chatId, "✏️ Send your new password: 6 to 30 characters, no spaces or quotes.\nI delete your message as soon as I have read it.", $this->cancelKeyboard());
            return;
        }
        if ($data === 'pw:new') {
            $password = $this->changePanelPassword($chatId, $user, null);
            if ($password !== null) {
                $url = $this->app->panelLoginUrl();
                $this->say($chatId, '✅ <b>New panel password</b> for <code>' . self::e((string) $user['username']) . "</code>:\n"
                    . '<code>' . self::e($password) . "</code>\n\n"
                    . 'Log in' . ($url !== '' ? ' at ' . self::e($url) : '') . ' with username <code>' . self::e((string) $user['username'])
                    . '</code> and this password. Tap the password to copy it.' . $this->twoStepNote($user)
                    . "\n\n🗑 Delete this message once you have saved the password.");
            }
        }
    }

    /** The password the customer typed after "Choose my own". */
    private function passwordTyped(string $chatId, array $data, array $message): void
    {
        try {
            $this->tg()->call('deleteMessage', ['chat_id' => $chatId, 'message_id' => (int) ($message['message_id'] ?? 0)]);
        } catch (\Throwable $e) {
        }
        $user = $this->passwordUser($chatId);
        if ($user === null || strcasecmp((string) $user['username'], (string) ($data['username'] ?? '')) !== 0) {
            $this->clearSession($chatId);
            return;
        }
        $password = $this->changePanelPassword($chatId, $user, (string) ($message['text'] ?? ''));
        if ($password === null) {
            return; // the reason was sent; they can type another one or Cancel
        }
        $this->clearSession($chatId);
        $url = $this->app->panelLoginUrl();
        $this->say($chatId, '✅ Your new panel password is saved. Log in' . ($url !== '' ? ' at ' . self::e($url) : '')
            . ' with username <code>' . self::e((string) $user['username']) . '</code>.' . $this->twoStepNote($user));
    }

    /**
     * @return string|null the new password, or null after telling the customer why not
     */
    private function changePanelPassword(string $chatId, array $user, ?string $typed): ?string
    {
        $username = (string) $user['username'];
        if (!$this->app->db()->rateLimit('pwreset:' . strtolower($username), self::$passwordResetsPerDay, 86400)) {
            $this->clearSession($chatId);
            $this->say($chatId, 'The password of this account was changed several times today. Please try again tomorrow, or contact support.',
                ['reply_markup' => ['inline_keyboard' => [[['text' => '🆘 Support', 'callback_data' => 'sup']]]]]);
            return null;
        }
        try {
            $password = $this->app->adminTools()->resetPanelPassword($user, $typed, 'telegram ' . $this->actor);
        } catch (UserError $e) {
            if ($e->errorCode === 'invalid_password') {
                $this->say($chatId, '⚠️ ' . self::e($e->getMessage()) . ' Send another one, or tap Cancel.', $this->cancelKeyboard());
                return null;
            }
            $this->passwordFailed($chatId, $username, $e);
            return null;
        } catch (\Throwable $e) {
            $this->passwordFailed($chatId, $username, $e);
            return null;
        }
        $this->notifyOtherAdmins('', '🔑 Account <code>' . self::e($username) . '</code> set a new panel password from Telegram (' . self::e($this->actor) . ').');

        return $password;
    }

    private function passwordFailed(string $chatId, string $username, \Throwable $e): void
    {
        $this->clearSession($chatId);
        $this->app->log('warning', 'Panel password reset failed', ['user' => $username, 'error' => $e->getMessage()]);
        $this->say($chatId, 'Sorry, the password could not be changed right now. Nothing was changed. Please try again later, or contact support.');
        $this->notifyOtherAdmins('', '⚠️ Panel password reset for <code>' . self::e($username) . '</code> failed: ' . self::e($e->getMessage()));
    }

    /** The account linked to this chat, or null after explaining how to link it. */
    private function passwordUser(string $chatId): ?array
    {
        $username = $this->app->customers()->linkedUsername($chatId);
        $user = $username !== null ? $this->payments()->lookupUser($username) : null;
        if ($user === null) {
            $this->clearSession($chatId);
            $this->say($chatId, '🔑 To get a new password here, this Telegram has to be linked to your account first. '
                . 'Ask us for an invite link: tap Support and tell us your username.',
                ['reply_markup' => ['inline_keyboard' => [[['text' => '🆘 Support', 'callback_data' => 'sup']]]]]);
        }

        return $user;
    }

    private function twoStepNote(array $user): string
    {
        try {
            $row = (new MagnusDb($this->app))->user((int) $user['id']);
            if (!empty($row['googleAuthenticator_enable'])) {
                return "\n🔐 Two-step login stays on: you still need the code from your authenticator app.";
            }
        } catch (\Throwable $e) {
        }

        return '';
    }

    // ----------------------------------------------------- admin: extra buttons

    /**
     * Admin buttons not handled by TelegramBot::onAdminButton(). Returns false if unknown.
     */
    private function onAdminButtonExtra(string $chatId, string $command, string $arg): bool
    {
        switch ($command) {
            case 'reply':
                $this->setSession($chatId, 'adm_reply', ['chat' => $arg]);
                $this->say($chatId, '↩️ Type your reply.', $this->cancelKeyboard());
                return true;
            case 'replyu':
                // A customer wrote in the panel's 💬 Support.
                $this->setSession($chatId, 'adm_reply', ['thread' => Support::key($arg)]);
                $this->say($chatId, '↩️ Type your reply to <code>' . self::e($arg) . '</code>. They see it in the panel'
                    . ($this->app->customers()->chatsForUsername($arg) !== [] ? ' and in Telegram' : '') . '.', $this->cancelKeyboard());
                return true;
            case 'banks':
                $this->sendBankList($chatId);
                return true;
            case 'bankok':
            case 'bankno':
                $this->bankDecision($chatId, $arg, $command === 'bankok');
                return true;
            case 'calls':
                $this->sendCalls($chatId, $arg, true);
                return true;
            case 'live':
                $this->sendLiveCalls($chatId);
                return true;
            case 'cdr':
            case 'cdrf':
                $this->sendCallRecords($chatId, $command === 'cdrf', $arg);
                return true;
            case 'cdrc':
                $this->sendCallCountries($chatId);
                return true;
            case 'block':
            case 'unblock':
                $user = $this->payments()->lookupUser($arg);
                if ($user === null) {
                    $this->say($chatId, 'Account not found.');
                    return true;
                }
                $this->askConfirm($chatId, ($command === 'block' ? '⛔ Block' : '✅ Unblock') . ' account <code>' . self::e((string) $user['username']) . '</code>?'
                    . ($command === 'block' ? "\nThe customer cannot call or log in until you unblock it." : ''), [
                    'type' => 'user_active', 'username' => (string) $user['username'], 'active' => $command === 'block' ? 0 : 1,
                ]);
                return true;
            case 'sippw':
                $this->askSipPassword($chatId, $arg);
                return true;
            case 'sippwgen':
                $this->clearSession($chatId);
                $this->confirmSipPassword($chatId, $arg, null);
                return true;
            case 'recst':
                if ($arg === '') {
                    $this->setSession($chatId, 'adm_recst', []);
                    $this->say($chatId, '🎙 Send the account <b>username</b> to turn call recording and call records in the bot on or off.', $this->cancelKeyboard());
                    return true;
                }
                $this->sendRecordingStatus($chatId, $arg);
                return true;
            case 'rec':
                $this->askRecording($chatId, $arg, null);
                return true;
            case 'ucdr':
                $this->askCdrAccess($chatId, $arg, null);
                return true;
            case 'ucid':
                $this->askCallerIdAccess($chatId, $arg, null);
                return true;
            case 'recdl':
                try {
                    $call = $this->app->callLog()->answered((int) $arg);
                } catch (\Throwable $e) {
                    $this->say($chatId, '📞 Call records are unavailable: the bot cannot read the MagnusBilling database.');
                    return true;
                }
                if ($call === null) {
                    $this->say($chatId, 'Call not found.');
                    return true;
                }
                $this->sendRecordingFile($chatId, $call);
                return true;
            case 'webrtc':
                if ($arg === '') {
                    $this->setSession($chatId, 'adm_webrtc', []);
                    $this->say($chatId, '🌐 Send a <b>SIP username</b> or account username to enable or disable WebRTC (browser calling).', $this->cancelKeyboard());
                    return true;
                }
                $this->askWebrtc($chatId, $arg, null);
                return true;
            case 'plan':
                $this->askPlan($chatId, $arg);
                return true;
            case 'setplan':
                [$planId, $username] = array_pad(explode(':', $arg, 2), 2, '');
                $this->confirmPlan($chatId, $username, (int) $planId);
                return true;
            case 'promos':
                $this->sendPromos($chatId);
                return true;
            case 'promonew':
                $this->setSession($chatId, 'adm_promo_code', []);
                $this->say($chatId, "🎟 <b>New promo code</b> (1/4)\nSend the code (3–20 letters and digits), e.g. <code>WELCOME10</code>.", $this->cancelKeyboard());
                return true;
            case 'promouses':
            case 'promodays':
                $session = $this->getSession($chatId);
                $expected = $command === 'promouses' ? 'adm_promo_uses' : 'adm_promo_days';
                if ($session['state'] !== $expected) {
                    $this->say($chatId, 'That button has expired. Open 🎟 Promo codes again.');
                    return true;
                }
                $this->promoStep($chatId, $session, $arg);
                return true;
            case 'promooff':
                $this->askConfirm($chatId, '⛔ Disable promo code <code>' . self::e($arg) . '</code>?', ['type' => 'promo_off', 'code' => $arg]);
                return true;
            case 'setlow':
            case 'sethour':
            case 'setbank':
                $names = ['setlow' => 'low_balance', 'sethour' => 'report_hour', 'setbank' => 'bank_instructions'];
                $questions = [
                    'setlow' => '🪫 Send the balance below which linked customers get a low-balance alert (e.g. <code>2</code>), or <code>0</code> to turn alerts off.',
                    'sethour' => '📊 Send the hour for the daily report (0–23, server time ' . date('H:i') . '), or <code>off</code>.',
                    'setbank' => "🏦 Send the bank details customers should transfer to (bank, IBAN, name...).\nSend <code>off</code> to turn bank transfer off.",
                ];
                $this->setSession($chatId, 'adm_setting', ['name' => $names[$command]]);
                $this->say($chatId, $questions[$command], $this->cancelKeyboard());
                return true;
            case 'theme':
                $current = Settings::normalizeTheme((string) ($this->app->config['site']['theme'] ?? 'voip'));
                $base = $this->app->baseUrl();
                $buttons = [];
                foreach (Settings::THEMES as $key => $label) {
                    $row = [['text' => $label . ($key === $current ? ' ✓' : ''), 'callback_data' => 'adm:settheme:' . $key]];
                    if (preg_match('#^https?://#', $base)) {
                        $row[] = ['text' => '👀 Preview', 'url' => $base . '/?preview=' . $key];
                    }
                    $buttons[] = $row;
                }
                $buttons[] = [['text' => '« Settings', 'callback_data' => 'adm:settings']];
                $this->say(
                    $chatId,
                    "🎨 <b>Website theme</b>\nTap a theme to switch to it, or 👀 Preview to look first. Previews don't change anything for customers.",
                    ['reply_markup' => ['inline_keyboard' => $buttons]]
                );
                return true;
            case 'settheme':
                $this->askSettingChange($chatId, 'theme', $arg);
                return true;
            case 'reportnow':
                $this->dailyReport();
                return true;
            case 'botprofile':
                $this->sendBotProfile($chatId);
                return true;
            case 'fraud':
                $this->sendFraudSettings($chatId);
                return true;
            case 'ref':
                $this->sendReferralSettings($chatId);
                return true;
            case 'bundles':
                $this->sendBundleSettings($chatId);
                return true;
            case 'bndt':
                $on = $this->app->bundles()->toggle((int) $arg, $this->actor);
                $this->say($chatId, $on ? '✅ On sale now.' : '⏸ Taken off sale.');
                $this->sendBundleSettings($chatId);
                return true;
            case 'reftoggle':
                $this->askSettingChange($chatId, 'ref_enabled', empty($this->app->config['referral']['enabled']) ? 'on' : 'off');
                return true;
            case 'refset':
                $names = ['friend' => 'ref_friend_percent', 'percent' => 'ref_percent', 'mamount' => 'ref_milestone_amount', 'mbonus' => 'ref_milestone_bonus'];
                $questions = [
                    'friend' => '🎁 Welcome bonus for the <b>invited friend</b>, in % of their first top-up? (e.g. <code>5</code>, or <code>0</code> for none)',
                    'percent' => '🎁 Bonus for the <b>customer who invites</b>, in % of the friend\'s first top-up? (e.g. <code>5</code>, or <code>0</code> for none)',
                    'mamount' => '🏁 The inviter gets the fixed bonus when the friend\'s top-ups reach <b>how much in total</b>? (e.g. <code>100</code>)',
                    'mbonus' => '🏁 How much <b>credit</b> does the inviter get then? (e.g. <code>15</code>, or <code>0</code> to turn it off)',
                ];
                if (!isset($names[$arg])) {
                    return true;
                }
                $this->setSession($chatId, 'adm_setting', ['name' => $names[$arg]]);
                $this->say($chatId, $questions[$arg], $this->cancelKeyboard());
                return true;
            case 'fraudset':
                $names = ['daily' => 'fraud_daily', 'hour' => 'fraud_hour', 'rate' => 'fraud_rate', 'calls' => 'fraud_calls'];
                if (!isset($names[$arg])) {
                    return true;
                }
                $questions = [
                    'daily' => '💸 Alert when a customer\'s calls cost more than how much <b>per day</b>? (e.g. <code>50</code>, or <code>off</code>)',
                    'hour' => '⏱ Alert when a customer\'s calls cost more than how much <b>in one hour</b>? (e.g. <code>20</code>, or <code>off</code>)',
                    'rate' => '🌍 Alert on calls that cost more than how much <b>per minute</b>? (e.g. <code>1</code>, or <code>off</code>)',
                    'calls' => '📞 Alert when a customer has more than how many <b>calls at the same time</b>? (e.g. <code>10</code>, or <code>off</code>)',
                ];
                $this->setSession($chatId, 'adm_setting', ['name' => $names[$arg]]);
                $this->say($chatId, $questions[$arg], $this->cancelKeyboard());
                return true;
            case 'fraudauto':
                $this->askSettingChange($chatId, 'fraud_autoblock', empty($this->app->config['fraud']['auto_block']) ? 'on' : 'off');
                return true;
            case 'fraudok':
                $this->app->fraudGuard()->okToday($arg);
                $this->say($chatId, '🙈 OK. No more fraud alerts for <code>' . self::e($arg) . '</code> today.');
                $this->notifyOtherAdmins($chatId, '🛡 ' . self::e($this->actor) . ' marked <code>' . self::e($arg) . '</code> as OK for today.');
                return true;
            case 'botdesc':
            case 'botabout':
                $name = $command === 'botdesc' ? 'bot_description' : 'bot_about';
                $max = $command === 'botdesc' ? BotProfile::DESCRIPTION_MAX : BotProfile::SHORT_DESCRIPTION_MAX;
                $this->setSession($chatId, 'adm_setting', ['name' => $name]);
                $this->say($chatId, $command === 'botdesc'
                    ? "✏️ Send the new <b>description</b>, up to {$max} characters.\nCustomers see it in an empty chat with the bot, before they press START. Line breaks and emoji are fine.\nSend <code>default</code> to go back to the standard text."
                    : "✏️ Send the new <b>About</b> text, up to {$max} characters.\nIt is shown on the bot's profile and when someone shares the bot.\nSend <code>default</code> to go back to the standard text.", $this->cancelKeyboard());
                return true;
            case 'botdefault':
                $this->askConfirm($chatId, '↩️ Go back to the standard bot description and About text?', ['type' => 'bot_default']);
                return true;
            case 'botsync':
                $this->say($chatId, '🔄 ' . $this->applyBotProfile());
                $this->sendBotProfile($chatId);
                return true;
        }

        return false;
    }

    // ------------------------------------------------------------------ bundles

    /** @return array<int,array<string,mixed>> */
    private function bundlesForSale(): array
    {
        try {
            return $this->app->bundles()->forSale();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * /bundles: minute bundles for the linked account, each with a Buy button.
     */
    private function sendBundles(string $chatId): void
    {
        $bundles = $this->bundlesForSale();
        if ($bundles === []) {
            $this->say($chatId, 'There are no minute bundles for sale at the moment.');
            return;
        }
        $username = $this->app->customers()->linkedUsername($chatId);
        if ($username === null) {
            $this->say($chatId, 'Link your Telegram to your account first: ask us for an invite link, or open the customer panel and tap Connect Telegram.');
            return;
        }
        $active = null;
        try {
            $user = $this->payments()->lookupUser($username);
            $active = $user !== null ? $this->app->bundles()->active((int) $user['id']) : null;
        } catch (\Throwable $e) {
        }
        $lines = ['📦 <b>Minute bundles</b> for <code>' . self::e($username) . '</code>'];
        $lines[] = $active !== null
            ? 'Active now: <b>' . self::e($active['label']) . '</b> (' . self::e($active['includes']) . '). Buying a different one replaces it.'
            : 'Pay once with crypto. The bundle then renews from your balance every period while there is enough credit.';
        $lines[] = '';
        $keyboard = [];
        foreach ($bundles as $bundle) {
            $lines[] = '• <b>' . self::e($bundle['label']) . '</b>: ' . self::e($bundle['includes']) . ' per ' . self::e($bundle['period'])
                . ', <b>' . self::e($bundle['price']) . '</b>';
            $keyboard[] = [['text' => ($active !== null && $active['id'] === $bundle['id'] ? '🔁 Pay next ' . $bundle['period'] . ': ' : '🛒 ')
                . $bundle['label'] . ' · ' . $bundle['price'], 'callback_data' => 'bnd:' . $bundle['id']]];
        }
        $this->say($chatId, implode("\n", $lines), ['reply_markup' => ['inline_keyboard' => $keyboard]]);
    }

    private function buyBundle(string $chatId, int $offerId): void
    {
        $username = $this->app->customers()->linkedUsername($chatId);
        if ($username === null) {
            $this->sendBundles($chatId);
            return;
        }
        if (!$this->app->db()->rateLimit('tg_quick:' . $chatId, 10, 600)) {
            $this->say($chatId, 'You have started several payments in a short time. Please wait a few minutes.');
            return;
        }
        $order = $this->app->bundles()->order($username, $offerId, 'telegram', ['tg_chat_id' => $chatId]);
        $this->sendOrderCreated($chatId, $order);
    }

    private function sendBundleSettings(string $chatId): void
    {
        try {
            $all = $this->app->bundles()->all();
        } catch (\Throwable $e) {
            $this->say($chatId, '📦 Could not read the MagnusBilling Offers: ' . self::e($e->getMessage()));
            return;
        }
        $sale = $this->app->bundles()->saleIds();
        $lines = [
            '📦 <b>Minute bundles</b>',
            'Customers buy these with crypto in the panel and with /bundles in the bot. They are your MagnusBilling Offers (Rates → Offers).',
            'Free minutes only count on tariffs with <b>Package offer = Yes</b> in MagnusBilling.',
            '',
        ];
        $keyboard = [];
        if ($all === []) {
            $lines[] = 'No Offers yet. Create one in MagnusBilling under Rates → Offers, then come back here.';
        }
        foreach ($all as $bundle) {
            $on = in_array($bundle['id'], $sale, true);
            $lines[] = ($on ? '✅' : '⬜') . ' <b>' . self::e($bundle['label']) . '</b>: ' . self::e($bundle['includes']) . ' per ' . self::e($bundle['period'])
                . ', ' . self::e($bundle['price']);
            if (strlen((string) $bundle['id']) < 20) {
                $keyboard[] = [['text' => ($on ? '⏸ Stop selling ' : '▶️ Sell ') . $bundle['label'], 'callback_data' => 'adm:bndt:' . $bundle['id']]];
            }
        }
        $keyboard[] = [['text' => '« Settings', 'callback_data' => 'adm:settings']];
        $this->say($chatId, implode("\n", $lines), ['reply_markup' => ['inline_keyboard' => $keyboard]]);
    }

    // ---------------------------------------------------------------- referrals

    /**
     * /start r_<code>: remembered for this chat for 30 days and used for its payments.
     */
    private function acceptReferral(string $chatId, string $code, bool $admin): void
    {
        $referrals = $this->app->referrals();
        $code = Referrals::normalizeCode($code);
        if ($referrals->enabled() && $code !== '' && $referrals->referrerFor($code) !== null) {
            $this->app->db()->kvSet('ref:chat:' . $chatId, (string) json_encode(['code' => $code, 'until' => time() + 30 * 86400]));
            $r = $this->app->config['referral'];
            $this->say($chatId, '🎁 <b>A friend invited you!</b>' . ((float) $r['friend_percent'] > 0
                ? "\nYou get <b>" . self::e(rtrim(rtrim(number_format((float) $r['friend_percent'], 2), '0'), '.'))
                    . '%</b> extra credit on your first top-up of ' . self::e($this->payments()->money($r['min_amount'])) . ' or more.'
                : ''));
        }
        $this->sendWelcome($chatId, $admin);
    }

    private function chatReferral(string $chatId): string
    {
        $saved = json_decode((string) $this->app->db()->kvGet('ref:chat:' . $chatId), true);

        return is_array($saved) && (int) ($saved['until'] ?? 0) > time() ? (string) ($saved['code'] ?? '') : '';
    }

    /**
     * /invite: the customer's own referral links (needs a linked account).
     */
    private function sendReferral(string $chatId): void
    {
        $referrals = $this->app->referrals();
        if (!$referrals->enabled()) {
            $this->say($chatId, 'The referral program is not running at the moment.');
            return;
        }
        $username = $this->app->customers()->linkedUsername($chatId);
        if ($username === null) {
            $this->say($chatId, 'Link your Telegram to your account first: ask us for an invite link, or open the customer panel and tap Connect Telegram.');
            return;
        }
        $links = $referrals->links($username);
        $stats = $referrals->stats($username);
        $lines = array_merge(['🎁 <b>Invite friends, get bonus credit</b>'], $referrals->rules(), ['', 'Your link: ' . self::e($links['web'])]);
        if ($links['telegram'] !== '') {
            $lines[] = 'Telegram: ' . self::e($links['telegram']);
        }
        $lines[] = '';
        $lines[] = 'Friends invited: <b>' . $stats['friends'] . '</b> · rewarded: <b>' . $stats['rewarded'] . '</b> · you earned: <b>'
            . self::e(number_format($stats['earned'], 2)) . '</b>';
        $share = 'https://t.me/share/url?url=' . rawurlencode($links['telegram'] !== '' ? $links['telegram'] : $links['web'])
            . '&text=' . rawurlencode('Cheap international calls with ' . $this->app->config['site']['name'] . '. Use my link for extra credit:');
        $this->say($chatId, implode("\n", $lines), ['reply_markup' => ['inline_keyboard' => [[['text' => '📤 Share with a friend', 'url' => $share]]]]]);
    }

    private function sendReferralSettings(string $chatId): void
    {
        $r = $this->app->config['referral'];
        $percent = static function ($value): string {
            return rtrim(rtrim(number_format((float) $value, 2), '0'), '.') . '%';
        };
        $lines = [
            '🎁 <b>Referrals</b>: <b>' . (!empty($r['enabled']) ? 'on' : 'off') . '</b>',
            'Every customer has an invite link (in the panel and with /invite in the bot).',
            'On a new friend\'s first top-up of ' . self::e($this->payments()->money($r['min_amount'])) . ' or more:',
            '• the customer who invited gets <b>' . self::e($percent($r['percent'])) . '</b> as credit',
            '• the friend gets <b>' . self::e($percent($r['friend_percent'])) . '</b> extra',
            $this->app->referrals()->milestoneOn()
                ? '🏁 When the friend\'s top-ups reach ' . self::e($this->payments()->money($r['milestone_amount'], true)) . ' in total, the customer who invited gets <b>'
                    . self::e(Referrals::credit((float) $r['milestone_bonus'])) . ' credit</b> (once per friend)'
                : '🏁 Fixed bonus when the friend\'s top-ups reach a total: <b>off</b>',
            'At most ' . self::e(number_format((float) $r['max_bonus'], 2)) . ' credit each, ' . (int) $r['max_per_month'] . ' rewards per customer a month'
                . ((int) $r['max_account_age_days'] > 0 ? ', only accounts newer than ' . (int) $r['max_account_age_days'] . ' days' : '') . ' <i>(config.php)</i>.',
        ];
        $recent = $this->app->referrals()->recent(6);
        if ($recent !== []) {
            $lines[] = '';
            $lines[] = '<b>Latest</b>';
            $icons = ['pending' => '⏳', 'paying' => '🔄', 'rewarded' => '✅', 'failed' => '🚨', 'rejected' => '⛔'];
            foreach ($recent as $row) {
                $lines[] = ($icons[$row['status']] ?? '•') . ' <code>' . self::e((string) $row['referrer']) . '</code> → <code>' . self::e((string) $row['friend']) . '</code>'
                    . ($row['status'] === 'rewarded' ? ' · ' . self::e(number_format((float) $row['referrer_bonus'], 2)) . ' / ' . self::e(number_format((float) $row['friend_bonus'], 2)) : '')
                    . (($row['milestone_status'] ?? '') === 'paid' ? ' · 🏁 ' . self::e(number_format((float) $row['milestone_bonus'], 2)) : '')
                    . (!empty($row['note']) ? ' · ' . self::e((string) $row['note']) : '');
            }
        }
        $this->say($chatId, implode("\n", $lines), ['reply_markup' => ['inline_keyboard' => [
            [['text' => !empty($r['enabled']) ? '⏸ Turn off' : '▶️ Turn on', 'callback_data' => 'adm:reftoggle']],
            [['text' => '✏️ Inviter bonus %', 'callback_data' => 'adm:refset:percent'], ['text' => '✏️ Friend bonus %', 'callback_data' => 'adm:refset:friend']],
            [['text' => '🏁 Top-up total', 'callback_data' => 'adm:refset:mamount'], ['text' => '🏁 Fixed bonus', 'callback_data' => 'adm:refset:mbonus']],
            [['text' => '« Settings', 'callback_data' => 'adm:settings']],
        ]]]);
    }

    // ------------------------------------------------------------- fraud guard

    private function sendFraudSettings(string $chatId): void
    {
        $f = $this->app->config['fraud'];
        $limit = static function ($value): string {
            return (float) $value > 0 ? '<b>' . number_format((float) $value, 2) . '</b>' : '<b>off</b>';
        };
        $custom = $this->app->db()->all('SELECT username, daily_limit FROM ' . $this->app->db()->table('fraud_limits') . ' ORDER BY username LIMIT 15');
        $lines = [
            '🛡 <b>Fraud guard</b>' . (empty($f['enabled']) ? ' (off in config.php)' : ''),
            'Checked every 5 minutes from MagnusBilling\'s call records. Admins get an alert with Block and OK buttons.',
            '',
            '💸 Daily limit per customer: ' . $limit($f['daily_limit']),
            '⏱ Hourly limit per customer: ' . $limit($f['hour_limit']),
            '🌍 Expensive calls: over ' . $limit($f['max_rate']) . ' per minute',
            '📡 Premium/satellite ranges: ' . self::e(implode(', ', (array) $f['risky_prefixes']) ?: 'none') . ' <i>(config.php)</i>',
            '📞 Calls at once: more than ' . ((int) $f['max_calls'] > 0 ? '<b>' . (int) $f['max_calls'] . '</b>' : '<b>off</b>'),
            '⛔ Block automatically over the daily/hourly limit: <b>' . (!empty($f['auto_block']) ? 'on' : 'off') . '</b>',
        ];
        if ($custom !== []) {
            $lines[] = '';
            $lines[] = '<b>Own daily limits</b> (/limit username amount):';
            foreach ($custom as $row) {
                $lines[] = '• <code>' . self::e((string) $row['username']) . '</code>: ' . $limit($row['daily_limit']);
            }
        } else {
            $lines[] = '';
            $lines[] = 'Give one customer a different daily limit with /limit username amount.';
        }
        $this->say($chatId, implode("\n", $lines), ['reply_markup' => ['inline_keyboard' => [
            [['text' => '💸 Daily limit', 'callback_data' => 'adm:fraudset:daily'], ['text' => '⏱ Hourly limit', 'callback_data' => 'adm:fraudset:hour']],
            [['text' => '🌍 Per-minute price', 'callback_data' => 'adm:fraudset:rate'], ['text' => '📞 Calls at once', 'callback_data' => 'adm:fraudset:calls']],
            [['text' => !empty($f['auto_block']) ? '⛔ Auto-block: turn off' : '⛔ Auto-block: turn on', 'callback_data' => 'adm:fraudauto']],
            [['text' => '« Settings', 'callback_data' => 'adm:settings']],
        ]]]);
    }

    /**
     * /limit <username> <amount|off|default>
     */
    private function commandLimit(string $chatId, array $args): void
    {
        $username = (string) ($args[0] ?? '');
        $value = strtolower((string) ($args[1] ?? ''));
        if ($username === '' || $value === '') {
            $this->say($chatId, "Usage: <code>/limit username 100</code> sets that customer's daily spending limit.\n"
                . '<code>/limit username off</code> turns it off for them, <code>/limit username default</code> goes back to the normal limit.');
            return;
        }
        $user = $this->payments()->lookupUser($username);
        if ($user === null) {
            throw new UserError('unknown_user', 'No account found with that username.');
        }
        $name = (string) $user['username'];
        if ($value === 'default') {
            $limit = null;
        } elseif ($value === 'off') {
            $limit = 0.0;
        } else {
            $limit = (float) Settings::validateAmount($value);
        }
        $this->askConfirm($chatId, '🛡 ' . ($limit === null ? 'Use the normal daily limit for <code>' . self::e($name) . '</code>?'
            : ($limit > 0 ? 'Alert when <code>' . self::e($name) . '</code> spends more than <b>' . number_format($limit, 2) . '</b> a day?'
                : 'Turn the daily limit off for <code>' . self::e($name) . '</code>?')), [
            'type' => 'fraud_limit', 'username' => $name, 'limit' => $limit,
        ]);
    }

    // ------------------------------------------------------------- bot profile

    private function sendBotProfile(string $chatId): void
    {
        $profile = new BotProfile($this->app);
        $description = $profile->description();
        $about = $profile->shortDescription();
        $origin = static function (bool $custom): string {
            return $custom ? 'custom' : 'standard';
        };
        $lines = [
            '🤖 <b>Bot profile</b>',
            'What people see before they press START, and on the bot\'s profile.',
            '',
            '<b>Description</b> · ' . $origin($profile->isCustom('long')) . ' · ' . BotProfile::length($description) . '/' . BotProfile::DESCRIPTION_MAX,
            '<blockquote>' . self::e($description) . '</blockquote>',
            '<b>About</b> · ' . $origin($profile->isCustom('short')) . ' · ' . BotProfile::length($about) . '/' . BotProfile::SHORT_DESCRIPTION_MAX,
            '<blockquote>' . self::e($about) . '</blockquote>',
            '<b>Command menu</b>: ' . count($profile->commands('customer')) . ' commands for customers, '
                . count($profile->commands('admin')) . ' for admins (in admin chats only).',
        ];
        $keyboard = [
            [['text' => '✏️ Description', 'callback_data' => 'adm:botdesc'], ['text' => '✏️ About text', 'callback_data' => 'adm:botabout']],
        ];
        if ($profile->isCustom('long') || $profile->isCustom('short')) {
            $keyboard[] = [['text' => '↩️ Standard texts', 'callback_data' => 'adm:botdefault']];
        }
        $keyboard[] = [['text' => '🔄 Send to Telegram again', 'callback_data' => 'adm:botsync']];
        $keyboard[] = [['text' => '« Settings', 'callback_data' => 'adm:settings']];
        $this->say($chatId, implode("\n", $lines), ['reply_markup' => ['inline_keyboard' => $keyboard]]);
    }

    /**
     * Sends the profile to Telegram and describes the result in one short line.
     */
    private function applyBotProfile(): string
    {
        $result = (new BotProfile($this->app))->apply();
        $this->app->log('info', 'Bot profile sent to Telegram', $result + ['admin' => $this->actor]);
        if ($result['warnings'] === []) {
            return 'Updated in Telegram. The description only shows in an empty chat, so open the bot from another account to see it.';
        }

        return "Updated in Telegram, with problems:\n• " . self::e(implode("\n• ", $result['warnings']));
    }

    /**
     * Admin text for the extra flows. Returns false if the state is not ours.
     */
    private function onAdminTextExtra(string $chatId, array $session, string $text): bool
    {
        $data = $session['data'];
        switch ($session['state']) {
            case 'adm_reply':
                $support = $this->app->support();
                $thread = isset($data['thread']) ? (string) $data['thread'] : $support->keyForChat((string) $data['chat']);
                $sent = $support->reply($thread, $text, $this->actor, 'telegram'); // checks the text before the session is cleared
                $this->clearSession($chatId);
                $this->say($chatId, '✅ Reply sent' . (Support::isChatKey($thread) ? '' : ' (panel' . ($sent['telegram'] > 0 ? ' and Telegram' : '') . ')') . '.');
                $this->notifyOtherAdmins($chatId, '💬 ' . self::e($this->actor) . ' replied to a support message.');
                return true;
            case 'adm_promo_code':
            case 'adm_promo_percent':
            case 'adm_promo_uses':
            case 'adm_promo_days':
                $this->promoStep($chatId, $session, $text);
                return true;
            case 'adm_sippw_custom':
                $this->clearSession($chatId);
                $this->confirmSipPassword($chatId, (string) $data['sip'], $text);
                return true;
            case 'adm_webrtc':
                $this->clearSession($chatId);
                $this->sendWebrtc($chatId, $text);
                return true;
            case 'adm_recst':
                $this->clearSession($chatId);
                $this->sendRecordingStatus($chatId, $text);
                return true;
        }

        return false;
    }

    /**
     * Confirmed admin actions for the extra flows. Returns false if the type is not ours.
     */
    private function runConfirmedExtra(string $chatId, array $action): bool
    {
        $magnus = $this->app->magnus();
        switch ($action['type'] ?? '') {
            case 'fraud_limit':
                $limit = $action['limit'] === null ? null : (float) $action['limit'];
                $this->app->fraudGuard()->setDailyLimit((string) $action['username'], $limit, $this->actor);
                $this->say($chatId, '✅ Saved. ' . ($limit === null ? 'The normal daily limit applies to <code>' . self::e((string) $action['username']) . '</code>.'
                    : 'Daily limit for <code>' . self::e((string) $action['username']) . '</code>: <b>' . ($limit > 0 ? number_format($limit, 2) : 'off') . '</b>.'));
                $this->notifyOtherAdmins($chatId, '🛡 ' . self::e($this->actor) . ' changed the daily limit of <code>' . self::e((string) $action['username']) . '</code>.');
                return true;
            case 'bot_default':
                $settings = $this->app->settings();
                $settings->set('bot_description', '', $this->actor);
                $settings->set('bot_about', '', $this->actor);
                $this->say($chatId, '✅ Standard texts restored. ' . $this->applyBotProfile());
                $this->sendBotProfile($chatId);
                $this->notifyOtherAdmins($chatId, '🤖 ' . self::e($this->actor) . ' restored the standard bot description.');
                return true;
            case 'user_active':
                $user = $this->payments()->lookupUser((string) $action['username']);
                if ($user === null) {
                    throw new UserError('unknown_user', 'Account not found any more.');
                }
                $this->updateMagnus('user', (int) $user['id'], ['active' => (int) $action['active']]);
                $verb = (int) $action['active'] ? 'unblocked' : 'blocked';
                $this->say($chatId, ((int) $action['active'] ? '✅' : '⛔') . ' Account <code>' . self::e((string) $user['username']) . '</code> ' . $verb . '.');
                $this->notifyOtherAdmins($chatId, '👤 ' . self::e($this->actor) . ' ' . $verb . ' account <code>' . self::e((string) $user['username']) . '</code>');
                $this->app->log('info', 'Admin ' . $verb . ' an account', ['user' => $user['username'], 'admin' => $this->actor]);
                return true;

            case 'sip_password':
                $sip = $magnus->findSip((string) $action['sip']);
                if ($sip === null) {
                    throw new UserError('not_found', 'SIP account not found any more.');
                }
                $this->updateMagnus('sip', (int) $sip['id'], ['secret' => (string) $action['password']]);
                $this->say($chatId, "🔑 New SIP password for <code>" . self::e((string) $sip['name']) . '</code>: <code>' . self::e((string) $action['password'])
                    . "</code>\nThe customer must update it on their phone or softphone.");
                $this->notifyOtherAdmins($chatId, '🔑 ' . self::e($this->actor) . ' set a new SIP password for <code>' . self::e((string) $sip['name']) . '</code>');
                $this->app->log('info', 'Admin changed a SIP password', ['sip' => $sip['name'], 'admin' => $this->actor]);
                return true;

            case 'user_recording':
                $user = $this->payments()->lookupUser((string) $action['username']);
                if ($user === null) {
                    throw new UserError('unknown_user', 'Account not found any more.');
                }
                $on = (bool) $action['on'];
                $name = (string) $user['username'];
                $mp3 = $this->app->recordings()->converter() !== null;
                $result = $this->app->adminTools()->setRecording($user, $on, !$mp3, $this->actor);
                $cdr = $this->app->customers()->cdrAccess($name);
                $told = $this->tellCustomer($name, $on
                    ? '🎙 <b>Call recording is on</b> for your account <code>' . self::e($name) . '</code>. Your calls are recorded from now on.'
                        . ($cdr ? "\nTo get a recording, open 📞 My calls and tap the 🎙 number of the call." : '')
                    : '🎙 Call recording is off for your account <code>' . self::e($name) . '</code>. New calls are not recorded.',
                    $on && $cdr ? ['reply_markup' => ['inline_keyboard' => [[['text' => '📞 My calls', 'callback_data' => 'calls']]]]] : []);
                $lines = ['✅ Recording is <b>' . ($on ? 'on' : 'off') . '</b> for <code>' . self::e($name) . '</code> ('
                    . $result['lines'] . ' SIP line' . ($result['lines'] === 1 ? '' : 's') . ').'];
                if ($result['format'] !== null) {
                    $lines[] = 'Recordings are saved as WAV so they play on phones.';
                } elseif ($result['format_failed']) {
                    $lines[] = '⚠️ The recording format could not be switched to WAV. Install ffmpeg on the server (apt-get install ffmpeg) so the bot can send MP3s.';
                }
                if ($on && !$cdr) {
                    $lines[] = 'To let the customer download recordings in the bot, also enable 📜 CDR.';
                }
                if ($told > 0) {
                    $lines[] = 'The customer was told on Telegram.';
                }
                $this->say($chatId, implode("\n", $lines), strlen($name) <= 50 ? ['reply_markup' => ['inline_keyboard' => [
                    self::recordingButtons($name, ['on' => $on ? $result['lines'] : 0, 'total' => $result['lines']], $cdr),
                ]]] : []);
                $this->notifyOtherAdmins($chatId, '🎙 ' . self::e($this->actor) . ' turned call recording ' . ($on ? 'on' : 'off') . ' for <code>' . self::e($name) . '</code>');
                return true;

            case 'cid_access':
                $name = (string) $action['username'];
                $on = (bool) $action['on'];
                $customers = $this->app->customers();
                $customers->setCallerIdAccess($name, $on, $this->actor);
                $told = $on ? $this->tellCustomer($name, '📞 <b>You can now change your caller ID</b> for account <code>' . self::e($name) . "</code>.\n"
                    . 'Tap the button below, or in the customer panel open ☎️ SIP lines.',
                    ['reply_markup' => ['inline_keyboard' => [[['text' => '📞 Change caller ID', 'callback_data' => 'mycid']]]]]) : 0;
                $lines = [$on
                    ? '✅ <code>' . self::e($name) . '</code> can now change the caller ID of their SIP lines, in the panel and here in the bot. You get a message for every change.'
                    : '✅ The caller ID of <code>' . self::e($name) . '</code> is locked. The current caller ID stays.'];
                if ($told > 0) {
                    $lines[] = 'The customer was told on Telegram.';
                }
                $this->say($chatId, implode("\n", $lines), strlen($name) <= 50 ? ['reply_markup' => ['inline_keyboard' => [[self::callerIdAccessButton($name, $on)]]]] : []);
                $this->notifyOtherAdmins($chatId, '📞 ' . self::e($this->actor) . ' ' . ($on ? 'allowed' : 'locked') . ' caller ID changes for <code>' . self::e($name) . '</code>');
                return true;

            case 'cdr_access':
                $name = (string) $action['username'];
                $on = (bool) $action['on'];
                $customers = $this->app->customers();
                $customers->setCdrAccess($name, $on, $this->actor);
                $recording = false;
                $state = null;
                $user = $this->payments()->lookupUser($name);
                if ($user !== null) {
                    try {
                        $state = AdminTools::recordingState($this->app->magnus()->sipAccountsForUser((int) $user['id']));
                        $recording = $state !== null && $state['on'] > 0;
                    } catch (\Throwable $e) {
                    }
                }
                $told = $on ? $this->tellCustomer($name, '📜 <b>Call records are on</b> for your account <code>' . self::e($name) . '</code>.'
                    . "\nTap 📞 My calls to see all your answered and failed calls" . ($recording ? ' and get call recordings.' : '.'),
                    ['reply_markup' => ['inline_keyboard' => [[['text' => '📞 My calls', 'callback_data' => 'calls']]]]]) : 0;
                $lines = ['✅ Call records in the bot are <b>' . ($on ? 'on' : 'off') . '</b> for <code>' . self::e($name) . '</code>.'];
                if ($on && !$recording && $state !== null) {
                    $lines[] = 'Recording is off for this account: enable 🎙 recording too if the customer should get recordings.';
                }
                if ($told > 0) {
                    $lines[] = 'The customer was told on Telegram.';
                } elseif ($on && $customers->chatsForUsername($name) === []) {
                    $lines[] = 'The customer has not linked Telegram yet: send them a 🔗 Telegram invite.';
                }
                $this->say($chatId, implode("\n", $lines), strlen($name) <= 50 ? ['reply_markup' => ['inline_keyboard' => [
                    self::recordingButtons($name, $state, $on),
                ]]] : []);
                $this->notifyOtherAdmins($chatId, '📜 ' . self::e($this->actor) . ' turned call records ' . ($on ? 'on' : 'off') . ' in the bot for <code>' . self::e($name) . '</code>');
                return true;

            case 'sip_webrtc':
                $sip = $magnus->findSip((string) $action['sip']);
                if ($sip === null) {
                    throw new UserError('not_found', 'SIP account not found any more.');
                }
                $on = (bool) $action['on'];
                $result = $this->app->adminTools()->setWebrtc($sip, $on, $this->actor);
                $name = self::e((string) $sip['name']);
                $told = $this->tellWebrtcCustomer($result['sip'], $on);
                $lines = ['✅ WebRTC is <b>' . ($on ? 'on' : 'off') . '</b> for SIP <code>' . $name . '</code>.'];
                if ($result['codecs'] !== null) {
                    $lines[] = 'Codecs are now <code>' . self::e($result['codecs']) . '</code>.';
                }
                if ($on) {
                    $lines[] = $told > 0 ? 'The customer was told on Telegram how to use it.'
                        : 'The customer has no linked Telegram. Tell them: panel → SIP Users → select the line → Webphone.';
                    $lines[] = '<i>If the Webphone says it cannot connect to WSS, run magnus-webphone/setup.sh on the server once.</i>';
                } elseif ($told > 0) {
                    $lines[] = 'The customer was told on Telegram.';
                }
                $this->say($chatId, implode("\n", $lines));
                $this->notifyOtherAdmins($chatId, '🌐 ' . self::e($this->actor) . ' turned WebRTC ' . ($on ? 'on' : 'off') . ' for SIP <code>' . $name . '</code>');
                return true;

            case 'user_plan':
                $user = $this->payments()->lookupUser((string) $action['username']);
                if ($user === null) {
                    throw new UserError('unknown_user', 'Account not found any more.');
                }
                $this->updateMagnus('user', (int) $user['id'], ['id_plan' => (int) $action['plan']]);
                $this->say($chatId, '📦 Account <code>' . self::e((string) $user['username']) . '</code> is now on plan <b>' . self::e((string) $action['plan_name']) . '</b>.');
                $this->notifyOtherAdmins($chatId, '📦 ' . self::e($this->actor) . ' moved <code>' . self::e((string) $user['username']) . '</code> to plan ' . self::e((string) $action['plan_name']));
                $this->app->log('info', 'Admin changed a plan', ['user' => $user['username'], 'plan' => $action['plan'], 'admin' => $this->actor]);
                return true;

            case 'bank_approve':
            case 'bank_reject':
                $table = $this->app->db()->table('manual_payments');
                $approve = $action['type'] === 'bank_approve';
                $claimed = $this->app->db()->run(
                    'UPDATE ' . $table . " SET status = ?, decided_by = ?, decided_at = ? WHERE id = ? AND status = 'waiting'",
                    [$approve ? 'approving' : 'rejected', substr($this->actor, 0, 100), time(), (string) $action['id']]
                );
                $row = $this->app->db()->one('SELECT * FROM ' . $table . ' WHERE id = ?', [(string) $action['id']]);
                if (!$claimed || $row === null) {
                    $this->say($chatId, 'That transfer was already handled.');
                    return true;
                }
                $money = $this->payments()->money($row['amount'], false, (string) $row['currency']);
                if (!$approve) {
                    $this->say((string) $row['chat_id'], '❌ We could not confirm your bank transfer of ' . self::e($money) . ' (ref <code>' . self::e((string) $row['reference'])
                        . '</code>). Please contact support.', ['reply_markup' => ['inline_keyboard' => [[['text' => '🆘 Support', 'callback_data' => 'sup']]]]]);
                    $this->say($chatId, '❌ Rejected. The customer was told.');
                    $this->notifyOtherAdmins($chatId, '🏦 ' . self::e($this->actor) . ' rejected a bank transfer of ' . self::e($money) . ' for <code>' . self::e((string) $row['username']) . '</code>');
                    return true;
                }
                $order = $this->payments()->createManualOrder((string) $row['username'], (string) $row['amount'], (string) $row['chat_id'], (string) $row['reference']);
                $order = $this->payments()->markPaid((string) $order['id'], $this->actor);
                $this->app->db()->run('UPDATE ' . $table . " SET status = 'approved', order_id = ? WHERE id = ?", [(string) $order['id'], (string) $action['id']]);
                $this->say($chatId, $this->orderText($order, true));
                $this->notifyOtherAdmins($chatId, '🏦 ' . self::e($this->actor) . ' approved a bank transfer of ' . self::e($money) . ' for <code>' . self::e((string) $row['username']) . '</code>');
                return true;

            case 'promo_new':
                $this->app->promos()->create((string) $action['code'], (string) $action['percent'], (int) $action['uses'], (int) $action['days'], $this->actor);
                $this->say($chatId, '🎟 Promo code <code>' . self::e((string) $action['code']) . '</code> is active. Share this link: '
                    . self::e($this->app->baseUrl() . '/?promo=' . $action['code']));
                $this->notifyOtherAdmins($chatId, '🎟 ' . self::e($this->actor) . ' created promo code <code>' . self::e((string) $action['code']) . '</code> (+' . self::e((string) $action['percent']) . '%)');
                return true;

            case 'promo_off':
                $this->app->promos()->disable((string) $action['code'], $this->actor);
                $this->say($chatId, '⛔ Promo code <code>' . self::e((string) $action['code']) . '</code> disabled.');
                return true;
        }

        return false;
    }

    /**
     * MagnusBilling update with a friendly error (e.g. missing update permission).
     */
    private function updateMagnus(string $module, int $id, array $fields): void
    {
        try {
            $this->app->magnus()->updateRecord($module, $id, $fields);
        } catch (\Throwable $e) {
            if (stripos($e->getMessage(), 'invalid API action') !== false) {
                throw new UserError('missing_permission', 'The MagnusBilling API key has no update permission yet. Run install.sh again to grant it.', 503);
            }
            throw new UserError('billing_error', 'MagnusBilling: ' . $e->getMessage(), 502);
        }
    }

    // ------------------------------------------------- admin: account actions

    private function askSipPassword(string $chatId, string $query): void
    {
        $accounts = $this->app->adminTools()->findSipAccounts($query);
        if ($accounts === []) {
            $this->say($chatId, 'No SIP account found.');
            return;
        }
        if (count($accounts) > 1) {
            $buttons = [];
            foreach (array_slice($accounts, 0, 8) as $sip) {
                if (strlen((string) $sip['name']) <= 50) {
                    $buttons[] = [['text' => '🔑 ' . $sip['name'], 'callback_data' => 'adm:sippw:' . $sip['name']]];
                }
            }
            $this->say($chatId, 'Which SIP account?', ['reply_markup' => ['inline_keyboard' => $buttons]]);
            return;
        }
        $this->setSession($chatId, 'adm_sippw_custom', ['sip' => (string) $accounts[0]['name']]);
        $this->say($chatId, '🔑 New SIP password for <code>' . self::e((string) $accounts[0]['name']) . '</code>: type one (6–30 characters), or tap Generate.', ['reply_markup' => ['inline_keyboard' => [
            [['text' => '🎲 Generate password', 'callback_data' => 'adm:sippwgen:' . $accounts[0]['name']]],
            [['text' => 'Cancel', 'callback_data' => 'cancel']],
        ]]]);
    }

    private function confirmSipPassword(string $chatId, string $sip, ?string $password): void
    {
        if ($password === null) {
            do {
                $password = substr(str_replace(['+', '/', '='], '', base64_encode(random_bytes(12))), 0, 12);
            } while (!MagnusBilling::isSafeValue($password) || strlen($password) < 12);
        } else {
            $password = $this->app->adminTools()->normalizeNewPassword($password);
        }
        $this->askConfirm($chatId, '🔑 Set the SIP password of <code>' . self::e($sip) . '</code> to <code>' . self::e($password) . "</code>?\nPhones using the old password stop working until updated.", [
            'type' => 'sip_password', 'sip' => $sip, 'password' => $password,
        ]);
    }

    // ------------------------------------- admin: call recording and call records

    /** Recordings a customer may download per hour. */
    private static $recordingsPerHour = 30;

    /**
     * 🎙 Recording & CDR of one customer: whether their SIP lines record calls, and whether their bot shows detailed
     * call records (answered and failed calls, recordings), with a button to switch each.
     */
    private function sendRecordingStatus(string $chatId, string $username): void
    {
        if (trim($username) === '') {
            $this->say($chatId, "Usage: <code>/recording 100234</code>, <code>/recording 100234 on</code> or <code>off</code>\n"
                . 'and <code>/cdr 100234 on</code> or <code>off</code> for the call records in the customer\'s bot.');
            return;
        }
        $payments = $this->payments();
        $user = $payments->lookupUser($payments->normalizeUsername($username));
        if ($user === null) {
            $this->say($chatId, 'No account found with username <code>' . self::e($username) . '</code>.');
            return;
        }
        $name = (string) $user['username'];
        try {
            $state = AdminTools::recordingState($this->app->magnus()->sipAccountsForUser((int) $user['id']));
        } catch (\Throwable $e) {
            $state = null;
        }
        $cdr = $this->app->customers()->cdrAccess($name);
        $linked = $this->app->customers()->chatsForUsername($name) !== [];
        $format = strtolower(trim((string) ($user['mix_monitor_format'] ?? '')));
        $lines = [
            '🎙 <b>Recording &amp; call records</b> · <code>' . self::e($name) . '</code>',
            'Recording: ' . ($state === null ? 'unknown (no SIP lines, or MagnusBilling does not show it)' : self::recordingText($state))
                . ($state !== null && $state['on'] > 0 && $format !== '' ? ' · saved as ' . self::e($format) : ''),
            'Call records in the customer\'s bot: <b>' . ($cdr ? 'on' : 'off') . '</b>',
            'Telegram: ' . ($linked ? 'linked' : 'not linked (the customer cannot use the bot yet)'),
            '',
            'With both on, the customer taps 📞 My calls in the bot to see every call and download its recording.',
        ];
        $keyboard = [];
        if (strlen($name) <= 50) {
            $keyboard[] = self::recordingButtons($name, $state, $cdr);
            $keyboard[] = [['text' => '📞 Calls', 'callback_data' => 'adm:calls:' . $name], ['text' => '« Account', 'callback_data' => 'adm:account:' . $name]];
        }
        $this->say($chatId, implode("\n", $lines), ['reply_markup' => ['inline_keyboard' => array_values(array_filter($keyboard))]]);
    }

    /** "on (2 SIP lines)", "off", "on for 1 of 2 SIP lines". */
    private static function recordingText(array $state): string
    {
        if ($state['on'] === 0) {
            return '<b>off</b>';
        }
        if ($state['on'] === $state['total']) {
            return '<b>on</b> (' . $state['total'] . ' SIP line' . ($state['total'] === 1 ? '' : 's') . ')';
        }

        return '<b>on for ' . $state['on'] . ' of ' . $state['total'] . ' SIP lines</b>';
    }

    /**
     * [🎙 Enable/Disable recording] [📜 Enable/Disable CDR] for a username of at most 50 characters.
     *
     * @param array{on:int,total:int}|null $state
     * @return list<array{text:string,callback_data:string}>
     */
    private static function recordingButtons(string $username, ?array $state, bool $cdr): array
    {
        $row = [];
        if ($state !== null) {
            $row[] = ['text' => '🎙 ' . ($state['on'] === $state['total'] ? 'Disable' : 'Enable') . ' recording', 'callback_data' => 'adm:rec:' . $username];
        }
        $row[] = ['text' => '📜 ' . ($cdr ? 'Disable' : 'Enable') . ' CDR', 'callback_data' => 'adm:ucdr:' . $username];

        return $row;
    }

    /**
     * Asks to turn call recording on or off for all SIP lines of a customer. $on null switches it.
     */
    private function askRecording(string $chatId, string $username, ?bool $on): void
    {
        $payments = $this->payments();
        $user = trim($username) === '' ? null : $payments->lookupUser($payments->normalizeUsername($username));
        if ($user === null) {
            $this->say($chatId, trim($username) === '' ? 'Usage: <code>/recording 100234 on</code> or <code>off</code>'
                : 'No account found with username <code>' . self::e($username) . '</code>.');
            return;
        }
        $name = (string) $user['username'];
        try {
            $sips = $this->app->magnus()->sipAccountsForUser((int) $user['id']);
        } catch (\Throwable $e) {
            throw new UserError('billing_error', 'MagnusBilling: ' . $e->getMessage(), 502);
        }
        $state = AdminTools::recordingState($sips);
        if ($state === null) {
            $this->say($chatId, $sips === [] ? 'Account <code>' . self::e($name) . '</code> has no SIP lines.'
                : 'MagnusBilling does not show the recording setting of SIP lines, so it cannot be changed from here. Use MagnusBilling → SIP Users → Record call.');
            return;
        }
        $on = $on ?? $state['on'] < $state['total'];
        if ($on ? $state['on'] === $state['total'] : $state['on'] === 0) {
            $this->say($chatId, '🎙 Recording is already <b>' . ($on ? 'on' : 'off') . '</b> for <code>' . self::e($name) . '</code>.');
            return;
        }
        $customers = $this->app->customers();
        $linked = $customers->chatsForUsername($name) !== [];
        if ($on) {
            $format = strtolower(trim((string) ($user['mix_monitor_format'] ?? '')));
            $mp3 = $this->app->recordings()->converter() !== null;
            $text = '🎙 Record all calls of <code>' . self::e($name) . '</code>? (' . $state['total'] . ' SIP line' . ($state['total'] === 1 ? '' : 's') . ")\n"
                . ($mp3 ? 'Recordings are kept on the MagnusBilling server, and the bot sends them as MP3.'
                    : (array_key_exists('mix_monitor_format', $user) && in_array($format, ['', 'gsm', 'wav49'], true)
                        ? 'Recordings will be saved as WAV files (about 1 MB per call minute) so they play on phones.'
                        : 'Recordings are kept on the MagnusBilling server.'))
                . "\n" . ($customers->cdrAccess($name)
                    ? 'The customer can download them in the bot (📞 My calls).'
                    : 'To let the customer download them in the bot, also tap 📜 Enable CDR.')
                . ($linked ? "\nThe customer is told on Telegram." : '');
        } else {
            $text = '🎙 Stop recording the calls of <code>' . self::e($name) . "</code>?\nRecordings made so far are kept."
                . ($linked ? "\nThe customer is told on Telegram." : '');
        }
        $this->askConfirm($chatId, $text, ['type' => 'user_recording', 'username' => $name, 'on' => $on]);
    }

    /**
     * Asks to turn the detailed call records in a customer's bot on or off. $on null switches it.
     */
    private function askCdrAccess(string $chatId, string $username, ?bool $on): void
    {
        $payments = $this->payments();
        $user = trim($username) === '' ? null : $payments->lookupUser($payments->normalizeUsername($username));
        if ($user === null) {
            $this->say($chatId, trim($username) === '' ? 'Usage: <code>/cdr 100234 on</code> or <code>off</code>'
                : 'No account found with username <code>' . self::e($username) . '</code>.');
            return;
        }
        $name = (string) $user['username'];
        $current = $this->app->customers()->cdrAccess($name);
        $on = $on ?? !$current;
        if ($on === $current) {
            $this->say($chatId, '📜 Call records in the bot are already <b>' . ($on ? 'on' : 'off') . '</b> for <code>' . self::e($name) . '</code>.');
            return;
        }
        $text = $on
            ? '📜 Show detailed call records to <code>' . self::e($name) . "</code> in the bot?\n"
                . 'Under 📞 My calls they will see all their answered and failed calls, page by page, and download the recordings of recorded calls.'
            : '📜 Hide the detailed call records from <code>' . self::e($name) . "</code>?\n"
                . 'They keep the short list of their latest calls, without recordings.';
        $this->askConfirm($chatId, $text, ['type' => 'cdr_access', 'username' => $name, 'on' => $on]);
    }

    /** "📞 Allow caller ID change" or "📞 Lock caller ID" for the account card. */
    private static function callerIdAccessButton(string $username, bool $on): array
    {
        return ['text' => $on ? '📞 Lock caller ID (customer may change it now)' : '📞 Let customer change caller ID', 'callback_data' => 'adm:ucid:' . $username];
    }

    /**
     * Asks to let a customer change the caller ID of their own SIP lines, or to lock it again. $on null switches it.
     */
    private function askCallerIdAccess(string $chatId, string $username, ?bool $on): void
    {
        $payments = $this->payments();
        $user = trim($username) === '' ? null : $payments->lookupUser($payments->normalizeUsername($username));
        if ($user === null) {
            $this->say($chatId, trim($username) === '' ? 'Usage: <code>/cidaccess 100234 on</code> or <code>off</code>'
                : 'No account found with username <code>' . self::e($username) . '</code>.');
            return;
        }
        $name = (string) $user['username'];
        $current = $this->app->customers()->callerIdAccess($name);
        $on = $on ?? !$current;
        if ($on === $current) {
            $this->say($chatId, '📞 <code>' . self::e($name) . '</code> ' . ($on ? 'can already change' : 'cannot change') . ' their caller ID.',
                strlen($name) <= 50 ? ['reply_markup' => ['inline_keyboard' => [[self::callerIdAccessButton($name, $on)]]]] : []);
            return;
        }
        $text = $on
            ? '📞 Let <code>' . self::e($name) . "</code> change the caller ID of their SIP lines?\n"
                . 'They can do it in the customer panel (☎️ SIP lines) and here in the bot (👤 My account), up to 10 times an hour. '
                . 'You get a message for every change. Only allow it for customers you trust: they can show any number.'
            : '📞 Lock the caller ID of <code>' . self::e($name) . "</code>?\nThey can no longer change it. The current caller ID stays.";
        $this->askConfirm($chatId, $text, ['type' => 'cid_access', 'username' => $name, 'on' => $on]);
    }

    /**
     * 👤 My account → 📞 Change caller ID: pick the SIP line (when there are several), then type the number.
     */
    private function onCallerIdButton(string $chatId, string $line): void
    {
        $username = $this->app->customers()->linkedUsername($chatId);
        $user = $username !== null ? $this->payments()->lookupUser($username) : null;
        if ($user === null) {
            $this->say($chatId, 'Your Telegram is not linked to an account yet. Ask us for an invite link.');
            return;
        }
        if (!$this->app->customers()->callerIdAccess((string) $user['username'])) {
            $this->say($chatId, '📞 Changing the caller ID is not turned on for your account. Ask support if you need it.',
                ['reply_markup' => ['inline_keyboard' => [[['text' => '🆘 Support', 'callback_data' => 'sup']]]]]);
            return;
        }
        try {
            $sips = $this->app->magnus()->sipAccountsForUser((int) $user['id']);
        } catch (\Throwable $e) {
            $this->say($chatId, 'Your SIP lines could not be loaded right now. Please try again in a minute.');
            return;
        }
        if ($sips === []) {
            $this->say($chatId, 'Your account has no SIP line yet. Tap Support and we will set one up.');
            return;
        }
        $sip = null;
        if ($line === '' && count($sips) === 1) {
            $sip = $sips[0];
        }
        foreach ($sips as $row) {
            if ($line !== '' && strcasecmp((string) $row['name'], $line) === 0) {
                $sip = $row;
            }
        }
        if ($sip === null) {
            $keyboard = [];
            foreach (array_slice($sips, 0, 10) as $row) {
                if (strlen((string) $row['name']) <= 56) {
                    $keyboard[] = [['text' => '📞 ' . $row['name'] . ' · ' . ((string) ($row['callerid'] ?? '') !== '' ? $row['callerid'] : 'not set'), 'callback_data' => 'mycid:' . $row['name']]];
                }
            }
            $this->say($chatId, '📞 Which SIP line?', ['reply_markup' => ['inline_keyboard' => $keyboard]]);
            return;
        }
        $this->setSession($chatId, 'cust_cid', ['username' => (string) $user['username'], 'line' => (string) $sip['name']]);
        $this->say($chatId, '📞 Caller ID of SIP <code>' . self::e((string) $sip['name']) . '</code> is now <code>'
            . self::e((string) ($sip['callerid'] ?? '') !== '' ? (string) $sip['callerid'] : 'not set') . "</code>.\n"
            . 'Send the new number with country code, for example <code>14155550123</code>.', $this->cancelKeyboard());
    }

    /** The number the customer typed after 📞 Change caller ID. */
    private function callerIdTyped(string $chatId, array $data, string $text): void
    {
        $username = $this->app->customers()->linkedUsername($chatId);
        $user = $username !== null ? $this->payments()->lookupUser($username) : null;
        if ($user === null || strcasecmp((string) $user['username'], (string) ($data['username'] ?? '')) !== 0) {
            $this->clearSession($chatId);
            return;
        }
        try {
            $result = $this->app->adminTools()->customerSetCallerId($user, (string) ($data['line'] ?? ''), $text, 'bot');
        } catch (UserError $e) {
            if (in_array($e->errorCode, ['invalid_callerid', 'same_callerid'], true)) {
                $this->say($chatId, '❌ ' . self::e($e->getMessage()) . ' Send another number, or tap Cancel.', $this->cancelKeyboard());
                return;
            }
            $this->clearSession($chatId);
            throw $e;
        }
        $this->clearSession($chatId);
        $this->say($chatId, '✅ Caller ID of SIP <code>' . self::e((string) $result['sip']['name']) . '</code> is now <code>'
            . self::e((string) ($result['sip']['callerid'] ?? '')) . '</code>. Calls you make from now on show it.');
    }

    /**
     * Tells a customer's linked chats about a change.
     *
     * @return int chats told
     */
    private function tellCustomer(string $username, string $html, array $extra = []): int
    {
        $told = 0;
        foreach ($this->app->customers()->chatsForUsername($username) as $chat) {
            try {
                $this->say($chat, $html, $extra);
                $told++;
            } catch (\Throwable $e) {
                $this->app->log('warning', 'Customer notice not sent', ['chat' => $chat, 'error' => $e->getMessage()]);
            }
        }

        return $told;
    }

    // ------------------------------------------- customer: call records (CDR)

    /**
     * 📞 My calls. Customers with call records turned on (by an admin) see all their answered or failed calls, page by
     * page, with a 🎙 button for each recorded call. Everyone else gets the short list of latest calls.
     */
    private function sendMyCalls(string $chatId, bool $failed, int $before): void
    {
        $customers = $this->app->customers();
        $username = $customers->linkedUsername($chatId);
        if ($username === null) {
            return;
        }
        if (!$customers->cdrAccess($username)) {
            $this->sendCalls($chatId, $username, false);
            return;
        }
        $log = $this->app->callLog();
        try {
            $page = $log->recent($failed, $username, max(0, $before));
            $today = !$failed && $before === 0 && $page['found'] ? $log->today($page['username']) : null;
        } catch (\Throwable $e) {
            $this->app->log('warning', 'Customer call records unavailable', ['user' => $username, 'error' => $e->getMessage()]);
            $this->sendCalls($chatId, $username, false);
            return;
        }
        if (!$page['found']) {
            $this->say($chatId, 'Account not found.');
            return;
        }
        $username = $page['username'];
        $recordings = $failed ? [] : $this->app->recordings()->find($username, array_column($page['calls'], 'uniqueid'));
        $lines = [($failed ? '❌ <b>Calls that did not connect</b>' : '📞 <b>Your calls</b>') . ' · <code>' . self::e($username) . '</code>'];
        if ($today !== null) {
            $lines[] = 'Today: ' . $today['answered'] . ' call' . ($today['answered'] === 1 ? '' : 's') . ' · '
                . self::totalTime($today['seconds']) . ' · ' . self::e(number_format($today['cost'], 2)) . ' spent';
        } elseif ($before > 0) {
            $lines[] = 'Older calls';
        }
        if ($page['calls'] === []) {
            $lines[] = '';
            $lines[] = $before > 0 ? 'No older calls.' : ($failed ? 'No failed calls.' : 'No calls yet.');
        }
        $recButtons = [];
        foreach ($page['calls'] as $call) {
            $mark = '';
            if (isset($recordings[$call['uniqueid']])) {
                $recButtons[] = ['text' => '🎙 ' . (count($recButtons) + 1), 'callback_data' => 'mr:' . $call['id']];
                $mark = ' · 🎙' . count($recButtons);
            }
            $lines[] = '';
            $lines[] = self::e(self::callTime($call['time'])) . ' · ' . self::e(self::callPlace($call))
                . ($call['sip'] !== '' && $call['sip'] !== $username ? ' · line ' . self::e($call['sip']) : '');
            $lines[] = '<code>' . self::e($call['number']) . '</code> · '
                . ($failed ? self::e($call['status']) : self::callLength($call['seconds']) . ' · ' . self::e(number_format($call['cost'], 4))) . $mark;
        }
        if ($recButtons !== []) {
            $lines[] = '';
            $lines[] = '🎙 Tap a number to get the recording of that call.';
        }
        $keyboard = array_chunk($recButtons, 5);
        $kind = $failed ? 'f' : 'a';
        $row = [];
        if ($page['more'] && $page['calls'] !== []) {
            $row[] = ['text' => '⬅️ Older', 'callback_data' => 'mc:' . $kind . ':' . end($page['calls'])['id']];
        }
        $row[] = ['text' => '🔄 Refresh', 'callback_data' => 'mc:' . $kind . ':0'];
        $keyboard[] = $row;
        $keyboard[] = [$failed ? ['text' => '📞 Answered calls', 'callback_data' => 'mc:a:0'] : ['text' => '❌ Failed calls', 'callback_data' => 'mc:f:0']];
        $this->say($chatId, implode("\n", $lines), ['reply_markup' => ['inline_keyboard' => $keyboard]]);
    }

    /** 🎙 button in 📞 My calls: sends the recording of one of the customer's own calls. */
    private function sendMyRecording(string $chatId, int $callId): void
    {
        $customers = $this->app->customers();
        $username = $customers->linkedUsername($chatId);
        if ($username === null) {
            return;
        }
        if (!$customers->cdrAccess($username)) {
            $this->say($chatId, 'Call recordings are not available on your account. Please contact support.');
            return;
        }
        if (!$this->app->db()->rateLimit('recdl:' . strtolower($username), self::$recordingsPerHour, 3600)) {
            $this->say($chatId, 'You downloaded many recordings in the last hour. Please try again later.');
            return;
        }
        try {
            $call = $this->app->callLog()->answered($callId, $username);
        } catch (\Throwable $e) {
            $this->app->log('warning', 'Customer call records unavailable', ['user' => $username, 'error' => $e->getMessage()]);
            $this->say($chatId, 'Call recordings are unavailable right now. Please try again later.');
            return;
        }
        if ($call === null) {
            $this->say($chatId, 'That call was not found on your account.');
            return;
        }
        $this->sendRecordingFile($chatId, $call);
    }

    /**
     * Sends the recording of a call (as returned by CallLog::answered) to a chat: an MP3 when ffmpeg is installed,
     * otherwise the file as MagnusBilling saved it.
     *
     * @param array<string,mixed> $call
     */
    private function sendRecordingFile(string $chatId, array $call): void
    {
        $recordings = $this->app->recordings();
        $uniqueid = (string) $call['uniqueid'];
        $path = $uniqueid === '' ? null : ($recordings->find((string) $call['username'], [$uniqueid])[$uniqueid] ?? null);
        if ($path === null) {
            $this->say($chatId, '🎙 There is no recording of this call. Only calls made while recording is on are recorded.');
            return;
        }
        $file = null;
        try {
            $file = $recordings->forTelegram($path);
            $size = (int) filesize($file['path']);
            if ($size > Recordings::TELEGRAM_MAX_BYTES) {
                $this->say($chatId, '🎙 This recording is too big to send in Telegram (' . number_format($size / 1048576, 1)
                    . ' MB). You can download it in the customer panel: CDR → select the call → Download REC.');
                return;
            }
            $number = (string) $call['number'];
            $stamp = (string) preg_replace('/\D/', '', (string) $call['time']);
            $name = 'call-' . preg_replace('/\D/', '', $number) . '-' . substr($stamp, 0, 8) . '-' . substr($stamp, 8, 4)
                . ($file['mp3'] ? '.mp3' : '.' . strtolower(pathinfo($path, PATHINFO_EXTENSION)));
            $caption = '🎙 ' . self::e(self::callTime((string) $call['time'])) . ' · <code>' . self::e($number) . '</code> · '
                . self::e(self::callPlace($call)) . ' · ' . self::callLength((int) $call['seconds']);
            if ($file['mp3']) {
                $this->tg()->sendAudio($chatId, $file['path'], $caption, $name, 'Call to ' . $number);
            } else {
                $this->tg()->sendDocument($chatId, $file['path'], $caption
                    . ($file['plays'] ? '' : "\n<i>Play it with an app such as VLC.</i>"), $name);
            }
            $this->app->log('info', 'Call recording sent', ['call' => $call['id'], 'user' => $call['username'], 'chat' => $chatId, 'mp3' => $file['mp3']]);
        } catch (\Throwable $e) {
            $this->app->log('warning', 'Call recording not sent', ['call' => $call['id'], 'error' => $e->getMessage()]);
            $this->say($chatId, 'Sorry, the recording could not be sent right now. Please try again later.');
        } finally {
            if ($file !== null && $file['temporary']) {
                @unlink($file['path']);
            }
        }
    }

    // --------------------------------------- admin: browser calling (WebRTC)

    /**
     * The SIP accounts of a SIP or account username, each with its WebRTC setting and an enable/disable button.
     */
    private function sendWebrtc(string $chatId, string $query): void
    {
        $query = trim($query);
        if ($query === '') {
            $this->say($chatId, 'Usage: <code>/webrtc 100234</code> (SIP username or account username), or <code>/webrtc 100234 on</code> / <code>off</code>');
            return;
        }
        $accounts = $this->app->adminTools()->findSipAccounts($query);
        if ($accounts === []) {
            $this->say($chatId, 'No SIP account found for <code>' . self::e($query) . '</code>.');
            return;
        }
        if (AdminTools::webrtcOn($accounts[0]) === null) {
            $this->say($chatId, self::e(AdminTools::WEBRTC_UNSUPPORTED));
            return;
        }
        $lines = ['🌐 <b>WebRTC (browser calling)</b>', 'With it on, the customer calls from the panel: SIP Users → select the line → Webphone.', ''];
        $buttons = [];
        foreach ($accounts as $sip) {
            $on = AdminTools::webrtcOn($sip) === true;
            $owner = (string) ($sip['idUserusername'] ?? ($sip['accountcode'] ?? ''));
            $lines[] = ($on ? '🟢' : '⚪️') . ' SIP <code>' . self::e((string) $sip['name']) . '</code>'
                . ($owner !== '' && $owner !== (string) $sip['name'] ? ' · account <code>' . self::e($owner) . '</code>' : '')
                . ': <b>' . ($on ? 'on' : 'off') . '</b>';
            if (count($buttons) < 8 && strlen((string) $sip['name']) <= 50) {
                $buttons[] = [self::webrtcButton($sip, count($accounts) > 1)];
            }
        }
        $buttons[] = [['text' => '« Admin panel', 'callback_data' => 'adm:panel']];
        $this->say($chatId, implode("\n", $lines), ['reply_markup' => ['inline_keyboard' => $buttons]]);
    }

    /**
     * "🌐 Enable WebRTC" / "🌐 Disable WebRTC" button for a SIP account (the name is at most 50 characters).
     *
     * @param array<string,mixed> $sip
     * @return array{text:string, callback_data:string}
     */
    private static function webrtcButton(array $sip, bool $withName): array
    {
        $on = AdminTools::webrtcOn($sip) === true;

        return [
            'text' => '🌐 ' . ($on ? 'Disable' : 'Enable') . ' WebRTC' . ($withName ? ' for ' . $sip['name'] : ''),
            'callback_data' => 'adm:webrtc:' . $sip['name'],
        ];
    }

    /**
     * Asks to turn WebRTC on or off for one SIP account. $on null switches it.
     */
    private function askWebrtc(string $chatId, string $query, ?bool $on): void
    {
        $query = trim($query);
        if ($query === '') {
            $this->sendWebrtc($chatId, '');
            return;
        }
        $accounts = $this->app->adminTools()->findSipAccounts($query);
        if (count($accounts) !== 1) {
            $this->sendWebrtc($chatId, $query); // not found, or several lines: list them with a button each
            return;
        }
        $sip = $accounts[0];
        $name = (string) $sip['name'];
        $state = AdminTools::webrtcOn($sip);
        if ($state === null) {
            $this->say($chatId, self::e(AdminTools::WEBRTC_UNSUPPORTED));
            return;
        }
        $on = $on ?? !$state;
        if ($on === $state) {
            $this->say($chatId, '🌐 WebRTC is already <b>' . ($on ? 'on' : 'off') . '</b> for SIP <code>' . self::e($name) . '</code>.');
            return;
        }
        if ($on) {
            $allow = trim((string) ($sip['allow'] ?? ''));
            $text = '🌐 Enable WebRTC for SIP <code>' . self::e($name) . "</code>?\n"
                . "The customer can then call from the browser: panel → SIP Users → select the line → Webphone.\n"
                . '⚠️ While it is on, SIP apps (Zoiper, MicroSIP…) can still log in with this line, but their calls fail. '
                . 'If the customer also uses a SIP app, give the browser a separate SIP line.'
                . (AdminTools::browserCodecs($allow) !== null
                    ? "\nIts codecs (<code>" . self::e($allow) . "</code>) don't work in browsers, so alaw and ulaw will be added." : '');
        } else {
            $text = '🌐 Disable WebRTC for SIP <code>' . self::e($name) . "</code>?\nThe Webphone stops working for this line, and SIP apps can call with it again.";
        }
        $this->askConfirm($chatId, $text, ['type' => 'sip_webrtc', 'sip' => $name, 'on' => $on]);
    }

    /**
     * Tells the customer's linked Telegram chats that browser calling is on or off.
     *
     * @param array<string,mixed> $sip
     * @return int chats told
     */
    private function tellWebrtcCustomer(array $sip, bool $on): int
    {
        $owner = (string) ($sip['idUserusername'] ?? ($sip['accountcode'] ?? ''));
        $chats = $owner === '' ? [] : $this->app->customers()->chatsForUsername($owner);
        $line = '<code>' . self::e((string) $sip['name']) . '</code>';
        $text = $on
            ? '🌐 <b>Browser calling is on</b> for your SIP line ' . $line . ".\n"
                . "Log in to the customer panel, open <b>SIP Users</b>, select the line and tap <b>Webphone</b>. Allow the microphone when your browser asks.\n"
                . 'While browser calling is on, use this line in the browser only: calls from SIP apps with it will not go through.'
            : '🌐 Browser calling is off for your SIP line ' . $line . '. You can use it in your SIP app again.';
        $url = $this->app->panelLoginUrl();
        $extra = $on && preg_match('#^https://#i', $url) ? ['reply_markup' => ['inline_keyboard' => [[['text' => '🌐 Open the panel', 'url' => $url]]]]] : [];
        $told = 0;
        foreach ($chats as $chat) {
            try {
                $this->say($chat, $text, $extra);
                $told++;
            } catch (\Throwable $e) {
                $this->app->log('warning', 'WebRTC notice not sent', ['chat' => $chat, 'error' => $e->getMessage()]);
            }
        }

        return $told;
    }

    private function askPlan(string $chatId, string $username): void
    {
        try {
            $plans = $this->app->magnus()->plans();
        } catch (\Throwable $e) {
            $plans = [];
        }
        $buttons = [];
        foreach (array_slice($plans, 0, 10) as $plan) {
            if (isset($plan['id'], $plan['name']) && strlen($username) <= 40) {
                $buttons[] = [['text' => '📦 ' . $plan['name'], 'callback_data' => 'adm:setplan:' . (int) $plan['id'] . ':' . $username]];
            }
        }
        if ($buttons === []) {
            $this->say($chatId, 'No plans found in MagnusBilling.');
            return;
        }
        $buttons[] = [['text' => 'Cancel', 'callback_data' => 'cancel']];
        $this->say($chatId, '📦 New plan for <code>' . self::e($username) . '</code>?', ['reply_markup' => ['inline_keyboard' => $buttons]]);
    }

    private function confirmPlan(string $chatId, string $username, int $planId): void
    {
        $name = '#' . $planId;
        try {
            foreach ($this->app->magnus()->plans() as $plan) {
                if ((int) ($plan['id'] ?? 0) === $planId) {
                    $name = (string) $plan['name'];
                }
            }
        } catch (\Throwable $e) {
        }
        $this->askConfirm($chatId, '📦 Move <code>' . self::e($username) . '</code> to plan <b>' . self::e($name) . '</b>?', [
            'type' => 'user_plan', 'username' => $username, 'plan' => $planId, 'plan_name' => $name,
        ]);
    }

    private function sendLiveCalls(string $chatId): void
    {
        try {
            $calls = $this->app->magnus()->liveCalls(30);
        } catch (\Throwable $e) {
            $this->say($chatId, 'Live calls are unavailable right now.');
            return;
        }
        if ($calls === []) {
            $this->say($chatId, '📞 No calls in progress.', ['reply_markup' => ['inline_keyboard' => [[['text' => '🔄 Refresh', 'callback_data' => 'adm:live']]]]]);
            return;
        }
        $lines = ['📞 <b>Live calls</b> (' . count($calls) . ')'];
        foreach (array_slice($calls, 0, 25) as $call) {
            $seconds = (int) ($call['duration'] ?? 0);
            $lines[] = '<code>' . self::e((string) ($call['sip_account'] ?? '?')) . '</code> → ' . self::e((string) ($call['ndiscado'] ?? ''))
                . ' · ' . sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60) . ' · ' . self::e((string) ($call['status'] ?? ''));
        }
        $this->say($chatId, implode("\n", $lines), ['reply_markup' => ['inline_keyboard' => [[['text' => '🔄 Refresh', 'callback_data' => 'adm:live']]]]]);
    }

    // ------------------------------------------------ admin: call records (CDR)

    /**
     * Answered calls (pkg_cdr) or failed calls (pkg_cdr_failed): who called, which country, the number, and the
     * length and cost or why it failed. $arg is "<older than id>:<username>" from the buttons; both are optional.
     */
    private function sendCallRecords(string $chatId, bool $failed, string $arg): void
    {
        [$before, $username] = array_pad(explode(':', $arg, 2), 2, '');
        $before = max(0, (int) $before);
        $log = $this->app->callLog();
        try {
            $page = $log->recent($failed, $username, $before);
            $today = $page['found'] && $before === 0 ? $log->today($page['username']) : null;
        } catch (\Throwable $e) {
            $this->app->log('warning', 'Call records unavailable', ['error' => $e->getMessage()]);
            $this->say($chatId, '📞 Call records are unavailable: the bot cannot read the MagnusBilling database. '
                . 'It needs to run on the MagnusBilling server, like the fraud guard.');
            return;
        }
        if (!$page['found']) {
            $this->say($chatId, 'No account found with username <code>' . self::e($username) . '</code>.');
            return;
        }
        $username = $page['username'];
        $lines = [($failed ? '❌ <b>Failed calls</b>' : '📞 <b>Recent calls</b>') . ($username !== '' ? ' · <code>' . self::e($username) . '</code>' : '')];
        if ($today !== null) {
            $total = $today['answered'] + $today['failed'];
            $lines[] = 'Today: ' . $today['answered'] . ' answered · ' . self::totalTime($today['seconds']) . ' · '
                . self::e(number_format($today['cost'], 2)) . ' spent · ' . $today['failed'] . ' failed'
                . ($total > 0 ? ' (' . (int) round($today['answered'] * 100 / $total) . '% answered)' : '');
        } else {
            $lines[] = 'Older calls';
        }
        if ($page['calls'] === []) {
            $lines[] = '';
            $lines[] = $before > 0 ? 'No older calls.' : ($failed ? 'No failed calls.' : 'No calls yet.');
        }
        // Recorded calls get a 🎙 number; full admins can tap it to get the recording.
        $recorded = [];
        if (!$failed) {
            $byUser = [];
            foreach ($page['calls'] as $call) {
                $byUser[$call['username']][] = $call['uniqueid'];
            }
            foreach ($byUser as $owner => $uniqueids) {
                $recorded += $this->app->recordings()->find((string) $owner, $uniqueids);
            }
        }
        $recButtons = [];
        foreach ($page['calls'] as $call) {
            $mark = '';
            if (isset($recorded[$call['uniqueid']])) {
                $recButtons[] = ['text' => '🎙 ' . (count($recButtons) + 1), 'callback_data' => 'adm:recdl:' . $call['id']];
                $mark = ' · 🎙' . count($recButtons);
            }
            $lines[] = '';
            $lines[] = self::e(self::callTime($call['time'])) . ' · <b>' . self::e($call['username']) . '</b>'
                . ($call['sip'] !== '' && $call['sip'] !== $call['username'] ? ' (' . self::e($call['sip']) . ')' : '')
                . ' → ' . self::e(self::callPlace($call));
            $lines[] = '<code>' . self::e($call['number']) . '</code> · ' . ($failed
                ? self::e($call['status']) . ($call['trunk'] !== '' ? ' · trunk ' . self::e($call['trunk']) : '')
                : self::callLength($call['seconds']) . ' · ' . self::e(number_format($call['cost'], 4))) . $mark;
        }

        $kind = $failed ? 'cdrf' : 'cdr';
        $rows = $this->app->isAdminChat($chatId) ? array_chunk($recButtons, 5) : [];
        $row = [];
        if ($page['more'] && $page['calls'] !== []) {
            $row[] = ['text' => '⬅️ Older', 'callback_data' => 'adm:' . $kind . ':' . end($page['calls'])['id'] . ':' . $username];
        }
        $row[] = ['text' => '🔄 Refresh', 'callback_data' => 'adm:' . $kind . ':0:' . $username];
        $rows[] = $row;
        $row = [$failed
            ? ['text' => '📞 Answered calls', 'callback_data' => 'adm:cdr:0:' . $username]
            : ['text' => '❌ Failed calls', 'callback_data' => 'adm:cdrf:0:' . $username]];
        if ($username === '') {
            $row[] = ['text' => '🌍 By country today', 'callback_data' => 'adm:cdrc'];
        }
        $rows[] = $row;
        // Telegram allows 64 bytes of button data: leave out buttons for very long usernames.
        $rows = array_map(static function (array $buttons): array {
            return array_values(array_filter($buttons, static function (array $button): bool {
                return strlen($button['callback_data']) <= 64;
            }));
        }, $rows);
        $this->say($chatId, implode("\n", $lines), ['reply_markup' => ['inline_keyboard' => array_values(array_filter($rows))]]);
    }

    /** Today's calls by country: answered, minutes, cost and failed. */
    private function sendCallCountries(string $chatId): void
    {
        try {
            $summary = $this->app->callLog()->countriesToday();
        } catch (\Throwable $e) {
            $this->app->log('warning', 'Call records unavailable', ['error' => $e->getMessage()]);
            $this->say($chatId, '📞 Call records are unavailable: the bot cannot read the MagnusBilling database.');
            return;
        }
        $lines = ['🌍 <b>Calls by country today</b>'];
        if ($summary['countries'] === []) {
            $lines[] = 'No calls today yet.';
        }
        foreach (array_slice($summary['countries'], 0, 25) as $country) {
            $total = $country['answered'] + $country['failed'];
            $lines[] = $country['flag'] . ' <b>' . self::e($country['name']) . '</b>: ' . $country['answered'] . ' answered'
                . ($country['answered'] > 0 ? ' · ' . self::totalTime($country['seconds']) . ' · ' . self::e(number_format($country['cost'], 2)) : '')
                . ($country['failed'] > 0 ? ' · ' . $country['failed'] . ' failed (' . (int) round($country['answered'] * 100 / $total) . '% answered)' : '');
        }
        if (count($summary['countries']) > 25) {
            $lines[] = '… and ' . (count($summary['countries']) - 25) . ' more';
        }
        if ($summary['capped']) {
            $lines[] = '<i>Counted from the first ' . number_format(CallLog::SUMMARY_MAX) . ' calls of the day.</i>';
        }
        $this->say($chatId, implode("\n", $lines), ['reply_markup' => ['inline_keyboard' => [[
            ['text' => '🔄 Refresh', 'callback_data' => 'adm:cdrc'],
            ['text' => '📞 Recent calls', 'callback_data' => 'adm:cdr'],
            ['text' => '❌ Failed', 'callback_data' => 'adm:cdrf'],
        ]]]]);
    }

    /** "🇬🇧 United Kingdom", with the rate plan's destination name when it adds something ("UK Mobile"). */
    private static function callPlace(array $call): string
    {
        $destination = (string) $call['destination'];
        $country = $call['country'];
        if ($country === null) {
            return $destination !== '' ? $destination : 'unknown country';
        }
        $place = $country['name'];
        if ($destination !== '' && strcasecmp($destination, $place) !== 0) {
            $place = stripos($destination, $place) !== false ? $destination : $place . ' · ' . $destination;
        }

        return $country['flag'] . ' ' . $place;
    }

    /** "14:02" for today, "29 Nov 14:02" before. */
    private static function callTime(string $time): string
    {
        $ts = strtotime($time);
        if ($ts === false) {
            return $time;
        }

        return date('Y-m-d', $ts) === date('Y-m-d') ? date('H:i', $ts) : date('j M H:i', $ts);
    }

    /** "3:12", or "1:02:03" for an hour or more. */
    private static function callLength(int $seconds): string
    {
        return $seconds >= 3600
            ? sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60)
            : sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    /** "4h 12m" or "37m". */
    private static function totalTime(int $seconds): string
    {
        $minutes = (int) round($seconds / 60);

        return $minutes >= 60 ? intdiv($minutes, 60) . 'h ' . ($minutes % 60) . 'm' : $minutes . 'm';
    }

    // ------------------------------------------------------- admin: promos

    private function sendPromos(string $chatId): void
    {
        $rows = $this->app->promos()->all();
        $lines = ['🎟 <b>Promo codes</b>'];
        $buttons = [[['text' => '➕ New promo code', 'callback_data' => 'adm:promonew']]];
        foreach ($rows as $row) {
            $state = !(int) $row['active'] ? 'off' : ($row['expires_at'] !== null && (int) $row['expires_at'] < time() ? 'expired' : 'active');
            $lines[] = '<code>' . self::e((string) $row['code']) . '</code> · +' . self::e(rtrim(rtrim((string) $row['percent'], '0'), '.')) . '% · used '
                . (int) $row['uses'] . ((int) $row['max_uses'] > 0 ? '/' . (int) $row['max_uses'] : '')
                . ($row['expires_at'] !== null ? ' · until ' . date('d M', (int) $row['expires_at']) : '') . ' · ' . $state;
            if ($state === 'active' && count($buttons) < 8) {
                $buttons[] = [['text' => '⛔ Disable ' . $row['code'], 'callback_data' => 'adm:promooff:' . $row['code']]];
            }
        }
        if ($rows === []) {
            $lines[] = 'No codes yet.';
        }
        $buttons[] = [['text' => '« Admin panel', 'callback_data' => 'adm:panel']];
        $this->say($chatId, implode("\n", $lines), ['reply_markup' => ['inline_keyboard' => $buttons]]);
    }

    /**
     * New promo wizard: code -> percent -> max uses -> days valid -> confirm.
     */
    private function promoStep(string $chatId, array $session, string $input): void
    {
        $data = $session['data'];
        switch ($session['state']) {
            case 'adm_promo_code':
                $data['code'] = Promos::normalizeCode($input);
                $this->setSession($chatId, 'adm_promo_percent', $data);
                $this->say($chatId, "🎟 <b>New promo code</b> (2/4)\nExtra credit in percent (1–100), e.g. <code>10</code>.", $this->cancelKeyboard());
                return;
            case 'adm_promo_percent':
                $percent = (float) str_replace(['%', ','], ['', '.'], trim($input));
                if ($percent <= 0 || $percent > 100) {
                    throw new UserError('invalid_percent', 'Send a number from 1 to 100.');
                }
                $data['percent'] = rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.');
                $this->setSession($chatId, 'adm_promo_uses', $data);
                $this->say($chatId, "🎟 <b>New promo code</b> (3/4)\nHow many top-ups can use it? Tap or type a number.", ['reply_markup' => ['inline_keyboard' => [
                    [['text' => '10', 'callback_data' => 'adm:promouses:10'], ['text' => '50', 'callback_data' => 'adm:promouses:50'], ['text' => '100', 'callback_data' => 'adm:promouses:100']],
                    [['text' => 'Unlimited', 'callback_data' => 'adm:promouses:0']],
                    [['text' => 'Cancel', 'callback_data' => 'cancel']],
                ]]]);
                return;
            case 'adm_promo_uses':
                if (!preg_match('/^\d{1,6}$/', trim($input))) {
                    throw new UserError('invalid_number', 'Send a whole number, or tap Unlimited.');
                }
                $data['uses'] = (int) $input;
                $this->setSession($chatId, 'adm_promo_days', $data);
                $this->say($chatId, "🎟 <b>New promo code</b> (4/4)\nHow many days is it valid?", ['reply_markup' => ['inline_keyboard' => [
                    [['text' => '7 days', 'callback_data' => 'adm:promodays:7'], ['text' => '30 days', 'callback_data' => 'adm:promodays:30'], ['text' => '90 days', 'callback_data' => 'adm:promodays:90']],
                    [['text' => 'No expiry', 'callback_data' => 'adm:promodays:0']],
                    [['text' => 'Cancel', 'callback_data' => 'cancel']],
                ]]]);
                return;
            case 'adm_promo_days':
                if (!preg_match('/^\d{1,4}$/', trim($input))) {
                    throw new UserError('invalid_number', 'Send a number of days, or tap No expiry.');
                }
                $data['days'] = (int) $input;
                $this->clearSession($chatId);
                $this->askConfirm($chatId, implode("\n", [
                    '🎟 <b>Create promo code?</b>',
                    'Code: <code>' . self::e((string) $data['code']) . '</code>',
                    'Extra credit: +' . self::e((string) $data['percent']) . '%',
                    'Uses: ' . ((int) $data['uses'] > 0 ? (int) $data['uses'] : 'unlimited'),
                    'Valid: ' . ((int) $data['days'] > 0 ? (int) $data['days'] . ' days' : 'no expiry'),
                ]), ['type' => 'promo_new'] + $data);
                return;
        }
    }
}
