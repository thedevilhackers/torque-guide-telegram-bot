<?php

declare(strict_types=1);

namespace Gateway;

/**
 * Service container: holds the configuration and lazily builds the clients.
 */
final class App
{
    /** @var array<string,mixed> effective settings (config.php + admin overrides from the database) */
    public $config;

    /** @var array<string,mixed> config.php merged with defaults, before admin overrides */
    private $baseConfig;

    /** @var Database|null */
    private $db;
    /** @var MagnusBilling|null */
    private $magnus;
    /** @var OxaPay|null */
    private $oxapay;
    /** @var Telegram|null */
    private $telegram;
    /** @var TelegramBot|null */
    private $bot;
    /** @var Payments|null */
    private $payments;

    public function __construct(array $config)
    {
        $this->config = $this->baseConfig = self::withDefaults($config);
        date_default_timezone_set((string) $this->config['site']['timezone']);
    }

    public static function load(?string $path = null): self
    {
        $path = $path ?? ((string) getenv('GATEWAY_CONFIG') ?: GATEWAY_ROOT . '/config.php');
        if (!is_file($path)) {
            throw new \RuntimeException('Missing config.php. Copy config.example.php to config.php and fill it in.');
        }
        $config = require $path;
        if (!is_array($config)) {
            throw new \RuntimeException('config.php must return an array.');
        }

        return new self($config);
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    public static function defaults(): array
    {
        return [
            'site' => [
                'name' => 'Top up',
                'tagline' => 'Add balance to your account with crypto',
                'base_url' => '',
                'support_url' => '',
                'terms_url' => '',
                'logo_url' => '',
                'accent' => '#4f46e5',
                'theme' => 'voip',
                'announcement' => '',
                'timezone' => 'UTC',
            ],
            'terms' => [
                'email' => '',
                'address' => '',
                'jurisdiction' => '',
                'refund_days' => 14,
                'updated' => '',
                'file' => '',
            ],
            'payments' => [
                'currency' => 'USD',
                'currency_symbol' => '$',
                'min_amount' => 5,
                'max_amount' => 1000,
                'presets' => [10, 25, 50, 100],
                'credit_rate' => 1,
                'bonus' => [],
                'ask_email' => false,
                'coins' => ['USDT', 'BTC', 'ETH', 'TRX', 'LTC', 'BNB', 'TON', 'DOGE'],
                'low_balance' => 2,
                'bank_instructions' => '',
                'refill_description' => 'OxaPay top-up #{order} (track {track})',
            ],
            'magnus' => [
                'url' => '',
                'api_key' => '',
                'api_secret' => '',
                'verify_ssl' => true,
            ],
            'oxapay' => [
                'merchant_api_key' => '',
                'base_url' => 'https://api.oxapay.com/v1',
                'lifetime' => 60,
                'fee_paid_by_payer' => 1,
                'under_paid_coverage' => 0,
                'to_currency' => '',
                'mixed_payment' => true,
                'sandbox' => false,
                'verify_with_api' => true,
            ],
            'telegram' => [
                'enabled' => false,
                'bot_token' => '',
                'bot_username' => '',
                'name' => '',
                'description' => '',
                'short_description' => '',
                'webhook_secret' => '',
                'admin_chat_ids' => [],
                'viewer_chat_ids' => [],
                'notify_admins' => true,
                'report_hour' => 9,
            ],
            'referral' => [
                // Referral program (app/Referrals.php)
                'enabled' => true,
                'percent' => 5,               // bonus for the customer who invited, % of the friend's first top-up
                'friend_percent' => 5,        // welcome bonus for the friend, % of their first top-up
                'min_amount' => 10,           // the friend's first top-up must be at least this much
                'max_bonus' => 20,            // most credit either side gets for one referral
                'max_per_month' => 20,        // most rewarded referrals per customer in 30 days
                'max_account_age_days' => 30, // the friend's MagnusBilling account must be newer than this (0 = any)
                'milestone_amount' => 100,    // when the friend's top-ups reach this total...
                'milestone_bonus' => 15,      // ...the customer who invited gets this much credit, once (0 = off)
            ],
            'backup' => [
                // Nightly backups (bin/backup.sh, installed by install.sh)
                'enabled' => true,
                'hour' => 3,                // server time
                'keep' => 7,                // encrypted backups kept on the server
                'telegram' => true,         // also send each backup to the admin chats (the copy off the server)
                'include_calls' => false,   // include call history (pkg_cdr...); can make backups very large
            ],
            'fraud' => [
                // Fraud guard (see app/FraudGuard.php). Amounts are MagnusBilling credit; 0 turns a check off.
                'enabled' => true,
                'daily_limit' => 50,        // per customer per day; change one customer with /limit in the bot
                'hour_limit' => 20,         // per customer in the last hour
                'max_rate' => 1.0,          // price per minute of a single call
                'max_calls' => 10,          // calls at the same time
                'auto_block' => false,      // block customers over the daily or hourly limit straight away
                'risky_prefixes' => ['870', '881', '882', '883', '979'], // satellite and premium international ranges
            ],
            'panel' => [
                // Customer-panel add-on (public/panel/), shown inside MagnusBilling. See panel-addon.sh.
                'enabled' => true,
                'login_url' => '',          // address of the customer panel, for the "Log in" link
                'site_login_url' => '',     // website login page; empty = /login/ when the website is installed
                'sip_server' => '',         // SIP server shown to customers; empty = this domain without www.
                'sip_port' => '5060',
                'magnus_db_config' => '',   // empty = /etc/asterisk/res_config_mysql.conf
                'session_name' => '',       // empty = PHP default (PHPSESSID), the same as MagnusBilling
                'magnus_db_dsn' => '',      // testing only
            ],
            'api' => [
                'keys' => [],
                'cors_origins' => [],
                'rate_limits' => [
                    'check_user' => [60, 600],
                    'create_payment' => [10, 600],
                    'order' => [300, 600],
                    'promo' => [30, 600],
                ],
            ],
            'database' => [
                'dsn' => 'sqlite:' . GATEWAY_ROOT . '/data/gateway.sqlite',
                'username' => null,
                'password' => null,
                'prefix' => 'oxg_',
            ],
            'app' => [
                'log_file' => GATEWAY_ROOT . '/data/gateway.log',
                'trust_proxy_headers' => false,
                'debug' => false,
            ],
        ];
    }

    private static function withDefaults(array $config): array
    {
        $merged = self::defaults();
        foreach ($config as $section => $values) {
            if (isset($merged[$section]) && is_array($values)) {
                // One level deep on purpose: lists such as "presets" are replaced, not merged by index.
                $merged[$section] = array_replace($merged[$section], $values);
            } else {
                $merged[$section] = $values;
            }
        }

        return $merged;
    }

    public function db(): Database
    {
        if ($this->db === null) {
            $this->db = new Database($this->baseConfig['database']);
            $this->refreshSettings();
        }

        return $this->db;
    }

    public function settings(): Settings
    {
        return new Settings($this);
    }

    /**
     * Re-applies the admin overrides stored in the database (called after a change).
     */
    public function refreshSettings(): void
    {
        $this->config = Settings::apply($this->baseConfig, $this->settings()->overrides());
    }

    /**
     * The value config.php gives a payments setting, ignoring admin overrides.
     *
     * @return mixed
     */
    public function baseSetting(string $key)
    {
        return $this->baseConfig['payments'][$key] ?? null;
    }

    public function magnus(): MagnusBilling
    {
        return $this->magnus ?? ($this->magnus = new MagnusBilling($this->config['magnus']));
    }

    public function oxapay(): OxaPay
    {
        return $this->oxapay ?? ($this->oxapay = new OxaPay($this->config['oxapay']));
    }

    public function payments(): Payments
    {
        return $this->payments ?? ($this->payments = new Payments($this));
    }

    public function telegramEnabled(): bool
    {
        return !empty($this->config['telegram']['enabled']) && (string) $this->config['telegram']['bot_token'] !== '';
    }

    public function telegram(): Telegram
    {
        if (!$this->telegramEnabled()) {
            throw new \RuntimeException('Telegram is not enabled (telegram.enabled, telegram.bot_token).');
        }

        return $this->telegram ?? ($this->telegram = new Telegram((string) $this->config['telegram']['bot_token']));
    }

    public function bot(): TelegramBot
    {
        return $this->bot ?? ($this->bot = new TelegramBot($this));
    }

    public function adminTools(): AdminTools
    {
        return new AdminTools($this);
    }

    public function customers(): Customers
    {
        return new Customers($this);
    }

    public function presence(): Presence
    {
        return new Presence($this);
    }

    public function promos(): Promos
    {
        return new Promos($this);
    }

    public function cron(): Cron
    {
        return new Cron($this);
    }

    public function bundles(): Bundles
    {
        return new Bundles($this);
    }

    public function referrals(): Referrals
    {
        return new Referrals($this);
    }

    public function fraudGuard(): FraudGuard
    {
        return new FraudGuard($this);
    }

    public function callLog(): CallLog
    {
        return new CallLog($this);
    }

    public function recordings(): Recordings
    {
        return new Recordings($this);
    }

    public function support(): Support
    {
        return new Support($this);
    }

    public function outbox(): Outbox
    {
        return new Outbox($this);
    }

    public function templates(): Templates
    {
        return new Templates($this);
    }

    /**
     * Public URL of the public/ folder without a trailing slash.
     */
    public function baseUrl(): string
    {
        $configured = rtrim((string) $this->config['site']['base_url'], '/');
        if ($configured !== '') {
            return $configured;
        }
        if (PHP_SAPI === 'cli' || empty($_SERVER['HTTP_HOST'])) {
            return '';
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (!empty($this->config['app']['trust_proxy_headers']) && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');

        return ($https ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . $dir;
    }

    /**
     * Settings that are safe to expose to browsers and API clients.
     *
     * @return array<string,mixed>
     */
    public function publicConfig(): array
    {
        $site = $this->config['site'];
        $pay = $this->config['payments'];
        $tg = $this->config['telegram'];

        return [
            'site' => [
                'name' => (string) $site['name'],
                'tagline' => (string) $site['tagline'],
                'support_url' => (string) $site['support_url'],
                'logo_url' => (string) $site['logo_url'],
            ],
            'payments' => [
                'currency' => (string) $pay['currency'],
                'currency_symbol' => (string) $pay['currency_symbol'],
                'min_amount' => (float) $pay['min_amount'],
                'max_amount' => (float) $pay['max_amount'],
                'presets' => array_values(array_map('floatval', (array) $pay['presets'])),
                'credit_rate' => (float) $pay['credit_rate'],
                'bonus' => array_values((array) $pay['bonus']),
                'ask_email' => (bool) $pay['ask_email'],
            ],
            'telegram_bot' => $this->telegramEnabled() ? ltrim((string) $tg['bot_username'], '@') : '',
        ];
    }

    /**
     * Public address of the Terms & Conditions page (site.terms_url, or {base_url}/terms/).
     */
    public function termsUrl(): string
    {
        $configured = trim((string) ($this->config['site']['terms_url'] ?? ''));
        if ($configured !== '') {
            return $configured;
        }
        $base = $this->baseUrl();

        return $base !== '' ? $base . '/terms/' : 'terms/';
    }

    /**
     * Runs $send(chatId) for every admin chat on its own, so a chat that cannot receive messages (an admin who never
     * pressed Start, a wrong ID, a group the bot left) does not stop the others.
     *
     * @return array{sent:int,failed:array<string,string>} failed: chat ID => what went wrong and what to do
     */
    public function eachAdminChat(callable $send): array
    {
        $sent = 0;
        $failed = [];
        $chats = array_unique(array_filter(array_map(static function ($chat): string {
            return trim((string) $chat);
        }, (array) ($this->config['telegram']['admin_chat_ids'] ?? [])), 'strlen'));
        foreach ($chats as $chat) {
            try {
                $send($chat);
                $sent++;
            } catch (\Throwable $e) {
                $error = (string) preg_replace('/^Telegram \w+ failed: /', '', $e->getMessage());
                $failed[$chat] = $error . Telegram::chatProblemHint($error);
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    /**
     * The website's login page (panel.site_login_url, else /login/ when the Unity Carrier website is installed in
     * this domain's web root), or ''. The panel sends people who are not logged in there.
     */
    public function siteLoginUrl(): string
    {
        $url = trim((string) ($this->config['panel']['site_login_url'] ?? ''));
        if ($url !== '') {
            return $url;
        }
        $root = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');

        return $root !== '' && is_file($root . '/login/index.html') && is_file($root . '/uc-assets/site.js') ? '/login/' : '';
    }

    /** Address of the customer panel (panel.login_url, or the one saved by panel-addon.php set-login-url), or ''. */
    public function panelLoginUrl(): string
    {
        $url = trim((string) ($this->config['panel']['login_url'] ?? ''));
        if ($url === '') {
            try {
                $url = trim((string) $this->db()->kvGet('panel:login_url'));
            } catch (\Throwable $e) {
            }
        }

        return $url;
    }

    public function isAdminChat($chatId): bool
    {
        foreach ((array) $this->config['telegram']['admin_chat_ids'] as $admin) {
            if ((string) $admin === (string) $chatId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Admins plus view-only admins (who can look at orders and accounts but not change anything).
     */
    public function isViewerChat($chatId): bool
    {
        if ($this->isAdminChat($chatId)) {
            return true;
        }
        foreach ((array) ($this->config['telegram']['viewer_chat_ids'] ?? []) as $viewer) {
            if ((string) $viewer === (string) $chatId) {
                return true;
            }
        }

        return false;
    }

    public function log(string $level, string $message, array $context = []): void
    {
        if ($level === 'info') {
            $this->audit($message, $context);
        }
        $file = (string) $this->config['app']['log_file'];
        if ($file === '') {
            return;
        }
        $line = json_encode([
            'time' => date('c'),
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
    }

    /** Context keys that name what an admin action was about, most specific first. */
    private const AUDIT_TARGETS = ['user', 'username', 'sip', 'order', 'audience', 'id'];

    /**
     * Every admin change is logged with an "admin" (or "by") in its context. Those also go to the activity list
     * admins see in the panel (🧾 Activity), kept for a year.
     *
     * @param array<string,mixed> $context
     */
    private function audit(string $message, array $context): void
    {
        $actor = (string) ($context['admin'] ?? ($context['by'] ?? ''));
        if ($actor === '') {
            return;
        }
        $target = '';
        foreach (self::AUDIT_TARGETS as $key) {
            if (isset($context[$key]) && is_scalar($context[$key]) && (string) $context[$key] !== '') {
                $target = (string) $context[$key];
                break;
            }
        }
        unset($context['admin'], $context['by'], $context['slow_reply']);
        try {
            $db = $this->db();
            $db->insert('audit', [
                // Sorts by time, so entries from the same second keep their order.
                'id' => str_pad(dechex((int) (microtime(true) * 1000000)), 14, '0', STR_PAD_LEFT) . bin2hex(random_bytes(5)),
                'at' => time(),
                'actor' => substr($actor, 0, 100),
                'action' => substr($message, 0, 200),
                'target' => $target !== '' ? substr($target, 0, 100) : null,
                'detail' => (string) json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            ]);
            if (random_int(1, 200) === 1) {
                $db->run('DELETE FROM ' . $db->table('audit') . ' WHERE at < ?', [time() - 366 * 86400]);
            }
        } catch (\Throwable $e) {
            // The activity list must never stop the action itself.
        }
    }
}
