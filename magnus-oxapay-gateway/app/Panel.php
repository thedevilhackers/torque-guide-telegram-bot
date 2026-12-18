<?php

declare(strict_types=1);

namespace Gateway;

/**
 * The customer-panel add-on: a page shown inside the MagnusBilling panel (through its "Extra" menu slots)
 * with the customer's balance, a crypto top-up, a Connect Telegram button and two-step login.
 *
 * Every action works only on the account of the person logged in to the panel (see MagnusSession).
 */
final class Panel
{
    /** How long a new two-step key waits for its first code. */
    private const SETUP_TTL = 900;

    /** @var App */
    private $app;

    /** @var array{id_user:int, username:string, is_client:bool, is_admin:bool, session_id:string, actions?:array<string,string>} */
    private $session;

    /** @var MagnusDb */
    private $magnus;

    /** @var array<string,mixed>|null */
    private $user;

    /**
     * @param array{id_user:int, username:string, is_client:bool, is_admin:bool, session_id:string, actions?:array<string,string>} $session
     */
    public function __construct(App $app, array $session, ?MagnusDb $magnus = null)
    {
        $this->app = $app;
        $this->session = $session;
        $this->magnus = $magnus ?? new MagnusDb($app);
    }

    /**
     * The logged-in account, re-read from MagnusBilling (the session alone is not trusted for the username).
     *
     * @return array<string,mixed>
     */
    public function account(): array
    {
        if ($this->user === null) {
            $user = $this->magnus->user($this->session['id_user']);
            if ($user === null || strcasecmp((string) $user['username'], $this->session['username']) !== 0) {
                throw new UserError('not_logged_in', 'Please log in to the customer panel again.', 401);
            }
            if ((int) ($user['active'] ?? 1) !== 1) {
                throw new UserError('account_disabled', 'This account is disabled. Please contact support.', 403);
            }
            $this->user = $user;
        }

        return $this->user;
    }

    public function username(): string
    {
        return (string) $this->account()['username'];
    }

    public function isAdmin(): bool
    {
        return $this->session['is_admin'];
    }

    /**
     * The admin tools (dashboard, customers, inbox, messages, all calls). Only for MagnusBilling admins.
     */
    public function admin(): AdminPanel
    {
        if (!$this->isAdmin()) {
            throw new UserError('forbidden', 'Only admins can open this.', 403);
        }

        return new AdminPanel($this->app, $this->magnus, $this->username(), (array) ($this->session['actions'] ?? []));
    }

    /**
     * Token for the page's own requests: tied to this panel login, so other sites cannot use it.
     */
    public function csrfToken(): string
    {
        return hash_hmac('sha256', $this->session['session_id'] . '|' . $this->session['id_user'], $this->secret());
    }

    public function checkCsrf(?string $token): void
    {
        if ($token === null || !hash_equals($this->csrfToken(), $token)) {
            throw new UserError('bad_request', 'This page has expired. Reload it and try again.', 403);
        }
    }

    // ------------------------------------------------------------------ data

    /**
     * @return array<string,mixed> everything the page shows
     */
    /**
     * The customer's SIP lines, without passwords (sipSecret() shows one when asked).
     *
     * @return list<array{id:int, name:string, callerid:string, codecs:string, webrtc:bool, status:string}>
     */
    public function sipLines(): array
    {
        $user = $this->account();
        $lines = [];
        foreach ($this->app->magnus()->sipAccountsForUser((int) $user['id']) as $row) {
            $status = strtolower(trim((string) ($row['lineStatus'] ?? '')));
            $lines[] = [
                'id' => (int) ($row['id'] ?? 0),
                'name' => (string) ($row['name'] ?? ''),
                'callerid' => (string) ($row['callerid'] ?? ''),
                'codecs' => (string) ($row['allow'] ?? ''),
                'webrtc' => strtolower((string) ($row['webrtc'] ?? 'no')) === 'yes',
                'status' => $status === '' ? '' : (strpos($status, 'unreg') !== false || strpos($status, 'unavail') !== false ? 'offline' : 'online'),
            ];
        }

        return $lines;
    }

