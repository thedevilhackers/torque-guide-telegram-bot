<?php

declare(strict_types=1);

namespace Gateway;

/**
 * Settings that admins can change from Telegram without editing config.php.
 * They are stored in the gateway database and override config.php until reset.
 */
final class Settings
{
    /** Invoice currencies offered in the admin panel and their symbols. */
    public const CURRENCIES = ['EUR' => '€', 'USD' => '$', 'GBP' => '£'];

    /** Website themes (all share the same layout; colours and fonts differ). */
    public const THEMES = [
        'voip' => '🔵 Midnight Blue',
        'emerald' => '🟢 Emerald Signal',
        'violet' => '🟣 Violet Pulse',
        'luxury' => '🟡 Gold Premium',
        'light' => '⚪ Light Corporate',
    ];

    /** Theme fonts from Google Fonts (display font for headings). */
    public const THEME_FONTS = [
        'voip' => 'Space+Grotesk:wght@500;600;700',
        'emerald' => 'Sora:wght@500;600;700',
        'violet' => 'Outfit:wght@500;600;700',
        'luxury' => 'Playfair+Display:wght@600;700',
        'light' => 'Plus+Jakarta+Sans:wght@500;600;700;800',
    ];

    /**
     * Known theme key for $value (older names are mapped), or 'voip'.
     */
    public static function normalizeTheme(string $value): string
    {
        $value = strtolower(trim($value));
        $aliases = ['classic' => 'light', 'blue' => 'voip', 'gold' => 'luxury', 'green' => 'emerald', 'purple' => 'violet'];
        $value = $aliases[$value] ?? $value;

        return isset(self::THEMES[$value]) ? $value : 'voip';
    }

    /** setting name => [config section, config key] */
    private const KEYS = [
        'min_amount' => ['payments', 'min_amount'],
        'max_amount' => ['payments', 'max_amount'],
        'currency' => ['payments', 'currency'],
        'low_balance' => ['payments', 'low_balance'],
        'bank_instructions' => ['payments', 'bank_instructions'],
        'report_hour' => ['telegram', 'report_hour'],
        'theme' => ['site', 'theme'],
        'bot_description' => ['telegram', 'description'],
        'bot_about' => ['telegram', 'short_description'],
        'fraud_daily' => ['fraud', 'daily_limit'],
        'fraud_hour' => ['fraud', 'hour_limit'],
        'fraud_rate' => ['fraud', 'max_rate'],
        'fraud_calls' => ['fraud', 'max_calls'],
        'fraud_autoblock' => ['fraud', 'auto_block'],
        'ref_enabled' => ['referral', 'enabled'],
        'ref_percent' => ['referral', 'percent'],
        'ref_friend_percent' => ['referral', 'friend_percent'],
        'ref_milestone_amount' => ['referral', 'milestone_amount'],
        'ref_milestone_bonus' => ['referral', 'milestone_bonus'],
    ];

    /** Settings stored as text (the others are numbers). */
    private const TEXTS = ['bank_instructions', 'theme', 'bot_description', 'bot_about'];

    /** @var App */
    private $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    /**
     * Applies stored overrides on top of a config array.
     *
     * @param array<string,string> $overrides
     */
    public static function apply(array $config, array $overrides): array
    {
        foreach ($overrides as $name => $value) {
            if (!isset(self::KEYS[$name])) {
                continue;
            }
            [$section, $key] = self::KEYS[$name];
            if ($name === 'currency') {
                $config[$section]['currency'] = $value;
                $config[$section]['currency_symbol'] = self::CURRENCIES[$value] ?? '';
            } elseif (in_array($name, self::TEXTS, true)) {
                $config[$section][$key] = $value;
            } elseif ($name === 'report_hour' || $name === 'fraud_calls') {
                $config[$section][$key] = (int) $value;
            } elseif ($name === 'fraud_autoblock' || $name === 'ref_enabled') {
                $config[$section][$key] = $value === '1';
            } else {
                $config[$section][$key] = (float) $value;
            }
        }

        return $config;
    }

