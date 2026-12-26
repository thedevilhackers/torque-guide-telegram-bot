<?php

/**
 * Panel add-on, shown inside MagnusBilling through its "Extra" menu slots (see panel-addon.sh).
 *
 * Customers:  ?tab=home      balance, announcements, call totals and shortcuts
 *             ?tab=calls     their call history (search, CSV download, recordings when allowed)
 *             ?tab=support   chat with the team (also in Telegram)
 *             ?tab=topup     crypto top-up, minute bundles, invite friends
 *             ?tab=security  Connect Telegram and two-step login
 * Admins:     ?tab=dash      dashboard: customers, sign-ups, calls, revenue, top-ups, support waiting
 *             ?tab=users     customers: search, activate, block, credit, message
 *             ?tab=inbox     support conversations from the panel and Telegram
 *             ?tab=send      message one customer, all customers, low-balance customers or every bot user
 *             ?tab=calls     every customer's calls
 *             ?tab=activity  what admins changed (panel and bot)
 * POST actions activate_telegram / activation_status: the website's sign-up page (account activation in Telegram)
 * ?rec=<call id>&t=<token>          a call recording
 * ?export=calls&t=<token>[&user=]   calls of the last 30 days as CSV
 * ?export=customers&t=<token>[&filter=&q=]   the admin customer list as CSV
 * ?ping=1                           health check used by the installer
 *
 * It must be opened on the same domain as the panel, so the browser sends the panel's login cookie.
 */

declare(strict_types=1);

use Gateway\MagnusSession;
use Gateway\Panel;
use Gateway\Settings;
use Gateway\UserError;
use Gateway\Web;

require __DIR__ . '/../../app/bootstrap.php';

$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

if (isset($_GET['ping'])) {
    $app = Web::boot(true);
    Web::json(['addon' => 'unity-panel', 'ok' => true, 'enabled' => !empty($app->config['panel']['enabled'])]);
}

$app = Web::boot($isPost);
if (empty($app->config['panel']['enabled'])) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit("The panel add-on is turned off.\n");
}

$session = MagnusSession::read($app);

// ------------------------------------------------------------------ downloads