    /** The password of one of the customer's own SIP lines. */
    public function sipSecret(int $id): string
    {
        if (!$this->app->db()->rateLimit('panel_sip:' . strtolower($this->session['username']), 30, 600)) {
            throw new UserError('rate_limited', 'Too many requests. Please wait a few minutes.', 429);
        }
        $user = $this->account();
        foreach ($this->app->magnus()->sipAccountsForUser((int) $user['id']) as $row) {
            if ((int) ($row['id'] ?? 0) === $id && $id > 0) {
                return (string) ($row['secret'] ?? '');
            }
        }

        throw new UserError('not_found', 'That SIP line is not on your account.', 404);
    }

    /**
     * Where customers put the SIP server: panel.sip_server, else this site's domain without "www.".
     *
     * @return array{server:string, port:string}
     */
    public function sipServer(): array
    {
        $server = trim((string) ($this->app->config['panel']['sip_server'] ?? ''));
        if ($server === '') {
            $host = strtolower((string) strtok((string) ($_SERVER['HTTP_HOST'] ?? ''), ':'));
            $server = preg_replace('/^www\./', '', $host) ?? '';
        }
        $port = trim((string) ($this->app->config['panel']['sip_port'] ?? ''));

        return ['server' => $server, 'port' => $port !== '' ? $port : '5060'];
    }

    public function overview(): array
    {
        $user = $this->account();
        $payments = $this->app->payments();
        $orders = array_map(static function (array $order) use ($payments): array {
            return [
                'id' => (string) $order['id'],
                'amount' => $payments->orderMoney($order),
                'status' => (string) $order['status'],
                'label' => Payments::statusLabel((string) $order['status']),
                'date' => date('j M Y, H:i', (int) $order['created_at']),
            ];
        }, $payments->ordersForUsername((string) $user['username'], 6));

        return [
            'username' => (string) $user['username'],
            'name' => trim((string) ($user['firstname'] ?? '') . ' ' . (string) ($user['lastname'] ?? '')),
            'credit' => number_format((float) ($user['credit'] ?? 0), 2),
            'orders' => $orders,
            'telegram' => [
                'enabled' => $this->telegramEnabled(),
                'bot' => ltrim((string) ($this->app->config['telegram']['bot_username'] ?? ''), '@'),
                'linked' => count($this->app->customers()->chatsForUsername((string) $user['username'])),
            ],
            'two_step' => $this->twoStepOn(),
            'referral' => $this->referral((string) $user['username']),
            'bundles' => $this->bundles((int) $user['id']),
            'support_unread' => $this->app->support()->unread(Support::key((string) $user['username']), 'out'),
            'notices' => $this->app->support()->notices((string) $user['username']),
            'cdr' => $this->app->customers()->cdrAccess((string) $user['username']),
            'alert' => $this->alert(),
            'callerid' => $this->app->customers()->callerIdAccess((string) $user['username']),
        ];
    }

    /**
     * The customer changes the caller ID of one of their SIP lines, when an admin allowed it for the account.
     *
     * @return array{name:string, callerid:string, slow:bool}
     */
    public function setCallerId(string $line, string $callerId): array
    {
        $this->limit('panel_cid', 20, 600, 'Too many attempts. Please wait a few minutes.');
        $result = $this->app->adminTools()->customerSetCallerId($this->account(), $line, $callerId, 'panel');

        return ['name' => (string) $result['sip']['name'], 'callerid' => (string) ($result['sip']['callerid'] ?? ''), 'slow' => $result['slow']];
    }

    // ------------------------------------------------------------- presence

    /**
     * Notes that this account is using the panel (admins see who is online). Never stops the page.
     */
    public function seen(string $ip, string $agent): void
    {
        try {
            $this->app->presence()->touch($this->session, $ip, $agent);
        } catch (\Throwable $e) {
        }
    }

    /** Log out pressed: the account is no longer shown as online. */
    public function leave(): void
    {
        try {
            $this->app->presence()->leave($this->session['username']);
        } catch (\Throwable $e) {
        }
    }