    /** Parses an amount such as 50, 12.5 or €20 (more than 0); returns it with two decimals. */
    public static function validateAmount(string $value): string
    {
        $text = str_replace(',', '.', trim(ltrim(trim($value), '€$£')));
        if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $text) || (float) $text <= 0) {
            throw new UserError('invalid_amount', 'Enter an amount greater than 0, such as 50 or 12.50.');
        }

        return number_format((float) $text, 2, '.', '');
    }

    public static function symbolFor(string $currency): string
    {
        return self::CURRENCIES[strtoupper($currency)] ?? '';
    }

    /**
     * @return array<string,string> setting name => stored value
     */
    public function overrides(): array
    {
        $rows = $this->app->db()->all('SELECT skey, svalue FROM ' . $this->app->db()->table('settings'));
        $out = [];
        foreach ($rows as $row) {
            if (isset(self::KEYS[$row['skey']])) {
                $out[(string) $row['skey']] = (string) $row['svalue'];
            }
        }

        return $out;
    }

    /**
     * Validates and normalises a new value against the current effective settings.
     */
    public function validate(string $name, string $value): string
    {
        $pay = $this->app->config['payments'];
        if ($name === 'currency') {
            $value = strtoupper(trim($value));
            if (!isset(self::CURRENCIES[$value])) {
                throw new UserError('invalid_currency', 'Choose one of: ' . implode(', ', array_keys(self::CURRENCIES)) . '.');
            }
            return $value;
        }
        if (!isset(self::KEYS[$name])) {
            throw new UserError('invalid_setting', 'Unknown setting.');
        }
        if ($name === 'bank_instructions') {
            $value = trim($value);
            if (in_array(strtolower($value), ['-', 'off', 'none', 'disable'], true)) {
                return '';
            }
            $length = function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
            if ($length > 1000) {
                throw new UserError('invalid_text', 'Keep the bank details under 1000 characters.');
            }
            return $value;
        }
        if ($name === 'bot_description' || $name === 'bot_about') {
            $value = trim(str_replace(["\r\n", "\r"], "\n", $value));
            if (in_array(strtolower($value), ['default', 'reset', '-'], true)) {
                return '';
            }
            $max = $name === 'bot_about' ? BotProfile::SHORT_DESCRIPTION_MAX : BotProfile::DESCRIPTION_MAX;
            $length = BotProfile::length($value);
            if ($length > $max) {
                throw new UserError('invalid_text', 'Telegram allows up to ' . $max . ' characters here. That text has ' . $length . '.');
            }
            return $value;
        }
        if ($name === 'ref_percent' || $name === 'ref_friend_percent') {
            $text = trim(rtrim(trim($value), '%'));
            if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/', $text) || (float) $text > 100) {
                throw new UserError('invalid_value', 'Send a percentage from 0 to 100, such as 5.');
            }
            return number_format((float) $text, 2, '.', '');
        }
        if ($name === 'ref_milestone_amount' || $name === 'ref_milestone_bonus') {
            $text = str_replace(',', '.', trim(ltrim(trim($value), '€$£')));
            if (in_array(strtolower($text), ['off', 'none', '-'], true)) {
                return '0';
            }
            if (!preg_match('/^\d{1,6}(\.\d{1,2})?$/', $text)) {
                throw new UserError('invalid_value', 'Send an amount such as ' . ($name === 'ref_milestone_amount' ? '100' : '15') . ', or 0 to turn it off.');
            }
            return number_format((float) $text, 2, '.', '');
        }
        if ($name === 'fraud_autoblock' || $name === 'ref_enabled') {
            $value = strtolower(trim($value));
            if (in_array($value, ['1', 'on', 'yes', 'true'], true)) {
                return '1';
            }
            if (in_array($value, ['0', 'off', 'no', 'false'], true)) {
                return '0';
            }
            throw new UserError('invalid_value', 'Send on or off.');
        }
        if ($name === 'fraud_calls') {
            $value = strtolower(trim($value));
            if ($value === 'off') {
                return '0';
            }
            if (!preg_match('/^\d{1,4}$/', $value)) {
                throw new UserError('invalid_value', 'Send a whole number such as 10, or off.');
            }
            return (string) (int) $value;
        }
        if (strpos($name, 'fraud_') === 0 && in_array(strtolower(trim($value)), ['off', '0'], true)) {
            return '0';
        }
        if ($name === 'theme') {
            $raw = strtolower(trim($value));
            $value = self::normalizeTheme($raw);
            if ($value === 'voip' && !in_array($raw, ['voip', 'blue'], true)) {
                throw new UserError('invalid_theme', 'Choose one of: ' . implode(', ', array_keys(self::THEMES)) . '.');
            }
            return $value;
        }
        if ($name === 'report_hour') {
            $value = strtolower(trim($value));
            if (in_array($value, ['off', '-1', 'none'], true)) {
                return '-1';
            }
            if (!preg_match('/^\d{1,2}$/', $value) || (int) $value > 23) {
                throw new UserError('invalid_hour', 'Send an hour from 0 to 23, or off.');
            }
            return (string) (int) $value;
        }
        $text = str_replace(',', '.', trim(ltrim(trim($value), '€$£')));
        if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $text) || ((float) $text <= 0 && $name !== 'low_balance' && strpos($name, 'fraud_') !== 0)) {
            throw new UserError('invalid_amount', 'Enter an amount greater than 0, such as 5 or 2.50.');
        }
        $amount = (float) $text;
        if ($name === 'low_balance' || strpos($name, 'fraud_') === 0) {
            return number_format($amount, 2, '.', '');
        }
        if ($name === 'min_amount' && $amount >= (float) $pay['max_amount']) {
            throw new UserError('invalid_amount', 'The minimum must be lower than the maximum (' . number_format((float) $pay['max_amount'], 2) . ').');
        }
        if ($name === 'max_amount' && $amount <= (float) $pay['min_amount']) {
            throw new UserError('invalid_amount', 'The maximum must be higher than the minimum (' . number_format((float) $pay['min_amount'], 2) . ').');
        }

        return number_format($amount, 2, '.', '');
    }

    public function set(string $name, string $value, string $actor): void
    {
        $value = $this->validate($name, $value);
        if ($value === '' && ($name === 'bot_description' || $name === 'bot_about')) {
            // Back to the standard text (or the one in config.php).
            $this->app->db()->run('DELETE FROM ' . $this->app->db()->table('settings') . ' WHERE skey = ?', [$name]);
        } else {
            $this->app->db()->run(
                'REPLACE INTO ' . $this->app->db()->table('settings') . ' (skey, svalue, updated_at, updated_by) VALUES (?, ?, ?, ?)',
                [$name, $value, time(), substr($actor, 0, 100)]
            );
        }
        $this->app->refreshSettings();
        $this->app->log('info', 'Admin changed a setting', ['setting' => $name, 'value' => $value, 'admin' => $actor]);
    }

    public function reset(string $actor): void
    {
        $this->app->db()->run('DELETE FROM ' . $this->app->db()->table('settings') . " WHERE skey IN ('min_amount', 'max_amount', 'currency')");
        $this->app->refreshSettings();
        $this->app->log('info', 'Admin reset settings to config.php', ['admin' => $actor]);
    }
}