if (!$isPost && (isset($_GET['rec']) || isset($_GET['export']))) {
    $fail = static function (int $status, string $text): void {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        exit($text . "\n");
    };
    if ($session === null) {
        $fail(401, 'Please log in to the panel again.');
    }
    try {
        $panel = new Panel($app, $session);
        $panel->checkCsrf(isset($_GET['t']) ? (string) $_GET['t'] : null);
        if (isset($_GET['rec'])) {
            if (!$app->db()->rateLimit('panel_rec:' . $session['id_user'], 120, 600)) {
                $fail(429, 'Too many recordings opened. Please wait a few minutes.');
            }
            $file = $panel->recording((int) $_GET['rec']);
            if ($file === null) {
                $fail(404, 'There is no recording of this call.');
            }
            $audio = $app->recordings()->forTelegram($file['path']);
            $ext = $audio['mp3'] ? 'mp3' : strtolower(pathinfo($file['path'], PATHINFO_EXTENSION));
            $types = ['mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'gsm' => 'audio/x-gsm'];
            header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
            header('Content-Length: ' . (string) filesize($audio['path']));
            header('Content-Disposition: ' . (isset($_GET['download']) ? 'attachment' : 'inline') . '; filename="call-' . (int) $_GET['rec'] . '.' . $ext . '"');
            header('Cache-Control: private, no-store');
            header('X-Content-Type-Options: nosniff');
            readfile($audio['path']);
            if ($audio['temporary']) {
                @unlink($audio['path']);
            }
            exit;
        }
        if ((string) $_GET['export'] === 'customers') {
            $rows = $panel->admin()->exportCustomers(substr((string) ($_GET['filter'] ?? ''), 0, 20), substr((string) ($_GET['q'] ?? ''), 0, 60));
            if (!$app->db()->rateLimit('panel_export:' . $session['id_user'], 10, 600)) {
                $fail(429, 'Too many downloads. Please wait a few minutes.');
            }
            @set_time_limit(300);
            $first = $rows->current(); // checks the admin's rights before anything is sent
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="customers-' . date('Y-m-d') . '.csv"');
            header('Cache-Control: no-store');
            $out = fopen('php://output', 'wb');
            for (; $rows->valid(); $rows->next()) {
                fputcsv($out, array_map(static function ($cell): string {
                    $cell = (string) $cell;

                    return preg_match('/^[=+\-@\t\r]/', $cell) ? "'" . $cell : $cell; // never a spreadsheet formula
                }, $rows->current()), ',', '"', '');
            }
            fclose($out);
            exit;
        }
        // CSV of the last 30 days of answered calls.
        $username = $panel->isAdmin() ? trim((string) ($_GET['user'] ?? '')) : $panel->username();
        $panel->account();
        if (!$panel->callsAllowed()) {
            $fail(403, 'Call records are not turned on for your account. Ask support if you need them.');
        }
        if (!$app->db()->rateLimit('panel_export:' . $session['id_user'], 10, 600)) {
            $fail(429, 'Too many downloads. Please wait a few minutes.');
        }
        @set_time_limit(300);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="calls-' . ($username !== '' ? preg_replace('/[^A-Za-z0-9_.-]/', '', $username) . '-' : '') . date('Y-m-d') . '.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'wb');
        $admin = $panel->isAdmin();
        fputcsv($out, array_merge(['Date and time'], $admin ? ['Customer'] : [], ['SIP account', 'Number', 'Country', 'Destination', 'Seconds', 'Minutes', 'Cost']), ',', '"', '');
        foreach ((new \Gateway\CallLog($app))->export($username, 30) as $call) {
            $number = $call['number'];
            fputcsv($out, array_merge([$call['time']], $admin ? [$call['username']] : [], [
                $call['sip'],
                preg_match('/^[=+\-@]/', $number) ? "'" . $number : $number, // never a spreadsheet formula
                $call['country'],
                $call['destination'],
                $call['seconds'],
                number_format($call['seconds'] / 60, 2, '.', ''),
                number_format($call['cost'], 4, '.', ''),
            ]), ',', '"', '');
        }
        fclose($out);
        exit;
    } catch (UserError $e) {
        $fail($e->httpStatus, $e->getMessage());
    } catch (\Throwable $e) {
        $app->log('error', 'Panel add-on download failed', ['error' => $e->getMessage()]);
        $fail(500, 'Something went wrong. Please try again.');
    }
}

// ------------------------------------------------------------------ actions (JSON)

if ($isPost) {
    try {
        if ($session === null) {
            throw new UserError('not_logged_in', 'Please log in to the customer panel again.', 401);
        }
        $origin = Web::header('Origin');
        if ($origin !== null && $origin !== 'null' && strcasecmp((string) parse_url($origin, PHP_URL_HOST), (string) strtok((string) ($_SERVER['HTTP_HOST'] ?? ''), ':')) !== 0) {
            throw new UserError('bad_request', 'Request refused.', 403);
        }
        $panel = new Panel($app, $session);
        $panel->checkCsrf(Web::header('X-CSRF-Token'));
        $input = Web::input();
        if (($input['action'] ?? '') !== 'logout') {
            $panel->seen(Web::clientIp($app), (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        }
        $str = static function (string $key) use ($input): string {
            return is_scalar($input[$key] ?? null) ? (string) $input[$key] : '';
        };
        $int = static function (string $key) use ($input): int {
            return is_numeric($input[$key] ?? null) ? (int) $input[$key] : 0;
        };
        switch ($str('action')) {
            case 'overview':
                $result = $panel->overview();
                break;
            case 'topup':
                $result = $panel->topup($str('amount'), $str('promo'), Web::clientIp($app));
                break;
            case 'bundle':
                $result = $panel->buyBundle($int('id'), Web::clientIp($app));
                break;
            case 'telegram':
                $result = $panel->telegramLink();
                break;
            case 'activate_telegram':
                // Used by the website's sign-up page right after a new account was created and logged in.
                $result = $panel->activationLink($str('telegram'));
                break;
            case 'activation_status':
                $result = $panel->activationStatus();
                break;
            case 'twostep_start':
                $result = $panel->twoStepStart();
                break;
            case 'twostep_confirm':
                $panel->twoStepConfirm($str('code'));
                $result = ['two_step' => true];
                break;
            case 'twostep_disable':
                $panel->twoStepDisable($str('code'));
                $result = ['two_step' => false];
                break;

            // ----------------------------------------------------- customer
            case 'home':
                $result = $panel->callStats();
                break;
            case 'calls':
                $result = $panel->calls($str('kind') === 'failed', $int('before'), $str('q'));
                break;
            case 'support':
                $result = $panel->support($str('before'));
                break;
            case 'support_send':
                $result = $panel->supportSend($str('text'));
                break;
            case 'notice_close':
                $panel->closeNotices($str('id'));
                $result = [];
                break;
            case 'sip_secret':
                $result = ['secret' => $panel->sipSecret($int('id'))];
                break;
            case 'ping':
                // The open page says it is still there (who is online), and gets the support badge back.
                $result = ['ok' => true];
                break;
            case 'logout':
                $panel->leave();
                $result = [];
                break;
            case 'sip_callerid':
                $result = $panel->setCallerId($str('line'), $str('callerid'));
                break;
            case 'alert_set':
                $result = $panel->setAlert($str('level'));
                break;
            case 'password':
                $panel->changePassword($str('current'), $str('new'));
                $result = ['changed' => true];
                break;

            // -------------------------------------------------------- admin
            case 'dashboard':
                $result = $panel->admin()->dashboard();
                break;
            case 'users':
                $result = $panel->admin()->customersList($str('filter'), $str('q'), $int('page'));
                break;
            case 'user_status':
                $result = $panel->admin()->setStatus($int('id'), $str('status'));
                break;
            case 'user_credit':
                $result = $panel->admin()->credit($int('id'), $str('amount'), $str('note'));
                break;
            case 'clear_preview':
                $result = $panel->admin()->clearPreview($str('kind'), $int('days'));
                break;
            case 'clear_start':
                $result = $panel->admin()->clearStart($str('kind'), $int('days'), $int('expect'));
                break;
            case 'clear_more':
                $result = $panel->admin()->clearMore($str('job'));
                break;
            case 'online':
                $result = $panel->admin()->online();
                break;
            case 'customer_card':
                $result = $panel->admin()->customerCard($int('id'));
                break;
            case 'note_save':
                $result = ['note' => $panel->admin()->saveNote($int('id'), $str('text'))];
                break;
            case 'activity':
                $result = $panel->admin()->activity($str('q'), $int('before'));
                break;
            case 'device_info':
                $result = $panel->admin()->deviceStatus();
                break;
            case 'device_create':
                $result = $panel->admin()->deviceCreate(!empty($input['reply']));
                break;
            case 'device_off':
                $result = $panel->admin()->deviceOff();
                break;
            case 'user_cid':
                $result = $panel->admin()->setCallerIdAccess($int('id'), !empty($input['on']));
                break;
            case 'admin_sip_cid':
                $result = $panel->admin()->sipCallerId($int('id'), $str('line'), $str('callerid'));
                break;
            case 'user_cdr':
                $result = $panel->admin()->setCallRecords($int('id'), !empty($input['on']));
                break;
            case 'inbox':
                $result = $panel->admin()->inbox(!empty($input['waiting']), $str('q'));
                break;
            case 'conversation':
                $result = $panel->admin()->conversation($str('thread'), $str('before'));
                break;
            case 'reply':
                $result = $panel->admin()->reply($str('thread'), $str('text'));
                break;
            case 'audiences':
                $result = $panel->admin()->audiences();
                break;
            case 'send':
                $result = $panel->admin()->send($str('audience'), $str('username'), $str('text'), !empty($input['panel']), !empty($input['telegram']), $int('days'));
                break;
            case 'send_more':
                $result = $panel->admin()->sendMore($str('batch'));
                break;
            case 'notice_remove':
                $panel->admin()->removeNotice($str('id'));
                $result = [];
                break;
            case 'templates':
                $result = $panel->admin()->templates();
                break;
            case 'template_save':
                $result = $panel->admin()->saveTemplate($str('id'), $str('title'), $str('text'), $str('audience'));
                break;
            case 'template_delete':
                $panel->admin()->deleteTemplate($str('id'));
                $result = [];
                break;
            case 'admin_calls':
                $result = $panel->admin()->calls($str('kind') === 'failed', $str('user'), $int('before'), $str('q'));
                break;
            default:
                throw new UserError('bad_request', 'Unknown action.');
        }
        Web::json(['ok' => true, 'data' => $result]);
    } catch (UserError $e) {
        Web::json(['ok' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]], $e->httpStatus);
    } catch (\Throwable $e) {
        $app->log('error', 'Panel add-on action failed', ['error' => $e->getMessage()]);
        Web::json(['ok' => false, 'error' => ['code' => 'server_error', 'message' => 'Something went wrong. Please try again.']], 500);
    }
}

// ------------------------------------------------------------------ page

// Not logged in: open the website's login page, which comes back here. Not inside a MagnusBilling window
// (Sec-Fetch-Dest: iframe), where the page shows a "log in" link for the whole window instead.
$siteLogin = $app->siteLoginUrl();
if ($session === null && $siteLogin !== '' && strtolower((string) Web::header('Sec-Fetch-Dest')) !== 'iframe') {
    $back = (string) ($_SERVER['REQUEST_URI'] ?? '');
    header('Cache-Control: no-store');
    header('Location: ' . $siteLogin . (strpos($siteLogin, '?') === false ? '?' : '&') . 'next=' . rawurlencode($back), true, 302);
    exit;
}

$nonce = Web::nonce();
Web::securityHeaders($nonce);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');

$site = $app->config['site'];
$pay = $app->config['payments'];
$payments = $app->payments();
$e = [Web::class, 'e'];

$panel = null;
$view = null;
$error = null;
if ($session !== null) {
    try {
        $panel = new Panel($app, $session);
        $view = $panel->overview();
        $panel->seen(Web::clientIp($app), (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    } catch (UserError $ex) {
        $error = $ex->getMessage();
    } catch (\Throwable $ex) {
        $app->log('error', 'Panel add-on page failed', ['error' => $ex->getMessage()]);
        $error = 'This page is unavailable right now. Please try again in a few minutes.';
    }
}
$isAdmin = $panel !== null && $panel->isAdmin();

$customerTabs = ['home' => '🏠 Home', 'calls' => '📞 Calls', 'sip' => '☎️ SIP lines', 'support' => '💬 Support', 'topup' => '💳 Top up', 'security' => '🔐 Telegram & security'];
$adminTabs = ['dash' => '📊 Dashboard', 'users' => '👥 Customers', 'inbox' => '💬 Inbox', 'send' => '📣 Send message', 'calls' => '📞 Calls', 'activity' => '🧾 Activity', 'security' => '🔐 Security'];
$tab = (string) ($_GET['tab'] ?? 'home');
$can = [];
if ($isAdmin) {
    // Only what the admin's MagnusBilling group may see.
    $can = $panel->admin()->permissions();
    foreach (['users' => 'users', 'calls' => 'calls', 'activity' => 'activity'] as $key => $right) {
        if (empty($can[$right])) {
            unset($adminTabs[$key]);
        }
    }
    $tab = ['home' => 'dash', 'support' => 'inbox'][$tab] ?? $tab;
    $tab = isset($adminTabs[$tab]) || $tab === 'topup' ? $tab : 'dash';
    $tabs = $adminTabs;
} else {
    // Calls and call prices only when an admin turned call records on for the account (as in the bot).
    if ($view === null || empty($view['cdr'])) {
        unset($customerTabs['calls']);
    }
    $tab = isset($customerTabs[$tab]) ? $tab : 'home';
    $tabs = $customerTabs;
}
$titles = $tabs + ['topup' => '💳 Top up'];
$title = trim((string) preg_replace('/^\S+\s/u', '', $titles[$tab]));

$bot = ltrim((string) ($app->config['telegram']['bot_username'] ?? ''), '@');
$client = [
    'csrf' => $panel !== null ? $panel->csrfToken() : '',
    'tab' => $tab,
    'admin' => $isAdmin,
    'symbol' => (string) $pay['currency_symbol'],
    'currency' => (string) $pay['currency'],
    'min' => (float) $pay['min_amount'],
    'max' => (float) $pay['max_amount'],
    'detail' => $view !== null && !empty($view['cdr']),
    'bot' => $bot,
    'user' => substr(trim((string) ($_GET['user'] ?? '')), 0, 100),
    'thread' => substr(trim((string) ($_GET['thread'] ?? '')), 0, 110),
    'can' => $can,
    'alert' => $view !== null ? $view['alert'] : null,
];
$presets = array_values(array_filter(array_map('floatval', (array) $pay['presets']), static function (float $v) use ($pay): bool {
    return $v >= (float) $pay['min_amount'] && $v <= (float) $pay['max_amount'];
}));
$coins = array_slice(array_map('strval', (array) ($pay['coins'] ?? [])), 0, 6);
$loginUrl = $app->panelLoginUrl();
$badge = static function (int $n): string {
    return $n > 0 ? ' <span class="count">' . ($n > 99 ? '99+' : $n) . '</span>' : '';
};
$waiting = 0;
if ($isAdmin && $view !== null) {
    try {
        $waiting = $app->support()->waiting();
    } catch (\Throwable $ex) {
    }
}
$theme = Settings::normalizeTheme((string) ($site['theme'] ?? 'voip'));
$themeColor = ['voip' => '#050a14', 'emerald' => '#03100b', 'violet' => '#0b0614', 'luxury' => '#07070a', 'light' => '#f5f7fb'][$theme];
$brand = trim((string) ($app->config['telegram']['name'] ?? '')) !== '' ? (string) $app->config['telegram']['name'] : (string) $site['name'];
$magnusPath = (string) (parse_url($loginUrl !== '' ? $loginUrl : '/panel/', PHP_URL_PATH) ?: '/panel/');
$magnusPath = rtrim($magnusPath, '/') . '/';
if (substr($magnusPath, -10) === 'index.php/') {
    $magnusPath = substr($magnusPath, 0, -10);
}
$client['magnus'] = $magnusPath;
$client['login'] = $siteLogin !== '' ? $siteLogin : $magnusPath;
?><!doctype html>
<html lang="en" data-theme="<?= $e($theme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="<?= $e($themeColor) ?>">
    <title><?= $e($title) ?> · <?= $e($brand) ?></title>
    <script nonce="<?= $e($nonce) ?>">if (window.top !== window.self) document.documentElement.className += ' framed';</script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=<?= Settings::THEME_FONTS[$theme] ?>&display=swap">
    <link rel="stylesheet" href="panel.css?v=13">
</head>
<body>
<div class="backdrop" aria-hidden="true"></div>
<?php if ($view !== null): ?>
    <header class="topbar">
        <div class="topbar-inner">
            <a class="brand" href="?tab=<?= $isAdmin ? 'dash' : 'home' ?>">
                <span class="brand-logo" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M6.6 10.8a15.1 15.1 0 0 0 6.6 6.6l2.2-2.2a1 1 0 0 1 1-.25 11.4 11.4 0 0 0 3.6.57 1 1 0 0 1 1 1V20a1 1 0 0 1-1 1A17 17 0 0 1 3 4a1 1 0 0 1 1-1h3.5a1 1 0 0 1 1 1c0 1.25.2 2.45.57 3.57a1 1 0 0 1-.25 1z" fill="currentColor"/></svg></span>
                <span class="brand-name"><?= $e($brand) ?></span>
            </a>
            <?php if (!$isAdmin): ?>
                <a class="top-balance" href="?tab=topup" title="Balance · top up"><span class="muted small">Balance</span> <b><?= $e((string) $pay['currency_symbol'] . $view['credit']) ?></b></a>
            <?php else: ?>
                <a class="top-link" href="<?= $e($magnusPath) ?>" id="open-magnus" title="MagnusBilling's own panel: trunks, plans, rates and everything else">⚙️ <span class="long">MagnusBilling</span></a>
            <?php endif; ?>
            <span class="top-user" title="Logged in"><?= $e($view['username']) ?></span>
            <button type="button" class="mini" id="logout">Log out</button>
        </div>
    </header>
<?php endif; ?>
<main class="wrap<?= $isAdmin && !in_array($tab, ['topup', 'security'], true) ? ' wide' : '' ?>">
    <?php if ($session === null): ?>
        <section class="card center">
            <h1>Please log in</h1>
            <p class="muted">Log in to see your calls, SIP lines and balance, chat with support, top up and connect Telegram.</p>
            <?php if ($siteLogin !== ''): ?>
                <p><a class="btn" href="<?= $e($siteLogin) ?>" target="_top">Log in</a></p>
            <?php elseif ($loginUrl !== ''): ?>
                <p><a class="btn" href="<?= $e($loginUrl) ?>" target="_top">Open the customer panel</a></p>
            <?php else: ?>
                <p class="muted small">If you are logged in, reload the panel. This page must be opened from the same address as the panel.</p>
            <?php endif; ?>
        </section>
    <?php elseif ($error !== null): ?>
        <section class="card center">
            <h1>Unavailable</h1>
            <p class="muted"><?= $e($error) ?></p>
        </section>
    <?php else: ?>
        <header class="head">
            <div>
                <p class="eyebrow"><?= $e($site['name']) ?><?= $isAdmin ? ' · admin' : '' ?></p>
                <h1><?= $e($isAdmin ? $title : ($view['name'] !== '' ? $view['name'] : $view['username'])) ?></h1>
                <p class="muted small"><?= $isAdmin ? 'Logged in as' : 'Account' ?> <code><?= $e($view['username']) ?></code></p>
            </div>
            <?php if (!$isAdmin || $tab === 'topup'): ?>
                <div class="balance">
                    <span class="muted small">Balance</span>
                    <strong id="balance"><?= $e($view['credit']) ?></strong>
                </div>
            <?php endif; ?>
        </header>
        <?php if ($isAdmin && in_array($tab, ['topup', 'security'], true)): ?>
            <p class="note">This is your own admin account. Customers see this page with their account.</p>
        <?php endif; ?>

        <nav class="tabs" aria-label="Sections">
            <?php foreach ($tabs as $key => $label): ?>
                <a href="?tab=<?= $e($key) ?>" class="<?= $tab === $key ? 'on' : '' ?>"><?= $e($label) ?><?php
                    if ($key === 'support') { echo $badge((int) $view['support_unread']); }
                    if ($key === 'inbox') { echo $badge($waiting); } ?></a>
            <?php endforeach; ?>
        </nav>

        <?php if (!$isAdmin && $view['notices'] !== [] && in_array($tab, ['home', 'calls', 'topup'], true)): ?>
            <section class="notices" id="notices" aria-label="Announcements">
                <?php foreach ($view['notices'] as $notice): ?>
                    <div class="notice">
                        <span class="notice-icon" aria-hidden="true">📣</span>
                        <div><p><?= nl2br($e($notice['text'])) ?></p><small class="muted"><?= $e(date('j M Y', $notice['time'])) ?></small></div>
                    </div>
                <?php endforeach; ?>
                <button class="link small" type="button" id="notices-close" data-id="<?= $e($view['notices'][0]['id']) ?>">Hide</button>
            </section>
        <?php endif; ?>

        <?php if ($tab === 'home'): ?>
            <?php $credit = (float) str_replace(',', '', (string) $view['credit']); $level = (float) $view['alert']['level']; ?>
            <?php if ($level > 0 && $credit < $level): ?>
                <section class="card lowbal">
                    <div><h2>⚠️ Your balance is low</h2><p class="muted small">You have <?= $e($pay['currency_symbol'] . $view['credit']) ?> left, below your alert level of <?= $e($pay['currency_symbol'] . number_format($level, 2)) ?>. Calls stop when it runs out.</p></div>
                    <a class="btn" href="?tab=topup">Top up now</a>
                </section>
            <?php endif; ?>
            <section class="tiles">
                <a class="tile" href="?tab=topup"><span class="ico">💳</span><b>Top up</b><small>Add credit with crypto</small></a>
                <?php if (!empty($view['cdr'])): ?>
                    <a class="tile" href="?tab=calls"><span class="ico">📞</span><b>My calls</b><small>History, minutes and spending</small></a>
                <?php endif; ?>
                <a class="tile" href="?tab=sip"><span class="ico">☎️</span><b>SIP lines</b><small>Login details for your phone or PBX</small></a>
                <a class="tile" href="?tab=support"><span class="ico">💬</span><b>Support<?= $badge((int) $view['support_unread']) ?></b><small><?= (int) $view['support_unread'] > 0 ? 'New reply from our team' : 'Chat with our team' ?></small></a>
                <a class="tile" href="?tab=security"><span class="ico">🔐</span><b>Telegram &amp; security</b><small><?= $view['telegram']['linked'] > 0 ? 'Telegram connected' : 'Connect Telegram' ?> · two-step <?= $view['two_step'] ? 'on' : 'off' ?></small></a>
            </section>
            <?php if (!empty($view['cdr'])): ?>
                <section class="card">
                    <div class="row"><h2>Your calls</h2><a class="small" href="?tab=calls">See all calls →</a></div>
                    <div class="stats" id="home-stats"><p class="muted small">Loading…</p></div>
                    <div class="chart" id="home-chart" aria-label="Spending in the last 14 days"></div>
                    <ul class="call-list" id="home-calls"></ul>
                </section>
            <?php endif; ?>
            <?php if ($view['telegram']['enabled'] && $view['telegram']['linked'] === 0): ?>
                <section class="card hint">
                    <h2>Get alerts in Telegram</h2>
                    <p class="muted">Connect @<?= $e($view['telegram']['bot']) ?> for payment messages, low-balance alerts and support replies on your phone.</p>
                    <a class="btn" href="?tab=security">Connect Telegram</a>
                </section>
            <?php endif; ?>

        <?php elseif ($tab === 'sip' && !$isAdmin): ?>
            <?php
            $sipError = null;
            $lines = [];
            try {
                $lines = $panel->sipLines();
            } catch (\Throwable $ex) {
                $sipError = $ex instanceof UserError ? $ex->getMessage() : 'Your SIP lines could not be loaded right now. Please try again in a minute.';
                if (!$ex instanceof UserError) {
                    $app->log('error', 'Panel SIP lines failed', ['error' => $ex->getMessage()]);
                }
            }
            $sipServer = $panel->sipServer();
            ?>
            <section class="card">
                <h2>☎️ Your SIP lines</h2>
                <p class="muted small">Put these details in your phone, softphone (Zoiper, MicroSIP, Linphone…) or PBX. Dial numbers in international format, for example <code>14155550123</code>.</p>
                <?php if ($sipError !== null): ?>
                    <p class="msg err"><?= $e($sipError) ?></p>
                <?php elseif ($lines === []): ?>
                    <p class="msg">Your account has no SIP line yet. Message <a href="?tab=support">support</a> and we will set one up.</p>
                <?php else: ?>
                    <div class="sip-list">
                        <?php foreach ($lines as $line): ?>
                            <article class="sip">
                                <div class="sip-head">
                                    <b><?= $e($line['name']) ?></b>
                                    <?php if ($line['status'] !== ''): ?>
                                        <span class="badge <?= $line['status'] === 'online' ? 'ok' : '' ?>"><i class="dot <?= $line['status'] === 'online' ? 'on' : '' ?>"></i><?= $line['status'] === 'online' ? 'Connected' : 'Not connected' ?></span>
                                    <?php endif; ?>
                                </div>
                                <dl class="kv">
                                    <div><dt>Username</dt><dd><span><?= $e($line['name']) ?></span><button type="button" class="mini" data-copy="<?= $e($line['name']) ?>">Copy</button></dd></div>
                                    <div><dt>Password</dt><dd><span class="secret" data-sip="<?= (int) $line['id'] ?>">••••••••</span><button type="button" class="mini" data-reveal="<?= (int) $line['id'] ?>">Show</button></dd></div>
                                    <div><dt>Server</dt><dd><span><?= $e($sipServer['server']) ?></span><button type="button" class="mini" data-copy="<?= $e($sipServer['server']) ?>">Copy</button></dd></div>
                                    <div><dt>Port</dt><dd><span><?= $e($sipServer['port']) ?> UDP</span></dd></div>
                                    <?php if (!empty($view['callerid'])): ?>
                                        <div><dt>Caller ID</dt><dd><span class="cid-value"><?= $e($line['callerid'] !== '' ? $line['callerid'] : 'not set') ?></span><button type="button" class="mini" data-cid="<?= $e($line['name']) ?>" data-current="<?= $e($line['callerid']) ?>">✏️ Change</button></dd></div>
                                    <?php elseif ($line['callerid'] !== ''): ?><div><dt>Caller ID</dt><dd><span><?= $e($line['callerid']) ?></span></dd></div><?php endif; ?>
                                    <?php if ($line['codecs'] !== ''): ?><div><dt>Codecs</dt><dd><span><?= $e($line['codecs']) ?></span></dd></div><?php endif; ?>
                                </dl>
                                <?php if ($line['webrtc'] && $siteLogin !== ''): ?>
                                    <p class="small" style="margin:10px 0 0">🌐 Browser calling is on for this line: <a href="/webphone/" target="_top">open the webphone</a>.</p>
                                <?php endif; ?>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <p class="msg" id="sip-msg" role="status" hidden></p>
            </section>

        <?php elseif ($tab === 'calls' && !$isAdmin): ?>
            <section class="card">
                <div class="stats" id="call-stats"><p class="muted small">Loading…</p></div>
            </section>
            <section class="card">
                <div class="toolbar">
                    <div class="seg" role="group" aria-label="Which calls">
                        <button type="button" class="on" data-kind="answered">Answered</button>
                        <button type="button" data-kind="failed">Not connected</button>
                    </div>
                    <input type="search" id="call-search" placeholder="Search a number" inputmode="tel" aria-label="Search a number">
                    <a class="btn light" id="call-csv" href="#">⬇ CSV · 30 days</a>
                </div>
                <ul class="call-list" id="call-rows"></ul>
                <button type="button" id="call-more" class="btn light wide" hidden>Load older calls</button>
                <p class="msg" id="calls-msg" role="status" hidden></p>
            </section>

        <?php elseif ($tab === 'support'): ?>
            <section class="card chat">
                <div class="row"><h2>💬 Support</h2><span class="badge <?= $view['telegram']['linked'] > 0 ? 'ok' : '' ?>"><?= $view['telegram']['linked'] > 0 ? 'Replies also in Telegram' : 'Replies here' ?></span></div>
                <p class="muted small">Write to our team. You get the answer here<?= $view['telegram']['linked'] > 0 ? ' and in Telegram (@' . $e($bot) . ')' : '' ?>.
                    Messages you send to @<?= $e($bot) ?> in Telegram show up here too.</p>
                <button type="button" class="link small" id="chat-older" hidden>Show older messages</button>
                <div class="thread" id="thread" aria-live="polite"><p class="muted small">Loading…</p></div>
                <form id="chat-form" class="composer">
                    <textarea id="chat-text" maxlength="3000" rows="3" placeholder="Type your message…" required aria-label="Your message"></textarea>
                    <button class="btn" type="submit">Send</button>
                </form>
                <p class="msg" id="chat-msg" role="status" hidden></p>
            </section>

        <?php elseif ($tab === 'dash'): ?>
            <div id="dash"><section class="card"><p class="muted">Loading the dashboard…</p></section></div>

        <?php elseif ($tab === 'users'): ?>
            <section class="card">
                <div class="toolbar">
                    <div class="seg scroll" role="group" aria-label="Filter">
                        <?php foreach (['all' => 'All', 'online' => '🟢 In panel now', 'active' => 'Active', 'pending' => 'Pending', 'blocked' => 'Blocked', 'low' => 'Low balance', 'linked' => 'Telegram', 'new' => 'New (7 days)'] as $key => $label): ?>
                            <button type="button" data-filter="<?= $e($key) ?>" class="<?= $key === 'all' ? 'on' : '' ?>"><?= $e($label) ?></button>
                        <?php endforeach; ?>
                    </div>
                    <input type="search" id="user-search" placeholder="Username, name, email or phone" aria-label="Search customers">
                    <a class="btn light" id="user-csv" href="#">⬇ CSV</a>
                </div>
                <p class="muted small" id="user-total"></p>
                <div class="users" id="user-rows"></div>
                <div class="pager">
                    <button type="button" class="btn light" id="user-prev" hidden>← Newer</button>
                    <button type="button" class="btn light" id="user-next" hidden>Older →</button>
                </div>
                <p class="msg" id="users-msg" role="status" hidden></p>
            </section>
            <?php if ($panel->admin()->can('refill', 'c')): ?>
                <section class="card" id="clear">
                    <h2>🧹 Set balances of inactive accounts to 0</h2>
                    <p class="muted small">Removes the remaining credit of accounts nobody uses. Check first: nothing changes until you confirm. Each balance is taken off with a MagnusBilling refill (with a note), so it shows in the account's refill history and you can give it back with ± Credit.</p>
                    <form id="clear-form" class="clear-form">
                        <fieldset class="audience">
                            <legend>Which accounts</legend>
                            <label><input type="radio" name="clear-kind" value="blocked" checked> <span><b>Blocked (inactive) accounts</b><small>Status inactive in MagnusBilling, with credit left</small></span></label>
                            <label><input type="radio" name="clear-kind" value="idle"> <span><b>No calls and no top-ups for
                                <select id="clear-days" aria-label="Days without calls or top-ups">
                                    <?php foreach ([30, 60, 90, 180, 365] as $d): ?><option value="<?= $d ?>"<?= $d === 90 ? ' selected' : '' ?>><?= $d ?> days</option><?php endforeach; ?>
                                </select></b><small>Any status. Accounts newer than that are left alone</small></span></label>
                            <label><input type="radio" name="clear-kind" value="nologin"> <span><b>Not logged in for
                                <select id="clear-days-login" aria-label="Days without logging in">
                                    <?php foreach ([30, 60, 90, 180, 365] as $d): ?><option value="<?= $d ?>"<?= $d === 90 ? ' selected' : '' ?>><?= $d ?> days</option><?php endforeach; ?>
                                </select></b><small>No panel login, no calls and no top-ups in that time. Customers who call are always kept, even if they never log in</small></span></label>
                        </fieldset>
                        <button class="btn light" type="submit" id="clear-check">Check which accounts</button>
                    </form>
                    <div id="clear-result" hidden></div>
                    <p class="msg" id="clear-msg" role="status" hidden></p>
                </section>
            <?php endif; ?>

        <?php elseif ($tab === 'inbox'): ?>
            <div class="inbox">
                <section class="card list-pane">
                    <div class="toolbar">
                        <div class="seg" role="group" aria-label="Which conversations">
                            <button type="button" class="on" data-waiting="1">Waiting</button>
                            <button type="button" data-waiting="0">All</button>
                        </div>
                        <input type="search" id="inbox-search" placeholder="Search account" aria-label="Search conversations">
                    </div>
                    <ul class="threads" id="threads"><li class="muted small">Loading…</li></ul>
                </section>
                <section class="card chat conv-pane" id="conv">
                    <p class="muted">Choose a conversation.</p>
                </section>
            </div>

        <?php elseif ($tab === 'send'): ?>
            <div class="send-grid">
                <section class="card">
                    <h2>📣 Send a message</h2>
                    <form id="send-form" class="send">
                        <fieldset class="audience">
                            <legend>Who gets it</legend>
                            <label><input type="radio" name="audience" value="user" checked> <span><b>One customer</b><small id="aud-user">Their panel, and Telegram if connected</small></span></label>
                            <input id="send-user" placeholder="Customer username" autocomplete="off" aria-label="Customer username">
                            <label><input type="radio" name="audience" value="all"> <span><b>All customers</b><small id="aud-all">…</small></span></label>
                            <label><input type="radio" name="audience" value="low"> <span><b>Customers with low balance</b><small id="aud-low">…</small></span></label>
                            <label><input type="radio" name="audience" value="bot"> <span><b>Everyone who used the Telegram bot</b><small id="aud-bot">…</small></span></label>
                        </fieldset>
                        <fieldset class="where" id="send-where">
                            <legend>Where</legend>
                            <label><input type="checkbox" id="send-panel" checked> In the customer panel</label>
                            <label><input type="checkbox" id="send-telegram" checked> In Telegram</label>
                            <label class="days" id="send-days-wrap">Show the announcement for
                                <select id="send-days"><option value="1">1 day</option><option value="3">3 days</option><option value="7" selected>7 days</option><option value="14">14 days</option><option value="30">30 days</option></select>
                            </label>
                        </fieldset>
                        <div class="saved-pick">
                            <p class="small"><b>⚡ Saved messages</b> <span class="muted">· click one to use it</span></p>
                            <div class="tpl-chips" id="tpl-chips"><span class="muted small">Loading…</span></div>
                        </div>
                        <label class="field"><span>Message</span>
                            <textarea id="send-text" rows="6" maxlength="3000" required placeholder="Write your message, or click a saved message above…"></textarea>
                            <small class="muted"><span id="send-count">0</span> / 3000 · <button type="button" class="link small" id="tpl-from-send">💾 Save this text as a saved message</button></small>
                        </label>
                        <button class="btn wide" type="submit" id="send-btn">Send</button>
                        <div class="progress" id="send-progress" hidden><div class="bar"><i id="send-bar"></i></div><p class="small" id="send-progress-text"></p></div>
                        <p class="msg" id="send-msg" role="status" hidden></p>
                    </form>
                </section>
                <aside>
                    <section class="card" id="saved">
                        <div class="row"><h2>⚡ Saved messages</h2><button type="button" class="mini" id="tpl-new">+ New</button></div>
                        <form id="tpl-form" class="tpl-form" hidden>
                            <label class="field"><span>Name</span><input id="tpl-title" maxlength="60" required placeholder="e.g. 🛠 Maintenance"></label>
                            <label class="field"><span>Picks this audience</span>
                                <select id="tpl-audience">
                                    <option value="">Keep what is selected</option>
                                    <option value="user">One customer (and Inbox replies)</option>
                                    <option value="all">All customers</option>
                                    <option value="low">Customers with low balance</option>
                                    <option value="bot">Everyone who used the bot</option>
                                </select>
                            </label>
                            <label class="field"><span>Text</span><textarea id="tpl-text" rows="5" maxlength="3000" required></textarea>
                                <small class="muted">Filled in when you use it: <code>{pay}</code> top-up page, <code>{panel}</code> customer panel, <code>{bot}</code> Telegram bot.</small>
                            </label>
                            <div class="actions"><button class="btn" type="submit" id="tpl-save">Save</button><button class="btn light" type="button" id="tpl-cancel">Cancel</button></div>
                            <p class="msg" id="tpl-msg" role="status" hidden></p>
                        </form>
                        <ul class="plain tpl-list" id="tpl-list"><li class="muted small">Loading…</li></ul>
                    </section>
                    <section class="card">
                        <h2>Announcements running</h2>
                        <ul class="plain" id="notice-list"><li class="muted small">Loading…</li></ul>
                    </section>
                    <section class="card">
                        <h2>Recent Telegram sends</h2>
                        <ul class="plain" id="batch-list"><li class="muted small">Loading…</li></ul>
                    </section>
                </aside>
            </div>

        <?php elseif ($tab === 'calls' && $isAdmin): ?>
            <section class="card">
                <div class="stats" id="call-stats"><p class="muted small">Loading…</p></div>
            </section>
            <section class="card">
                <div class="toolbar">
                    <div class="seg" role="group" aria-label="Which calls">
                        <button type="button" class="on" data-kind="answered">Answered</button>
                        <button type="button" data-kind="failed">Failed</button>
                    </div>
                    <input type="search" id="call-user" placeholder="Customer username" aria-label="Customer username" value="<?= $e($client['user']) ?>">
                    <input type="search" id="call-search" placeholder="Number" inputmode="tel" aria-label="Search a number">
                    <a class="btn light" id="call-csv" href="#">⬇ CSV · 30 days</a>
                </div>
                <ul class="call-list admin" id="call-rows"></ul>
                <button type="button" id="call-more" class="btn light wide" hidden>Load older calls</button>
                <p class="msg" id="calls-msg" role="status" hidden></p>
            </section>

        <?php elseif ($tab === 'activity'): ?>
            <section class="card">
                <p class="muted small">Every change made by admins in this panel and in the Telegram bot: credit, blocks, call records, messages, notes, passwords. Newest first, kept for a year.</p>
                <div class="toolbar">
                    <input type="search" id="act-search" placeholder="Admin, customer or action" aria-label="Search the activity">
                </div>
                <ul class="activity" id="act-rows"><li class="muted small">Loading…</li></ul>
                <button type="button" id="act-more" class="btn light wide" hidden>Load older</button>
                <p class="msg" id="act-msg" role="status" hidden></p>
            </section>

        <?php elseif ($tab === 'topup'): ?>
            <section class="card">
                <h2>Add credit</h2>
                <p class="muted">Pay with <?= $e($coins !== [] ? implode(', ', array_slice($coins, 0, 3)) . ' and more' : 'crypto') ?>. Your balance updates automatically once the payment confirms.</p>
                <form id="topup" class="topup" autocomplete="off">
                    <?php if ($presets !== []): ?>
                        <div class="chips" role="group" aria-label="Amount">
                            <?php foreach ($presets as $preset): ?>
                                <button type="button" class="chip" data-amount="<?= $e($preset) ?>"><?= $e($payments->money($preset, true)) ?></button>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <label class="field">
                        <span>Amount (<?= $e($pay['currency']) ?>)</span>
                        <span class="money"><i><?= $e($pay['currency_symbol']) ?></i><input id="amount" name="amount" inputmode="decimal" placeholder="<?= $e(number_format((float) $pay['min_amount'], 2)) ?>" required></span>
                        <small class="muted">From <?= $e($payments->money($pay['min_amount'])) ?> to <?= $e($payments->money($pay['max_amount'])) ?></small>
                    </label>
                    <details class="promo">
                        <summary>Have a promo code?</summary>
                        <input id="promo" name="promo" maxlength="32" placeholder="CODE">
                    </details>
                    <button class="btn wide" type="submit" id="pay">Pay with crypto</button>
                    <p class="msg" id="topup-msg" role="status" hidden></p>
                </form>
            </section>

            <?php if ($view['bundles']['for_sale'] !== []): $active = $view['bundles']['active']; ?>
                <section class="card">
                    <h2>📦 Minute bundles</h2>
                    <?php if ($active !== null): ?>
                        <p class="msg ok">Active: <b><?= $e($active['label']) ?></b> (<?= $e($active['includes']) ?>). It renews from your balance every <?= $e($active['period']) ?>.</p>
                    <?php else: ?>
                        <p class="muted">Pay once with crypto. The bundle then renews from your balance every period while there is enough credit.</p>
                    <?php endif; ?>
                    <div class="bundles">
                        <?php foreach ($view['bundles']['for_sale'] as $bundle): $isActive = $active !== null && $active['id'] === $bundle['id']; ?>
                            <div class="bundle<?= $isActive ? ' on' : '' ?>">
                                <strong><?= $e($bundle['label']) ?></strong>
                                <span><?= $e($bundle['includes']) ?></span>
                                <span class="muted small">per <?= $e($bundle['period']) ?></span>
                                <b class="price"><?= $e($bundle['price']) ?></b>
                                <button class="btn" type="button" data-bundle="<?= (int) $bundle['id'] ?>"><?= $isActive ? 'Pay next ' . $e($bundle['period']) : 'Buy' ?></button>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($active !== null): ?>
                        <p class="small muted">Buying a different bundle replaces the active one.</p>
                    <?php endif; ?>
                    <p class="msg" id="bundle-msg" role="status" hidden></p>
                </section>
            <?php endif; ?>

            <?php if ($view['referral'] !== null): $ref = $view['referral']; ?>
                <section class="card">
                    <div class="row">
                        <h2>🎁 Invite friends</h2>
                        <span class="badge ok"><?= $e(number_format($ref['earned'], 2)) ?> earned</span>
                    </div>
                    <?php foreach ($ref['rules'] as $rule): ?>
                        <p class="muted"><?= $rule /* built and escaped by Referrals::rules() */ ?></p>
                    <?php endforeach; ?>
                    <div class="copy">
                        <input id="ref-link" value="<?= $e($ref['web']) ?>" readonly aria-label="Your invite link">
                        <button class="btn" type="button" id="ref-copy" data-copy="ref-link">Copy</button>
                    </div>
                    <?php if ($ref['telegram'] !== ''): ?>
                        <p class="small muted">Telegram link: <a href="<?= $e($ref['telegram']) ?>" target="_blank" rel="noopener"><?= $e($ref['telegram']) ?></a></p>
                    <?php endif; ?>
                    <p class="small muted">Friends invited: <b><?= (int) $ref['friends'] ?></b> · rewarded: <b><?= (int) $ref['rewarded'] ?></b></p>
                </section>
            <?php endif; ?>

            <section class="card">
                <h2>Recent top-ups</h2>
                <?php if ($view['orders'] === []): ?>
                    <p class="muted">No top-ups yet.</p>
                <?php else: ?>
                    <ul class="orders">
                        <?php foreach ($view['orders'] as $order): ?>
                            <li>
                                <span><strong><?= $e($order['amount']) ?></strong><small class="muted"><?= $e($order['date']) ?></small></span>
                                <a class="status s-<?= $e($order['status']) ?>" href="<?= $e($app->baseUrl() . '/status.php?order=' . rawurlencode($order['id'])) ?>" target="_blank" rel="noopener"><?= $e($order['label']) ?></a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        <?php else: ?>
            <?php if ($isAdmin && !empty($can['users'])): ?>
                <section class="card" id="device">
                    <div class="row"><h2>📟 Desk phone status</h2><span class="badge" id="dev-badge">…</span></div>
                    <p class="muted">A secret link for the Unity Carrier desk phone (ESP32 with a touch screen). Its admin screens then show who is in
                        the customer panel, live and recent calls, money today, sign-ups waiting and the support chats, and it chimes when a
                        support message or a payment comes in. Paste the link into the phone's setup page; turn it off here at any time.</p>
                    <p class="small muted" id="dev-info"></p>
                    <div id="dev-new" class="dev-new" hidden>
                        <label class="field"><span>Your link (shown only now: copy it to the phone)</span><input id="dev-url" readonly></label>
                        <button class="btn light" type="button" id="dev-copy">Copy</button>
                    </div>
                    <label class="check"><input type="checkbox" id="dev-reply"> Let the phone answer support chats with a saved message</label>
                    <div class="actions">
                        <button class="btn" type="button" id="dev-create">Make a link</button>
                        <button class="btn light" type="button" id="dev-off" hidden>Turn off</button>
                    </div>
                    <p class="msg" id="dev-msg" role="status" hidden></p>
                </section>
            <?php endif; ?>
            <?php if ($view['telegram']['enabled']): ?>
                <section class="card">
                    <div class="row">
                        <h2>Telegram</h2>
                        <span class="badge <?= $view['telegram']['linked'] > 0 ? 'ok' : '' ?>"><?= $view['telegram']['linked'] > 0 ? 'Connected' : 'Not connected' ?></span>
                    </div>
                    <p class="muted">Connect @<?= $e($view['telegram']['bot']) ?> to your account:</p>
                    <ul class="ticks">
                        <li>A message for every payment, and when your credit lands</li>
                        <li>An alert when your balance runs low</li>
                        <li>Top up, check your balance and calls, and chat with support in Telegram</li>
                    </ul>
                    <?php if ($view['telegram']['linked'] > 0): ?>
                        <p class="muted small">Connected to <?= (int) $view['telegram']['linked'] ?> Telegram chat<?= $view['telegram']['linked'] === 1 ? '' : 's' ?>. You can connect another one below.</p>
                    <?php endif; ?>
                    <button class="btn" type="button" id="tg">Connect Telegram</button>
                    <p class="msg" id="tg-msg" role="status" hidden></p>
                </section>
            <?php endif; ?>

            <?php if (!$isAdmin): ?>
                <section class="card" id="alert">
                    <div class="row"><h2>🔔 Low-balance alert</h2><span class="badge <?= $view['alert']['level'] > 0 ? 'ok' : '' ?>" id="alert-badge"><?= $view['alert']['level'] > 0 ? 'On' : 'Off' ?></span></div>
                    <p class="muted">We warn you <?= $view['telegram']['enabled'] ? 'in Telegram and ' : '' ?>on your Home page when your balance drops below:</p>
                    <div class="seg" role="group" aria-label="Alert level" id="alert-levels">
                        <?php foreach ($view['alert']['options'] as $option): ?>
                            <button type="button" data-level="<?= (int) $option ?>" class="<?= (float) $option === (float) $view['alert']['level'] ? 'on' : '' ?>"><?= $option === 0 ? 'Off' : $e($pay['currency_symbol'] . $option) ?></button>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($view['telegram']['enabled'] && $view['telegram']['linked'] === 0): ?>
                        <p class="small muted">Connect Telegram above to get the alert on your phone.</p>
                    <?php endif; ?>
                    <p class="msg" id="alert-msg" role="status" hidden></p>
                </section>
            <?php endif; ?>

            <section class="card" id="password">
                <h2>🔑 Change password</h2>
                <p class="muted">For logging in to this panel. Your SIP line passwords do not change.</p>
                <form id="pw-form" class="pw-form" autocomplete="on">
                    <input type="text" name="username" value="<?= $e($view['username']) ?>" autocomplete="username" hidden>
                    <label class="field"><span>Current password</span><input type="password" id="pw-current" autocomplete="current-password" required maxlength="100"></label>
                    <label class="field"><span>New password</span><input type="password" id="pw-new" autocomplete="new-password" required minlength="6" maxlength="30"><small class="muted">6 to 30 characters, no spaces or quotes</small></label>
                    <label class="field"><span>New password again</span><input type="password" id="pw-again" autocomplete="new-password" required minlength="6" maxlength="30"></label>
                    <button class="btn" type="submit" id="pw-save">Change password</button>
                </form>
                <p class="msg" id="pw-msg" role="status" hidden></p>
            </section>

            <section class="card" id="twostep">
                <div class="row">
                    <h2>Two-step login</h2>
                    <span class="badge <?= $view['two_step'] ? 'ok' : 'warn' ?>" id="ts-badge"><?= $view['two_step'] ? 'On' : 'Off' ?></span>
                </div>
                <p class="muted">Protects your account even if someone learns your password: logging in also needs a 6-digit code from an
                    app on your phone (Google Authenticator, Microsoft Authenticator, Authy…).</p>

                <div id="ts-off" <?= $view['two_step'] ? 'hidden' : '' ?>>
                    <button class="btn" type="button" id="ts-start">Turn on two-step login</button>
                    <div id="ts-setup" class="setup" hidden>
                        <ol>
                            <li>Open your authenticator app and scan this code.</li>
                            <li>Enter the 6-digit code the app shows.</li>
                        </ol>
                        <div class="qr" id="ts-qr" aria-label="QR code"></div>
                        <p class="small muted">Can't scan? Enter this key in the app: <code id="ts-secret"></code></p>
                        <form id="ts-confirm" class="inline">
                            <input id="ts-code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="123456" required>
                            <button class="btn" type="submit">Confirm</button>
                        </form>
                    </div>
                </div>

                <div id="ts-on" <?= $view['two_step'] ? '' : 'hidden' ?>>
                    <p class="small">You will be asked for the code at your first login each day and when you log in from a new IP address.
                        Keep the app on your phone. If you lose it, contact support.</p>
                    <details class="danger">
                        <summary>Turn off two-step login</summary>
                        <form id="ts-disable" class="inline">
                            <input id="ts-off-code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="Current code" required>
                            <button class="btn ghost" type="submit">Turn off</button>
                        </form>
                    </details>
                </div>
                <p class="msg" id="ts-msg" role="status" hidden></p>
            </section>
        <?php endif; ?>
        <footer class="foot">
            <span>© <?= date('Y') ?> <?= $e($brand) ?></span>
            <?php if ($bot !== ''): ?><a href="https://t.me/<?= $e($bot) ?>" rel="noopener" target="_blank">Telegram</a><?php endif; ?>
            <a href="<?= $e($app->termsUrl()) ?>" target="_blank" rel="noopener">Terms</a>
        </footer>
    <?php endif; ?>
</main>
<script type="application/json" id="panel-config"><?= json_encode($client, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="qrcode.js?v=1.4.4"></script>
<script src="panel.js?v=6"></script>
<script src="panel-app.js?v=9"></script>
</body>
</html>