    // ------------------------------------------------------- low-balance alert

    /** The amounts a customer can choose for their low-balance alert (0 = off). */
    public const ALERT_LEVELS = [0, 1, 2, 5, 10, 20, 50, 100];

    /**
     * The customer's own low-balance alert: the level (their choice, else payments.low_balance) and whether
     * Telegram is connected to receive it.
     *
     * @return array{level:float, own:bool, default:float, options:list<int>}
     */
    public function alert(): array
    {
        $default = (float) ($this->app->config['payments']['low_balance'] ?? 0);
        $own = $this->app->db()->kvGet('lowbal_level:' . strtolower($this->session['username']));

        return [
            'level' => $own !== null ? (float) $own : $default,
            'own' => $own !== null,
            'default' => $default,
            'options' => self::ALERT_LEVELS,
        ];
    }

    /**
     * @return array{level:float, own:bool, default:float, options:list<int>}
     */
    public function setAlert(string $level): array
    {
        $this->limit('panel_alert', 20, 600, 'Too many changes. Please wait a few minutes.');
        if (!is_numeric($level) || !in_array((int) $level, self::ALERT_LEVELS, true) || (float) $level !== (float) (int) $level) {
            throw new UserError('bad_request', 'Choose one of the amounts.');
        }
        $username = $this->username();
        $db = $this->app->db();
        $db->kvSet('lowbal_level:' . strtolower($username), (string) (int) $level);
        $db->kvSet('lowbal:' . strtolower($username), null); // alert again at the new level

        return $this->alert();
    }

    // -------------------------------------------------------------- password

    /**
     * Changes the panel password after checking the current one. The SIP password does not change.
     */
    public function changePassword(string $current, string $new): void
    {
        $this->limit('panel_pw', 5, 900, 'Too many attempts. Please wait 15 minutes and try again.');
        $user = $this->account();
        $stored = (string) ($this->magnus->password((int) $user['id']) ?? '');
        $current = trim($current);
        $ok = $stored !== '' && $current !== '' && (hash_equals($stored, $current)
            || (preg_match('/^[a-f0-9]{40}$/i', $stored) === 1 && hash_equals(strtolower($stored), sha1($current))));
        if (!$ok) {
            usleep(300000);
            throw new UserError('wrong_password', 'Your current password is not right.');
        }
        if (trim($new) === $current) {
            throw new UserError('invalid_password', 'Choose a password that is different from the current one.');
        }
        $this->app->adminTools()->resetPanelPassword($user, $new, 'customer (panel)');
        $this->user = null;
    }

    // ------------------------------------------------------------------ calls

    /**
     * Whether the customer may see their call records and call prices. They are hidden until an admin turns them
     * on for the account (📜 Call records, the same switch as in the bot). Admins always may.
     */
    public function callsAllowed(): bool
    {
        if ($this->isAdmin()) {
            return $this->admin()->can('call', 'r');
        }

        return $this->app->customers()->cdrAccess($this->username());
    }

    private function needCalls(): void
    {
        if (!$this->callsAllowed()) {
            throw new UserError('not_allowed', 'Call records are not turned on for your account. Ask support if you need them.', 403);
        }
    }

    /**
     * The customer's call totals (today, 7 and 30 days), the last 14 days and the latest calls, for 🏠 Home and 📞 Calls.
     *
     * @return array<string,mixed>
     */
    public function callStats(): array
    {
        $this->needCalls();
        $log = new CallLog($this->app, $this->magnus);
        $username = $this->username();

        return [
            'periods' => $log->periods($username),
            'daily' => $log->daily(14, $username),
            'live' => $log->liveCount($username),
            'recent' => $this->calls(false, 0, '', 5)['calls'],
        ];
    }

    /**
     * The customer's own calls, with prices, failed calls and recordings. Only when an admin turned on call
     * records for the account (the same switch as in the bot).
     *
     * @return array{calls:list<array<string,mixed>>, more:bool, detail:bool}
     */
    public function calls(bool $failed, int $before, string $number, int $limit = 25): array
    {
        $this->needCalls();
        $username = $this->username();
        $detail = true;
        $page = (new CallLog($this->app, $this->magnus))->recent($failed, $username, max(0, $before), $limit, $number);
        $recordings = $detail && !$failed ? $this->app->recordings()->find($page['username'], array_column($page['calls'], 'uniqueid')) : [];
        $calls = [];
        foreach ($page['calls'] as $call) {
            $row = [
                'id' => $call['id'],
                'time' => $call['time'],
                'sip' => $call['sip'],
                'number' => $call['number'],
                'country' => $call['country'],
                'destination' => $call['destination'],
                'seconds' => $call['seconds'],
                'cost' => $call['cost'],
                'recording' => isset($recordings[$call['uniqueid']]),
            ];
            if ($failed) {
                $row['status'] = $call['status'];
            }
            $calls[] = $row;
        }

        return ['calls' => $calls, 'more' => $page['more'], 'detail' => $detail];
    }

    /**
     * The recording of one answered call, if this person may hear it: admins any call, customers their own
     * calls when detailed call records are on.
     *
     * @return array{path:string, username:string}|null
     */
    public function recording(int $callId): ?array
    {
        $log = new CallLog($this->app, $this->magnus);
        if ($this->isAdmin()) {
            if (!$this->admin()->can('call', 'r')) {
                return null;
            }
            $call = $log->answered($callId);
        } else {
            $username = $this->username();
            if (!$this->app->customers()->cdrAccess($username)) {
                return null;
            }
            $call = $log->answered($callId, $username);
        }
        if ($call === null || $call['uniqueid'] === '' || $call['username'] === '') {
            return null;
        }
        $found = $this->app->recordings()->find((string) $call['username'], [$call['uniqueid']]);

        return isset($found[$call['uniqueid']]) ? ['path' => $found[$call['uniqueid']], 'username' => (string) $call['username']] : null;
    }

    // ---------------------------------------------------------------- support

    /**
     * The customer's conversation with the team, oldest first; opening it marks the team's answers as read.
     *
     * @return array{messages:list<array<string,mixed>>, more:bool, telegram:int}
     */
    public function support(string $before = ''): array
    {
        $key = Support::key($this->username());
        $support = $this->app->support();
        $page = $support->thread($key, $before);
        if ($before === '') {
            $support->markRead($key, 'out');
        }

        return $page + ['telegram' => count($support->chats($key))];
    }

    /**
     * @return array<string,mixed> the saved message
     */
    public function supportSend(string $text): array
    {
        return $this->app->support()->fromCustomer($this->username(), $text);
    }

    public function closeNotices(string $id): void
    {
        $this->app->support()->closeNotices($this->username(), $id);
    }

    /**
     * @return array{for_sale: array<int,array<string,mixed>>, active: array<string,mixed>|null}
     */
    private function bundles(int $userId): array
    {
        try {
            $bundles = new Bundles($this->app, $this->magnus);
            $forSale = $bundles->forSale();

            return ['for_sale' => $forSale, 'active' => $forSale !== [] ? $bundles->active($userId) : null];
        } catch (\Throwable $e) {
            return ['for_sale' => [], 'active' => null]; // no Offers table or none on sale: the section is hidden
        }
    }

    /**
     * Starts paying for a minute bundle for the logged-in account.
     *
     * @return array{order:string, payment_url:string, status_url:string}
     */
    public function buyBundle(int $offerId, string $ip): array
    {
        $this->limit('panel_topup', 10, 600, 'Too many payments started. Please wait a few minutes.');
        $order = (new Bundles($this->app, $this->magnus))->order($this->username(), $offerId, 'panel', ['ip' => $ip]);

        return [
            'order' => (string) $order['id'],
            'payment_url' => (string) ($order['payment_url'] ?? ''),
            'status_url' => $this->app->baseUrl() . '/status.php?order=' . rawurlencode((string) $order['id']),
        ];
    }

    /**
     * @return array<string,mixed>|null the customer's invite link and earnings, if the program is on
     */
    private function referral(string $username): ?array
    {
        $referrals = $this->app->referrals();
        if (!$referrals->enabled()) {
            return null;
        }
        $r = $this->app->config['referral'];
        $percent = static function ($value): string {
            return rtrim(rtrim(number_format((float) $value, 2), '0'), '.') . '%';
        };

        return $referrals->links($username) + $referrals->stats($username) + [
            'percent' => $percent($r['percent']),
            'friend_percent' => $percent($r['friend_percent']),
            'min' => $this->app->payments()->money($r['min_amount']),
            'rules' => $referrals->rules(),
        ];
    }

    // ----------------------------------------------------------------- top-up

    /**
     * Creates a crypto payment for the logged-in account.
     *
     * @return array{order:string, payment_url:string, status_url:string}
     */
    public function topup(string $amount, string $promo, string $ip): array
    {
        $this->limit('panel_topup', 10, 600, 'Too many payments started. Please wait a few minutes.');
        $order = $this->app->payments()->createOrder(
            ['username' => $this->username(), 'amount' => $amount, 'promo' => $promo],
            'panel',
            ['ip' => $ip]
        );

        return [
            'order' => (string) $order['id'],
            'payment_url' => (string) ($order['payment_url'] ?? ''),
            'status_url' => $this->app->baseUrl() . '/status.php?order=' . rawurlencode((string) $order['id']),
        ];
    }

    // --------------------------------------------------------------- telegram

    /**
     * One-time link that connects a Telegram chat to the logged-in account.
     *
     * @return array{link:string}
     */
    public function telegramLink(): array
    {
        if (!$this->telegramEnabled()) {
            throw new UserError('telegram_off', 'Telegram is not available right now.', 503);
        }
        $this->limit('panel_tg', 10, 600, 'Too many links created. Please wait a few minutes.');
        $customers = $this->app->customers();
        $token = $customers->createInvite($this->username(), 'panel:' . $this->username());

        return ['link' => $customers->inviteLink($token)];
    }

    // ------------------------------------------------------ sign-up activation

    /**
     * The logged-in account, also while it waits for activation after sign-up (MagnusBilling active = 2).
     *
     * @return array<string,mixed>
     */
    private function newAccount(): array
    {
        $user = $this->magnus->user($this->session['id_user']);
        if ($user === null || strcasecmp((string) $user['username'], $this->session['username']) !== 0) {
            throw new UserError('not_logged_in', 'Please log in to the customer panel again.', 401);
        }
        if ((int) ($user['active'] ?? 1) === 0) {
            throw new UserError('account_disabled', 'This account is disabled. Please contact support.', 403);
        }

        return $user;
    }

    /**
     * One-time link for the website's sign-up page: the customer presses Start in the bot, confirms there,
     * and the bot activates the account (if it is still waiting) and connects that Telegram to it.
     * Only $telegram (a Telegram username) can use the link.
     *
     * @return array{link:string, active:bool}
     */
    public function activationLink(string $telegram): array
    {
        if (!$this->telegramEnabled()) {
            throw new UserError('telegram_off', 'Telegram is not available right now.', 503);
        }
        $handle = (string) preg_replace('/^@+/', '', trim($telegram));
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{4,31}$/', $handle)) {
            throw new UserError('bad_telegram', 'Enter your Telegram username, like @yourname.');
        }
        $user = $this->newAccount();
        $this->limit('panel_act', 10, 600, 'Too many links created. Please wait a few minutes.');
        $customers = $this->app->customers();
        $token = $customers->createActivation((string) $user['username'], $handle);

        return ['link' => $customers->activationLink($token), 'active' => (int) ($user['active'] ?? 1) === 1];
    }

    /**
     * @return array{active:bool, linked:int}
     */
    public function activationStatus(): array
    {
        $user = $this->newAccount();

        return [
            'active' => (int) ($user['active'] ?? 1) === 1,
            'linked' => count($this->app->customers()->chatsForUsername((string) $user['username'])),
        ];
    }

    private function telegramEnabled(): bool
    {
        $tg = $this->app->config['telegram'];

        return !empty($tg['enabled']) && (string) $tg['bot_token'] !== '' && (string) $tg['bot_username'] !== '';
    }

    // --------------------------------------------------------- two-step login

    public function twoStepOn(): bool
    {
        $user = $this->account();

        return (int) ($user['googleAuthenticator_enable'] ?? 0) > 0 && strlen((string) ($user['google_authenticator_key'] ?? '')) >= 16;
    }

    /**
     * Starts turning two-step login on: a new key, shown as a QR code until the first code confirms it.
     *
     * @return array{secret:string, uri:string}
     */
    public function twoStepStart(): array
    {
        if ($this->twoStepOn()) {
            throw new UserError('two_step_on', 'Two-step login is already on.');
        }
        $this->limit('panel_2fa_start', 10, 600, 'Please wait a few minutes and try again.');
        $secret = Totp::secret();
        $this->app->db()->kvSet($this->setupKey(), (string) json_encode(['secret' => $secret, 'expires' => time() + self::SETUP_TTL]));
        $issuer = (string) $this->app->config['site']['name'];

        return ['secret' => $secret, 'uri' => Totp::uri($secret, $this->username(), $issuer !== '' ? $issuer : 'VoIP')];
    }

    public function twoStepConfirm(string $code): void
    {
        $this->limit('panel_2fa_try', 10, 600, 'Too many attempts. Please wait a few minutes.');
        $pending = json_decode((string) $this->app->db()->kvGet($this->setupKey()), true);
        if (!is_array($pending) || (int) ($pending['expires'] ?? 0) < time() || empty($pending['secret'])) {
            throw new UserError('setup_expired', 'The setup expired. Start again.');
        }
        if (!$this->codeOnce((string) $pending['secret'], $code)) {
            throw new UserError('invalid_code', 'That code is not right. Check the time on your phone and try the newest code.');
        }
        $this->magnus->setTwoStep($this->session['id_user'], (string) $pending['secret']);
        $this->app->db()->kvSet($this->setupKey(), null);
        $this->user = null;
        $this->app->log('info', 'Customer turned on two-step login in the panel', ['user' => $this->session['username']]);
    }

    public function twoStepDisable(string $code): void
    {
        $this->limit('panel_2fa_try', 10, 600, 'Too many attempts. Please wait a few minutes.');
        if (!$this->twoStepOn()) {
            return;
        }
        if (!$this->codeOnce((string) $this->account()['google_authenticator_key'], $code)) {
            throw new UserError('invalid_code', 'That code is not right, or it was already used. Enter the newest code from your authenticator app.');
        }
        $this->magnus->setTwoStep($this->session['id_user'], '');
        $this->user = null;
        $this->app->log('info', 'Customer turned off two-step login in the panel', ['user' => $this->session['username']]);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Checks a two-step code and remembers it, so the same code (seen over someone's shoulder, or sent twice)
     * cannot be used again.
     */
    private function codeOnce(string $secret, string $code): bool
    {
        $slice = Totp::match($secret, $code);
        if ($slice === null) {
            return false;
        }
        $db = $this->app->db();
        $key = 'panel2fa_used:' . $this->session['id_user'];
        if ($slice <= (int) $db->kvGet($key)) {
            return false;
        }
        $db->kvSet($key, (string) $slice);

        return true;
    }

    private function setupKey(): string
    {
        return 'panel2fa:' . $this->session['id_user'];
    }

    private function limit(string $name, int $max, int $window, string $message): void
    {
        if (!$this->app->db()->rateLimit($name . ':' . $this->session['id_user'], $max, $window)) {
            throw new UserError('rate_limited', $message, 429);
        }
    }

    private function secret(): string
    {
        $db = $this->app->db();
        $secret = (string) $db->kvGet('panel:secret');
        if (strlen($secret) < 32) {
            $secret = bin2hex(random_bytes(32));
            $db->kvSet('panel:secret', $secret);
        }

        return $secret;
    }
}
