<?php

/**
 * Test suite (no dependencies):  php tests/run.php
 */

declare(strict_types=1);

use Gateway\App;
use Gateway\Http;
use Gateway\UserError;

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/FakeServices.php';

$tests = [];
$failures = 0;

function test(string $name, callable $fn): void
{
    global $tests;
    $tests[$name] = $fn;
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function same($expected, $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($message !== '' ? $message . ': ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function throwsUserError(callable $fn, string $code): void
{
    try {
        $fn();
    } catch (UserError $e) {
        same($code, $e->errorCode, 'error code');
        return;
    }
    throw new RuntimeException("Expected UserError {$code}");
}

/**
 * @return array{0:App, 1:FakeServices}
 */
function makeApp(array $overrides = []): array
{
    $fake = new FakeServices();
    Http::setTransport($fake);
    $config = [
        'site' => ['name' => 'Test Carrier', 'base_url' => 'https://pay.example.test'],
        'magnus' => ['url' => FakeServices::MAGNUS_URL, 'api_key' => FakeServices::MAGNUS_KEY, 'api_secret' => FakeServices::MAGNUS_SECRET],
        'oxapay' => ['merchant_api_key' => FakeServices::OXAPAY_KEY, 'base_url' => 'https://api.oxapay.test/v1'],
        'telegram' => ['enabled' => true, 'bot_token' => '123:abc', 'bot_username' => 'testpay_bot', 'admin_chat_ids' => [999], 'webhook_secret' => 'secret-secret-secret'],
        'database' => ['dsn' => 'sqlite::memory:'],
        'app' => ['log_file' => ''],
    ];
    foreach ($overrides as $section => $values) {
        $config[$section] = array_replace($config[$section] ?? [], $values);
    }

    return [new App($config), $fake];
}

function messagesTo(FakeServices $fake, string $chatId): array
{
    $out = [];
    foreach ($fake->telegram as $call) {
        if ($call['method'] === 'sendMessage' && (string) $call['params']['chat_id'] === $chatId) {
            $out[] = $call['params'];
        }
    }

    return $out;
}

// ---------------------------------------------------------------- input

test('amount parsing and limits', function () {
    [$app] = makeApp();
    $p = $app->payments();
    same('25.00', $p->parseAmount('25'));
    same('25.50', $p->parseAmount('25,5'));
    same('10.00', $p->parseAmount(10));
    throwsUserError(function () use ($p) { $p->parseAmount('abc'); }, 'invalid_amount');
    throwsUserError(function () use ($p) { $p->parseAmount('1.234'); }, 'invalid_amount');
    throwsUserError(function () use ($p) { $p->parseAmount('-5'); }, 'invalid_amount');
    throwsUserError(function () use ($p) { $p->parseAmount('4.99'); }, 'amount_too_low');
    throwsUserError(function () use ($p) { $p->parseAmount('1000.01'); }, 'amount_too_high');
});

test('username validation', function () {
    [$app] = makeApp();
    $p = $app->payments();
    same('alice', $p->normalizeUsername('  alice '));
    throwsUserError(function () use ($p) { $p->normalizeUsername(''); }, 'invalid_username');
    throwsUserError(function () use ($p) { $p->normalizeUsername("ali'ce"); }, 'invalid_username');
    throwsUserError(function () use ($p) { $p->normalizeUsername(str_repeat('a', 65)); }, 'invalid_username');
});

test('quote applies credit rate and the best bonus tier', function () {
    [$app] = makeApp(['payments' => ['credit_rate' => 2, 'bonus' => [['min' => 50, 'percent' => 5], ['min' => 100, 'percent' => 10]]]]);
    $p = $app->payments();
    same('40.0000', $p->quote('20.00')['credit']);
    same('105.0000', $p->quote('50.00')['credit']);
    same(10.0, $p->quote('150.00')['bonus_percent']);
    same('330.0000', $p->quote('150.00')['credit']);
});

test('config lists replace defaults instead of merging by index', function () {
    [$app] = makeApp(['payments' => ['presets' => [5, 20]]]);
    same([5, 20], $app->config['payments']['presets']);
});

// --------------------------------------------------------------- orders

test('create order: unknown user is rejected before any invoice', function () {
    [$app, $fake] = makeApp();
    throwsUserError(function () use ($app) {
        $app->payments()->createOrder(['username' => 'nobody', 'amount' => '10'], 'web');
    }, 'unknown_user');
    same(0, count($fake->invoices));
});

test('create order: signed Magnus lookup + OxaPay invoice', function () {
    [$app, $fake] = makeApp();
    $order = $app->payments()->createOrder(['username' => 'ALICE', 'amount' => '25'], 'web', ['ip' => '1.2.3.4']);
    same('pending', $order['status']);
    same('alice', $order['username'], 'stores the canonical Magnus username');
    same(7, (int) $order['magnus_user_id']);
    check((bool) preg_match('/^[a-f0-9]{24}$/', $order['id']), 'random order id');
    $invoice = $fake->invoices[$order['track_id']];
    same(25.0, (float) $invoice['amount']);
    same('USD', $invoice['currency']);
    same($order['id'], $invoice['order_id']);
    same('https://pay.example.test/webhook.php', $invoice['callback_url']);
    same('https://pay.example.test/status.php?order=' . $order['id'], $invoice['return_url']);
    same('https://pay.oxapay.com/123/' . $order['track_id'], $order['payment_url']);
});

test('create order: OxaPay outage marks the order failed with a friendly error', function () {
    [$app, $fake] = makeApp();
    $fake->oxapayDown = true;
    throwsUserError(function () use ($app) {
        $app->payments()->createOrder(['username' => 'alice', 'amount' => '10'], 'web');
    }, 'gateway_unavailable');
    $orders = $app->payments()->recent();
    same('failed', $orders[0]['status']);
    check(strpos((string) $orders[0]['last_error'], 'maintenance') !== false, 'stores the provider error');
});

test('create order: return_url and reference only for trusted API clients', function () {
    [$app, $fake] = makeApp();
    $input = ['username' => 'alice', 'amount' => '10', 'reference' => 'INV-77', 'return_url' => 'https://crm.example/done'];
    $public = $app->payments()->createOrder($input, 'web');
    same(null, $public['reference']);
    check(strpos($fake->invoices[$public['track_id']]['return_url'], 'pay.example.test/status.php') !== false, 'public caller cannot change return_url');

    $trusted = $app->payments()->createOrder($input, 'api', ['trusted' => true]);
    same('INV-77', $trusted['reference']);
    same('https://crm.example/done', $fake->invoices[$trusted['track_id']]['return_url']);

    throwsUserError(function () use ($app) {
        $app->payments()->createOrder(['username' => 'alice', 'amount' => '10', 'return_url' => 'javascript:alert(1)'], 'api', ['trusted' => true]);
    }, 'invalid_return_url');
});

test('values MagnusBilling treats as attacks are never sent (would ban 127.0.0.1)', function () {
    [$app, $fake] = makeApp(['payments' => ['refill_description' => 'Print receipt {order}']]);
    foreach (['evaltest', 'copy1', 'xprintx', 'Alert'] as $name) {
        throwsUserError(function () use ($app, $name) {
            $app->payments()->createOrder(['username' => $name, 'amount' => '10'], 'web');
        }, 'unknown_user');
    }
    same(0, count($fake->magnusCalls), 'no Magnus request for unsafe usernames');

    // An unsafe refill description template falls back to a safe one.
    $order = $app->payments()->createOrder(['username' => 'alice', 'amount' => '10'], 'web');
    $fake->oxapayStatus($order['track_id'], 'Paid');
    [$body, $hmac] = $fake->webhook($order['track_id'], 'Paid');
    same([200, 'ok'], $app->payments()->handleWebhook($body, $hmac));
    same('credited', $app->payments()->getOrder($order['id'])['status']);
    check(strpos($fake->refills[0]['description'], 'OxaPay top-up #' . $order['id']) === 0, 'fallback description');
    same(0, $fake->sqlInjectStrikes, 'no SqlInject strikes');

    check(\Gateway\MagnusBilling::isSafeValue('100234'), 'normal username is safe');
    check(!\Gateway\MagnusBilling::isSafeValue(str_repeat('a', 251)), 'too long');
});

// -------------------------------------------------------------- webhook

test('webhook: bad HMAC is rejected and nothing is credited', function () {
    [$app, $fake] = makeApp();
    $order = $app->payments()->createOrder(['username' => 'alice', 'amount' => '10'], 'web');
    $fake->oxapayStatus($order['track_id'], 'Paid');
    [$body] = $fake->webhook($order['track_id'], 'Paid');
    same([400, 'invalid hmac'], $app->payments()->handleWebhook($body, str_repeat('0', 128)));
    same([400, 'invalid hmac'], $app->payments()->handleWebhook($body, null));
    [$body, $hmac] = $fake->webhook($order['track_id'], 'Paid', 'some-other-key');
    same([400, 'invalid hmac'], $app->payments()->handleWebhook($body, $hmac));
    same(0, count($fake->refills));
    same(1.5, $fake->users[7]['credit']);
});

test('webhook: paid invoice credits Magnus exactly once', function () {
    [$app, $fake] = makeApp();
    $order = $app->payments()->createOrder(['username' => 'alice', 'amount' => '10'], 'web');
    $fake->oxapayStatus($order['track_id'], 'Paid');
    [$body, $hmac] = $fake->webhook($order['track_id'], 'Paid');

    same([200, 'ok'], $app->payments()->handleWebhook($body, strtoupper($hmac)));
    same([200, 'ok'], $app->payments()->handleWebhook($body, $hmac), 'duplicate webhook');
    same([200, 'ok'], $app->payments()->handleWebhook($body, $hmac), 'third delivery');

    same(1, count($fake->refills), 'one refill');
    same(11.5, $fake->users[7]['credit']);
    check(strpos($fake->refills[0]['description'], $order['id']) !== false, 'refill description has the order id');
    same(1, $fake->refills[0]['payment']);
    same(0, $fake->sqlInjectStrikes, 'default requests pass MagnusBilling\'s SqlInject filter');
    $stored = $app->payments()->getOrder($order['id']);
    same('credited', $stored['status']);
    same('1', $stored['refill_id']);

    $admin = messagesTo($fake, '999');
    same(1, count($admin), 'one admin alert');
    check(strpos($admin[0]['text'], 'New top-up') !== false, 'admin alert text');
});

test('webhook: body says Paid but OxaPay API says otherwise -> no credit', function () {
    [$app, $fake] = makeApp();
    $order = $app->payments()->createOrder(['username' => 'alice', 'amount' => '10'], 'web');
    $fake->oxapayStatus($order['track_id'], 'Paying');
    [$body, $hmac] = $fake->webhook($order['track_id'], 'Paid');
    same([200, 'ok'], $app->payments()->handleWebhook($body, $hmac));
    same(0, count($fake->refills));
    same('paying', $app->payments()->getOrder($order['id'])['status']);
});

test('webhook: track_id that does not belong to the order is ignored', function () {
    [$app, $fake] = makeApp();
    $a = $app->payments()->createOrder(['username' => 'alice', 'amount' => '10'], 'web');
    $b = $app->payments()->createOrder(['username' => 'alice', 'amount' => '500'], 'web');
    $fake->oxapayStatus($a['track_id'], 'Paid');
    $body = json_encode(['track_id' => $a['track_id'], 'status' => 'Paid', 'type' => 'invoice', 'order_id' => $b['id'], 'amount' => 500]);
    same([200, 'ok'], $app->payments()->handleWebhook($body, hash_hmac('sha512', $body, FakeServices::OXAPAY_KEY)));
    same(0, count($fake->refills));
    same('pending', $app->payments()->getOrder($b['id'])['status']);
});

test('webhook: Magnus outage -> credit_failed, 500 for OxaPay retry, then credited once', function () {
    [$app, $fake] = makeApp();
    $order = $app->payments()->createOrder(['username' => 'alice', 'amount' => '20'], 'web');
    $fake->oxapayStatus($order['track_id'], 'Paid');
    [$body, $hmac] = $fake->webhook($order['track_id'], 'Paid');

    $fake->magnusDown = true;
    same([500, 'retry'], $app->payments()->handleWebhook($body, $hmac));
    same('credit_failed', $app->payments()->getOrder($order['id'])['status']);
    same([500, 'retry'], $app->payments()->handleWebhook($body, $hmac));
    same(1, count(array_filter(messagesTo($fake, '999'), function ($m) { return strpos($m['text'], 'credit failed') !== false; })), 'alert sent once');

    $fake->magnusDown = false;
    same([200, 'ok'], $app->payments()->handleWebhook($body, $hmac));
    same('credited', $app->payments()->getOrder($order['id'])['status']);
    same(1, count($fake->refills));
    same(21.5, $fake->users[7]['credit']);
});

test('lost Magnus reply does not lead to a double credit', function () {
    [$app, $fake] = makeApp();
    $order = $app->payments()->createOrder(['username' => 'alice', 'amount' => '10'], 'web');
    $fake->oxapayStatus($order['track_id'], 'Paid');
    [$body, $hmac] = $fake->webhook($order['track_id'], 'Paid');

    $fake->loseNextRefillReply = true;
    same([200, 'ok'], $app->payments()->handleWebhook($body, $hmac), 'late reply is recognised as saved');
    same(1, count($fake->refills), 'refill was actually saved');
    same(0, count(array_filter(messagesTo($fake, '999'), function ($m) { return strpos($m['text'], 'credit failed') !== false; })), 'no false alarm');

    same([200, 'ok'], $app->payments()->handleWebhook($body, $hmac));
    same(1, count($fake->refills), 'retry found the existing refill');
    same(11.5, $fake->users[7]['credit']);
    same('credited', $app->payments()->getOrder($order['id'])['status']);
});

test('order stuck in crediting is recovered by admin retry without double credit', function () {
    [$app, $fake] = makeApp();
    $order = $app->payments()->createOrder(['username' => 'alice', 'amount' => '10'], 'web');
    $fake->oxapayStatus($order['track_id'], 'Paid');
    [$body, $hmac] = $fake->webhook($order['track_id'], 'Paid');
    $app->payments()->handleWebhook($body, $hmac);
    // Simulate a crash right after Magnus saved the refill.
    $app->db()->run("UPDATE oxg_orders SET status = 'crediting' WHERE id = ?", [$order['id']]);

    same([200, 'ok'], $app->payments()->handleWebhook($body, $hmac), 'webhooks leave a locked order alone');
    same('crediting', $app->payments()->getOrder($order['id'])['status']);
    same('credited', $app->payments()->retry($order['id'])['status']);
    same(1, count($fake->refills));
});

test('expired and underpaid invoices', function () {
    [$app, $fake] = makeApp();
    $a = $app->payments()->createOrder(['username' => 'alice', 'amount' => '10'], 'telegram', ['tg_chat_id' => '555']);
    $fake->oxapayStatus($a['track_id'], 'Expired');
    [$body, $hmac] = $fake->webhook($a['track_id'], 'Expired');
    same([200, 'ok'], $app->payments()->handleWebhook($body, $hmac));
    same('expired', $app->payments()->getOrder($a['id'])['status']);
    check(strpos(messagesTo($fake, '555')[0]['text'], 'expired') !== false, 'customer told about expiry');

    // A late payment on an expired invoice is still credited.
    $fake->oxapayStatus($a['track_id'], 'Paid');
    [$body, $hmac] = $fake->webhook($a['track_id'], 'Paid');
    $app->payments()->handleWebhook($body, $hmac);
    same('credited', $app->payments()->getOrder($a['id'])['status']);

    $b = $app->payments()->createOrder(['username' => 'alice', 'amount' => '10'], 'web');
    $fake->oxapayStatus($b['track_id'], 'Underpaid');
    [$body, $hmac] = $fake->webhook($b['track_id'], 'Underpaid');
    $app->payments()->handleWebhook($body, $hmac);
    same('underpaid', $app->payments()->getOrder($b['id'])['status']);
});

test('status page refresh credits a paid order even if the webhook never arrived', function () {
    [$app, $fake] = makeApp();
    $order = $app->payments()->createOrder(['username' => 'alice', 'amount' => '10'], 'web');
    $fake->oxapayStatus($order['track_id'], 'Paid');
    $refreshed = $app->payments()->refreshIfStale($order);
    same('credited', $refreshed['status']);
    $view = $app->payments()->publicView($refreshed);
    same(true, $view['is_final']);
    same(null, $view['payment_url']);
    same('10.00', $view['credit']);

    // Throttled: a second refresh within 15 s does not call OxaPay again.
    $other = $app->payments()->createOrder(['username' => 'alice', 'amount' => '10'], 'web');
    $app->payments()->refreshIfStale($other);
    $fake->oxapayStatus($other['track_id'], 'Paid');
    same('pending', $app->payments()->refreshIfStale($app->payments()->getOrder($other['id']))['status']);
});

test('amount mismatch holds the order for review', function () {
    [$app, $fake] = makeApp(['oxapay' => ['verify_with_api' => false]]);
    $order = $app->payments()->createOrder(['username' => 'alice', 'amount' => '50'], 'web');
    $body = json_encode(['track_id' => $order['track_id'], 'status' => 'Paid', 'type' => 'invoice', 'order_id' => $order['id'], 'amount' => 5, 'currency' => 'USD']);
    $app->payments()->handleWebhook($body, hash_hmac('sha512', $body, FakeServices::OXAPAY_KEY));
    same('review', $app->payments()->getOrder($order['id'])['status']);
    same(0, count($fake->refills));
    same('credited', $app->payments()->retry($order['id'])['status'], 'admin can force it');
});

test('rate limiter', function () {
    [$app] = makeApp();
    $db = $app->db();
    same(true, $db->rateLimit('k', 2, 60));
    same(true, $db->rateLimit('k', 2, 60));
    same(false, $db->rateLimit('k', 2, 60));
    same(true, $db->rateLimit('other', 2, 60));
});

// ------------------------------------------------------------- telegram

test('telegram: guided top-up flow and payment confirmation', function () {
    [$app, $fake] = makeApp();
    $bot = $app->bot();
    $msg = function (string $text) use ($bot) {
        $bot->handleUpdate(['update_id' => 1, 'message' => ['chat' => ['id' => 4242, 'type' => 'private'], 'text' => $text]]);
    };

    $msg('/start');
    check(strpos(messagesTo($fake, '4242')[0]['text'], 'Test Carrier') !== false, 'welcome');

    $msg('/topup');
    $msg('ghost');
    $last = messagesTo($fake, '4242');
    check(strpos(end($last)['text'], 'No account found') !== false, 'unknown username message');

    $msg('alice');
    $last = messagesTo($fake, '4242');
    $keyboard = end($last)['reply_markup']['inline_keyboard'];
    same('amt:10', $keyboard[0][0]['callback_data'], 'preset buttons');

    $bot->handleUpdate(['update_id' => 2, 'callback_query' => [
        'id' => 'cb1', 'data' => 'amt:25', 'from' => ['id' => 4242], 'message' => ['chat' => ['id' => 4242]],
    ]]);
    $last = messagesTo($fake, '4242');
    $payMessage = end($last);
    check(strpos($payMessage['text'], 'Payment created') !== false, 'payment created message');
    check(strpos($payMessage['reply_markup']['inline_keyboard'][0][0]['url'], 'https://pay.oxapay.com/') === 0, 'pay button');

    $order = $app->payments()->recent(1)[0];
    same('telegram', $order['source']);
    same('4242', $order['tg_chat_id']);
    same('25.00', number_format((float) $order['amount'], 2, '.', ''));

    $fake->oxapayStatus($order['track_id'], 'Paid');
    [$body, $hmac] = $fake->webhook($order['track_id'], 'Paid');
    $app->payments()->handleWebhook($body, $hmac);
    $last = messagesTo($fake, '4242');
    check(strpos(end($last)['text'], 'Payment confirmed') !== false, 'customer notified');
});

test('telegram: one-line /topup and admin commands', function () {
    [$app, $fake] = makeApp();
    $bot = $app->bot();
    $bot->handleUpdate(['message' => ['chat' => ['id' => 77, 'type' => 'private'], 'text' => '/topup 100234 15']]);
    same(1, count($app->payments()->recent()));

    $bot->handleUpdate(['message' => ['chat' => ['id' => 77, 'type' => 'private'], 'text' => '/recent']]);
    $last = messagesTo($fake, '77');
    check(strpos(end($last)['text'], 'Unknown command') !== false, 'non-admin cannot use /recent');

    $bot->handleUpdate(['message' => ['chat' => ['id' => 999, 'type' => 'private'], 'text' => '/recent']]);
    $last = messagesTo($fake, '999');
    check(strpos(end($last)['text'], '100234') !== false, 'admin sees recent orders');

    $bot->handleUpdate(['message' => ['chat' => ['id' => 999, 'type' => 'private'], 'text' => '/balance alice']]);
    $last = messagesTo($fake, '999');
    check(strpos(end($last)['text'], '1.50') !== false, 'admin balance lookup');

    $bot->handleUpdate(['message' => ['chat' => ['id' => 77, 'type' => 'private'], 'text' => '/topup alice 2']]);
    $last = messagesTo($fake, '77');
    check(strpos(end($last)['text'], 'minimum') !== false, 'amount validation message');
});

/**
 * Sends a Telegram message as $chatId and returns the bot's last reply to that chat.
 */
function tgSay(\Gateway\App $app, FakeServices $fake, $chatId, string $text, string $username = 'boss'): array
{
    $app->bot()->handleUpdate(['message' => [
        'chat' => ['id' => $chatId, 'type' => 'private'], 'from' => ['id' => $chatId, 'username' => $username], 'text' => $text,
    ]]);
    $replies = messagesTo($fake, (string) $chatId);

    return end($replies) ?: [];
}

function tgTap(\Gateway\App $app, FakeServices $fake, $chatId, string $data, string $username = 'boss'): array
{
    $app->bot()->handleUpdate(['callback_query' => [
        'id' => 'cb' . mt_rand(), 'data' => $data, 'from' => ['id' => $chatId, 'username' => $username], 'message' => ['chat' => ['id' => $chatId]],
    ]]);
    $replies = messagesTo($fake, (string) $chatId);

    return end($replies) ?: [];
}

function confirmButton(array $reply): string
{
    return (string) ($reply['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? '');
}

test('admin: /sip lists SIP accounts by SIP name or account username', function () {
    [$app, $fake] = makeApp();
    $reply = tgSay($app, $fake, 999, '/sip alice');
    check(strpos($reply['text'], 'alice') !== false && strpos($reply['text'], '15550001') !== false, 'sip by name');
    check(strpos($reply['text'], 'alice2') === false, 'exact SIP name match wins');

    [$app, $fake] = makeApp();
    $fake->sips[21]['name'] = 'alice-desk';
    $reply = tgSay($app, $fake, 999, '/sip alice');
    check(strpos($reply['text'], 'alice-desk') !== false && strpos($reply['text'], 'alice2') !== false, 'all SIP accounts of the user');

    $reply = tgSay($app, $fake, 999, '/sip nobody');
    check(strpos($reply['text'], 'No SIP account') !== false, 'not found');
});

test('admin: /callerid asks for confirmation, then updates MagnusBilling once', function () {
    [$app, $fake] = makeApp(['telegram' => ['admin_chat_ids' => [999, 1000]]]);
    $reply = tgSay($app, $fake, 999, '/callerid 100234 +1 (555) 777-8888');
    check(strpos($reply['text'], 'Change caller ID') !== false, 'asks to confirm');
    same('100234', $fake->sips[23]['callerid'], 'nothing changed before confirming');

    $button = confirmButton($reply);
    check(strpos($button, 'cf:') === 0, 'confirm button');
    $done = tgTap($app, $fake, 999, $button);
    check(strpos($done['text'], 'Caller ID updated') !== false, 'success reply');
    same('+15557778888', $fake->sips[23]['callerid']);
    same('+15557778888', $fake->sips[23]['cid_number']);

    $other = messagesTo($fake, '1000');
    check(strpos(end($other)['text'], '@boss changed caller ID') !== false, 'other admins informed');

    $again = tgTap($app, $fake, 999, $button);
    check(strpos($again['text'], 'expired or was already used') !== false, 'button works only once');
    same(1, count(array_filter($fake->magnusCalls, function ($c) { return $c['module'] === 'sip' && $c['action'] === 'save'; })));
});

test('admin: caller ID validation, ambiguity and cancel', function () {
    [$app, $fake] = makeApp();
    $reply = tgSay($app, $fake, 999, '/callerid 100234 12ab');
    check(strpos($reply['text'], 'Caller ID must be') !== false, 'invalid number');

    $fake->sips[21]['name'] = 'alice-desk';
    $reply = tgSay($app, $fake, 999, '/callerid alice 15551234');
    check(strpos($reply['text'], 'has 2 SIP accounts') !== false, 'asks which SIP account');

    $reply = tgSay($app, $fake, 999, '/callerid alice2 15551234');
    $cancel = tgTap($app, $fake, 999, 'cancel');
    check(strpos($cancel['text'], 'Nothing was changed') !== false, 'cancel');
    $late = tgTap($app, $fake, 999, confirmButton($reply));
    check(strpos($late['text'], 'expired') !== false, 'confirm after cancel is refused');
    same('15550002', $fake->sips[22]['callerid']);
});

test('admin: commands are refused for non-admins, even with a forged button', function () {
    [$app, $fake] = makeApp();
    $reply = tgSay($app, $fake, 4242, '/callerid 100234 15559999');
    check(strpos($reply['text'], 'Unknown command') !== false, 'not offered to customers');
    $admin = tgSay($app, $fake, 999, '/addcredit alice 50');
    tgTap($app, $fake, 4242, confirmButton($admin));
    same(1.5, $fake->users[7]['credit'], 'button from another chat does nothing');
    same('100234', $fake->sips[23]['callerid']);
});

test('admin: /addcredit and /removecredit change the balance through a refill', function () {
    [$app, $fake] = makeApp();
    $reply = tgSay($app, $fake, 999, '/addcredit alice 25 bank transfer 123');
    check(strpos($reply['text'], 'Add <b>25.00</b> credit to') !== false, 'confirm text');
    same(1.5, $fake->users[7]['credit'], 'unchanged before confirming');
    $done = tgTap($app, $fake, 999, confirmButton($reply));
    check(strpos($done['text'], 'New balance: <b>26.50</b>') !== false, 'new balance shown');
    same(26.5, $fake->users[7]['credit']);
    check(strpos($fake->refills[0]['description'], 'Telegram admin @boss: bank transfer 123') === 0, 'audit description');

    $reply = tgSay($app, $fake, 999, '/removecredit alice 6.5 correction');
    check(strpos($reply['text'], 'Remove <b>6.50</b> credit from') !== false, 'remove confirm text');
    tgTap($app, $fake, 999, confirmButton($reply));
    same(20.0, $fake->users[7]['credit']);
    same(-6.5, $fake->refills[1]['credit']);

    $reply = tgSay($app, $fake, 999, '/addcredit alice 0');
    check(strpos($reply['text'], 'non-zero amount') !== false, 'zero rejected');
    $reply = tgSay($app, $fake, 999, '/addcredit ghost 5');
    check(strpos($reply['text'], 'No account found') !== false, 'unknown user');

    // A note MagnusBilling would flag as an attack is replaced, never sent.
    $reply = tgSay($app, $fake, 999, '/addcredit alice 1 copy of invoice');
    tgTap($app, $fake, 999, confirmButton($reply));
    check((bool) preg_match('/^Manual credit via Telegram admin #adm-[a-f0-9]{8}, Old credit 20$/', $fake->refills[2]['description']), 'safe fallback description');
    same(0, $fake->sqlInjectStrikes);
});

test('admin: /markpaid credits an open order once and tells the customer', function () {
    [$app, $fake] = makeApp();
    $order = $app->payments()->createOrder(['username' => 'alice', 'amount' => '10'], 'telegram', ['tg_chat_id' => '555']);
    $reply = tgSay($app, $fake, 999, '/markpaid ' . $order['id']);
    check(strpos($reply['text'], 'Mark this order as paid') !== false, 'confirm text');
    tgTap($app, $fake, 999, confirmButton($reply));
    $stored = $app->payments()->getOrder($order['id']);
    same('credited', $stored['status']);
    same('admin_paid', $stored['provider_status']);
    same(11.5, $fake->users[7]['credit']);
    $customer = messagesTo($fake, '555');
    check(strpos(end($customer)['text'], 'Payment confirmed') !== false, 'customer notified');

    $reply = tgSay($app, $fake, 999, '/markpaid ' . $order['id']);
    check(strpos($reply['text'], 'already credited') !== false, 'second time refused');
    same(1, count($fake->refills));
});

test('admin: missing update permission gives a clear fix', function () {
    [$app, $fake] = makeApp();
    $fake->apiActions = 'cr';
    $reply = tgSay($app, $fake, 999, '/callerid 100234 15559999');
    $done = tgTap($app, $fake, 999, confirmButton($reply));
    check(strpos($done['text'], 'Run install.sh again') !== false, 'tells the admin how to fix it');
    same('100234', $fake->sips[23]['callerid']);
});

test('bot: menu buttons, My payments and one-tap repeat top-up', function () {
    [$app, $fake] = makeApp();
    $welcome = tgSay($app, $fake, 4242, '/start', 'customer');
    same('💳 Top up', $welcome['reply_markup']['keyboard'][0][0]['text'], 'menu keyboard');

    $reply = tgSay($app, $fake, 4242, '🧾 My payments', 'customer');
    check(strpos($reply['text'], 'No payments from this chat yet') !== false, 'empty history');

    tgSay($app, $fake, 4242, '/topup alice 10', 'customer');
    $reply = tgSay($app, $fake, 4242, '🧾 My payments', 'customer');
    check(strpos($reply['text'], 'alice') !== false && strpos($reply['text'], '$10.00') !== false, 'history lists the order');
    check(strpos($reply['reply_markup']['inline_keyboard'][0][0]['url'], 'https://pay.oxapay.com/') === 0, 'pay button for open order');

    $reply = tgSay($app, $fake, 4242, '💳 Top up', 'customer');
    same('usr:alice', $reply['reply_markup']['inline_keyboard'][0][0]['callback_data'], 'previous username offered');
    $reply = tgTap($app, $fake, 4242, 'usr:alice');
    check(strpos($reply['text'], 'Choose an amount') !== false, 'tap goes straight to the amount');
});

test('bot: website deep links (top up for a username, follow an order)', function () {
    [$app, $fake] = makeApp();
    $reply = tgSay($app, $fake, 600, '/start u_alice', 'customer');
    check(strpos($reply['text'], 'Account: <code>alice</code>') !== false, 'u_ link starts top-up');

    $order = $app->payments()->createOrder(['username' => 'alice', 'amount' => '15'], 'web');
    $reply = tgSay($app, $fake, 600, '/start o_' . $order['id'], 'customer');
    check(strpos($reply['text'], 'Notifications are on') !== false, 'o_ link subscribes');
    same('600', $app->payments()->getOrder($order['id'])['tg_chat_id']);
    $reply = tgSay($app, $fake, 600, '/start o_' . $order['id'], 'customer');
    check(strpos($reply['text'], 'Notifications are on') !== false, 'second tap is fine');

    $reply = tgSay($app, $fake, 601, '/start o_' . $order['id'], 'someone');
    check(strpos($reply['text'], 'another Telegram chat') !== false, 'cannot take over another chat\'s order');
    same('600', $app->payments()->getOrder($order['id'])['tg_chat_id']);

    $fake->oxapayStatus($order['track_id'], 'Paid');
    [$body, $hmac] = $fake->webhook($order['track_id'], 'Paid');
    $app->payments()->handleWebhook($body, $hmac);
    $last = messagesTo($fake, '600');
    check(strpos(end($last)['text'], 'Payment confirmed') !== false, 'web order notified on Telegram');
});

test('admin: /find lists orders of an account', function () {
    [$app, $fake] = makeApp();
    $app->payments()->createOrder(['username' => 'alice', 'amount' => '12'], 'web');
    $reply = tgSay($app, $fake, 999, '/find ALICE');
    check(strpos($reply['text'], '$12.00') !== false, 'finds case-insensitively');
    $reply = tgSay($app, $fake, 4242, '/find alice', 'customer');
    check(strpos($reply['text'], 'Unknown command') !== false, 'admin only');
});

function findButton(array $reply, string $label): string
{
    foreach ($reply['reply_markup']['inline_keyboard'] ?? [] as $row) {
        foreach ($row as $button) {
            if (strpos($button['text'], $label) !== false && isset($button['callback_data'])) {
                return $button['callback_data'];
            }
        }
    }
    throw new RuntimeException("No button '{$label}'");
}

test('admin panel: menu button only for admins', function () {
    [$app, $fake] = makeApp();
    $welcome = tgSay($app, $fake, 999, '/start');
    same('🛠 Admin panel', $welcome['reply_markup']['keyboard'][2][1]['text'], 'admin menu button');
    $customer = tgSay($app, $fake, 4242, '/start', 'customer');
    same('🆘 Support', $customer['reply_markup']['keyboard'][1][0]['text'], 'support button');
    same(1, count($customer['reply_markup']['keyboard'][2]), 'customers do not get the admin button');

    $panel = tgSay($app, $fake, 999, '🛠 Admin panel');
    check(strpos($panel['text'], 'Admin panel') !== false, 'panel opens');
    findButton($panel, 'Add credit');

    $reply = tgSay($app, $fake, 4242, '🛠 Admin panel', 'customer');
    check(strpos($reply['text'], 'Admin panel') === false, 'typing the label does nothing for customers');
    $reply = tgTap($app, $fake, 4242, 'adm:add');
    check(strpos($reply['text'] ?? '', 'send the account') === false, 'forged admin button ignored');
});

test('admin panel: add credit with buttons only', function () {
    [$app, $fake] = makeApp();
    $panel = tgSay($app, $fake, 999, '/admin');
    $ask = tgTap($app, $fake, 999, findButton($panel, 'Add credit'));
    check(strpos($ask['text'], 'send the account <b>username</b>') !== false, 'asks for username');
    $amounts = tgSay($app, $fake, 999, 'ghost');
    check(strpos($amounts['text'], 'No account found') !== false, 'unknown user, asks again');
    $amounts = tgSay($app, $fake, 999, 'alice');
    check(strpos($amounts['text'], 'balance 1.50') !== false, 'shows balance');
    $confirm = tgTap($app, $fake, 999, findButton($amounts, '+25'));
    check(strpos($confirm['text'], 'Add <b>25.00</b> credit to') !== false, 'confirm step');
    $done = tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    check(strpos($done['text'], 'New balance: <b>26.50</b>') !== false, 'credited');
});

test('admin panel: remove credit with a typed amount and note', function () {
    [$app, $fake] = makeApp();
    tgTap($app, $fake, 999, 'adm:remove');
    tgSay($app, $fake, 999, 'alice');
    $confirm = tgSay($app, $fake, 999, '1.25 refund for test call');
    check(strpos($confirm['text'], 'Remove <b>1.25</b> credit from') !== false && strpos($confirm['text'], 'refund for test call') !== false, 'confirm with note');
    tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    same(0.25, $fake->users[7]['credit']);
    check((bool) preg_match('/^Telegram admin @boss: refund for test call #adm-[a-f0-9]{8}, Old credit 1\.5$/', $fake->refills[0]['description']), 'description with note and reference');
});

test('admin panel: account card -> change caller ID with buttons', function () {
    [$app, $fake] = makeApp();
    $card = tgTap($app, $fake, 999, 'adm:account:100234');
    check(strpos($card['text'], 'Balance: <b>0.00</b>') !== false && strpos($card['text'], 'caller ID') !== false, 'account card');
    $ask = tgTap($app, $fake, 999, findButton($card, 'Caller ID of 100234'));
    check(strpos($ask['text'], 'new caller ID') !== false, 'asks for number');
    $confirm = tgSay($app, $fake, 999, '+44 20 7946 0000');
    $done = tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    check(strpos($done['text'], 'Caller ID updated') !== false, 'updated');
    same('+442079460000', $fake->sips[23]['callerid']);

    // Via the panel's "Change caller ID" when the user has several SIP accounts
    $fake->sips[21]['name'] = 'alice-desk';
    tgTap($app, $fake, 999, 'adm:cid');
    $list = tgSay($app, $fake, 999, 'alice');
    $ask = tgTap($app, $fake, 999, findButton($list, 'alice2'));
    check(strpos($ask['text'], 'SIP <code>alice2</code>') !== false, 'picked from list');
});

test('admin panel: mark paid from the unpaid list, and alert buttons', function () {
    [$app, $fake] = makeApp();
    $order = $app->payments()->createOrder(['username' => 'alice', 'amount' => '10'], 'web');
    $list = tgTap($app, $fake, 999, 'adm:markpaid');
    $confirm = tgTap($app, $fake, 999, findButton($list, 'alice · $10.00'));
    check(strpos($confirm['text'], 'Mark this order as paid') !== false, 'confirm');
    tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    same('credited', $app->payments()->getOrder($order['id'])['status']);

    // A failed credit alert carries Re-check / Mark paid buttons.
    $other = $app->payments()->createOrder(['username' => 'alice', 'amount' => '20'], 'web');
    $fake->oxapayStatus($other['track_id'], 'Paid');
    $fake->magnusDown = true;
    [$body, $hmac] = $fake->webhook($other['track_id'], 'Paid');
    $app->payments()->handleWebhook($body, $hmac);
    $alerts = messagesTo($fake, '999');
    $alert = end($alerts);
    check(strpos($alert['text'], 'credit failed') !== false, 'alert');
    same('adm:retry:' . $other['id'], findButton($alert, 'Re-check'));
    $fake->magnusDown = false;
    $after = tgTap($app, $fake, 999, 'adm:retry:' . $other['id']);
    check(strpos($after['text'], 'Paid, credit added') !== false, 'Re-check button credits it');
});

test('settings: admin changes the minimum top-up with buttons', function () {
    [$app, $fake] = makeApp();
    $panel = tgSay($app, $fake, 999, '/admin');
    $settings = tgTap($app, $fake, 999, findButton($panel, 'Settings'));
    check(strpos($settings['text'], 'Minimum top-up: <b>$5.00</b>') !== false, 'shows current minimum');
    $ask = tgTap($app, $fake, 999, findButton($settings, 'Minimum'));
    $confirm = tgTap($app, $fake, 999, findButton($ask, '$2'));
    check(strpos($confirm['text'], 'from <b>$5.00</b> to <b>$2.00</b>') !== false, 'confirm text');
    same(5.0, (float) $app->config['payments']['min_amount'], 'unchanged before confirming');
    tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    same(2.0, (float) $app->config['payments']['min_amount']);
    same('2.00', $app->payments()->parseAmount('2'), 'customers can now pay 2');
    same(2.0, $app->publicConfig()['payments']['min_amount'], 'website config updated');

    $reply = tgSay($app, $fake, 4242, '/topup alice', 'customer');
    check(strpos($reply['text'], 'between $2.00 and') !== false, 'bot uses new minimum');
});

test('settings: stored in the database, so every request and restart sees them', function () {
    $file = sys_get_temp_dir() . '/gw-settings-' . bin2hex(random_bytes(4)) . '.sqlite';
    try {
        [$first] = makeApp(['database' => ['dsn' => 'sqlite:' . $file]]);
        $first->db();
        $first->settings()->set('currency', 'eur', 'test');
        $first->settings()->set('min_amount', '3', 'test');
        [$second] = makeApp(['database' => ['dsn' => 'sqlite:' . $file]]);
        $second->db();
        same('EUR', $second->config['payments']['currency']);
        same('€', $second->config['payments']['currency_symbol']);
        same(3.0, (float) $second->config['payments']['min_amount']);
        same(5, $second->baseSetting('min_amount'), 'config.php value kept underneath');
    } finally {
        foreach (glob($file . '*') ?: [] as $leftover) {
            @unlink($leftover);
        }
    }
});

test('settings: typed values are validated and customers cannot change them', function () {
    [$app, $fake] = makeApp();
    tgTap($app, $fake, 999, 'adm:set:min');
    $reply = tgSay($app, $fake, 999, 'abc');
    check(strpos($reply['text'], 'greater than 0') !== false, 'bad number');
    $reply = tgSay($app, $fake, 999, '5000');
    check(strpos($reply['text'], 'lower than the maximum') !== false, 'min must be below max');
    $confirm = tgSay($app, $fake, 999, '€1,50');
    check(strpos($confirm['text'], 'to <b>$1.50</b>') !== false, 'accepts symbol and comma');

    tgTap($app, $fake, 4242, 'adm:set:min');
    $reply = tgSay($app, $fake, 4242, '1', 'customer');
    tgTap($app, $fake, 4242, confirmButton($confirm));
    same(5.0, (float) $app->config['payments']['min_amount'], 'customer cannot change settings');
});

test('settings: switch billing to euros; old orders keep dollars; reset', function () {
    [$app, $fake] = makeApp();
    $usd = $app->payments()->createOrder(['username' => 'alice', 'amount' => '10'], 'web');
    $fake->oxapayStatus($usd['track_id'], 'Paid');
    [$body, $hmac] = $fake->webhook($usd['track_id'], 'Paid');
    $app->payments()->handleWebhook($body, $hmac);

    $choose = tgTap($app, $fake, 999, 'adm:cur');
    $confirm = tgTap($app, $fake, 999, findButton($choose, 'EUR'));
    check(strpos($confirm['text'], 'from <b>USD</b> to <b>EUR</b>') !== false, 'confirm currency');
    $saved = tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    check(strpos($saved['text'], 'Currency: <b>EUR</b> (€)') !== false, 'settings show EUR');

    same('€5.00', $app->payments()->money(5));
    $eur = $app->payments()->createOrder(['username' => 'alice', 'amount' => '20'], 'web');
    same('EUR', $eur['currency']);
    same('EUR', $fake->invoices[$eur['track_id']]['currency'], 'OxaPay invoice in EUR');
    same('€20.00', $app->payments()->publicView($eur)['amount_display']);
    same('$10.00', $app->payments()->publicView($usd)['amount_display'], 'old order keeps $');

    $recent = tgSay($app, $fake, 999, '/recent');
    check(strpos($recent['text'], '€20.00') !== false && strpos($recent['text'], '$10.00') !== false, 'recent shows both currencies');
    same(0, $app->payments()->totalsSince(0)['count'], 'stats count only EUR (none credited yet)');

    $reply = tgTap($app, $fake, 999, 'adm:reset');
    tgTap($app, $fake, 999, findButton($reply, 'Confirm'));
    same('USD', $app->config['payments']['currency'], 'reset to config.php');
    same(1, $app->payments()->totalsSince(0)['count']);
});

test('admin: slow MagnusBilling reply (email step) is confirmed, not reported as an error', function () {
    [$app, $fake] = makeApp();
    $fake->users[8]['credit'] = 117.32;
    $fake->loseNextRefillReply = true;
    $reply = tgSay($app, $fake, 999, '/removecredit 100234 10');
    $done = tgTap($app, $fake, 999, confirmButton($reply));
    check(strpos($done['text'], 'New balance: <b>107.32</b>') !== false, 'reports the saved change');
    check(strpos($done['text'], 'Settings → SMTP') !== false, 'explains the slow reply');
    same(1, count($fake->refills), 'applied once');
    $progress = messagesTo($fake, '999');
    check(strpos($progress[count($progress) - 2]['text'], 'Saving in MagnusBilling') !== false, 'progress message first');

    $fake->loseNextSipReply = true;
    $reply = tgSay($app, $fake, 999, '/callerid 100234 15550009');
    $done = tgTap($app, $fake, 999, confirmButton($reply));
    check(strpos($done['text'], 'Caller ID updated') !== false, 'caller ID confirmed after lost reply');
});

test('admin: an unconfirmed change is reported as such, and nothing is applied', function () {
    [$app, $fake] = makeApp();
    $reply = tgSay($app, $fake, 999, '/addcredit alice 5');
    $fake->timeoutBeforeRefill = true;
    $done = tgTap($app, $fake, 999, confirmButton($reply));
    check(strpos($done['text'], 'did not confirm the change') !== false, 'clear message');
    check(strpos($done['text'], 'before trying again') !== false, 'warns against repeating');
    same(0, count($fake->refills));
    same(1.5, $fake->users[7]['credit']);

    // MagnusBilling completely unreachable: stops at the account lookup, nothing attempted.
    $reply = tgSay($app, $fake, 999, '/addcredit alice 5');
    $fake->magnusDown = true;
    $done = tgTap($app, $fake, 999, confirmButton($reply));
    $fake->magnusDown = false;
    check(strpos($done['text'], 'unavailable') !== false, 'lookup failure message');
    same(0, count($fake->refills));
});

function inviteToken(array $reply): string
{
    if (!preg_match('/start=l_([a-f0-9]{16})/', $reply['text'], $m)) {
        throw new RuntimeException('No invite link in: ' . $reply['text']);
    }

    return $m[1];
}

test('customers: create a customer step by step, then the customer links Telegram', function () {
    [$app, $fake] = makeApp();
    $menu = tgTap($app, $fake, 999, 'adm:cust');
    $step = tgTap($app, $fake, 999, findButton($menu, 'New customer'));
    check(strpos($step['text'], '(1/4)') !== false, 'asks username');
    $step = tgSay($app, $fake, 999, 'alice');
    check(strpos($step['text'], 'already exists') !== false, 'existing username refused');
    $step = tgSay($app, $fake, 999, 'x y');
    check(strpos($step['text'], 'Use 4 to 20') !== false, 'invalid username refused');
    $step = tgSay($app, $fake, 999, 'newcust1');
    check(strpos($step['text'], '(2/4)') !== false, 'asks password');
    $step = tgSay($app, $fake, 999, 'Secret99');
    check(strpos($step['text'], '(3/4)') !== false, 'asks email');
    $step = tgSay($app, $fake, 999, 'new@customer.test');
    check(strpos($step['text'], '(4/4)') !== false, 'asks plan');
    $confirm = tgTap($app, $fake, 999, findButton($step, 'Premium'));
    check(strpos($confirm['text'], 'Plan: Premium') !== false && strpos($confirm['text'], 'newcust1') !== false, 'summary');
    $done = tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    check(strpos($done['text'], 'Customer created') !== false && strpos($done['text'], 'Secret99') !== false, 'credentials shown');
    check(strpos($done['reply_markup']['inline_keyboard'][0][0]['url'], 'https://t.me/share/url?url=') === 0, 'share button');
    $new = end($fake->users);
    same('newcust1', $new['username']);
    same(2, $new['id_plan']);
    same('new@customer.test', $new['email']);
    $sip = end($fake->sips);
    same('newcust1', $sip['name'], 'SIP account created');

    // The customer opens the invite link.
    $token = inviteToken($done);
    tgSay($app, $fake, 777, '/start l_' . $token, 'newcustomer');
    $messages = messagesTo($fake, '777');
    check(strpos($messages[0]['text'], 'linked to account <code>newcust1</code>') !== false, 'linked');
    same('👤 My account', $messages[1]['reply_markup']['keyboard'][1][0]['text'], 'My account button');
    $account = tgSay($app, $fake, 777, '👤 My account', 'newcustomer');
    check(strpos($account['text'], 'Balance: <b>0.00</b>') !== false && strpos($account['text'], 'SIP <code>newcust1</code>') !== false, 'account card');
    same('usr:newcust1', $account['reply_markup']['inline_keyboard'][0][0]['callback_data'], 'top up own account');

    $reply = tgSay($app, $fake, 778, '/start l_' . $token, 'someoneelse');
    check(strpos($reply['text'], 'not valid any more') !== false, 'invite works once');
});

test('customers: automatic username, generated password, and the email rule', function () {
    [$app, $fake] = makeApp();
    tgTap($app, $fake, 999, 'adm:new');
    tgTap($app, $fake, 999, 'adm:newauto');
    tgTap($app, $fake, 999, 'adm:newgen');
    $plans = tgTap($app, $fake, 999, 'adm:newskip');
    $confirm = tgTap($app, $fake, 999, findButton($plans, 'Default plan'));
    check(strpos($confirm['text'], '<i>automatic</i>') !== false && strpos($confirm['text'], '<i>generated</i>') !== false, 'summary');
    $done = tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    check(strpos($done['text'], 'API allow multiple user/email') !== false, 'explains the unique email rule');
    same(2, count($fake->users), 'nothing created');

    $fake->apiAllowSameEmail = true;
    tgTap($app, $fake, 999, 'adm:new');
    tgTap($app, $fake, 999, 'adm:newauto');
    tgTap($app, $fake, 999, 'adm:newgen');
    $plans = tgTap($app, $fake, 999, 'adm:newskip');
    $confirm = tgTap($app, $fake, 999, findButton($plans, 'Default plan'));
    $done = tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    check(strpos($done['text'], 'Customer created') !== false, 'created');
    $new = end($fake->users);
    check(strpos($done['text'], '<code>' . $new['password'] . '</code>') !== false, 'generated password shown');
});

test('customers: invite for an existing account; website payments reach the linked chat', function () {
    [$app, $fake] = makeApp();
    $card = tgTap($app, $fake, 999, 'adm:account:alice');
    check(strpos($card['text'], 'Telegram: not linked') !== false, 'not linked yet');
    $invite = tgTap($app, $fake, 999, findButton($card, 'Telegram invite'));
    tgSay($app, $fake, 555, '/start l_' . inviteToken($invite), 'alice_tg');

    $order = $app->payments()->createOrder(['username' => 'alice', 'amount' => '10'], 'web');
    $fake->oxapayStatus($order['track_id'], 'Paid');
    [$body, $hmac] = $fake->webhook($order['track_id'], 'Paid');
    $app->payments()->handleWebhook($body, $hmac);
    $last = messagesTo($fake, '555');
    check(strpos(end($last)['text'], 'Payment confirmed') !== false, 'linked chat notified of a website payment');

    $card = tgTap($app, $fake, 999, 'adm:account:alice');
    check(strpos($card['text'], 'Telegram: linked (1 chat)') !== false, 'card shows link');

    $unlinked = tgTap($app, $fake, 555, 'unlink');
    check(strpos($unlinked['text'], 'no longer linked') !== false, 'unlink');
    same(null, $app->customers()->linkedUsername('555'));
});

test('notifications: message one customer, and broadcast to everyone', function () {
    [$app, $fake] = makeApp();
    $reply = tgTap($app, $fake, 999, 'adm:msgu:alice');
    check(strpos($reply['text'], 'not linked to Telegram') !== false, 'needs a link first');

    $invite = tgTap($app, $fake, 999, 'adm:inv:alice');
    tgSay($app, $fake, 555, '/start l_' . inviteToken($invite), 'alice_tg');
    tgTap($app, $fake, 999, 'adm:msgu:alice');
    $confirm = tgSay($app, $fake, 999, "Maintenance tonight 02:00-03:00 <b>UTC</b>");
    check(strpos($confirm['text'], 'Send this to 1 chat?') !== false, 'preview');
    tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    $got = messagesTo($fake, '555');
    same("📣 <b>Test Carrier</b>\n\nMaintenance tonight 02:00-03:00 &lt;b&gt;UTC&lt;/b&gt;", end($got)['text'], 'delivered, escaped');
    $admin = messagesTo($fake, '999');
    check(strpos(end($admin)['text'], 'Sent to 1 chat') !== false, 'report');

    // Broadcast: three more people used the bot, one of them blocked it.
    foreach ([601, 602, 603] as $chat) {
        tgSay($app, $fake, $chat, '/start', 'user' . $chat);
    }
    $fake->blockedChats = ['602'];
    $menu = tgTap($app, $fake, 999, 'adm:notify');
    $button = findButton($menu, 'Everyone who used the bot');
    same('adm:bc:all', $button);
    check(strpos(json_encode($menu['reply_markup'], JSON_UNESCAPED_UNICODE), 'Everyone who used the bot (5)') !== false, 'counts admin + 4 customers');
    tgTap($app, $fake, 999, $button);
    $confirm = tgSay($app, $fake, 999, 'New low rates to Europe!');
    tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    $admin = messagesTo($fake, '999');
    check(strpos(end($admin)['text'], 'Sent to 4 chats · 1 failed') !== false, 'blocked chat counted as failed: ' . end($admin)['text']);
    $got603 = messagesTo($fake, '603');
    check(strpos(end($got603)['text'], 'New low rates to Europe!') !== false, 'customer received broadcast');
    same(4, $app->customers()->counts()['users'], 'blocked chat skipped next time');

    $reply = tgTap($app, $fake, 601, 'adm:bc:all');
    check(empty($reply) || strpos($reply['text'] ?? '', 'Type the message') === false, 'customers cannot broadcast');
});

function linkChat(\Gateway\App $app, FakeServices $fake, $chat, string $username): void
{
    $invite = tgTap($app, $fake, 999, 'adm:inv:' . $username);
    tgSay($app, $fake, $chat, '/start l_' . inviteToken($invite), 'cust' . $chat);
}

function copiesTo(FakeServices $fake, string $chatId): array
{
    return array_values(array_filter($fake->telegram, function ($call) use ($chatId) {
        return $call['method'] === 'copyMessage' && (string) $call['params']['chat_id'] === $chatId;
    }));
}

test('cron: low-balance alert once per drop, again after recovery', function () {
    [$app, $fake] = makeApp();
    linkChat($app, $fake, 555, 'alice');
    $app->cron()->lowBalance();
    $alert = messagesTo($fake, '555');
    $alert = end($alert);
    check(strpos($alert['text'], 'Low balance') !== false && strpos($alert['text'], '1.50') !== false, 'alert sent');
    $keys = $alert['reply_markup']['inline_keyboard'];
    same(['qt:10:alice', 'qt:25:alice', 'qt:50:alice'], array_column($keys[0], 'callback_data'), 'one-tap amounts');
    same('usr:alice', end($keys)[0]['callback_data'], 'other amount');
    $before = count(messagesTo($fake, '555'));
    $app->cron()->lowBalance();
    same($before, count(messagesTo($fake, '555')), 'not repeated');
    $fake->users[7]['credit'] = 50;
    $app->cron()->lowBalance();
    $fake->users[7]['credit'] = 0.5;
    $app->cron()->lowBalance();
    same($before + 1, count(messagesTo($fake, '555')), 'alerts again after recovery');

    tgTap($app, $fake, 999, 'adm:setlow');
    $confirm = tgSay($app, $fake, 999, '0');
    tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    same('off', $app->cron()->lowBalance(), 'can be turned off');
});

test('cron: daily report, health alerts and missed-webhook orders', function () {
    [$app, $fake] = makeApp(['telegram' => ['report_hour' => 0]]);
    same('sent', $app->cron()->dailyReport());
    $report = messagesTo($fake, '999');
    check(strpos(end($report)['text'], 'Daily report') !== false, 'report sent');
    same('not due', $app->cron()->dailyReport(), 'once a day');

    $fake->magnusDown = true;
    $app->cron()->health();
    $count = count(messagesTo($fake, '999'));
    $app->cron()->health();
    $alerts = messagesTo($fake, '999');
    same($count + 1, count($alerts), 'alert after the second failure');
    check(strpos(end($alerts)['text'], 'MagnusBilling is not answering') !== false, 'down alert');
    $app->cron()->health();
    same($count + 1, count(messagesTo($fake, '999')), 'no repeat while down');
    $fake->magnusDown = false;
    $app->cron()->health();
    $alerts = messagesTo($fake, '999');
    check(strpos(end($alerts)['text'], 'MagnusBilling is answering again') !== false, 'recovery alert');

    $order = $app->payments()->createOrder(['username' => 'alice', 'amount' => '10'], 'web');
    $app->db()->run('UPDATE oxg_orders SET created_at = ? WHERE id = ?', [time() - 600, $order['id']]);
    $fake->oxapayStatus($order['track_id'], 'Paid');
    $app->cron()->run();
    same('credited', $app->payments()->getOrder($order['id'])['status'], 'credited without a webhook');
});

test('support: customer writes, admin replies', function () {
    [$app, $fake] = makeApp();
    $prompt = tgSay($app, $fake, 4242, '🆘 Support', 'mike');
    check(strpos($prompt['text'], 'Write your message') !== false, 'asks');
    $done = tgSay($app, $fake, 4242, 'My calls drop after 1 minute', 'mike');
    check(strpos($done['text'], 'Sent to our team') !== false, 'confirmed');
    $admin = messagesTo($fake, '999');
    $msg = end($admin);
    check(strpos($msg['text'], 'My calls drop after 1 minute') !== false && strpos($msg['text'], '@mike') !== false, 'forwarded');
    $ask = tgTap($app, $fake, 999, findButton($msg, 'Reply'));
    tgSay($app, $fake, 999, 'Please update your app, we fixed it.');
    $got = messagesTo($fake, '4242');
    check(strpos(end($got)['text'], 'Please update your app') !== false, 'customer got the reply');

    // A photo is copied to the admins.
    tgTap($app, $fake, 4242, 'sup');
    $app->bot()->handleUpdate(['message' => ['message_id' => 77, 'chat' => ['id' => 4242, 'type' => 'private'], 'from' => ['id' => 4242, 'username' => 'mike'], 'photo' => [['file_id' => 'abc']]]]);
    same(1, count(copiesTo($fake, '999')), 'photo copied');
});

test('bank transfer: receipt, admin approval credits the account', function () {
    [$app, $fake] = makeApp();
    tgTap($app, $fake, 999, 'adm:setbank');
    $confirm = tgSay($app, $fake, 999, "Bank: Example Bank\nIBAN: DE00 1234");
    tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));

    $amounts = tgSay($app, $fake, 4242, '/topup alice', 'mike');
    $ask = tgTap($app, $fake, 4242, findButton($amounts, 'Bank transfer'));
    check(strpos($ask['text'], 'How much') !== false, 'asks amount');
    $info = tgSay($app, $fake, 4242, '20', 'mike');
    check(strpos($info['text'], 'IBAN: DE00 1234') !== false && preg_match('/UC-[A-F0-9]{6}/', $info['text']), 'instructions and reference');
    $nudge = tgSay($app, $fake, 4242, 'I paid', 'mike');
    check(strpos($nudge['text'], 'photo or PDF') !== false, 'asks for the receipt');
    $app->bot()->handleUpdate(['message' => ['message_id' => 90, 'chat' => ['id' => 4242, 'type' => 'private'], 'from' => ['id' => 4242, 'username' => 'mike'], 'document' => ['file_id' => 'pdf1', 'mime_type' => 'application/pdf']]]);
    $copy = copiesTo($fake, '999');
    same(1, count($copy), 'receipt copied to admin');
    $approve = $copy[0]['params']['reply_markup']['inline_keyboard'][0][0]['callback_data'];
    check(strpos($approve, 'adm:bankok:') === 0, 'approve button');

    $confirm = tgTap($app, $fake, 999, $approve);
    tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    same(21.5, $fake->users[7]['credit'], 'credited');
    check((bool) preg_match('/^Bank transfer #[a-f0-9]{24} ref UC-[A-F0-9]{6}/', $fake->refills[0]['description']), 'refill note');
    $got = messagesTo($fake, '4242');
    check(strpos(end($got)['text'], 'Payment confirmed') !== false, 'customer told');
    $again = tgTap($app, $fake, 999, $approve);
    check(strpos($again['text'], 'already handled') !== false, 'only once');
});

test('promo codes: created in the bot, used on the website and in the bot', function () {
    [$app, $fake] = makeApp();
    tgTap($app, $fake, 999, 'adm:promonew');
    tgSay($app, $fake, 999, 'welcome10');
    $uses = tgSay($app, $fake, 999, '10');
    $days = tgTap($app, $fake, 999, findButton($uses, '50'));
    $confirm = tgTap($app, $fake, 999, findButton($days, '30 days'));
    check(strpos($confirm['text'], 'WELCOME10') !== false && strpos($confirm['text'], '+10%') !== false, 'summary');
    tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));

    $order = $app->payments()->createOrder(['username' => 'alice', 'amount' => '10', 'promo' => 'welcome10'], 'web');
    same('WELCOME10', $order['promo_code']);
    same('11.0000', number_format((float) $order['credit'], 4, '.', ''), '10% extra credit');
    $fake->oxapayStatus($order['track_id'], 'Paid');
    [$body, $hmac] = $fake->webhook($order['track_id'], 'Paid');
    $app->payments()->handleWebhook($body, $hmac);
    same(1, (int) $app->db()->one('SELECT uses FROM oxg_promos WHERE code = ?', ['WELCOME10'])['uses'], 'use counted');

    throwsUserError(function () use ($app) {
        $app->payments()->createOrder(['username' => 'alice', 'amount' => '10', 'promo' => 'NOPE1'], 'web');
    }, 'invalid_promo');

    $amounts = tgSay($app, $fake, 4242, '/topup alice', 'mike');
    tgTap($app, $fake, 4242, findButton($amounts, 'Promo code'));
    $withPromo = tgSay($app, $fake, 4242, 'WELCOME10', 'mike');
    check(strpos($withPromo['text'], 'Promo <code>WELCOME10</code>: +10% extra credit') !== false, 'promo shown');
    $created = tgTap($app, $fake, 4242, 'amt:25');
    check(strpos($created['text'], 'Credit: <b>27.50</b>') !== false, 'bot order has the bonus: ' . $created['text']);

    $app->promos()->disable('WELCOME10', 'test');
    throwsUserError(function () use ($app) { $app->promos()->validate('WELCOME10'); }, 'invalid_promo');
});

test('account actions: block, new SIP password, plan, calls, live calls', function () {
    [$app, $fake] = makeApp();
    $confirm = tgTap($app, $fake, 999, 'adm:block:alice');
    tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    same(0, $fake->users[7]['active']);
    $card = tgTap($app, $fake, 999, 'adm:account:alice');
    check(strpos($card['text'], 'blocked') !== false, 'card shows blocked');
    findButton($card, 'Unblock');

    $ask = tgTap($app, $fake, 999, 'adm:sippw:100234');
    $confirm = tgTap($app, $fake, 999, findButton($ask, 'Generate'));
    preg_match('/to <code>([^<]+)<\/code>/', $confirm['text'], $m);
    tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    same($m[1], $fake->sips[23]['secret'], 'new SIP password saved');

    $plans = tgTap($app, $fake, 999, 'adm:plan:alice');
    $confirm = tgTap($app, $fake, 999, findButton($plans, 'Premium'));
    tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    same(2, $fake->users[7]['id_plan']);

    $fake->calls = [
        ['id_user' => 7, 'starttime' => '2026-11-05 10:00:00', 'calledstation' => '447911123456', 'sessiontime' => 125, 'sessionbill' => 0.25],
        ['id_user' => 8, 'starttime' => '2026-11-05 10:05:00', 'calledstation' => '15550001', 'sessiontime' => 10, 'sessionbill' => 0.01],
    ];
    $calls = tgTap($app, $fake, 999, 'adm:calls:alice');
    check(strpos($calls['text'], '447911123456') !== false && strpos($calls['text'], '2:05') !== false && strpos($calls['text'], '15550001') === false, 'calls of that account only');
    linkChat($app, $fake, 555, 'alice');
    $mine = tgTap($app, $fake, 555, 'calls');
    check(strpos($mine['text'], '447911123456') !== false, 'customer sees own calls');

    $fake->liveCalls = [['sip_account' => '100234', 'ndiscado' => '4420711', 'duration' => 61, 'status' => 'Up']];
    $live = tgTap($app, $fake, 999, 'adm:live');
    check(strpos($live['text'], 'Live calls</b> (1)') !== false && strpos($live['text'], '1:01') !== false, 'live calls');
});

test('view-only admins can look but not change', function () {
    [$app, $fake] = makeApp(['telegram' => ['viewer_chat_ids' => [888]]]);
    $welcome = tgSay($app, $fake, 888, '/start', 'viewer');
    same('🛠 Admin panel', $welcome['reply_markup']['keyboard'][2][1]['text'], 'viewer gets the panel button');
    $panel = tgSay($app, $fake, 888, '🛠 Admin panel', 'viewer');
    check(strpos($panel['text'], 'View-only') !== false, 'view-only panel');
    $recent = tgTap($app, $fake, 888, 'adm:recent');
    check(strpos($recent['text'], 'No orders yet') !== false || strpos($recent['text'], 'Latest orders') !== false, 'can view');
    $denied = tgTap($app, $fake, 888, 'adm:add:alice');
    check(strpos($denied['text'], 'view-only access') !== false, 'cannot change');
    tgSay($app, $fake, 888, '/addcredit alice 5', 'viewer');
    same(1.5, $fake->users[7]['credit']);
});

test('themes: five themes, switched from the bot with preview links', function () {
    [$app, $fake] = makeApp();
    $menu = tgTap($app, $fake, 999, 'adm:theme');
    $rows = $menu['reply_markup']['inline_keyboard'];
    same(6, count($rows), 'five themes and a back button');
    same('https://pay.example.test/?preview=emerald', $rows[1][1]['url'], 'preview link');
    check(strpos($rows[0][0]['text'], '✓') !== false, 'current theme marked');
    $confirm = tgTap($app, $fake, 999, findButton($menu, 'Emerald Signal'));
    tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    same('emerald', $app->config['site']['theme']);
    same('light', \Gateway\Settings::normalizeTheme('classic'), 'old classic theme maps to light');
    same('luxury', \Gateway\Settings::normalizeTheme('LUXURY'));
    same('voip', \Gateway\Settings::normalizeTheme('unknown'));
    $denied = tgTap($app, $fake, 4242, 'adm:settheme:violet');
    same('emerald', $app->config['site']['theme'], 'customers cannot switch');
});

function telegramCalls(FakeServices $fake, string $method): array
{
    return array_values(array_map(static function (array $call): array {
        return $call['params'];
    }, array_filter($fake->telegram, static function (array $call) use ($method): bool {
        return $call['method'] === $method;
    })));
}

function lastCall(FakeServices $fake, string $method): array
{
    $calls = telegramCalls($fake, $method);

    return end($calls) ?: [];
}

function commandNames(array $params): array
{
    return array_column($params['commands'], 'command');
}

test('bot profile: standard description, About text and command menus', function () {
    [$app, $fake] = makeApp(['site' => ['name' => 'Test Carrier LLC'], 'telegram' => ['viewer_chat_ids' => [777]]]);
    $result = (new \Gateway\BotProfile($app))->apply();
    same([], $result['warnings'], 'no warnings');
    $description = telegramCalls($fake, 'setMyDescription')[0]['description'];
    check(strpos($description, 'Test Carrier VoIP account') !== false, 'company name without LLC');
    check(strpos($description, 'LLC') === false, 'no legal suffix');
    check(strpos($description, 'pay.example.test') !== false, 'website address');
    check(\Gateway\BotProfile::length($description) <= 512, 'description fits');
    $about = telegramCalls($fake, 'setMyShortDescription')[0]['short_description'];
    check(\Gateway\BotProfile::length($about) <= 120 && strpos($about, 'Test Carrier') !== false, 'about fits and names the company');
    $menus = telegramCalls($fake, 'setMyCommands');
    same(['topup', 'myorders', 'myaccount', 'status', 'support', 'bundles', 'invite', 'password', 'help', 'cancel'], commandNames($menus[0]), 'customer menu');
    check(!isset($menus[0]['scope']), 'customer menu is the default');
    same(['type' => 'chat', 'chat_id' => 999], $menus[1]['scope'], 'admin menu in the admin chat');
    check(in_array('addcredit', commandNames($menus[1]), true) && in_array('topup', commandNames($menus[1]), true), 'admins get both menus');
    same(777, $menus[2]['scope']['chat_id'], 'viewer menu');
    check(in_array('recent', commandNames($menus[2]), true) && !in_array('addcredit', commandNames($menus[2]), true), 'viewers get view commands only');
    same([], telegramCalls($fake, 'setMyName'), 'name untouched unless configured');

    // A chat removed from the admin lists goes back to the customer menu; unknown chats are reported, not fatal.
    $app->config['telegram']['admin_chat_ids'] = [555];
    $app->config['telegram']['viewer_chat_ids'] = [];
    $fake->unknownChats = ['555'];
    $result = (new \Gateway\BotProfile($app))->apply();
    same([999, 777], array_column(array_column(telegramCalls($fake, 'deleteMyCommands'), 'scope'), 'chat_id'), 'old admin menus removed');
    check(count($result['warnings']) === 1 && strpos($result['warnings'][0], 'press Start') !== false, 'unknown chat explained');

    // Very long company names are left out rather than breaking the limits.
    [$app] = makeApp(['site' => ['name' => str_repeat('Extremely Long Telecom Name ', 6)]]);
    $profile = new \Gateway\BotProfile($app);
    check(\Gateway\BotProfile::length($profile->shortDescription()) <= 120, 'long name: about fits');
    check(\Gateway\BotProfile::length($profile->description()) <= 512, 'long name: description fits');
});

test('bot profile: texts from config.php and changed by admins in the bot', function () {
    [$app, $fake] = makeApp(['telegram' => ['name' => 'TEST PAY', 'short_description' => 'Pay with crypto.']]);
    (new \Gateway\BotProfile($app))->apply();
    same('TEST PAY', telegramCalls($fake, 'setMyName')[0]['name'], 'name from config');
    same('Pay with crypto.', telegramCalls($fake, 'setMyShortDescription')[0]['short_description'], 'about from config');

    $screen = tgTap($app, $fake, 999, 'adm:botprofile');
    check(strpos($screen['text'], 'Pay with crypto.') !== false, 'profile screen shows the About text');
    tgTap($app, $fake, 999, 'adm:botdesc');
    $text = "⚡ UNITY PAY\nTop up in seconds.";
    $confirm = tgSay($app, $fake, 999, $text);
    tgTap($app, $fake, 999, confirmButton($confirm));
    same($text, $app->config['telegram']['description'], 'saved');
    same($text, lastCall($fake, 'setMyDescription')['description'], 'sent to Telegram right away');

    tgTap($app, $fake, 999, 'adm:botabout');
    $tooLong = tgSay($app, $fake, 999, str_repeat('a', 121));
    check(strpos($tooLong['text'], '120') !== false, 'about limit explained');

    $confirm = tgTap($app, $fake, 999, 'adm:botdefault');
    tgTap($app, $fake, 999, confirmButton($confirm));
    same('', $app->config['telegram']['description'], 'description back to standard');
    check(strpos(lastCall($fake, 'setMyDescription')['description'], 'Tap START') !== false, 'standard text sent');
    same('Pay with crypto.', $app->config['telegram']['short_description'], 'config.php text kept');

    $before = count(telegramCalls($fake, 'setMyDescription'));
    tgTap($app, $fake, 4242, 'adm:botdesc');
    tgTap($app, $fake, 4242, 'adm:botsync');
    same($before, count(telegramCalls($fake, 'setMyDescription')), 'customers cannot change the profile');
});

// ------------------------------------------------------------ panel add-on

/**
 * A MagnusBilling-like pkg_user table and a Panel for the logged-in customer $id.
 *
 * @return array{0:\Gateway\Panel, 1:\PDO}
 */
function makePanel(\Gateway\App $app, int $id = 7, string $username = 'alice', array $session = []): array
{
    $pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
    $pdo->exec("CREATE TABLE pkg_user (id INTEGER PRIMARY KEY, username TEXT, credit REAL, active INTEGER, firstname TEXT, lastname TEXT,
        email TEXT, googleAuthenticator_enable INTEGER DEFAULT 0, google_authenticator_key TEXT DEFAULT '')");
    $pdo->exec("INSERT INTO pkg_user VALUES (7, 'alice', 12.5, 1, 'Alice', 'Doe', 'a@example.test', 0, '')");
    $pdo->exec("INSERT INTO pkg_user VALUES (9, 'bob', 3, 0, 'Bob', '', '', 0, '')");
    $login = \Gateway\MagnusSession::fromArray($session + ['logged' => true, 'id_user' => $id, 'username' => $username, 'isClient' => true], 'sess-' . $id . '-abcdefghijklmnopqrstuvwxyz');

    return [new \Gateway\Panel($app, $login, new \Gateway\MagnusDb($app, $pdo)), $pdo];
}

test('panel add-on: two-step codes match RFC 6238 and MagnusBilling', function () {
    same('287082', \Gateway\Totp::code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1), 'RFC 6238 vector');
    same('081804', \Gateway\Totp::code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv(1111111109, 30)), 'RFC 6238 vector 2');
    $secret = \Gateway\Totp::secret();
    same(32, strlen($secret));
    check((bool) preg_match('/^[A-Z2-7]{32}$/', $secret), 'base32 secret');
    check(\Gateway\Totp::verify($secret, \Gateway\Totp::code($secret)), 'current code accepted');
    check(\Gateway\Totp::verify($secret, \Gateway\Totp::code($secret, intdiv(time(), 30) - 1)), '30 s old code accepted');
    check(!\Gateway\Totp::verify($secret, \Gateway\Totp::code($secret, intdiv(time(), 30) - 4)), '2 min old code refused');
    check(!\Gateway\Totp::verify($secret, 'abcdef') && !\Gateway\Totp::verify('', '123456'), 'junk refused');
    check(strpos(\Gateway\Totp::uri($secret, 'alice', 'Test Carrier'), 'otpauth://totp/Test%20Carrier:alice?secret=' . $secret) === 0, 'otpauth link');
});

test('panel add-on: only a fully logged-in MagnusBilling session counts', function () {
    check(\Gateway\MagnusSession::fromArray(['logged' => true, 'id_user' => 7, 'username' => 'alice', 'isClient' => true], 'x') !== null, 'logged in');
    same(null, \Gateway\MagnusSession::fromArray(['logged' => false, 'pending_2fa_user_id' => 7], 'x'), 'waiting for the two-step code');
    same(null, \Gateway\MagnusSession::fromArray(['logged' => true, 'id_user' => 7, 'username' => 'alice', 'isAdmin' => true, 'checkGoogleAuthenticator' => true], 'x'), 'password right, two-step code not typed yet');
    check(\Gateway\MagnusSession::fromArray(['logged' => true, 'id_user' => 7, 'username' => 'alice', 'checkGoogleAuthenticator' => false], 'x') !== null, 'two-step code typed');
    same(null, \Gateway\MagnusSession::fromArray(['logged' => '1', 'id_user' => 7, 'username' => 'alice'], 'x'), 'logged must be exactly true');
    same(null, \Gateway\MagnusSession::fromArray(['logged' => true, 'username' => 'alice'], 'x'), 'no user id');
    same(null, \Gateway\MagnusSession::fromArray([], 'x'), 'empty session');
});

test('panel add-on: account checks, overview and page token', function () {
    [$app] = makeApp();
    [$panel] = makePanel($app);
    $view = $panel->overview();
    same('alice', $view['username']);
    same('Alice Doe', $view['name']);
    same('12.50', $view['credit']);
    same(false, $view['two_step']);
    same(true, $view['telegram']['enabled']);
    same(0, $view['telegram']['linked']);

    $panel->checkCsrf($panel->csrfToken());
    throwsUserError(function () use ($panel) { $panel->checkCsrf('nope'); }, 'bad_request');
    [$other] = makePanel($app, 7, 'alice', []);
    check($other->csrfToken() === $panel->csrfToken(), 'same login, same token');
    [$mismatch] = makePanel($app, 7, 'mallory');
    throwsUserError(function () use ($mismatch) { $mismatch->overview(); }, 'not_logged_in');
    [$disabled] = makePanel($app, 9, 'bob');
    throwsUserError(function () use ($disabled) { $disabled->overview(); }, 'account_disabled');
    [$gone] = makePanel($app, 404, 'ghost');
    throwsUserError(function () use ($gone) { $gone->overview(); }, 'not_logged_in');
});

test('sign-up activation: new account is activated and linked in Telegram, only by the given username', function () {
    [$app, $fake] = makeApp(['telegram' => ['admin_chat_ids' => [999]]]);
    $fake->users[30] = ['id' => 30, 'username' => '7123456', 'credit' => 0, 'active' => 2, 'firstname' => 'Ada', 'lastname' => 'Lovelace'];
    [$panel, $pdo] = makePanel($app, 30, '7123456');
    $pdo->exec("INSERT INTO pkg_user VALUES (30, '7123456', 0, 2, 'Ada', 'Lovelace', 'ada@example.test', 0, '')");

    // The normal panel refuses accounts waiting for activation; the sign-up actions work.
    throwsUserError(function () use ($panel) { $panel->overview(); }, 'account_disabled');
    same(['active' => false, 'linked' => 0], $panel->activationStatus());
    throwsUserError(function () use ($panel) { $panel->activationLink('ab'); }, 'bad_telegram');
    throwsUserError(function () use ($panel) { $panel->activationLink('1adalove'); }, 'bad_telegram');
    $first = $panel->activationLink('@Ada_Lovelace');
    same(false, $first['active']);
    check((bool) preg_match('~^https://t\.me/testpay_bot\?start=a_([a-f0-9]{16})$~', $first['link'], $m1), 'activation link ' . $first['link']);
    $link = $panel->activationLink('ada_lovelace');
    preg_match('~start=a_([a-f0-9]{16})$~', $link['link'], $m);
    $token = $m[1];

    // An activation link is not an invite link, and only the newest one works.
    $reply = tgSay($app, $fake, 601, '/start l_' . $token, 'ada_lovelace');
    check(strpos($reply['text'], 'not valid any more') !== false, 'a_ token refused as l_');
    $reply = tgSay($app, $fake, 601, '/start a_' . $m1[1], 'ada_lovelace');
    check(strpos($reply['text'], 'not valid any more') !== false, 'older link replaced by the newer one');

    // Other Telegram users cannot use it.
    $reply = tgSay($app, $fake, 602, '/start a_' . $token, 'mallory');
    check(strpos($reply['text'], 'but you are <b>@mallory</b>') !== false, 'wrong username refused: ' . $reply['text']);
    $app->bot()->handleUpdate(['message' => ['chat' => ['id' => 603, 'type' => 'private'], 'from' => ['id' => 603, 'first_name' => 'X'], 'text' => '/start a_' . $token]]);
    $noName = messagesTo($fake, '603');
    check(strpos(end($noName)['text'], 'has no username yet') !== false, 'no username refused');
    $reply = tgTap($app, $fake, 602, 'act:' . $token, 'mallory');
    check(strpos($reply['text'], 'but you are') !== false, 'forged button refused');
    same(2, $fake->users[30]['active'], 'still waiting');

    // The right person: Start, then the button.
    $ask = tgSay($app, $fake, 601, '/start a_' . $token, 'Ada_Lovelace');
    check(strpos($ask['text'], 'activate your new account <code>7123456</code> (Ada Lovelace)') !== false, 'asks to activate: ' . $ask['text']);
    $button = findButton($ask, 'Activate my account');
    same('act:' . $token, $button);
    tgTap($app, $fake, 601, $button, 'ada_lovelace');
    same(1, $fake->users[30]['active'], 'activated in MagnusBilling');
    same('7123456', $app->customers()->linkedUsername('601'), 'linked');
    $texts = array_column(messagesTo($fake, '601'), 'text');
    check(count(array_filter($texts, function ($t) { return strpos($t, 'is active and connected to this Telegram') !== false; })) === 1, 'customer told');
    $admin = array_column(messagesTo($fake, '999'), 'text');
    check(strpos((string) end($admin), 'New account <code>7123456</code> activated through Telegram by @ada_lovelace') !== false, 'admins told: ' . end($admin));

    // Used once.
    $again = tgTap($app, $fake, 601, $button, 'ada_lovelace');
    check(strpos($again['text'], 'already used') !== false, 'works once');
    $pdo->exec('UPDATE pkg_user SET active = 1 WHERE id = 30');
    same(['active' => true, 'linked' => 1], $panel->activationStatus(), 'website sees it');
});

test('sign-up activation: confirmed by email first, blocked accounts, MagnusBilling down, Not now', function () {
    [$app, $fake] = makeApp();
    $fake->users[31] = ['id' => 31, 'username' => '7000031', 'credit' => 0, 'active' => 1];
    [$panel, $pdo] = makePanel($app, 31, '7000031');
    $pdo->exec("INSERT INTO pkg_user VALUES (31, '7000031', 0, 1, '', '', '', 0, '')");
    $link = $panel->activationLink('grace_h');
    same(true, $link['active']);
    $token = substr($link['link'], -16);
    $ask = tgSay($app, $fake, 611, '/start a_' . $token, 'grace_h');
    $button = findButton($ask, 'Connect my account');
    $reply = tgTap($app, $fake, 611, 'actno', 'grace_h');
    check(strpos($reply['text'], 'nothing was changed') !== false, 'Not now');
    tgTap($app, $fake, 611, $button, 'grace_h');
    same('7000031', $app->customers()->linkedUsername('611'), 'already active: linked only');
    $texts = array_column(messagesTo($fake, '611'), 'text');
    check(count(array_filter($texts, function ($t) { return strpos($t, 'is connected to this Telegram') !== false; })) === 1, 'connected message');

    // Blocked in MagnusBilling: no link, nothing changes.
    $fake->users[32] = ['id' => 32, 'username' => '7000032', 'credit' => 0, 'active' => 2];
    [$panel2, $pdo2] = makePanel($app, 32, '7000032');
    $pdo2->exec("INSERT INTO pkg_user VALUES (32, '7000032', 0, 2, '', '', '', 0, '')");
    $token2 = substr($panel2->activationLink('linus_t')['link'], -16);
    $fake->users[32]['active'] = 0;
    $reply = tgSay($app, $fake, 612, '/start a_' . $token2, 'linus_t');
    check(strpos($reply['text'], 'is blocked') !== false, 'blocked account');
    $pdo2->exec('UPDATE pkg_user SET active = 0 WHERE id = 32');
    throwsUserError(function () use ($panel2) { $panel2->activationLink('linus_t'); }, 'account_disabled');

    // MagnusBilling refuses the update: the link stays usable.
    $fake->users[33] = ['id' => 33, 'username' => '7000033', 'credit' => 0, 'active' => 2];
    [$panel3, $pdo3] = makePanel($app, 33, '7000033');
    $pdo3->exec("INSERT INTO pkg_user VALUES (33, '7000033', 0, 2, '', '', '', 0, '')");
    $token3 = substr($panel3->activationLink('marie_c')['link'], -16);
    $fake->failMagnusUpdate = true;
    $reply = tgTap($app, $fake, 613, 'act:' . $token3, 'marie_c');
    check(strpos($reply['text'], 'could not activate') !== false, 'friendly error: ' . $reply['text']);
    same(null, $app->customers()->linkedUsername('613'), 'not linked');
    $fake->failMagnusUpdate = false;
    tgTap($app, $fake, 613, 'act:' . $token3, 'marie_c');
    same(1, $fake->users[33]['active'], 'second try works');

    // Telegram off in the gateway.
    [$off] = makeApp(['telegram' => ['enabled' => false]]);
    [$panel4] = makePanel($off, 7, 'alice');
    throwsUserError(function () use ($panel4) { $panel4->activationLink('alice_tg'); }, 'telegram_off');
});

test('panel add-on: top-up for the logged-in account only', function () {
    [$app, $fake] = makeApp();
    [$panel] = makePanel($app);
    $result = $panel->topup('25', '', '203.0.113.9');
    $order = $app->payments()->getOrder($result['order']);
    same('alice', $order['username']);
    same('panel', $order['source']);
    same('25.00', number_format((float) $order['amount'], 2, '.', ''));
    check(strpos($result['payment_url'], 'http') === 0, 'payment link');
    check(strpos($result['status_url'], '/status.php?order=' . $result['order']) !== false, 'status link');
    throwsUserError(function () use ($panel) { $panel->topup('0.5', '', '1.1.1.1'); }, 'amount_too_low');
    same(1, count($panel->overview()['orders']), 'shown in recent top-ups');
});

test('panel add-on: Connect Telegram links the chat to the account', function () {
    [$app, $fake] = makeApp();
    [$panel] = makePanel($app);
    $link = $panel->telegramLink()['link'];
    check((bool) preg_match('#^https://t\.me/testpay_bot\?start=l_([a-f0-9]{16})$#', $link, $m), 'invite link');
    tgSay($app, $fake, 5151, '/start l_' . $m[1]);
    same('alice', $app->customers()->linkedUsername('5151'));
    same(1, $panel->overview()['telegram']['linked']);

    [$noBot] = makePanel(makeApp(['telegram' => ['enabled' => false]])[0]);
    throwsUserError(function () use ($noBot) { $noBot->telegramLink(); }, 'telegram_off');
});

test('panel add-on: customers turn two-step login on and off themselves', function () {
    [$app] = makeApp();
    [$panel, $pdo] = makePanel($app);
    $setup = $panel->twoStepStart();
    check(strpos($setup['uri'], 'secret=' . $setup['secret']) !== false, 'QR link holds the key');
    same(0, (int) $pdo->query('SELECT googleAuthenticator_enable FROM pkg_user WHERE id = 7')->fetchColumn(), 'nothing saved before the first code');
    throwsUserError(function () use ($panel) { $panel->twoStepConfirm('000000'); }, 'invalid_code');
    $panel->twoStepConfirm(\Gateway\Totp::code($setup['secret']));
    $row = $pdo->query('SELECT googleAuthenticator_enable, google_authenticator_key FROM pkg_user WHERE id = 7')->fetch();
    same(1, (int) $row['googleAuthenticator_enable'], 'on in MagnusBilling');
    same($setup['secret'], $row['google_authenticator_key'], 'key saved');
    same(true, $panel->overview()['two_step']);
    same('', (string) $pdo->query("SELECT google_authenticator_key FROM pkg_user WHERE id = 9")->fetchColumn(), 'other accounts untouched');
    throwsUserError(function () use ($panel) { $panel->twoStepStart(); }, 'two_step_on');
    throwsUserError(function () use ($panel) { $panel->twoStepConfirm(\Gateway\Totp::code(\Gateway\Totp::secret())); }, 'setup_expired');

    throwsUserError(function () use ($panel) { $panel->twoStepDisable('123456'); }, 'invalid_code');
    // The code that turned it on cannot be used again (seen over a shoulder, or sent twice).
    throwsUserError(function () use ($panel, $setup) { $panel->twoStepDisable(\Gateway\Totp::code($setup['secret'])); }, 'invalid_code');
    $panel->twoStepDisable(\Gateway\Totp::code($setup['secret'], intdiv(time(), 30) + 1));
    $row = $pdo->query('SELECT googleAuthenticator_enable, google_authenticator_key FROM pkg_user WHERE id = 7')->fetch();
    same(0, (int) $row['googleAuthenticator_enable'], 'off');
    same('', $row['google_authenticator_key'], 'key removed');

    // Guessing codes is limited.
    $panel->twoStepStart();
    for ($i = 0; $i < 7; $i++) {
        try { $panel->twoStepConfirm('000000'); } catch (\Gateway\UserError $e) { }
    }
    throwsUserError(function () use ($panel) { $panel->twoStepConfirm('000000'); }, 'rate_limited');
});

/**
 * Runs bin/panel-addon.php against a SQLite copy of MagnusBilling's menu tables.
 */
function addonCli(string $dbFile, string $args): array
{
    $cmd = 'UC_MAGNUS_DSN=' . escapeshellarg('sqlite:' . $dbFile) . ' ' . escapeshellarg(PHP_BINARY) . ' '
        . escapeshellarg(__DIR__ . '/../bin/panel-addon.php') . ' ' . $args . ' 2>&1';
    exec($cmd, $out, $code);

    return [$code, implode("\n", $out)];
}

function magnusMenuDb(): string
{
    $file = tempnam(sys_get_temp_dir(), 'mb');
    $pdo = new \PDO('sqlite:' . $file);
    $pdo->exec("CREATE TABLE pkg_module (id INTEGER PRIMARY KEY, text TEXT, module TEXT, icon_cls TEXT, id_module INTEGER, priority INTEGER)");
    $pdo->exec("CREATE TABLE pkg_configuration (id INTEGER PRIMARY KEY, config_key TEXT, config_value TEXT)");
    $pdo->exec("CREATE TABLE pkg_group_user (id INTEGER PRIMARY KEY, name TEXT, id_user_type INTEGER)");
    $pdo->exec("CREATE TABLE pkg_group_module (id_group INTEGER, id_module INTEGER, action TEXT, show_menu INTEGER DEFAULT 1,
        createShortCut INTEGER DEFAULT 0, createQuickStart INTEGER DEFAULT 0, PRIMARY KEY (id_group, id_module))");
    // Rows as in MagnusBilling 8's database.sql
    $pdo->exec("INSERT INTO pkg_module VALUES (1, 't(''Clients'')', NULL, 'x-fa fa-arrow-right', NULL, 1), (7, 't(''Billing'')', NULL, 'x-fa fa-arrow-right', NULL, 2),
        (12, 't(''Settings'')', NULL, 'x-fa fa-arrow-right', NULL, 7), (69, 't(''Extra'')', 'extra', 'x-fa fa-desktop', 12, 69),
        (100, 't(''Extra2'')', 'extra2', 'x-fa fa-desktop', 12, 10), (101, 't(''Extra3'')', 'extra3', 'x-fa fa-desktop', 12, 11)");
    $pdo->exec("INSERT INTO pkg_configuration VALUES (236, 'module_extra', 'index.php/extra/read'), (294, 'module_extra2', ''), (295, 'module_extra3', '')");
    $pdo->exec("INSERT INTO pkg_group_user VALUES (1, 'Administrator', 1), (2, 'Agent', 2), (3, 'Client', 3), (4, 'VIP clients', 3)");
    $pdo->exec("INSERT INTO pkg_group_module VALUES (3, 1, 'ru', 1, 0, 0), (3, 7, 'r', 1, 0, 0), (1, 100, 'crud', 0, 0, 0)");

    return $file;
}

function menuState(string $file): string
{
    $pdo = new \PDO('sqlite:' . $file);
    $out = [];
    foreach (['pkg_module ORDER BY id', 'pkg_configuration ORDER BY id', 'pkg_group_module ORDER BY id_group, id_module'] as $table) {
        $out[] = json_encode($pdo->query('SELECT * FROM ' . $table)->fetchAll(\PDO::FETCH_ASSOC));
    }

    return implode("\n", $out);
}

test('panel add-on installer: menu items, permissions and exact undo', function () {
    $db = magnusMenuDb();
    $undo = $db . '.undo.json';
    $before = menuState($db);

    [$code, $out] = addonCli($db, 'plan --addon-path=/pay/panel/');
    same(0, $code, $out);
    $plan = json_decode($out, true);
    same(['extra2', 'extra3', 'extra'], array_column($plan['items'], 'module'));
    same(['home', 'topup', 'security'], array_column($plan['items'], 'tab'));
    same([1, 7, 1], array_column($plan['items'], 'parent_id'), 'Dashboard under Clients, Top up under Billing, Telegram & security under Clients');

    [$code, $out] = addonCli($db, 'apply --addon-path=/pay/panel/ --undo=' . escapeshellarg($undo));
    same(0, $code, $out);
    $pdo = new \PDO('sqlite:' . $db);
    $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
    same('/pay/panel/?tab=home', $pdo->query("SELECT config_value FROM pkg_configuration WHERE config_key = 'module_extra2'")->fetchColumn());
    same('/pay/panel/?tab=topup', $pdo->query("SELECT config_value FROM pkg_configuration WHERE config_key = 'module_extra3'")->fetchColumn());
    same('/pay/panel/?tab=security', $pdo->query("SELECT config_value FROM pkg_configuration WHERE config_key = 'module_extra'")->fetchColumn());
    same(['text' => 'Dashboard & support', 'icon_cls' => 'x-fa fa-tachometer', 'id_module' => 1], $pdo->query('SELECT text, icon_cls, id_module FROM pkg_module WHERE id = 100')->fetch());
    same(['text' => 'Top up', 'icon_cls' => 'x-fa fa-credit-card', 'id_module' => 7], $pdo->query('SELECT text, icon_cls, id_module FROM pkg_module WHERE id = 101')->fetch());
    foreach ([3, 4] as $group) {
        $row = $pdo->query("SELECT action, show_menu, createShortCut FROM pkg_group_module WHERE id_group = $group AND id_module = 101")->fetch();
        same(['action' => 'r', 'show_menu' => 1, 'createShortCut' => 1], array_map(static function ($v) { return is_numeric($v) ? (int) $v : $v; }, $row), "customer group $group");
    }
    same('crud', $pdo->query('SELECT action FROM pkg_group_module WHERE id_group = 1 AND id_module = 100')->fetchColumn(), 'admin rights not lowered');
    same(1, (int) $pdo->query('SELECT createShortCut FROM pkg_group_module WHERE id_group = 1 AND id_module = 100')->fetchColumn(), 'admins get a desktop icon for the dashboard');
    same(0, (int) $pdo->query('SELECT createShortCut FROM pkg_group_module WHERE id_group = 1 AND id_module = 101')->fetchColumn(), 'but not for Top up');
    same(0, (int) $pdo->query('SELECT COUNT(*) FROM pkg_group_module WHERE id_group = 2')->fetchColumn(), 'agents untouched');

    // Running it again keeps the first undo record, so undo still goes all the way back.
    [$code, $out] = addonCli($db, 'apply --addon-path=/pay/panel/ --undo=' . escapeshellarg($undo));
    same(0, $code, $out);
    [$code, $out] = addonCli($db, 'remove --undo=' . escapeshellarg($undo));
    same(0, $code, $out);
    same($before, menuState($db), 'everything back exactly as before');

    // Slots used for something else are left alone.
    $pdo->exec("UPDATE pkg_configuration SET config_value = 'https://crm.example.test/' WHERE config_key = 'module_extra2'");
    $plan = json_decode(addonCli($db, 'plan --addon-path=/pay/panel/')[1], true);
    same(['extra3', 'extra'], array_column($plan['items'], 'module'), 'busy Extra2 skipped');
    same(['home', 'topup'], array_column($plan['items'], 'tab'), 'the most useful items first');
    $pdo->exec("UPDATE pkg_configuration SET config_value = 'https://x.example.test/' WHERE config_key = 'module_extra3'");
    $plan = json_decode(addonCli($db, 'plan --addon-path=/pay/panel/')[1], true);
    same([['module' => 'extra', 'tab' => 'home', 'label' => 'Dashboard & support']], array_map(static function (array $i): array {
        return ['module' => $i['module'], 'tab' => $i['tab'], 'label' => $i['label']];
    }, $plan['items']), 'one free slot: the dashboard, which links to everything');
    $pdo->exec("UPDATE pkg_configuration SET config_value = 'https://x.example.test/' WHERE config_key IN ('module_extra', 'module_extra3')");
    [$code, $out] = addonCli($db, 'plan --addon-path=/pay/panel/');
    check(strpos($out, '"ok": false') !== false && strpos($out, 'already used') !== false, 'no free slot reported');
    [$code] = addonCli($db, 'apply --addon-path=/pay/panel/ --undo=' . escapeshellarg($db . '.u2'));
    same(1, $code, 'apply refuses');
    @unlink($db); @unlink($undo);
});

test('one-tap top-up: amount buttons create the payment at once', function () {
    [$app, $fake] = makeApp();
    linkChat($app, $fake, 555, 'alice');
    $reply = tgTap($app, $fake, 555, 'qt:25:alice');
    check(strpos($reply['text'], 'Payment created') !== false, 'payment created');
    $pay = $reply['reply_markup']['inline_keyboard'][0][0];
    check(strpos($pay['text'], 'Pay') === 0 && strpos($pay['url'], 'http') === 0, 'Pay button');
    $order = $app->payments()->ordersForUsername('alice', 1)[0];
    same('25.00', number_format((float) $order['amount'], 2, '.', ''));
    same('555', (string) $order['tg_chat_id'], 'updates go to this chat');

    // After the payment is credited, the message offers the same amount again.
    $app->bot()->notify('credited', $app->payments()->getOrder((string) $order['id']));
    $done = messagesTo($fake, '555');
    $done = end($done);
    same('qt:25:alice', $done['reply_markup']['inline_keyboard'][0][0]['callback_data'], 'same again');

    // Junk and too many taps are handled.
    $before = count($app->payments()->ordersForUsername('alice', 50));
    tgTap($app, $fake, 555, 'qt:abc:alice');
    same($before, count($app->payments()->ordersForUsername('alice', 50)), 'bad amount ignored');
    for ($i = 0; $i < 11; $i++) {
        tgTap($app, $fake, 556, 'qt:10:alice');
    }
    $last = messagesTo($fake, '556');
    check(strpos(end($last)['text'], 'wait a few minutes') !== false, 'rate limited');
});

// ------------------------------------------------------------ fraud guard

/**
 * A MagnusBilling-like database with call records, live calls and the database clock NOW().
 */
function fraudDb(): \PDO
{
    $pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
    $pdo->sqliteCreateFunction('NOW', static function (): string { return date('Y-m-d H:i:s'); }, 0);
    $pdo->exec('CREATE TABLE pkg_user (id INTEGER PRIMARY KEY, username TEXT)');
    $pdo->exec("INSERT INTO pkg_user VALUES (7, 'alice'), (8, '100234'), (11, 'carol'), (12, 'dave')");
    $pdo->exec('CREATE TABLE pkg_cdr (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user INTEGER, starttime TEXT, sessiontime INTEGER, calledstation TEXT, sessionbill REAL)');
    $pdo->exec('CREATE TABLE pkg_call_online (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user INTEGER)');

    return $pdo;
}

function addCall(\PDO $pdo, int $user, float $cost, int $seconds = 120, string $number = '447700900123', int $minutesAgo = 5): void
{
    $stmt = $pdo->prepare('INSERT INTO pkg_cdr (id_user, starttime, sessiontime, calledstation, sessionbill) VALUES (?, ?, ?, ?, ?)');
    $stmt->execute([$user, date('Y-m-d H:i:s', time() - $minutesAgo * 60), $seconds, $number, $cost]);
}

function adminAlerts(FakeServices $fake): array
{
    return array_values(array_filter(messagesTo($fake, '999'), static function (array $m): bool {
        return strpos($m['text'], 'Fraud guard') !== false;
    }));
}

test('fraud guard: daily and hourly limits alert once, per-customer limits and OK today', function () {
    [$app, $fake] = makeApp(['fraud' => ['hour_limit' => 20, 'daily_limit' => 50, 'max_rate' => 0, 'max_calls' => 0]]);
    $pdo = fraudDb();
    $guard = new \Gateway\FraudGuard($app, new \Gateway\MagnusDb($app, $pdo));
    $guard->run(); // first run only remembers where the call records end
    for ($i = 0; $i < 6; $i++) {
        addCall($pdo, 7, 10.0, 600, '447700900123', 120 + $i);  // alice: 60 today, two hours ago
    }
    addCall($pdo, 11, 60.0, 600, '447700900124', 180);           // carol: 60 today, but her own limit is 100
    $guard->setDailyLimit('carol', 100.0, 'test');
    addCall($pdo, 12, 25.0, 300, '447700900125', 10);            // dave: 25 in the last hour
    same('2 alerts', $guard->run());
    $alerts = adminAlerts($fake);
    same(2, count($alerts));
    check(strpos($alerts[0]['text'], 'alice') !== false && strpos($alerts[0]['text'], '60.00') !== false && strpos($alerts[0]['text'], 'today') !== false, 'daily alert');
    check(strpos($alerts[1]['text'], 'dave') !== false && strpos($alerts[1]['text'], 'last hour') !== false, 'hourly alert');
    same(['adm:block:alice', 'adm:fraudok:alice'], array_column($alerts[0]['reply_markup']['inline_keyboard'][0], 'callback_data'));
    same('0 alerts', $guard->run(), 'not repeated');
    same(true, $fake->users[7]['active'] ?? true, 'not blocked without auto-block');

    // An admin taps "OK today": no more alerts for alice today.
    tgTap($app, $fake, 999, 'adm:fraudok:alice');
    $app->db()->kvSet('fraud:day:alice:' . date('Y-m-d'), null);
    same('0 alerts', $guard->run(), 'OK today respected');
});

test('fraud guard: expensive and satellite calls, too many calls at once', function () {
    [$app, $fake] = makeApp(['fraud' => ['daily_limit' => 0, 'hour_limit' => 0, 'max_rate' => 1.0, 'max_calls' => 10]]);
    $pdo = fraudDb();
    $guard = new \Gateway\FraudGuard($app, new \Gateway\MagnusDb($app, $pdo));
    addCall($pdo, 7, 50.0, 60, '447700900999');  // before the first run: ignored
    same('0 alerts', $guard->run());
    addCall($pdo, 7, 0.02, 60);                    // normal
    addCall($pdo, 7, 6.0, 120, '+4790012345678');  // 3.00 per minute
    addCall($pdo, 8, 0.10, 30, '00882161234567');  // cheap, but a satellite range
    for ($i = 0; $i < 12; $i++) {
        $pdo->exec('INSERT INTO pkg_call_online (id_user) VALUES (12)');
    }
    same('3 alerts', $guard->run());
    $text = implode("\n", array_column(adminAlerts($fake), 'text'));
    check(strpos($text, '4790•••5678') !== false && strpos($text, '3.00/min') !== false, 'expensive call, number partly hidden');
    check(strpos($text, 'premium/satellite range 882') !== false, 'satellite range');
    check(strpos($text, '12</b> calls at the same time') !== false, 'calls at once');
    check(strpos($text, '447700900999') === false && strpos($text, '4477•••0999') === false, 'old calls not reported');
});

test('fraud guard: automatic block, customer told, admins can unblock', function () {
    [$app, $fake] = makeApp(['fraud' => ['daily_limit' => 50, 'hour_limit' => 0, 'max_rate' => 0, 'max_calls' => 0, 'auto_block' => true]]);
    linkChat($app, $fake, 555, 'alice');
    $pdo = fraudDb();
    $guard = new \Gateway\FraudGuard($app, new \Gateway\MagnusDb($app, $pdo));
    $guard->run();
    addCall($pdo, 7, 75.0, 3000);
    $guard->run();
    same(0, $fake->users[7]['active'], 'blocked in MagnusBilling');
    $alert = adminAlerts($fake)[0];
    check(strpos($alert['text'], 'Blocked automatically') !== false, 'admins told');
    same('adm:unblock:alice', $alert['reply_markup']['inline_keyboard'][0][0]['callback_data'], 'Unblock button');
    $customer = messagesTo($fake, '555');
    check(strpos(end($customer)['text'], 'Account paused') !== false, 'customer told');
});

test('fraud guard: settings and /limit from the bot', function () {
    [$app, $fake] = makeApp();
    $screen = tgTap($app, $fake, 999, 'adm:fraud');
    check(strpos($screen['text'], 'Daily limit per customer: <b>50.00</b>') !== false, 'screen shows the limit');
    tgTap($app, $fake, 999, 'adm:fraudset:daily');
    $confirm = tgSay($app, $fake, 999, '75');
    tgTap($app, $fake, 999, confirmButton($confirm));
    same(75.0, (float) $app->config['fraud']['daily_limit'], 'daily limit changed');
    $confirm = tgTap($app, $fake, 999, 'adm:fraudauto');
    tgTap($app, $fake, 999, confirmButton($confirm));
    same(true, $app->config['fraud']['auto_block'], 'auto-block on');

    $confirm = tgSay($app, $fake, 999, '/limit alice 200');
    tgTap($app, $fake, 999, confirmButton($confirm));
    same(200.0, $app->fraudGuard()->dailyLimit('alice'));
    $confirm = tgSay($app, $fake, 999, '/limit alice default');
    tgTap($app, $fake, 999, confirmButton($confirm));
    same(75.0, $app->fraudGuard()->dailyLimit('alice'), 'back to the normal limit');
    $reply = tgSay($app, $fake, 999, '/limit nobody 10');
    check(strpos($reply['text'], 'No account found') !== false, 'unknown account');
    tgTap($app, $fake, 4242, 'adm:fraudok:alice');
    same(false, $app->fraudGuard()->isOkToday('alice'), 'customers cannot press admin buttons');
});

test('backups: encrypted file goes to Telegram as a document', function () {
    [$app, $fake] = makeApp();
    $file = tempnam(sys_get_temp_dir(), 'bk');
    file_put_contents($file, 'encrypted bytes');
    $app->telegram()->sendDocument('999', $file, '💾 <b>Nightly backup</b>');
    $call = lastCall($fake, 'sendDocument');
    same('999', $call['chat_id']);
    same($file, $call['document']['file'], 'uploaded as a file');
    same('💾 <b>Nightly backup</b>', $call['caption']);
    unlink($file);
});

test('backups: one admin chat that cannot receive files does not stop the others', function () {
    [$app, $fake] = makeApp(['telegram' => ['admin_chat_ids' => [555, 999, '602', 999, '']]]);
    $fake->unknownChats = ['555'];
    $fake->blockedChats = ['602'];
    $file = tempnam(sys_get_temp_dir(), 'bk');
    file_put_contents($file, 'encrypted bytes');
    $result = $app->eachAdminChat(static function (string $chat) use ($app, $file): void {
        $app->telegram()->sendDocument($chat, $file, 'backup');
    });
    unlink($file);
    same(1, $result['sent'], 'the good chat still gets it, once');
    same(['999'], array_column(telegramCalls($fake, 'sendDocument'), 'chat_id'), 'sent after the unknown chat failed');
    same(['555', '602'], array_map('strval', array_keys($result['failed'])), 'each failed chat named once, blanks skipped');
    same('Bad Request: chat not found (that person must open the bot and press Start, or the chat ID is wrong)', $result['failed']['555']);
    check(strpos($result['failed']['602'], 'unblock') !== false, 'blocked chat explained');

    $fake->unknownChats = ['555', '999', '602'];
    same(0, $app->eachAdminChat(static function (string $chat) use ($app): void {
        $app->telegram()->sendMessage($chat, 'test');
    })['sent'], 'nobody reachable');
    same('', \Gateway\Telegram::chatProblemHint('Too Many Requests: retry after 5'), 'no hint for other errors');
});

// ------------------------------------------------------------ call records (CDR)

test('countries: dialled numbers to country and flag', function () {
    $c = static function (string $number): string {
        $country = \Gateway\Countries::lookup($number);
        return $country === null ? '-' : $country['flag'] . ' ' . $country['name'];
    };
    same('🇬🇧 United Kingdom', $c('447700900123'));
    same('🇬🇧 United Kingdom', $c('+44 7700 900123'), 'plus and spaces');
    same('🇬🇧 United Kingdom', $c('00447700900123'), '00 prefix');
    same('🇺🇸 USA', $c('12125550123'));
    same('🇨🇦 Canada', $c('14165550123'), 'Canadian area code');
    same('🇯🇲 Jamaica', $c('18765550123'), 'Caribbean +1');
    same('🇰🇿 Kazakhstan', $c('77011234567'));
    same('🇷🇺 Russia', $c('79161234567'));
    same('🇳🇬 Nigeria', $c('2348012345678'));
    same('🇮🇳 India', $c('919876543210'));
    same('🇦🇪 United Arab Emirates', $c('971501234567'));
    same('🛰 Satellite phone', $c('881631234567'), 'satellite');
    same('-', $c('07700900123'), 'national number');
    same('-', $c(''), 'empty');
    same("Busy · cause 17: busy", \Gateway\CallLog::failure(2, 17));
    same('Congestion (route failed) · cause 34: no circuit available', \Gateway\CallLog::failure(5, 34));
    same('No answer', \Gateway\CallLog::failure(3, 16), 'normal hang-up not repeated');
});

/**
 * A MagnusBilling-like database with answered and failed calls, destinations and trunks.
 *
 * @return array{0:\Gateway\App, 1:FakeServices, 2:\PDO}
 */
function cdrApp(array $telegram = [], bool $full = true): array
{
    $file = tempnam(sys_get_temp_dir(), 'cdr');
    [$app, $fake] = makeApp(['panel' => ['magnus_db_dsn' => 'sqlite:' . $file], 'telegram' => $telegram]);
    $pdo = new \PDO('sqlite:' . $file, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
    $pdo->exec('CREATE TABLE pkg_user (id INTEGER PRIMARY KEY, username TEXT)');
    $pdo->exec("INSERT INTO pkg_user VALUES (7, 'alice'), (8, '100234')");
    if ($full) {
        $pdo->exec('CREATE TABLE pkg_cdr (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user INTEGER, id_prefix INTEGER, id_trunk INTEGER, src TEXT,
            starttime TEXT, sessiontime INTEGER, calledstation TEXT, sessionbill REAL, terminatecauseid INTEGER DEFAULT 1)');
        $pdo->exec('CREATE TABLE pkg_cdr_failed (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user INTEGER, id_prefix INTEGER, id_trunk INTEGER, src TEXT,
            starttime TEXT, calledstation TEXT, terminatecauseid INTEGER, hangupcause INTEGER)');
        $pdo->exec('CREATE TABLE pkg_prefix (id INTEGER PRIMARY KEY, prefix TEXT, destination TEXT)');
        $pdo->exec("INSERT INTO pkg_prefix VALUES (1, '447', 'United Kingdom Mobile'), (2, '234', 'Nigeria'), (3, '1', 'US Fixed')");
        $pdo->exec('CREATE TABLE pkg_trunk (id INTEGER PRIMARY KEY, trunkcode TEXT)');
        $pdo->exec("INSERT INTO pkg_trunk VALUES (1, 'carrierA'), (2, 'carrierB')");
    } else {
        // Oldest layout: no destinations, trunks, SIP account or hangup cause.
        $pdo->exec('CREATE TABLE pkg_cdr (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user INTEGER, starttime TEXT, sessiontime INTEGER, calledstation TEXT, sessionbill REAL)');
        $pdo->exec('CREATE TABLE pkg_cdr_failed (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user INTEGER, starttime TEXT, calledstation TEXT, terminatecauseid INTEGER)');
    }

    return [$app, $fake, $pdo];
}

function addCdr(\PDO $pdo, array $row): void
{
    $row += ['starttime' => date('Y-m-d H:i:s', time() - 300)];
    $pdo->prepare('INSERT INTO pkg_cdr (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')
        ->execute(array_values($row));
}

function addFailed(\PDO $pdo, array $row): void
{
    $row += ['starttime' => date('Y-m-d H:i:s', time() - 300)];
    $pdo->prepare('INSERT INTO pkg_cdr_failed (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')
        ->execute(array_values($row));
}

test('call records: admins see recent calls with who, country, length and cost, page by page', function () {
    [$app, $fake, $pdo] = cdrApp();
    addCdr($pdo, ['id_user' => 7, 'id_prefix' => 1, 'id_trunk' => 1, 'src' => 'alice-office', 'calledstation' => '447700900123',
        'sessiontime' => 192, 'sessionbill' => 0.21, 'starttime' => date('Y-m-d H:i:s', strtotime('-1 day'))]);
    addCdr($pdo, ['id_user' => 8, 'id_prefix' => 2, 'src' => '100234', 'calledstation' => '2348012345678', 'sessiontime' => 65, 'sessionbill' => 0.5]);
    for ($i = 0; $i < 10; $i++) {
        addCdr($pdo, ['id_user' => 7, 'id_prefix' => 3, 'src' => 'alice', 'calledstation' => '1212555010' . $i, 'sessiontime' => 60, 'sessionbill' => 0.01]);
    }
    addFailed($pdo, ['id_user' => 8, 'id_prefix' => 2, 'id_trunk' => 2, 'calledstation' => '2348012345679', 'terminatecauseid' => 5, 'hangupcause' => 34]);

    $reply = tgSay($app, $fake, 999, '/calls');
    $text = $reply['text'];
    check(strpos($text, '📞 <b>Recent calls</b>') === 0, 'title');
    check(strpos($text, 'Today: 11 answered · 11m · 0.60 spent · 1 failed (92% answered)') !== false, 'today line: ' . $text);
    check(strpos($text, '<b>alice</b> → 🇺🇸 USA · US Fixed') !== false, 'who and where');
    check(strpos($text, '<code>12125550109</code> · 1:00 · 0.0100') !== false, 'number, length, cost');
    check(strpos($text, '12125550109') < strpos($text, '12125550100'), 'newest first');
    check(strpos($text, '12125550100') !== false && strpos($text, '2348012345678') === false, 'one page (10 calls)');

    $older = tgTap($app, $fake, 999, findButton($reply, 'Older'));
    check(strpos($older['text'], 'Older calls') !== false, 'older page');
    check(strpos($older['text'], '<b>alice</b> (alice-office) → 🇬🇧 United Kingdom Mobile') !== false, 'SIP account and destination name');
    check(strpos($older['text'], '<code>447700900123</code> · 3:12 · 0.2100') !== false, 'older call');
    check(preg_match('/^\d{1,2} \w{3} \d\d:\d\d · <b>alice<\/b> \(alice-office\)/m', $older['text']) === 1, 'date shown for older days');
    check(strpos($older['text'], '<b>100234</b> → 🇳🇬 Nigeria') !== false, 'rest of the calls');
    check(strpos($older['text'], '12125550100') === false, 'no repeats');
    check(strpos(json_encode($older['reply_markup']), 'Older') === false, 'last page');

    // One customer, and accounts that do not exist.
    $mine = tgSay($app, $fake, 999, '/calls 100234');
    check(strpos($mine['text'], '<code>100234</code>') !== false && strpos($mine['text'], 'Today: 1 answered') !== false, 'one customer');
    check(strpos($mine['text'], '🇳🇬 Nigeria') !== false && strpos($mine['text'], 'alice') === false, 'only their calls');
    check(strpos(tgSay($app, $fake, 999, '/calls nobody')['text'], 'No account found') !== false, 'unknown account');
});

test('call records: failed calls show why, the trunk, and calls by country today', function () {
    [$app, $fake, $pdo] = cdrApp();
    addCdr($pdo, ['id_user' => 7, 'id_prefix' => 1, 'calledstation' => '447700900123', 'sessiontime' => 300, 'sessionbill' => 0.4]);
    addCdr($pdo, ['id_user' => 7, 'id_prefix' => 1, 'calledstation' => '447700900124', 'sessiontime' => 600, 'sessionbill' => 0.8]);
    addFailed($pdo, ['id_user' => 8, 'id_prefix' => 2, 'id_trunk' => 2, 'src' => '100234', 'calledstation' => '2348012345679', 'terminatecauseid' => 5, 'hangupcause' => 34]);
    addFailed($pdo, ['id_user' => 7, 'id_prefix' => 1, 'id_trunk' => 1, 'calledstation' => '447700900125', 'terminatecauseid' => 2, 'hangupcause' => 17]);
    addFailed($pdo, ['id_user' => 7, 'calledstation' => '0123', 'terminatecauseid' => 3]);

    $panel = tgSay($app, $fake, 999, '/admin');
    $reply = tgTap($app, $fake, 999, findButton($panel, 'Failed calls'));
    $text = $reply['text'];
    check(strpos($text, '❌ <b>Failed calls</b>') === 0, 'title');
    check(strpos($text, 'Today: 2 answered · 15m · 1.20 spent · 3 failed (40% answered)') !== false, 'today: ' . $text);
    check(strpos($text, '<b>100234</b> → 🇳🇬 Nigeria') !== false, 'who and where');
    check(strpos($text, '<code>2348012345679</code> · Congestion (route failed) · cause 34: no circuit available · trunk carrierB') !== false, 'why and trunk');
    check(strpos($text, 'Busy · cause 17: busy · trunk carrierA') !== false, 'busy');
    check(strpos($text, '<b>alice</b> → unknown country') !== false && strpos($text, 'No answer') !== false, 'unknown number');

    $countries = tgTap($app, $fake, 999, findButton($reply, 'By country'));
    $lines = explode("\n", $countries['text']);
    same('🌍 <b>Calls by country today</b>', $lines[0]);
    same('🇬🇧 <b>United Kingdom</b>: 2 answered · 15m · 1.20 · 1 failed (67% answered)', $lines[1], 'busiest first');
    same('🇳🇬 <b>Nigeria</b>: 0 answered · 1 failed (0% answered)', $lines[2]);
    same('❔ <b>Other</b>: 0 answered · 1 failed (0% answered)', $lines[3]);

    $answered = tgTap($app, $fake, 999, findButton($reply, 'Answered calls'));
    check(strpos($answered['text'], '📞 <b>Recent calls</b>') === 0, 'switch to answered calls');
});

test('call records: view-only admins can look, customers cannot; old databases and no database', function () {
    [$app, $fake, $pdo] = cdrApp(['viewer_chat_ids' => [777]], false);
    addCdr($pdo, ['id_user' => 7, 'calledstation' => '447700900123', 'sessiontime' => 30, 'sessionbill' => 0.05]);
    addFailed($pdo, ['id_user' => 7, 'calledstation' => '447700900124', 'terminatecauseid' => 2]);

    $viewer = tgSay($app, $fake, 777, '/calls');
    check(strpos($viewer['text'], '<b>alice</b> → 🇬🇧 United Kingdom') !== false, 'viewer sees calls, oldest database layout');
    check(strpos(tgTap($app, $fake, 777, 'adm:cdrf')['text'], 'Busy') !== false, 'viewer sees failed calls');
    check(strpos(tgSay($app, $fake, 4242, '/calls', 'customer')['text'], 'Unknown command') !== false, 'customers cannot');
    $before = count($fake->telegram);
    tgTap($app, $fake, 4242, 'adm:cdr');
    same([], array_filter(array_slice($fake->telegram, $before), static function (array $call): bool {
        return strpos((string) ($call['params']['text'] ?? ''), 'calls') !== false;
    }), 'customer buttons ignored');

    [$app, $fake] = makeApp(['panel' => ['magnus_db_dsn' => 'sqlite:/nonexistent-dir/magnus.db']]);
    check(strpos(tgSay($app, $fake, 999, '/failed')['text'], 'cannot read the MagnusBilling database') !== false, 'no database explained');
});

// ------------------------------------------------------------ panel password

test('panel password: linked customers get a new one or choose their own; SIP untouched', function () {
    [$app, $fake] = makeApp(['panel' => ['login_url' => 'https://www.carrier.test/panel/']]);
    linkChat($app, $fake, 4242, 'alice');

    $account = tgSay($app, $fake, 4242, '/myaccount', 'customer');
    $menu = tgTap($app, $fake, 4242, findButton($account, 'Panel password'));
    check(strpos($menu['text'], '🔑 <b>Panel password</b> · <code>alice</code>') === 0, 'menu');
    check(strpos($menu['text'], 'https://www.carrier.test/panel/') !== false && strpos($menu['text'], 'SIP login') !== false, 'where, and SIP unchanged');

    $reply = tgTap($app, $fake, 4242, findButton($menu, 'Make a new password'));
    $password = (string) ($fake->users[7]['password'] ?? '');
    check(preg_match('/^[A-Za-z2-9]{12}$/', $password) === 1, 'random 12-character password saved in MagnusBilling: ' . $password);
    check(strpos($reply['text'], '<code>' . $password . '</code>') !== false, 'shown to the customer');
    $alerts = array_values(array_filter(messagesTo($fake, '999'), static function (array $m): bool {
        return strpos($m['text'], 'panel password') !== false;
    }));
    same(1, count($alerts), 'admins told');
    check(strpos($alerts[0]['text'], $password) === false, 'never the password itself');
    $sipSaves = array_filter($fake->magnusCalls ?? [], static function ($c): bool {
        return ($c['module'] ?? '') === 'sip' && ($c['action'] ?? '') === 'save';
    });
    same([], $sipSaves, 'SIP account not changed');

    // Choose my own: the typed message is deleted, bad passwords are explained and can be retried.
    tgTap($app, $fake, 4242, 'pw:own');
    $type = static function (string $text, int $id) use ($app, $fake): array {
        $app->bot()->handleUpdate(['message' => ['message_id' => $id, 'chat' => ['id' => 4242, 'type' => 'private'],
            'from' => ['id' => 4242, 'username' => 'customer'], 'text' => $text]]);
        $replies = messagesTo($fake, '4242');
        return end($replies);
    };
    $bad = $type('my pass', 501);
    check(strpos($bad['text'], 'Use 6 to 30 characters') !== false, 'bad password explained');
    same($password, $fake->users[7]['password'], 'not changed');
    $type('123456', 502);
    same($password, $fake->users[7]['password'], 'too simple');
    throwsUserError(static function () use ($app): void {
        $app->adminTools()->resetPanelPassword(['id' => 7, 'username' => 'alicebob'], 'ALICEBOB', 'test');
    }, 'invalid_password');
    $ok = $type('Sunny-Day-77', 503);
    same('Sunny-Day-77', $fake->users[7]['password'], 'own password saved');
    check(strpos($ok['text'], 'saved') !== false && strpos($ok['text'], 'Sunny-Day-77') === false, 'confirmed without repeating it');
    same([501, 502, 503], array_column(telegramCalls($fake, 'deleteMessage'), 'message_id'), 'typed passwords deleted');
    check(strpos(tgSay($app, $fake, 4242, 'hello', 'customer')['text'] ?? '', 'saved') === false, 'flow finished');

    // A menu button while waiting is not taken as the password.
    tgTap($app, $fake, 4242, 'pw:own');
    tgSay($app, $fake, 4242, '👤 My account', 'customer');
    same('Sunny-Day-77', $fake->users[7]['password'], 'menu text is not a password');
});

test('panel password: only for linked chats, deep link, daily limit, MagnusBilling refusal', function () {
    [$app, $fake] = makeApp();
    $reply = tgSay($app, $fake, 5151, '/password', 'stranger');
    check(strpos($reply['text'], 'has to be linked to your account') !== false, 'not linked: explained');
    tgTap($app, $fake, 5151, 'pw:new');
    check(!isset($fake->users[7]['password']), 'nothing changed');

    linkChat($app, $fake, 4242, 'alice');
    $deep = tgSay($app, $fake, 4242, '/start pw', 'customer');
    check(strpos($deep['text'], 'Panel password') !== false, 't.me/bot?start=pw opens it');

    for ($i = 0; $i < 5; $i++) {
        tgTap($app, $fake, 4242, 'pw:new');
    }
    $fifth = $fake->users[7]['password'];
    $limited = tgTap($app, $fake, 4242, 'pw:new');
    check(strpos($limited['text'], 'several times today') !== false, 'daily limit');
    same($fifth, $fake->users[7]['password'], 'not changed after the limit');

    [$app, $fake] = makeApp();
    linkChat($app, $fake, 4242, 'alice');
    $fake->refusePassword = true;
    $failed = tgTap($app, $fake, 4242, 'pw:new');
    check(strpos($failed['text'], 'could not be changed') !== false, 'customer gets a plain message');
    $adminMessages = messagesTo($fake, '999');
    check(strpos(end($adminMessages)['text'] ?? '', 'failed') !== false, 'admins get the reason');
});

// ------------------------------------------------------------ buy rates import

/** MagnusBilling's provider tables (pkg_prefix, pkg_provider, pkg_trunk, pkg_rate_provider) in SQLite. */
function buyRatesDb(): \PDO
{
    $pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
    $pdo->exec('CREATE TABLE pkg_prefix (id INTEGER PRIMARY KEY AUTOINCREMENT, prefix TEXT NOT NULL UNIQUE, destination TEXT NOT NULL)');
    $pdo->exec("CREATE TABLE pkg_provider (id INTEGER PRIMARY KEY AUTOINCREMENT, provider_name TEXT NOT NULL UNIQUE, description TEXT, credit REAL DEFAULT 0)");
    $pdo->exec('CREATE TABLE pkg_trunk (id INTEGER PRIMARY KEY AUTOINCREMENT, id_provider INTEGER, trunkcode TEXT, host TEXT)');
    $pdo->exec('CREATE TABLE pkg_rate_provider (id INTEGER PRIMARY KEY AUTOINCREMENT, id_provider INTEGER NOT NULL, id_prefix INTEGER NOT NULL,
        buyrate REAL DEFAULT 0, buyrateinitblock INTEGER NOT NULL DEFAULT 1, buyrateincrement INTEGER NOT NULL DEFAULT 1, minimal_time_buy INTEGER NOT NULL DEFAULT 0)');
    $pdo->exec('CREATE TABLE pkg_configuration (config_key TEXT, config_value TEXT)');
    $pdo->exec("INSERT INTO pkg_configuration VALUES ('base_currency', 'USD')");
    $pdo->exec("INSERT INTO pkg_provider (id, provider_name) VALUES (1, 'Default'), (2, 'VoxBeam')");
    $pdo->exec("INSERT INTO pkg_trunk (id_provider, trunkcode, host) VALUES (2, 'vb-platinum', 'sip.voxbeam.com'), (1, 'other', 'sip.example.net')");
    $pdo->exec("INSERT INTO pkg_prefix (id, prefix, destination) VALUES (1, '44', 'United Kingdom'), (2, '93', 'Afghanistan'), (3, '999999', 'Old route')");
    $pdo->exec('INSERT INTO pkg_rate_provider (id_provider, id_prefix, buyrate, buyrateinitblock, buyrateincrement) VALUES (2, 1, 0.01, 60, 60), (2, 3, 0.5, 1, 1), (1, 1, 0.02, 1, 1)');

    return $pdo;
}

function rateFile(string $text): string
{
    $file = tempnam(sys_get_temp_dir(), 'rates');
    file_put_contents($file, $text);

    return $file;
}

test('buy rates: a Voxbeam deck becomes the provider\'s buy rates, names kept, undo from the backup', function () {
    $file = rateFile("Prefix,ISO,\"Named Route Name\",\"New Rate\",\"Connection Unit\",\"Bill Unit\",\"Existing Rate\",Status,Currency\r\n"
        . "44,GB,\"United Kingdom Fixed\",0.015000,1,1,0.0150,Unchanged,USD\r\n"
        . "9376,AF,\"Afghanistan Mobile - MTN\",0.139500,60,60,0.1395,Unchanged,USD\r\n"
        . "44800,GB,\"United Kingdom Fixed -  Free Phone\",0.000000,60,60,0,Unchanged,USD\r\n"
        . "93,AF,\"Afghanistan Fixed\",0.227300,60,1,0.2273,Unchanged,USD\r\n");
    $deck = \Gateway\BuyRates::parse($file);
    unlink($file);
    same([], $deck['errors']);
    same('USD', $deck['currency']);
    same(['prefix' => '9376', 'destination' => 'Afghanistan Mobile - MTN', 'rate' => 0.1395, 'init' => 60, 'increment' => 60, 'minimum' => 0], $deck['rows']['9376']);
    same('United Kingdom Fixed - Free Phone', $deck['rows']['44800']['destination'], 'spaces tidied');

    $pdo = buyRatesDb();
    $rates = new \Gateway\BuyRates($pdo);
    same(2, $rates->guessProvider('VOXBEAM')['id'], 'provider found from its trunk');
    same(null, $rates->guessProvider('nothing'));
    same(2, $rates->findProvider('voxbeam')['id'], 'by name, any case');
    same('USD', $rates->baseCurrency());

    $plan = $rates->plan(2, $deck['rows']);
    same([2, 3, 1, 0, 1, 0, 1], [$plan['new_prefixes'], $plan['new_rates'], $plan['changed'], $plan['cheaper'], $plan['dearer'], $plan['unchanged'], $plan['missing']], 'plan');

    $backup = tempnam(sys_get_temp_dir(), 'bk');
    same(2, $rates->export(2, $backup), 'backup of the current rates');
    $result = $rates->apply(2, $deck['rows']);
    same(['prefixes_added' => 2, 'inserted' => 3, 'updated' => 1, 'unchanged' => 0, 'removed' => 0], $result);
    $row = static function (string $prefix, int $provider = 2) use ($pdo): array {
        $stmt = $pdo->prepare('SELECT p.destination, r.buyrate, r.buyrateinitblock, r.buyrateincrement FROM pkg_rate_provider r JOIN pkg_prefix p ON p.id = r.id_prefix
            WHERE r.id_provider = ? AND p.prefix = ?');
        $stmt->execute([$provider, $prefix]);
        return $stmt->fetchAll();
    };
    same([['destination' => 'United Kingdom', 'buyrate' => 0.015, 'buyrateinitblock' => 1, 'buyrateincrement' => 1]], $row('44'), 'updated, existing name kept');
    same('Afghanistan Mobile - MTN', $row('9376')[0]['destination'], 'new prefix with the deck\'s name');
    same(0.02, (float) $row('44', 1)[0]['buyrate'], 'other provider untouched');
    same(1, count($row('999999')), 'missing prefix kept by default');
    same(4, $rates->plan(2, $deck['rows'])['unchanged'], 'second run changes nothing');

    same(1, $rates->apply(2, $deck['rows'], true)['removed'], 'remove missing');
    same([], $row('999999'));

    $undo = \Gateway\BuyRates::parse($backup);
    $rates->apply(2, $undo['rows'], true);
    unlink($backup);
    same(0.01, (float) $row('44')[0]['buyrate'], 'undo: old rate back');
    same(60, (int) $row('44')[0]['buyrateinitblock']);
    same(1, count($row('999999')), 'undo: old prefix back');
    same([], $row('9376'), 'undo: new rate gone');
});

test('buy rates: MagnusBilling column order, bad lines, repeats and currency conversion', function () {
    $file = rateFile("447;UK Mobile;0,05;30;6\n4420;London;0.01\n447;UK Mobile;0.06;30;6\n");
    $deck = \Gateway\BuyRates::parse($file, 0.5);
    unlink($file);
    same([], $deck['errors']);
    same(1, $deck['duplicates'], 'repeated prefix');
    same(['prefix' => '447', 'destination' => 'UK Mobile', 'rate' => 0.03, 'init' => 30, 'increment' => 6, 'minimum' => 0], $deck['rows']['447'], 'last one wins, multiplied');
    same(1, $deck['rows']['4420']['init'], 'blocks default to 1');

    $file = rateFile("prefix,destination,rate\n44,UK,abc\n+33,France,0.01\n49,Germany,0.02\n");
    $deck = \Gateway\BuyRates::parse($file);
    unlink($file);
    same(2, count($deck['errors']), 'bad lines reported');
    check(strpos($deck['errors'][0], 'line 2') === 0, 'with line numbers');

    $file = rateFile("Code,Price\n");
    $deck = \Gateway\BuyRates::parse($file);
    unlink($file);
    same([], $deck['rows'], 'header only');

    $file = rateFile("Country,Cost\nUK,0.1\n");
    try {
        \Gateway\BuyRates::parse($file);
        check(false, 'needs a prefix column');
    } catch (\RuntimeException $e) {
        check(strpos($e->getMessage(), 'prefix') !== false, 'explains the missing column');
    }
    unlink($file);

    $rates = new \Gateway\BuyRates(buyRatesDb());
    same('Voxbeam Gold', $rates->createProvider('Voxbeam Gold')['name'], 'create provider');
});

// ------------------------------------------------------------ referrals

/** Creates and pays a web order; returns the credited order. */
function paidOrder(\Gateway\App $app, FakeServices $fake, string $username, string $amount, string $ref = '', array $options = []): array
{
    $order = $app->payments()->createOrder(['username' => $username, 'amount' => $amount, 'ref' => $ref], 'web', $options);
    $fake->oxapayStatus($order['track_id'], 'Paid');
    [$body, $hmac] = $fake->webhook($order['track_id'], 'Paid');
    $app->payments()->handleWebhook($body, $hmac);

    return $app->payments()->getOrder((string) $order['id']);
}

function bonusRefills(FakeServices $fake): array
{
    return array_values(array_filter($fake->refills, static function (array $r): bool {
        return strpos($r['description'], 'referral #') !== false;
    }));
}

test('referrals: invited friend and inviter both get a bonus on the first top-up', function () {
    [$app, $fake] = makeApp(['referral' => ['percent' => 10, 'friend_percent' => 5, 'min_amount' => 10, 'max_bonus' => 20, 'milestone_bonus' => 0]]);
    linkChat($app, $fake, 555, 'alice');
    $code = $app->referrals()->codeFor('alice');
    same($code, $app->referrals()->codeFor('ALICE'), 'one code per customer');
    check(strpos($app->referrals()->links('alice')['web'], '/?ref=' . $code) !== false, 'web link');

    $order = paidOrder($app, $fake, '100234', '50', strtolower($code));
    same('credited', $order['status']);
    $bonuses = bonusRefills($fake);
    same(2, count($bonuses), 'two bonus refills');
    same([8, 2.5], [$bonuses[0]['id_user'], $bonuses[0]['credit']], 'friend: 5% of 50');
    same([7, 5.0], [$bonuses[1]['id_user'], $bonuses[1]['credit']], 'inviter: 10% of 50');
    $msg = messagesTo($fake, '555');
    check(strpos(end($msg)['text'], 'Referral bonus') !== false && strpos(end($msg)['text'], '+5.00') !== false, 'inviter told');
    same(['friends' => 1, 'rewarded' => 1, 'earned' => 5.0], $app->referrals()->stats('alice'));

    // Only the first top-up counts.
    paidOrder($app, $fake, '100234', '100', $code);
    same(2, count(bonusRefills($fake)), 'no second bonus');
});

test('referrals: the inviter gets 15 credit once the friend has topped up 100 in total', function () {
    [$app, $fake] = makeApp(['referral' => ['percent' => 0, 'friend_percent' => 0, 'milestone_amount' => 100, 'milestone_bonus' => 15]]);
    linkChat($app, $fake, 555, 'alice');
    $code = $app->referrals()->codeFor('alice');
    $rules = $app->referrals()->rules();
    same(1, count($rules), 'only the fixed bonus is on');
    check(strpos($rules[0], "a friend's top-ups reach") !== false && strpos($rules[0], '100 in total, you get <b>15 credit</b>') !== false, $rules[0]);

    paidOrder($app, $fake, '100234', '40', $code);
    paidOrder($app, $fake, '100234', '50');
    same([], bonusRefills($fake), '90 in total: not yet');
    paidOrder($app, $fake, '100234', '10');
    $bonuses = bonusRefills($fake);
    same(1, count($bonuses), '100 in total: bonus');
    same([7, 15.0], [$bonuses[0]['id_user'], $bonuses[0]['credit']], 'the inviter gets 15');
    check(strpos($bonuses[0]['description'], 'topped up') !== false, 'described in MagnusBilling');
    $msg = messagesTo($fake, '555');
    check(strpos(end($msg)['text'], '+15</b> credit') !== false, 'inviter told');
    same(['friends' => 1, 'rewarded' => 1, 'earned' => 15.0], $app->referrals()->stats('alice'));
    paidOrder($app, $fake, '100234', '200');
    same(1, count(bonusRefills($fake)), 'once per friend');

    // Together with the first top-up bonuses: one top-up of 100 pays all three.
    [$app, $fake] = makeApp(['referral' => ['percent' => 10, 'friend_percent' => 5, 'max_bonus' => 20]]);
    $code = $app->referrals()->codeFor('alice');
    paidOrder($app, $fake, '100234', '100', $code);
    same([5.0, 10.0, 15.0], array_column(bonusRefills($fake), 'credit'), 'friend 5%, inviter 10%, then the fixed 15');
    same(25.0, $app->referrals()->stats('alice')['earned']);
    check(count($app->referrals()->rules()) === 2, 'both rules shown');

    // Admins change it in the bot.
    tgTap($app, $fake, 999, 'adm:refset:mbonus');
    $confirm = tgSay($app, $fake, 999, '20');
    check(strpos($confirm['text'], '20 credit') !== false, 'confirm text');
    tgTap($app, $fake, 999, confirmButton($confirm));
    same(20.0, (float) $app->config['referral']['milestone_bonus']);
    tgTap($app, $fake, 999, 'adm:refset:mamount');
    $confirm = tgSay($app, $fake, 999, '250');
    tgTap($app, $fake, 999, confirmButton($confirm));
    same(250.0, (float) $app->config['referral']['milestone_amount']);
    $screen = tgTap($app, $fake, 999, 'adm:ref');
    check(strpos($screen['text'], '250 in total') !== false && strpos($screen['text'], '<b>20 credit</b>') !== false, 'settings screen');
    tgTap($app, $fake, 999, 'adm:refset:mbonus');
    tgTap($app, $fake, 999, confirmButton(tgSay($app, $fake, 999, 'off')));
    same(false, $app->referrals()->milestoneOn(), 'turned off');
});

test('referrals: abuse rules', function () {
    [$app, $fake] = makeApp(['referral' => ['min_amount' => 20, 'max_bonus' => 1, 'max_per_month' => 1]]);
    $code = $app->referrals()->codeFor('alice');

    paidOrder($app, $fake, 'alice', '50', $code);
    same(0, count(bonusRefills($fake)), 'no self-referral');

    $fake->users[30] = ['id' => 30, 'username' => 'old', 'credit' => 0, 'creationdate' => date('Y-m-d H:i:s', time() - 90 * 86400)];
    paidOrder($app, $fake, 'old', '50', $code);
    same(0, count(bonusRefills($fake)), 'old accounts do not count');

    $fake->users[31] = ['id' => 31, 'username' => 'paidbefore', 'credit' => 0];
    paidOrder($app, $fake, 'paidbefore', '50');
    paidOrder($app, $fake, 'paidbefore', '50', $code);
    same(0, count(bonusRefills($fake)), 'customers who already paid do not count');

    $fake->users[32] = ['id' => 32, 'username' => 'small', 'credit' => 0];
    paidOrder($app, $fake, 'small', '10', $code);
    same(0, count(bonusRefills($fake)), 'first top-up below the minimum: bonus waits');
    paidOrder($app, $fake, 'small', '25', $code);
    $bonuses = bonusRefills($fake);
    same([1.0, 1.0], array_column($bonuses, 'credit'), 'paid on the next big enough top-up, capped by max_bonus');

    $fake->users[33] = ['id' => 33, 'username' => 'second', 'credit' => 0];
    paidOrder($app, $fake, 'second', '50', $code);
    same(2, count(bonusRefills($fake)), 'monthly limit per inviter');
    same('rejected', $app->db()->one("SELECT status FROM oxg_referrals WHERE friend = 'second'")['status']);

    paidOrder($app, $fake, '100234', '50', 'NOSUCHCODE');
    same(null, $app->db()->one("SELECT status FROM oxg_referrals WHERE friend = '100234'"), 'unknown codes ignored');
});

test('referrals: invite links in the bot and the panel, settings', function () {
    [$app, $fake] = makeApp();
    $code = $app->referrals()->codeFor('alice');

    tgSay($app, $fake, 777, '/start r_' . $code);
    $welcome = messagesTo($fake, '777');
    check(strpos($welcome[0]['text'], 'A friend invited you') !== false, 'friend welcomed');
    tgSay($app, $fake, 777, '/topup 100234 25');
    same('pending', $app->db()->one("SELECT status FROM oxg_referrals WHERE friend = '100234'")['status'], 'payment from that chat carries the invite');

    $reply = tgSay($app, $fake, 888, '/invite');
    check(strpos($reply['text'], 'Link your Telegram') !== false, 'needs a linked account');
    linkChat($app, $fake, 555, 'alice');
    $reply = tgSay($app, $fake, 555, '/invite');
    check(strpos($reply['text'], '?ref=' . $code) !== false && strpos($reply['text'], 'start=r_' . $code) !== false, 'both links');
    check(strpos($reply['reply_markup']['inline_keyboard'][0][0]['url'], 'https://t.me/share/url?url=') === 0, 'share button');

    [$panel] = makePanel($app);
    same($code, $panel->overview()['referral']['code'], 'panel shows the link');

    $confirm = tgTap($app, $fake, 999, 'adm:reftoggle');
    tgTap($app, $fake, 999, confirmButton($confirm));
    same(false, $app->referrals()->enabled(), 'turned off from the bot');
    same(null, $panel->overview()['referral'], 'panel hides it');
    tgTap($app, $fake, 999, 'adm:refset:friend');
    $confirm = tgSay($app, $fake, 999, '7.5');
    tgTap($app, $fake, 999, confirmButton($confirm));
    same(7.5, (float) $app->config['referral']['friend_percent']);
});

// ------------------------------------------------------------ minute bundles

/**
 * App with a MagnusBilling-like Offers database shared by every MagnusDb, and a stand-in MagnusBilling that
 * activates Offers the way its UserController does (pkg_offer_use row, first period paid).
 *
 * @return array{0:\Gateway\App, 1:FakeServices, 2:\PDO}
 */
function bundleApp(): array
{
    $file = tempnam(sys_get_temp_dir(), 'mbo');
    [$app, $fake] = makeApp(['panel' => ['magnus_db_dsn' => 'sqlite:' . $file]]);
    $pdo = new \PDO('sqlite:' . $file, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
    $pdo->exec("CREATE TABLE pkg_user (id INTEGER PRIMARY KEY, username TEXT, credit REAL, active INTEGER, firstname TEXT, lastname TEXT, email TEXT,
        googleAuthenticator_enable INTEGER DEFAULT 0, google_authenticator_key TEXT DEFAULT '', id_offer INTEGER DEFAULT 0)");
    $pdo->exec("INSERT INTO pkg_user (id, username, credit, active, firstname, lastname, email) VALUES (7, 'alice', 1.5, 1, 'Alice', '', ''), (8, '100234', 0, 1, '', '', '')");
    $pdo->exec('CREATE TABLE pkg_offer (id INTEGER PRIMARY KEY, label TEXT, packagetype INTEGER, billingtype INTEGER, freetimetocall INTEGER, price REAL)');
    $pdo->exec("INSERT INTO pkg_offer VALUES (1, 'India 500', 2, 0, 30000, 9.99), (2, 'Unlimited UK', 0, 0, 0, 25), (3, 'Hidden', 2, 1, 600, 1)");
    $pdo->exec("CREATE TABLE pkg_offer_use (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user INTEGER, id_offer INTEGER, reservationdate TEXT,
        releasedate TEXT DEFAULT '0000-00-00 00:00:00', status INTEGER, month_payed INTEGER)");
    $fake->onOfferChange = static function (int $user, int $offer) use ($pdo): void {
        $pdo->prepare("UPDATE pkg_offer_use SET status = 0, releasedate = ? WHERE id_user = ? AND status = 1")->execute([date('Y-m-d H:i:s'), $user]);
        $pdo->prepare('UPDATE pkg_user SET id_offer = ? WHERE id = ?')->execute([$offer, $user]);
        if ($offer > 0) {
            $pdo->prepare('INSERT INTO pkg_offer_use (id_user, id_offer, reservationdate, status, month_payed) VALUES (?, ?, ?, 1, 1)')->execute([$user, $offer, date('Y-m-d H:i:s')]);
        }
    };
    $app->db()->kvSet('bundles:for_sale', '[1,2]');

    return [$app, $fake, $pdo];
}

function payBundle(\Gateway\App $app, FakeServices $fake, string $username, int $offer, array $options = []): array
{
    $order = $app->bundles()->order($username, $offer, 'web', $options);
    $fake->oxapayStatus($order['track_id'], 'Paid');
    [$body, $hmac] = $fake->webhook($order['track_id'], 'Paid');
    $app->payments()->handleWebhook($body, $hmac);

    return $app->payments()->getOrder((string) $order['id']);
}

test('minute bundles: catalogue from MagnusBilling Offers, only those on sale', function () {
    [$app] = bundleApp();
    $sale = $app->bundles()->forSale();
    same(['India 500', 'Unlimited UK'], array_column($sale, 'label'), 'Hidden is not on sale');
    same('500 free minutes', $sale[0]['includes']);
    same('Unlimited calls', $sale[1]['includes']);
    same('month', $sale[0]['period']);
    same('9.99', $sale[0]['amount']);
    same('$9.99', $sale[0]['price']);
    throwsUserError(function () use ($app) { $app->bundles()->order('alice', 3, 'web'); }, 'unknown_bundle');
});

test('minute bundles: buying activates the Offer, buying it again pays the next renewal', function () {
    [$app, $fake, $pdo] = bundleApp();
    linkChat($app, $fake, 555, 'alice');
    $order = payBundle($app, $fake, 'alice', 1);
    same('credited', $order['status']);
    same('bundle', $order['kind']);
    same('assign', $order['bundle_action']);
    same(1, $app->bundles()->activeOfferId(7), 'Offer active in MagnusBilling');
    same([], $fake->refills, 'no credit added for a new bundle');
    $msg = messagesTo($fake, '555');
    check(strpos(end($msg)['text'], 'Bundle active') !== false && strpos(end($msg)['text'], 'India 500') !== false, 'customer told');

    $again = payBundle($app, $fake, 'alice', 1);
    same('renew', $again['bundle_action']);
    same(1, count($fake->refills), 'price added as credit for the renewal');
    same(9.99, $fake->refills[0]['credit']);
    check(strpos($fake->refills[0]['description'], '#' . $again['id']) !== false, 'refill tied to the order');

    $switch = payBundle($app, $fake, 'alice', 2);
    same('assign', $switch['bundle_action']);
    same(2, $app->bundles()->activeOfferId(7), 'switched to the other bundle');
    same('0', (string) $pdo->query('SELECT status FROM pkg_offer_use WHERE id_offer = 1')->fetchColumn(), 'old one released');
});

test('minute bundles: a lost MagnusBilling reply is not repeated', function () {
    [$app, $fake] = bundleApp();
    $order = $app->bundles()->order('alice', 1, 'web');
    $fake->oxapayStatus($order['track_id'], 'Paid');
    // The Offer gets activated, but the reply is lost.
    $realHook = $fake->onOfferChange;
    $fake->onOfferChange = static function (int $user, int $offer) use ($realHook): void {
        $realHook($user, $offer);
        throw new RuntimeException('Request to magnus.test failed: Operation timed out');
    };
    [$body, $hmac] = $fake->webhook($order['track_id'], 'Paid');
    $app->payments()->handleWebhook($body, $hmac);
    $order = $app->payments()->getOrder((string) $order['id']);
    same('credited', $order['status'], 'late reply detected');
    same('assign', $order['bundle_action']);
    same([], $fake->refills, 'not turned into a renewal');
});

test('minute bundles: in the panel and the bot, admin chooses what is on sale', function () {
    [$app, $fake, $pdo] = bundleApp();
    $panel = new \Gateway\Panel($app, \Gateway\MagnusSession::fromArray(['logged' => true, 'id_user' => 7, 'username' => 'alice'], 'sess-abcdefghijklmnopqrstuvwxyz'),
        new \Gateway\MagnusDb($app, $pdo));
    same(['India 500', 'Unlimited UK'], array_column($panel->overview()['bundles']['for_sale'], 'label'));
    $result = $panel->buyBundle(1, '1.2.3.4');
    same('bundle', $app->payments()->getOrder($result['order'])['kind']);

    linkChat($app, $fake, 555, 'alice');
    $list = tgSay($app, $fake, 555, '/bundles');
    check(strpos($list['text'], 'India 500') !== false, 'bot lists bundles');
    same('bnd:1', $list['reply_markup']['inline_keyboard'][0][0]['callback_data']);
    $created = tgTap($app, $fake, 555, 'bnd:2');
    check(strpos($created['text'], 'Bundle: <b>📦 Unlimited UK</b>') !== false, 'payment created for the bundle');
    $reply = tgSay($app, $fake, 556, '/bundles');
    check(strpos($reply['text'], 'Link your Telegram') !== false, 'needs a linked account');

    $screen = tgTap($app, $fake, 999, 'adm:bundles');
    check(strpos($screen['text'], '⬜ <b>Hidden</b>') !== false && strpos($screen['text'], '✅ <b>India 500</b>') !== false, 'admin sees what is on sale');
    tgTap($app, $fake, 999, 'adm:bndt:3');
    same([1, 2, 3], $app->bundles()->saleIds(), 'put on sale');
    tgTap($app, $fake, 4242, 'adm:bndt:1');
    same([1, 2, 3], $app->bundles()->saleIds(), 'customers cannot change it');
});

test('telegram: unexpected errors reply politely instead of crashing', function () {
    [$app, $fake] = makeApp();
    $fake->magnusDown = true;
    $app->bot()->handleUpdate(['message' => ['chat' => ['id' => 5, 'type' => 'private'], 'text' => '/topup alice 10']]);
    $last = messagesTo($fake, '5');
    check(strpos(end($last)['text'], 'unavailable') !== false, 'friendly message');
});

test('webrtc: codecs a browser cannot use get alaw and ulaw', function () {
    same('g729,alaw,ulaw', \Gateway\AdminTools::browserCodecs('g729'));
    same('g729,gsm,alaw,ulaw', \Gateway\AdminTools::browserCodecs(' G729, gsm '));
    same(null, \Gateway\AdminTools::browserCodecs('g729,ulaw'));
    same(null, \Gateway\AdminTools::browserCodecs('opus'));
    same(null, \Gateway\AdminTools::browserCodecs('all'));
    same(null, \Gateway\AdminTools::browserCodecs(''), 'default codecs left alone');
    same(null, \Gateway\AdminTools::webrtcOn(['name' => 'x']), 'no setting before MagnusBilling 8');
    same(true, \Gateway\AdminTools::webrtcOn(['webrtc' => 'yes']));
});

test('webrtc: admin enables it from the account card, customer is told, then disables it', function () {
    [$app, $fake] = makeApp(['telegram' => ['admin_chat_ids' => [999, 1000]], 'panel' => ['login_url' => 'https://www.carrier.test/panel/']]);
    linkChat($app, $fake, 555, '100234');
    $card = tgTap($app, $fake, 999, 'adm:account:100234');
    $ask = tgTap($app, $fake, 999, findButton($card, 'Enable WebRTC'));
    check(strpos($ask['text'], 'Enable WebRTC for SIP <code>100234</code>') !== false, 'asks to confirm');
    check(strpos($ask['text'], 'their calls fail') !== false, 'warns about SIP apps');
    check(strpos($ask['text'], 'alaw and ulaw will be added') !== false, 'g729-only line gets browser codecs');
    same('no', $fake->sips[23]['webrtc'], 'nothing changed before confirming');

    $done = tgTap($app, $fake, 999, findButton($ask, 'Confirm'));
    same('yes', $fake->sips[23]['webrtc']);
    same('g729,alaw,ulaw', $fake->sips[23]['allow']);
    check(strpos($done['text'], 'WebRTC is <b>on</b>') !== false && strpos($done['text'], 'told on Telegram') !== false, 'admin reply');
    $customer = messagesTo($fake, '555');
    $notice = end($customer);
    check(strpos($notice['text'], 'Browser calling is on') !== false && strpos($notice['text'], 'Webphone') !== false, 'customer told how');
    same('https://www.carrier.test/panel/', $notice['reply_markup']['inline_keyboard'][0][0]['url'] ?? null, 'panel button');
    $other = messagesTo($fake, '1000');
    check(strpos(end($other)['text'], 'turned WebRTC on for SIP') !== false, 'other admins informed');
    same(1, count(array_filter($fake->magnusCalls, function ($c) { return $c['module'] === 'sip' && $c['action'] === 'save'; })));

    $sip = tgSay($app, $fake, 999, '/sip 100234');
    check(strpos($sip['text'], '🌐 WebRTC') !== false, '/sip shows it');
    findButton($sip, 'Disable WebRTC');
    $already = tgSay($app, $fake, 999, '/webrtc 100234 on');
    check(strpos($already['text'], 'already <b>on</b>') !== false, 'already on');

    $ask = tgSay($app, $fake, 999, '/webrtc 100234 off');
    check(strpos($ask['text'], 'Disable WebRTC') !== false && strpos($ask['text'], 'alaw and ulaw') === false, 'asks to disable');
    tgTap($app, $fake, 999, findButton($ask, 'Confirm'));
    same('no', $fake->sips[23]['webrtc']);
    same('g729,alaw,ulaw', $fake->sips[23]['allow'], 'codecs kept');
    $customer = messagesTo($fake, '555');
    check(strpos(end($customer)['text'], 'Browser calling is off') !== false, 'customer told it is off');
});

test('webrtc: panel button, several lines, old MagnusBilling, silent refusal, view-only admins', function () {
    [$app, $fake] = makeApp(['telegram' => ['viewer_chat_ids' => [888]]]);
    $fake->sips[21]['name'] = 'alice-desk'; // "alice" is then only the account, with two lines
    $panel = tgSay($app, $fake, 999, '/admin');
    $ask = tgTap($app, $fake, 999, findButton($panel, 'WebRTC'));
    check(strpos($ask['text'], 'SIP username') !== false, 'panel asks for a name');
    $list = tgSay($app, $fake, 999, 'alice');
    check(strpos($list['text'], 'alice2') !== false && strpos($list['text'], '<b>off</b>') !== false, 'both lines listed');
    $confirm = tgTap($app, $fake, 999, findButton($list, 'Enable WebRTC for alice2'));
    check(strpos($confirm['text'], 'alaw and ulaw') === false, 'line with alaw keeps its codecs');
    $done = tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    same('yes', $fake->sips[22]['webrtc']);
    same('no', $fake->sips[21]['webrtc'], 'only the chosen line');
    same('g729,alaw', $fake->sips[22]['allow']);
    check(strpos($done['text'], 'no linked Telegram') !== false, 'admin told to inform the customer');

    $several = tgSay($app, $fake, 999, '/webrtc alice on');
    check(strpos($several['text'], 'alice2') !== false && strpos($several['text'], 'Confirm') === false, 'several lines: pick one');

    $fake->ignoreWebrtc = true;
    $ask = tgSay($app, $fake, 999, '/webrtc 100234 on');
    $failed = tgTap($app, $fake, 999, findButton($ask, 'Confirm'));
    check(strpos($failed['text'], 'did not save the WebRTC setting') !== false, 'silent refusal reported');
    $fake->ignoreWebrtc = false;

    unset($fake->sips[23]['webrtc']);
    $old = tgSay($app, $fake, 999, '/webrtc 100234 on');
    check(strpos($old['text'], 'MagnusBilling 8') !== false, 'older MagnusBilling explained');
    $card = tgTap($app, $fake, 999, 'adm:account:100234');
    $labels = json_encode($card['reply_markup']['inline_keyboard']);
    check(strpos($labels, 'WebRTC') === false, 'no button without the setting');

    $view = tgTap($app, $fake, 888, 'adm:webrtc:alice-desk');
    check(strpos($view['text'] ?? '', 'Enable WebRTC') === false, 'view-only admin cannot change it');
    same('no', $fake->sips[21]['webrtc']);
    $usage = tgSay($app, $fake, 999, '/webrtc 100234 maybe');
    check(strpos($usage['text'], 'Usage') !== false, 'usage for an unknown mode');
});

/** A short silent 8 kHz PCM WAV, like MagnusBilling's "wav" recordings. */
function pcmWav(string $path, int $samples = 800): void
{
    $data = str_repeat(pack('v', 0), $samples);
    file_put_contents($path, 'RIFF' . pack('V', 36 + strlen($data)) . 'WAVE' . 'fmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16)
        . 'data' . pack('V', strlen($data)) . $data);
}

/** cdrApp() with pkg_cdr.uniqueid and a recordings folder like /var/spool/asterisk/monitor. */
function recordingApp(string $ffmpeg = '', array $telegram = []): array
{
    [$app, $fake, $pdo] = cdrApp($telegram);
    $pdo->exec('ALTER TABLE pkg_cdr ADD COLUMN uniqueid TEXT');
    $dir = sys_get_temp_dir() . '/monitor-' . bin2hex(random_bytes(4));
    mkdir($dir . '/alice', 0777, true);
    mkdir($dir . '/100234', 0777, true);
    $app->db(); // loads the bot settings over the config first
    $app->config['magnus']['recordings_dir'] = $dir;
    $app->config['magnus']['ffmpeg'] = $ffmpeg;

    return [$app, $fake, $pdo, $dir];
}

function removeTree(string $dir): void
{
    foreach ((array) glob($dir . '/*') as $path) {
        is_dir((string) $path) ? removeTree((string) $path) : @unlink((string) $path);
    }
    @rmdir($dir);
}

/** Files the bot sent to a chat (sendDocument / sendAudio). */
function uploadsTo(FakeServices $fake, string $chatId): array
{
    return array_values(array_filter($fake->telegram, function ($call) use ($chatId) {
        return in_array($call['method'], ['sendDocument', 'sendAudio'], true) && (string) $call['params']['chat_id'] === $chatId;
    }));
}

function cdrId(\PDO $pdo, string $uniqueid): int
{
    $stmt = $pdo->prepare('SELECT id FROM pkg_cdr WHERE uniqueid = ?');
    $stmt->execute([$uniqueid]);

    return (int) $stmt->fetchColumn();
}

test('recording: admin turns on recording and call records for one customer, who downloads their recordings', function () {
    [$app, $fake, $pdo, $dir] = recordingApp('', ['admin_chat_ids' => [999, 1000]]);
    linkChat($app, $fake, 555, 'alice');
    linkChat($app, $fake, 556, '100234');

    $card = tgTap($app, $fake, 999, 'adm:account:alice');
    check(strpos($card['text'], '🎙 Recording: <b>off</b>') !== false && strpos($card['text'], '📜 Call records in bot: off') !== false, 'card shows both off');
    $ask = tgTap($app, $fake, 999, findButton($card, 'Enable recording'));
    check(strpos($ask['text'], 'Record all calls of <code>alice</code>? (2 SIP lines)') !== false, 'asks to confirm: ' . $ask['text']);
    check(strpos($ask['text'], 'saved as WAV') !== false && strpos($ask['text'], 'also tap 📜 Enable CDR') !== false, 'explains format and CDR: ' . $ask['text']);
    same(0, $fake->sips[21]['record_call'], 'nothing changed before confirming');
    $done = tgTap($app, $fake, 999, findButton($ask, 'Confirm'));
    same(1, $fake->sips[21]['record_call']);
    same(1, $fake->sips[22]['record_call']);
    same(0, $fake->sips[23]['record_call'], 'other customers untouched');
    same('wav', $fake->users[7]['mix_monitor_format'], 'WAV so it plays on phones (no ffmpeg)');
    same('gsm', $fake->users[8]['mix_monitor_format']);
    check(strpos($done['text'], 'Recording is <b>on</b> for <code>alice</code> (2 SIP lines)') !== false && strpos($done['text'], 'told on Telegram') !== false, 'admin reply');
    $customer = messagesTo($fake, '555');
    check(strpos(end($customer)['text'], 'Call recording is on') !== false, 'customer told about recording');
    $other = messagesTo($fake, '1000');
    check(strpos(end($other)['text'], 'turned call recording on for <code>alice</code>') !== false, 'other admins told');
    $again = tgSay($app, $fake, 999, '/recording alice on');
    check(strpos($again['text'], 'already <b>on</b>') !== false, 'already on');

    $ask = tgSay($app, $fake, 999, '/cdr alice on');
    check(strpos($ask['text'], 'Show detailed call records to <code>alice</code>') !== false, 'CDR asks to confirm');
    check(!$app->customers()->cdrAccess('alice'), 'not before confirming');
    $done = tgTap($app, $fake, 999, findButton($ask, 'Confirm'));
    check($app->customers()->cdrAccess('alice') && !$app->customers()->cdrAccess('100234'), 'only alice');
    check(strpos($done['text'], 'Call records in the bot are <b>on</b>') !== false, 'admin reply');
    $customer = messagesTo($fake, '555');
    $notice = end($customer);
    check(strpos($notice['text'], 'Call records are on') !== false && strpos($notice['text'], 'get call recordings') !== false, 'customer told');
    same('calls', $notice['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null, 'My calls button');
    $status = tgSay($app, $fake, 999, '/recording alice');
    check(strpos($status['text'], 'saved as wav') !== false && strpos($status['text'], "customer's bot: <b>on</b>") !== false, 'status screen');
    findButton($status, 'Disable recording');
    findButton($status, 'Disable CDR');

    addCdr($pdo, ['id_user' => 7, 'id_prefix' => 1, 'src' => 'alice', 'calledstation' => '447700900123', 'sessiontime' => 125, 'sessionbill' => 0.25, 'uniqueid' => '1764000000.11']);
    addCdr($pdo, ['id_user' => 7, 'id_prefix' => 3, 'src' => 'alice2', 'calledstation' => '12125550100', 'sessiontime' => 30, 'sessionbill' => 0.01, 'uniqueid' => '1764000000.12']);
    addCdr($pdo, ['id_user' => 8, 'id_prefix' => 2, 'src' => '100234', 'calledstation' => '2348012345678', 'sessiontime' => 65, 'sessionbill' => 0.5, 'uniqueid' => '1764000000.13']);
    addFailed($pdo, ['id_user' => 7, 'id_prefix' => 1, 'id_trunk' => 1, 'calledstation' => '447700900999', 'terminatecauseid' => 2, 'hangupcause' => 17]);
    pcmWav($dir . '/alice/alice-447700900123.1764000000.11.wav');
    pcmWav($dir . '/100234/100234-2348012345678.1764000000.13.wav');

    $calls = tgTap($app, $fake, 555, 'calls');
    $text = $calls['text'];
    check(strpos($text, '📞 <b>Your calls</b> · <code>alice</code>') === 0, 'detailed view: ' . $text);
    check(strpos($text, 'Today: 2 calls') !== false, 'today line');
    check(strpos($text, '<code>447700900123</code> · 2:05 · 0.2500 · 🎙1') !== false, 'recorded call marked');
    check(strpos($text, '12125550100') !== false && strpos($text, '· line alice2') !== false, 'other line shown');
    check(strpos($text, '2348012345678') === false, 'no other customer calls');
    check(strpos($text, 'trunk') === false && strpos($text, 'carrierA') === false, 'no trunk names for customers');
    same('mr:' . cdrId($pdo, '1764000000.11'), findButton($calls, '🎙 1'));

    tgTap($app, $fake, 555, findButton($calls, '🎙 1'));
    $sent = uploadsTo($fake, '555');
    same(1, count($sent), 'one file sent');
    same('sendDocument', $sent[0]['method'], 'WAV sent as a file without ffmpeg');
    check(preg_match('/^call-447700900123-\d{8}-\d{4}\.wav$/', $sent[0]['params']['document']['name']) === 1, 'file name: ' . $sent[0]['params']['document']['name']);
    same('RIFF', $sent[0]['params']['document']['head']);
    check(strpos($sent[0]['params']['caption'], '<code>447700900123</code>') !== false && strpos($sent[0]['params']['caption'], 'VLC') === false, 'caption');

    $forged = tgTap($app, $fake, 555, 'mr:' . cdrId($pdo, '1764000000.13'));
    check(strpos($forged['text'], 'not found on your account') !== false, 'cannot download another customer recording');
    $none = tgTap($app, $fake, 555, 'mr:' . cdrId($pdo, '1764000000.12'));
    check(strpos($none['text'], 'no recording of this call') !== false, 'call without recording');
    same(1, count(uploadsTo($fake, '555')), 'nothing more sent');

    $failed = tgTap($app, $fake, 555, findButton($calls, 'Failed calls'));
    check(strpos($failed['text'], '❌ <b>Calls that did not connect</b>') === 0 && strpos($failed['text'], 'Busy') !== false, 'failed calls with reason');
    check(strpos($failed['text'], 'trunk') === false, 'no trunk for customers');

    $other = tgTap($app, $fake, 556, 'calls');
    check(strpos($other['text'], 'Latest calls') !== false || strpos($other['text'], 'No calls yet') !== false, 'customers without CDR keep the short list');
    $refused = tgTap($app, $fake, 556, 'mr:' . cdrId($pdo, '1764000000.13'));
    check(strpos($refused['text'], 'not available on your account') !== false, 'no downloads without CDR');

    $admin = tgSay($app, $fake, 999, '/calls alice');
    check(strpos($admin['text'], '0.2500 · 🎙1') !== false, 'admin list marks recordings');
    tgTap($app, $fake, 999, findButton($admin, '🎙 1'));
    same(1, count(uploadsTo($fake, '999')), 'admin gets the recording');

    $ask = tgTap($app, $fake, 999, 'adm:rec:alice');
    check(strpos($ask['text'], 'Stop recording the calls of <code>alice</code>') !== false, 'asks to stop');
    tgTap($app, $fake, 999, findButton($ask, 'Confirm'));
    same(0, $fake->sips[21]['record_call']);
    same(0, $fake->sips[22]['record_call']);
    $customer = messagesTo($fake, '555');
    check(strpos(end($customer)['text'], 'Call recording is off') !== false, 'customer told it is off');
    $ask = tgTap($app, $fake, 999, 'adm:ucdr:alice');
    tgTap($app, $fake, 999, findButton($ask, 'Confirm'));
    check(!$app->customers()->cdrAccess('alice'), 'CDR off');
    $short = tgTap($app, $fake, 555, 'calls');
    check(strpos($short['text'], 'Your calls') === false, 'back to the short list');
    removeTree($dir);
});

test('recording: MP3 with ffmpeg, GSM without, view-only admins, download limit, no SIP lines', function () {
    $ffmpeg = is_executable('/usr/bin/ffmpeg') ? '/usr/bin/ffmpeg' : '';
    [$app, $fake, $pdo, $dir] = recordingApp($ffmpeg, ['viewer_chat_ids' => [888]]);
    linkChat($app, $fake, 555, 'alice');
    $app->customers()->setCdrAccess('alice', true, 'test');
    addCdr($pdo, ['id_user' => 7, 'id_prefix' => 1, 'src' => 'alice', 'calledstation' => '447700900123', 'sessiontime' => 2, 'sessionbill' => 0.01, 'uniqueid' => '1764000000.21']);
    $gsm = $dir . '/alice/alice-447700900123.1764000000.21.gsm';
    if ($ffmpeg !== '') {
        exec(escapeshellarg($ffmpeg) . ' -nostdin -loglevel error -f lavfi -i sine=frequency=440:duration=2 -ar 8000 -ac 1 -c:a libgsm -f gsm ' . escapeshellarg($gsm), $out, $code);
        check($code === 0 && filesize($gsm) > 0, 'test GSM recording made');
        tgTap($app, $fake, 555, 'mr:' . cdrId($pdo, '1764000000.21'));
        $sent = uploadsTo($fake, '555');
        same('sendAudio', end($sent)['method'], 'MP3 that plays in Telegram');
        $audio = end($sent)['params']['audio'];
        check(substr($audio['name'], -4) === '.mp3' && $audio['size'] > 0, 'mp3 file');
        check(strpos($audio['head'], 'ID3') === 0 || ord($audio['head'][0]) === 0xFF, 'MP3 data');
        check(!file_exists($audio['file']), 'temporary MP3 deleted');
        check(file_exists($gsm), 'recording itself kept');
    } else {
        file_put_contents($gsm, str_repeat("\xD8", 330));
    }

    $app->config['magnus']['ffmpeg'] = '';
    tgTap($app, $fake, 555, 'mr:' . cdrId($pdo, '1764000000.21'));
    $sent = uploadsTo($fake, '555');
    $last = end($sent);
    same('sendDocument', $last['method'], 'GSM sent as a file');
    check(substr($last['params']['document']['name'], -4) === '.gsm' && strpos($last['params']['caption'], 'VLC') !== false, 'says how to play it');

    $view = tgSay($app, $fake, 888, '/calls alice', 'viewer');
    check(strpos($view['text'], '🎙1') !== false, 'view-only admins see the mark');
    check(strpos(json_encode($view['reply_markup'] ?? []), 'recdl') === false, 'but get no download button');
    $refused = tgTap($app, $fake, 888, 'adm:recdl:' . cdrId($pdo, '1764000000.21'));
    check(strpos($refused['text'], 'view-only') !== false, 'forged button refused');
    same([], uploadsTo($fake, '888'));
    $refused = tgTap($app, $fake, 888, 'adm:rec:alice');
    check(strpos($refused['text'], 'view-only') !== false, 'view-only admins cannot switch recording');

    $count = count(uploadsTo($fake, '555'));
    for ($i = $count; $i < 30; $i++) {
        tgTap($app, $fake, 555, 'mr:' . cdrId($pdo, '1764000000.21'));
    }
    same(30, count(uploadsTo($fake, '555')));
    $limited = tgTap($app, $fake, 555, 'mr:' . cdrId($pdo, '1764000000.21'));
    check(strpos($limited['text'], 'many recordings in the last hour') !== false, 'hourly limit');
    same(30, count(uploadsTo($fake, '555')));

    foreach ($fake->sips as $id => $sip) {
        if ((int) $sip['id_user'] === 8) {
            unset($fake->sips[$id]);
        }
    }
    $none = tgSay($app, $fake, 999, '/recording 100234 on');
    check(strpos($none['text'], 'has no SIP lines') !== false, 'no SIP lines');
    $usage = tgSay($app, $fake, 999, '/cdr alice maybe');
    check(strpos($usage['text'], 'Usage') !== false, 'usage for an unknown mode');
    removeTree($dir);
});

test('recordings: files are matched by the call id only, in the customer folder only', function () {
    [$app, , , $dir] = recordingApp();
    pcmWav($dir . '/alice/alice-4477.1764000000.123.wav');
    file_put_contents($dir . '/alice/alice-4477.1764000000.12.gsm', 'x');
    $rec = $app->recordings();
    same(['1764000000.12' => $dir . '/alice/alice-4477.1764000000.12.gsm'], $rec->find('alice', ['1764000000.12']), 'no partial id match');
    same([], $rec->find('../alice', ['1764000000.12']), 'unsafe folder name');
    same([], $rec->find('alice', ['*', '1764000000.1*']), 'no patterns');
    same([], $rec->find('100234', ['1764000000.12']), 'other customer folder');
    check(\Gateway\Recordings::isPlainWav($dir . '/alice/alice-4477.1764000000.123.wav'), 'PCM WAV plays on phones');
    check(!\Gateway\Recordings::isPlainWav($dir . '/alice/alice-4477.1764000000.12.gsm'), 'GSM does not');
    removeTree($dir);
});

// ------------------------------------------------- panel: support, admin tools

/**
 * A MagnusBilling-like database with customers of every status, calls, failed calls and a live call.
 * The fake MagnusBilling API writes its changes into it, like the real one.
 *
 * @return array{0:\Gateway\App, 1:FakeServices, 2:\PDO}
 */
function adminApp(): array
{
    [$app, $fake] = makeApp();
    $pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
    $pdo->exec("CREATE TABLE pkg_group_user (id INTEGER PRIMARY KEY, name TEXT, id_user_type INTEGER)");
    $pdo->exec("INSERT INTO pkg_group_user VALUES (1, 'Administrator', 1), (3, 'Client', 3)");
    $pdo->exec("CREATE TABLE pkg_user (id INTEGER PRIMARY KEY, id_group INTEGER, username TEXT, credit REAL, active INTEGER, firstname TEXT DEFAULT '',
        lastname TEXT DEFAULT '', email TEXT DEFAULT '', phone TEXT DEFAULT '', creationdate TEXT, lastuse TEXT DEFAULT '0000-00-00 00:00:00',
        googleAuthenticator_enable INTEGER DEFAULT 0, google_authenticator_key TEXT DEFAULT '')");
    $old = date('Y-m-d H:i:s', strtotime('-40 days'));
    $insert = $pdo->prepare('INSERT INTO pkg_user (id, id_group, username, credit, active, firstname, lastname, email, phone, creationdate) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $users = [
        [1, 1, 'root', 0, 1, 'Admin', '', '', '', $old],
        [7, 3, 'alice', 12.5, 1, 'Alice', 'Doe', 'alice@example.test', '+15550001', $old],
        [8, 3, '100234', 0.5, 1, '', '', '', '', $old],
        [9, 3, 'bob', 3, 0, 'Bob', 'Stone', 'bob@example.test', '', $old],
        [30, 3, 'newbie', 0, 2, 'New', 'Person', 'new@example.test', '', date('Y-m-d H:i:s')],
        [31, 3, 'carol', 50, 1, 'Carol', 'King', 'carol@example.test', '', $old],
    ];
    $fake->users = [];
    foreach ($users as $u) {
        $insert->execute($u);
        $fake->users[$u[0]] = ['id' => $u[0], 'username' => $u[2], 'credit' => $u[3], 'active' => $u[4], 'firstname' => $u[5], 'lastname' => $u[6], 'mix_monitor_format' => 'gsm'];
    }
    $pdo->exec('CREATE TABLE pkg_cdr (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user INTEGER, id_prefix INTEGER, id_trunk INTEGER, src TEXT, uniqueid TEXT,
        starttime TEXT, sessiontime INTEGER, calledstation TEXT, sessionbill REAL, buycost REAL, terminatecauseid INTEGER DEFAULT 1)');
    $pdo->exec('CREATE TABLE pkg_cdr_failed (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user INTEGER, id_prefix INTEGER, id_trunk INTEGER, src TEXT,
        starttime TEXT, calledstation TEXT, terminatecauseid INTEGER, hangupcause INTEGER)');
    $pdo->exec('CREATE TABLE pkg_prefix (id INTEGER PRIMARY KEY, prefix TEXT, destination TEXT)');
    $pdo->exec("INSERT INTO pkg_prefix VALUES (1, '447', 'United Kingdom Mobile'), (2, '234', 'Nigeria')");
    $pdo->exec('CREATE TABLE pkg_trunk (id INTEGER PRIMARY KEY, trunkcode TEXT)');
    $pdo->exec("INSERT INTO pkg_trunk VALUES (1, 'carrierA')");
    $pdo->exec('CREATE TABLE pkg_call_online (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user INTEGER)');
    $pdo->exec('INSERT INTO pkg_call_online (id_user) VALUES (7)');
    $today = date('Y-m-d');
    $cdr = $pdo->prepare('INSERT INTO pkg_cdr (id_user, id_prefix, id_trunk, src, uniqueid, starttime, sessiontime, calledstation, sessionbill, buycost) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $cdr->execute([31, 1, 1, 'carol', '1764000000.9', date('Y-m-d H:i:s', strtotime('-10 days')), 600, '447700900555', 2.0, 1.0]);
    $cdr->execute([7, 1, 1, 'alice-office', '1764000000.1', $today . ' 00:00:20', 120, '447700900123', 0.25, 0.10]);
    $cdr->execute([8, 2, 1, '100234', '1764000000.2', $today . ' 00:00:30', 300, '2348031234567', 1.20, 0.80]);
    $cdr->execute([7, 1, 1, 'alice-office', '1764000000.3', $today . ' 00:00:40', 60, '447700900124', 0.15, 0.05]);
    $pdo->prepare('INSERT INTO pkg_cdr_failed (id_user, id_prefix, id_trunk, src, starttime, calledstation, terminatecauseid, hangupcause) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([7, 1, 1, 'alice-office', $today . ' 00:00:50', '447700900999', 2, 17]);
    $fake->mirror = $pdo;

    return [$app, $fake, $pdo];
}

/** A panel login: a customer, or an admin with the given MagnusBilling group permissions. */
function panelFor(\Gateway\App $app, \PDO $pdo, int $id, string $username, bool $admin = false, array $actions = []): \Gateway\Panel
{
    $session = ['logged' => true, 'id_user' => $id, 'username' => $username, ($admin ? 'isAdmin' : 'isClient') => true];
    if ($actions !== []) {
        $session['action'] = $actions;
    }

    return new \Gateway\Panel($app, \Gateway\MagnusSession::fromArray($session, 'sess-' . $id . '-abcdefghijklmnopqrstuvwxyz'), new \Gateway\MagnusDb($app, $pdo));
}

test('panel support: one conversation in the panel and Telegram, answered from either side', function () {
    [$app, $fake, $pdo] = adminApp();
    linkChat($app, $fake, 555, 'alice');
    $alice = panelFor($app, $pdo, 7, 'alice');
    $root = panelFor($app, $pdo, 1, 'root', true);
    throwsUserError(function () use ($alice) { $alice->admin(); }, 'forbidden');

    // The customer writes in the panel: saved, and the admins get it in Telegram with a Reply button.
    $sent = $alice->supportSend("  Hello,\r\nmy calls to the UK fail  ");
    same("Hello,\nmy calls to the UK fail", $sent['text']);
    same('customer', $sent['from']);
    $toAdmin = messagesTo($fake, '999');
    $toAdmin = end($toAdmin);
    check(strpos($toAdmin['text'], 'Support message</b> from the panel · account <code>alice</code>') !== false, 'admins told');
    same('adm:replyu:alice', $toAdmin['reply_markup']['inline_keyboard'][0][0]['callback_data']);
    throwsUserError(function () use ($alice) { $alice->supportSend('   '); }, 'invalid_message');
    throwsUserError(function () use ($alice) { $alice->supportSend(str_repeat('x', 3001)); }, 'invalid_message');

    // Admin inbox: waiting, then read when opened.
    $inbox = $root->admin()->inbox(true, '');
    same(1, $inbox['waiting']);
    same(['alice'], array_column($inbox['threads'], 'thread'));
    same(1, $inbox['threads'][0]['unread']);
    $conv = $root->admin()->conversation('alice', '');
    same('alice', $conv['customer']['username']);
    same(1, $conv['telegram'], 'linked chat');
    same(0, $root->admin()->inbox(true, '')['waiting'], 'read when opened');
    same(1, count($root->admin()->inbox(false, '')['threads']), 'still under All');

    // Answer from the panel: the customer sees it in the panel and in Telegram.
    $reply = $root->admin()->reply('alice', 'Fixed, please try again');
    same(1, $reply['telegram']);
    $toCustomer = messagesTo($fake, '555');
    $toCustomer = end($toCustomer);
    same("💬 <b>Support</b>\n\nFixed, please try again", $toCustomer['text']);
    same('sup', $toCustomer['reply_markup']['inline_keyboard'][0][0]['callback_data'], 'customer can answer in Telegram');
    same(1, $alice->overview()['support_unread']);
    $thread = $alice->support();
    same(['customer', 'support'], array_column($thread['messages'], 'from'));
    same('root', $thread['messages'][1]['author']);
    same(0, $alice->overview()['support_unread'], 'read once opened');
    same(true, $root->admin()->conversation('alice', '')['messages'][0]['read'], 'the customer\'s message counts as answered');

    // Answer from Telegram (Reply button on the panel message).
    tgTap($app, $fake, 999, 'adm:replyu:alice');
    $done = tgSay($app, $fake, 999, 'Second answer from Telegram');
    same('✅ Reply sent (panel and Telegram).', $done['text']);
    $last = messagesTo($fake, '555');
    same("💬 <b>Support</b>\n\nSecond answer from Telegram", end($last)['text']);

    // The customer writes in Telegram: it joins the same conversation.
    tgSay($app, $fake, 555, '/support', 'cust555');
    tgSay($app, $fake, 555, 'Works now, thanks', 'cust555');
    $messages = $alice->support()['messages'];
    same(4, count($messages));
    same(['customer', 'telegram', 'Works now, thanks'], [$messages[3]['from'], $messages[3]['via'], $messages[3]['text']]);
    same(1, $root->admin()->inbox(true, '')['waiting'], 'waiting again');

    // A Telegram chat without an account gets its own conversation.
    tgSay($app, $fake, 777, '/support', 'stranger');
    tgSay($app, $fake, 777, 'How do I sign up?', 'stranger');
    $threads = $root->admin()->inbox(true, '')['threads'];
    same(['tg:777', 'alice'], array_column($threads, 'thread'));
    same('@stranger', $threads[0]['name']);
    tgTap($app, $fake, 999, 'adm:reply:777');
    tgSay($app, $fake, 999, 'Open our website and press Sign up.');
    $toStranger = messagesTo($fake, '777');
    same("💬 <b>Support</b>\n\nOpen our website and press Sign up.", end($toStranger)['text']);
    $conv = $root->admin()->conversation('tg:777', '');
    same(null, $conv['customer']);
    same(['customer', 'support'], array_column($conv['messages'], 'from'));
    $reply = $root->admin()->reply('tg:777', 'Anything else?');
    same(1, $reply['telegram']);
    same(['tg:777'], array_column($root->admin()->inbox(false, '777')['threads'], 'thread'), 'search');

    // Bad thread names and unknown customers are refused.
    throwsUserError(function () use ($root) { $root->admin()->conversation("alice' OR 1=1", ''); }, 'bad_request');
    throwsUserError(function () use ($root) { $root->admin()->reply('nobody', 'hi'); }, 'not_found');

    // Older messages page by page.
    $support = $app->support();
    for ($i = 0; $i < 45; $i++) {
        $support->add('carol', $i % 2 ? 'out' : 'in', 'message ' . $i, 'panel', 'x');
    }
    $page = $root->admin()->conversation('carol', '');
    same(\Gateway\Support::PAGE, count($page['messages']));
    same(true, $page['more']);
    same('message 44', end($page['messages'])['text'], 'newest last');
    $older = $root->admin()->conversation('carol', $page['messages'][0]['id']);
    same(['message 0', 'message 4'], [$older['messages'][0]['text'], end($older['messages'])['text']]);
    same(false, $older['more']);
});

test('panel messages: announcements, low-balance messages and Telegram sends in the background', function () {
    [$app, $fake, $pdo] = adminApp();
    linkChat($app, $fake, 555, 'alice');
    linkChat($app, $fake, 556, '100234');
    tgSay($app, $fake, 600, '/start', 'visitor'); // used the bot, no account
    $root = panelFor($app, $pdo, 1, 'root', true);
    $alice = panelFor($app, $pdo, 7, 'alice');

    $aud = $root->admin()->audiences();
    same(['panel' => 3, 'telegram' => 2], $aud['all'], 'active customers, linked chats');
    same(['panel' => 1, 'telegram' => 1, 'threshold' => 2.0], $aud['low']);
    check($aud['bot']['telegram'] >= 3, 'everyone who used the bot');

    // All customers: an announcement in the panel and a Telegram message.
    $result = $root->admin()->send('all', '', "Maintenance tonight\n02:00-03:00 UTC", true, true, 3);
    same(true, $result['notice']);
    same(3, $result['panel']);
    same(['total' => 2, 'sent' => 2, 'failed' => 0, 'waiting' => 0, 'done' => true], $result['progress']);
    $tg = messagesTo($fake, '555');
    same("📣 <b>Test Carrier</b>\n\nMaintenance tonight\n02:00-03:00 UTC", end($tg)['text']);
    $notices = $alice->overview()['notices'];
    same(1, count($notices));
    same("Maintenance tonight\n02:00-03:00 UTC", $notices[0]['text']);
    check($notices[0]['expires'] > time() + 2 * 86400 && $notices[0]['expires'] <= time() + 3 * 86400, '3 days');
    $alice->closeNotices($notices[0]['id']);
    same([], $alice->overview()['notices'], 'closed by the customer');
    same(1, count(panelFor($app, $pdo, 31, 'carol')->overview()['notices']), 'others still see it');
    $root->admin()->removeNotice($notices[0]['id']);
    same([], panelFor($app, $pdo, 31, 'carol')->overview()['notices'], 'removed');
    throwsUserError(function () use ($root, $notices) { $root->admin()->removeNotice($notices[0]['id']); }, 'not_found');
    throwsUserError(function () use ($root) { $root->admin()->send('all', '', 'x', false, false, 3); }, 'bad_request');

    // Low balance: a message in each one's conversation and Telegram; the inbox is not filled with them.
    $result = $root->admin()->send('low', '', 'Your balance is low. Top up to keep calling.', true, true, 7);
    same(1, $result['panel']);
    same(1, $result['telegram']);
    $low = panelFor($app, $pdo, 8, '100234');
    same(1, $low->overview()['support_unread']);
    same('broadcast', $low->support()['messages'][0]['via']);
    same([], $root->admin()->inbox(false, '')['threads'], 'no conversation started');
    same(0, $alice->overview()['support_unread'], 'not alice (12.50)');

    // One customer.
    $result = $root->admin()->send('user', 'ALICE', 'Your new rates are live.', true, true, 7);
    same(['panel' => 1, 'telegram' => 1], ['panel' => $result['panel'], 'telegram' => $result['telegram']]);
    same('Your new rates are live.', $alice->support()['messages'][0]['text']);
    throwsUserError(function () use ($root) { $root->admin()->send('user', 'ghost', 'hi', true, true, 7); }, 'not_found');
    throwsUserError(function () use ($root) { $root->admin()->send('everyone', '', 'hi', true, true, 7); }, 'bad_request');

    // Everyone who used the bot, with a chat that blocked it.
    $fake->blockedChats[] = '600';
    $result = $root->admin()->send('bot', '', 'Hello from the panel', false, true, 7);
    check($result['progress']['done'] && $result['progress']['failed'] === 1, 'blocked chat counted as failed');
    same(1, (int) $app->db()->one('SELECT blocked FROM ' . $app->db()->table('tg_users') . " WHERE chat_id = '600'")['blocked'], 'marked blocked');
    $recent = $root->admin()->audiences()['recent'];
    check(strpos($recent[0]['label'], 'Everyone who used the bot: Hello from the panel') === 0, 'listed');
});

test('panel messages: big Telegram sends go out a few at a time, never twice', function () {
    [$app, $fake] = makeApp();
    $outbox = $app->outbox();
    $chats = array_map('strval', range(1001, 1040));
    $batch = $outbox->queue(array_merge($chats, ['1001', 'junk']), '📣 <b>Hi</b>', [], 'test', 'root');
    same(40, $outbox->progress($batch)['total'], 'duplicates and junk dropped');
    same(15, $outbox->run(15, 10.0, $batch));
    same(['total' => 40, 'sent' => 15, 'failed' => 0, 'waiting' => 25, 'done' => false], $outbox->progress($batch));
    // The cron job finishes it.
    $out = implode("\n", $app->cron()->run());
    check(strpos($out, 'outbox: 25 queued Telegram messages sent') !== false, $out);
    same(true, $outbox->progress($batch)['done']);
    same(0, $outbox->run(50, 5.0), 'nothing left');
    $sends = array_count_values(array_filter(array_map(static function (array $p): string { return (string) $p['chat_id']; }, telegramCalls($fake, 'sendMessage')),
        static function (string $chat) use ($chats): bool { return in_array($chat, $chats, true); })); // the cron job also writes to the admins
    same(40, count($sends));
    same([1], array_values(array_unique($sends)), 'each chat once');
    same(1, $outbox->prune(-1), 'old batches pruned');
});

test('panel admin: dashboard, customer list, activate/block, credit and permissions', function () {
    [$app, $fake, $pdo] = adminApp();
    linkChat($app, $fake, 555, 'alice');
    $root = panelFor($app, $pdo, 1, 'root', true);
    $admin = $root->admin();

    $d = $admin->dashboard();
    $u = $d['users'];
    same([5, 3, 1, 1], [$u['total'], $u['active'], $u['pending'], $u['blocked']], 'customers by status (admins not counted)');
    same([1, 1, 1, 1, 2], [$u['new_today'], $u['new_week'], $u['low'], $u['linked'], $u['callers_week']]);
    same(66.0, $u['balance']);
    same(['newbie'], array_column($d['pending'], 'username'));
    $today = $d['calls']['periods']['today'];
    same([3, 480, 1.6, 1], [$today['answered'], $today['seconds'], $today['cost'], $today['failed']]);
    same(0.65, $today['profit']);
    same([4, 3.6], [$d['calls']['periods']['month']['answered'], $d['calls']['periods']['month']['cost']]);
    same(1, $d['calls']['live']);
    same(['100234', 'alice'], array_column($d['calls']['top'], 'username'), 'biggest spender first');
    same(14, count($d['calls']['daily']));
    same(1.6, end($d['calls']['daily'])['cost']);
    check($d['calls']['countries'][0]['name'] === 'United Kingdom', 'countries');
    same(['block' => true, 'credit' => true, 'users' => true, 'calls' => true, 'activity' => true, 'sip' => true], $d['can']);

    // Customer list with filters, search and status.
    $all = $admin->customersList('all', '', 0);
    same(5, $all['total']);
    same(['carol', 'newbie', 'bob', '100234', 'alice'], array_column($all['customers'], 'username'), 'newest first');
    same(['pending'], array_column($admin->customersList('pending', '', 0)['customers'], 'status'));
    same(['bob'], array_column($admin->customersList('blocked', '', 0)['customers'], 'username'));
    same(['100234'], array_column($admin->customersList('low', '', 0)['customers'], 'username'));
    same(['alice'], array_column($admin->customersList('linked', '', 0)['customers'], 'username'));
    same(['newbie'], array_column($admin->customersList('new', '', 0)['customers'], 'username'));
    same(['carol'], array_column($admin->customersList('all', 'KING', 0)['customers'], 'username'), 'search by name');
    same(['alice'], array_column($admin->customersList('all', '5550001', 0)['customers'], 'username'), 'search by phone');
    same([], $admin->customersList('all', '%', 0)['customers'], 'LIKE wildcards are plain text');
    $alice = $admin->customersList('all', 'alice@', 0)['customers'][0];
    same(['id' => 7, 'status' => 'active', 'credit' => 12.5, 'telegram' => 1, 'last_call' => ''],
        ['id' => $alice['id'], 'status' => $alice['status'], 'credit' => $alice['credit'], 'telegram' => $alice['telegram'], 'last_call' => $alice['last_call']]);

    // Activate the pending sign-up, block and unblock.
    same('active', $admin->setStatus(30, 'active')['status']);
    same(1, $fake->users[30]['active'], 'through the MagnusBilling API');
    same('blocked', $admin->setStatus(7, 'blocked')['status']);
    same('active', $admin->setStatus(7, 'active')['status']);
    throwsUserError(function () use ($admin) { $admin->setStatus(1, 'blocked'); }, 'not_found'); // admins are not customers
    throwsUserError(function () use ($admin) { $admin->setStatus(7, 'deleted'); }, 'bad_request');
    $fake->failMagnusUpdate = true;
    throwsUserError(function () use ($admin) { $admin->setStatus(31, 'blocked'); }, 'billing_error');
    $fake->failMagnusUpdate = false;

    // Credit through a MagnusBilling refill.
    $r = $admin->credit(7, '10', 'Welcome bonus');
    same(22.5, $r['customer']['credit']);
    check(strpos(end($fake->refills)['description'], 'Panel admin root: Welcome bonus #adm-') === 0, 'refill note');
    same(17.5, $admin->credit(7, '-5', '')['customer']['credit']);
    throwsUserError(function () use ($admin) { $admin->credit(7, 'abc', ''); }, 'invalid_amount');

    // The admin's MagnusBilling group decides what they may change.
    $viewer = panelFor($app, $pdo, 1, 'root', true, ['user' => 'r', 'refill' => 'r', 'call' => 'r'])->admin();
    same(['block' => false, 'credit' => false, 'users' => true, 'calls' => true, 'activity' => false, 'sip' => false], $viewer->dashboard()['can']);
    throwsUserError(function () use ($viewer) { $viewer->setStatus(7, 'blocked'); }, 'forbidden');
    throwsUserError(function () use ($viewer) { $viewer->credit(7, '5', ''); }, 'forbidden');
    same(5, $viewer->customersList('all', '', 0)['total'], 'but may look');
    $full = panelFor($app, $pdo, 1, 'root', true, ['user' => 'crud', 'refill' => 'cr'])->admin();
    same(['block' => true, 'credit' => true, 'users' => true, 'calls' => false, 'activity' => false, 'sip' => false], $full->permissions());
    // Reading needs read rights too: calls need "read" on CDR, the customer list "read" on Users.
    throwsUserError(function () use ($full) { $full->calls(false, '', 0, ''); }, 'forbidden');
    throwsUserError(function () use ($full) { $full->activity('', 0); }, 'forbidden');
    same(null, $full->dashboard()['calls'], 'no call figures without CDR rights');
    $billing = panelFor($app, $pdo, 1, 'root', true, ['refill' => 'cr', 'call' => 'r'])->admin();
    throwsUserError(function () use ($billing) { $billing->customersList('all', '', 0); }, 'forbidden');
    throwsUserError(function () use ($billing) { $billing->customerCard(7); }, 'forbidden');
});

test('panel calls: customers see their own calls, admins everyone\'s, with filters and totals', function () {
    [$app, $fake, $pdo] = adminApp();
    $alice = panelFor($app, $pdo, 7, 'alice');
    check(!$alice->callsAllowed(), 'hidden until an admin turns call records on');
    throwsUserError(function () use ($alice) { $alice->calls(false, 0, ''); }, 'not_allowed');
    throwsUserError(function () use ($alice) { $alice->calls(true, 0, ''); }, 'not_allowed');
    throwsUserError(function () use ($alice) { $alice->callStats(); }, 'not_allowed');
    same(false, $alice->overview()['cdr']);
    same(null, $alice->recording(2), 'no recordings without call records');
    $app->customers()->setCdrAccess('alice', true, 'test');
    check($alice->callsAllowed(), 'on after the admin switch');
    $page = $alice->calls(false, 0, '');
    same(['447700900124', '447700900123'], array_column($page['calls'], 'number'), 'own calls, newest first');
    same(true, $page['detail']);
    check(!array_key_exists('trunk', $page['calls'][0]) && !array_key_exists('username', $page['calls'][0]), 'no trunk or account names');
    same('United Kingdom', $page['calls'][0]['country']['name']);
    same(['447700900123'], array_column($alice->calls(false, 0, '+44 7700 900123')['calls'], 'number'), 'search by number');
    $failed = $alice->calls(true, 0, '');
    check(strpos($failed['calls'][0]['status'], 'Busy · cause 17: busy') === 0, 'failure reason');
    $stats = $alice->callStats();
    same([2, 180, 0.4, 1], [$stats['periods']['today']['answered'], $stats['periods']['today']['seconds'], $stats['periods']['today']['cost'], $stats['periods']['today']['failed']]);
    same(null, $stats['periods']['today']['profit'], 'no buy prices for customers');
    same(1, $stats['live']);
    same(2, count($stats['recent']));

    $admin = panelFor($app, $pdo, 1, 'root', true)->admin();
    $all = $admin->calls(false, '', 0, '');
    same(['alice', '100234', 'alice', 'carol'], array_column($all['calls'], 'username'));
    same('carrierA', $all['calls'][0]['trunk']);
    same(0.65, $all['periods']['today']['profit']);
    same(1, $all['live']);
    $one = $admin->calls(false, 'alice', 0, '');
    same(2, count($one['calls']));
    same(2, $one['periods']['today']['answered']);
    same(false, $admin->calls(false, 'ghost', 0, '')['found']);
    $more = $admin->calls(false, '', $all['calls'][1]['id'], '');
    same(['alice', 'carol'], array_column($more['calls'], 'username'), 'next page');
    check(!isset($more['periods']), 'totals only on the first page');
    same(1, count($admin->calls(true, '', 0, '')['calls']));

    $export = iterator_to_array((new \Gateway\CallLog($app, new \Gateway\MagnusDb($app, $pdo)))->export('alice', 30), false);
    same(['447700900124', '447700900123'], array_column($export, 'number'));
    same('United Kingdom', $export[0]['country']);
});

test('panel calls: admins turn a customer\'s call records on and off (the same switch as the bot)', function () {
    [$app, $fake, $pdo] = adminApp();
    $root = panelFor($app, $pdo, 1, 'root', true);
    check($root->callsAllowed(), 'admins always see calls');
    $admin = $root->admin();
    $row = $admin->customerByUsername('alice');
    same(false, $row['cdr']);
    $after = $admin->setCallRecords((int) $row['id'], true);
    same(true, $after['cdr']);
    check($app->customers()->cdrAccess('alice'), 'the bot sees the same switch');
    same(true, $admin->customersList('', 'alice', 0)['customers'][0]['cdr']);
    same(false, $admin->setCallRecords((int) $row['id'], false)['cdr']);
    check(!$app->customers()->cdrAccess('alice'), 'off again');
    $limited = panelFor($app, $pdo, 1, 'root', true, ['user' => 'r', 'refill' => 'r'])->admin();
    throwsUserError(function () use ($limited, $row) { $limited->setCallRecords((int) $row['id'], true); }, 'forbidden');
});

test('panel admin: set balances of blocked or unused accounts to 0, checked first, each account once', function () {
    [$app, $fake, $pdo] = adminApp();
    $pdo->exec('CREATE TABLE pkg_refill (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user INTEGER, credit REAL, description TEXT, date TEXT)');
    $old = date('Y-m-d H:i:s', strtotime('-200 days'));
    $add = $pdo->prepare('INSERT INTO pkg_user (id, id_group, username, credit, active, creationdate, lastuse) VALUES (?, 3, ?, ?, ?, ?, ?)');
    foreach ([
        [40, 'dave', 7.25, 1, $old, '0000-00-00 00:00:00'],                          // never called: unused
        [41, 'erin', 4, 1, $old, '0000-00-00 00:00:00'],                             // topped up 5 days ago: kept
        [42, 'frank', 2, 1, $old, date('Y-m-d H:i:s', strtotime('-1 day'))],          // used yesterday: kept
        [43, 'gina', -3, 0, $old, '0000-00-00 00:00:00'],                            // blocked but owes money: kept
    ] as $u) {
        $add->execute($u);
        $fake->users[$u[0]] = ['id' => $u[0], 'username' => $u[1], 'credit' => $u[2], 'active' => $u[3], 'firstname' => '', 'lastname' => '', 'mix_monitor_format' => 'gsm'];
    }
    $pdo->exec("INSERT INTO pkg_refill (id_user, credit, description, date) VALUES (41, 5, 'top-up', '" . date('Y-m-d H:i:s', strtotime('-5 days')) . "')");
    $admin = panelFor($app, $pdo, 1, 'root', true)->admin();

    $blocked = $admin->clearPreview('blocked', 0);
    same([1, 3.0, ['bob']], [$blocked['count'], $blocked['total'], array_column($blocked['customers'], 'username')], 'blocked with credit left');
    $idle = $admin->clearPreview('idle', 30);
    same(['dave', 'bob'], array_column($idle['customers'], 'username'), 'no calls, no top-ups for 30 days, largest first');
    same(10.25, $idle['total']);
    same(['carol', 'dave', 'bob'], array_column($admin->clearPreview('idle', 7)['customers'], 'username'), 'carol called 10 days ago, so she counts at 7 days');
    throwsUserError(function () use ($admin) { $admin->clearPreview('idle', 2); }, 'bad_request');
    throwsUserError(function () use ($admin) { $admin->clearPreview('everyone', 30); }, 'bad_request');
    throwsUserError(function () use ($admin) { $admin->clearStart('idle', 30, 5); }, 'changed');

    $run = $admin->clearStart('idle', 30, 2);
    same([true, 2, 0, 10.25], [$run['finished'], $run['done'], $run['skipped'], $run['removed']]);
    same(['bob', 'dave'], array_column($run['cleared'], 'username'), 'cleared in account order');
    same([0.0, 0.0], [(float) $pdo->query('SELECT credit FROM pkg_user WHERE id = 40')->fetchColumn(), (float) $pdo->query('SELECT credit FROM pkg_user WHERE id = 9')->fetchColumn()]);
    same([4.0, 2.0, -3.0], array_map(function ($id) use ($pdo) { return (float) $pdo->query('SELECT credit FROM pkg_user WHERE id = ' . $id)->fetchColumn(); }, [41, 42, 43]), 'others untouched');
    $last = end($fake->refills);
    same(-7.25, $last['credit'], 'the whole balance of the last one (dave)');
    check(strpos($last['description'], 'balance cleared, no calls for 30 days') !== false, 'refill note: ' . $last['description']);
    same(0, $admin->clearPreview('idle', 30)['count'], 'nothing left');
    throwsUserError(function () use ($admin, $run) { $admin->clearMore($run['job']); }, 'not_found');

    // Many accounts go in batches; an account is never charged twice.
    for ($i = 0; $i < 20; $i++) {
        $add->execute([100 + $i, 'blk' . $i, 1.5, 0, $old, '0000-00-00 00:00:00']);
        $fake->users[100 + $i] = ['id' => 100 + $i, 'username' => 'blk' . $i, 'credit' => 1.5, 'active' => 0, 'firstname' => '', 'lastname' => '', 'mix_monitor_format' => 'gsm'];
    }
    $first = $admin->clearStart('blocked', 0, 20);
    same([false, 15, 20], [$first['finished'], $first['done'], $first['total']]);
    $refills = count($fake->refills);
    // A second request for the same accounts (two tabs): the claimed ones are skipped.
    $state = json_decode((string) $app->db()->kvGet('clear:' . $first['job']), true);
    $state['next'] = 10;
    $app->db()->kvSet('clear:' . $first['job'], (string) json_encode($state));
    $second = $admin->clearMore($first['job']);
    same([true, 20, 5], [$second['finished'], $second['done'], count($fake->refills) - $refills], 'only the 5 left were charged');
    same(0, (int) $pdo->query('SELECT COUNT(*) FROM pkg_user WHERE credit <> 0 AND id >= 100')->fetchColumn());

    $other = panelFor($app, $pdo, 1, 'root', true, ['user' => 'ru', 'refill' => 'r'])->admin();
    throwsUserError(function () use ($other) { $other->clearPreview('blocked', 0); }, 'forbidden');
});

test('panel calls: recordings only for the account they belong to', function () {
    [$app, , $pdo, $dir] = recordingApp();
    $pdo->exec('CREATE TABLE pkg_group_user (id INTEGER PRIMARY KEY, name TEXT, id_user_type INTEGER)');
    $pdo->exec("INSERT INTO pkg_group_user VALUES (1, 'Administrator', 1)");
    $pdo->exec("ALTER TABLE pkg_user ADD COLUMN active INTEGER DEFAULT 1");
    $pdo->exec("ALTER TABLE pkg_user ADD COLUMN credit REAL DEFAULT 0");
    foreach (['firstname', 'lastname', 'email', 'google_authenticator_key'] as $column) {
        $pdo->exec("ALTER TABLE pkg_user ADD COLUMN {$column} TEXT DEFAULT ''");
    }
    $pdo->exec('ALTER TABLE pkg_user ADD COLUMN googleAuthenticator_enable INTEGER DEFAULT 0');
    $pdo->exec("INSERT INTO pkg_user (id, username) VALUES (1, 'root')");
    addCdr($pdo, ['id_user' => 7, 'calledstation' => '447700900123', 'sessiontime' => 30, 'sessionbill' => 0.1, 'uniqueid' => '1764000000.12']);
    addCdr($pdo, ['id_user' => 8, 'calledstation' => '447700900124', 'sessiontime' => 30, 'sessionbill' => 0.1, 'uniqueid' => '1764000000.13']);
    file_put_contents($dir . '/alice/alice-4477.1764000000.12.wav', 'RIFF');
    file_put_contents($dir . '/100234/100234-4477.1764000000.13.wav', 'RIFF');
    $app->customers()->setCdrAccess('alice', true, 'test');
    $alice = panelFor($app, $pdo, 7, 'alice');
    $calls = $alice->calls(false, 0, '')['calls'];
    same([true], array_column($calls, 'recording'));
    same($dir . '/alice/alice-4477.1764000000.12.wav', $alice->recording($calls[0]['id'])['path']);
    same(null, $alice->recording($calls[0]['id'] + 1), "another customer's call");
    $root = panelFor($app, $pdo, 1, 'root', true);
    same('100234', $root->recording($calls[0]['id'] + 1)['username'], 'admins hear any call');
    removeTree($dir);
});

test('panel saved messages: ready-made texts, placeholders filled in, add, change and delete', function () {
    [$app, , $pdo] = adminApp();
    $app->db()->kvSet('panel:login_url', 'https://www.example.test/panel/');
    $bot = ltrim((string) $app->config['telegram']['bot_username'], '@');
    $root = panelFor($app, $pdo, 1, 'root', true)->admin();
    $list = $root->templates()['templates'];
    check(count($list) >= 8, 'common messages are there from the start');
    $low = $list[0];
    same('low', $low['audience']);
    check(strpos($low['raw'], '{pay}') !== false, 'saved with the placeholder');
    check(strpos($low['text'], 'https://pay.example.test/') !== false && strpos($low['text'], '{pay}') === false, 'filled in when listed: ' . $low['text']);
    $howTo = array_values(array_filter($list, static function ($t) { return strpos($t['raw'], '{bot}') !== false && $t['audience'] === 'user'; }))[0];
    check($bot !== '' && strpos($howTo['text'], 'https://t.me/' . $bot) !== false, 'bot link: ' . $howTo['text']);
    $welcome = array_values(array_filter($list, static function ($t) { return strpos($t['raw'], '{panel}') !== false; }))[0];
    check(strpos($welcome['text'], 'https://www.example.test/panel/') !== false, 'panel link');

    $new = $root->saveTemplate('', '  🎉  New route ', 'Cheaper calls to the UK from today: {pay}', 'all');
    same('🎉 New route', $new['title']);
    same('root', $new['by']);
    same($new['id'], end($root->templates()['templates'])['id'], 'added at the end');
    $changed = $root->saveTemplate($new['id'], 'New UK route', 'Cheaper calls to the UK.', '');
    same(['New UK route', '', 'Cheaper calls to the UK.'], [$changed['title'], $changed['audience'], $changed['text']]);
    $root->deleteTemplate($new['id']);
    check(!in_array($new['id'], array_column($root->templates()['templates'], 'id'), true), 'deleted');
    $root->deleteTemplate($low['id']);
    check(!in_array($low['id'], array_column($root->templates()['templates'], 'id'), true), 'a common one stays deleted (not added again)');

    foreach ([['', 'text', 'all', 'invalid_title'], [str_repeat('x', 61), 'text', 'all', 'invalid_title'], ['Ok', '', 'all', 'invalid_message'],
              ['Ok', 'text', 'everyone', 'bad_request']] as [$title, $text, $audience, $code]) {
        try {
            $root->saveTemplate('', $title, $text, $audience);
            check(false, 'refused: ' . $code);
        } catch (\Gateway\UserError $e) {
            same($code, $e->errorCode);
        }
    }
    try {
        $root->saveTemplate('abc', 'Ok', 'text', '');
        check(false, 'unknown id');
    } catch (\Gateway\UserError $e) {
        same('not_found', $e->errorCode);
    }
    try {
        panelFor($app, $pdo, 7, 'alice')->admin();
        check(false, 'customers cannot reach saved messages');
    } catch (\Gateway\UserError $e) {
        same('forbidden', $e->errorCode);
    }
    check(isset($root->audiences()['templates']), 'the Send tab gets them with the audiences');
});

test('panel SIP lines: customers see their own lines, passwords one at a time', function () {
    [$app, $fake, $pdo] = adminApp();
    $fake->sips[21]['secret'] = 'Secret-21';
    $fake->sips[21]['lineStatus'] = 'OK (12 ms)';
    $fake->sips[22]['lineStatus'] = 'unregistered';
    $fake->sips[23]['secret'] = 'Secret-23';
    $alice = panelFor($app, $pdo, 7, 'alice');
    $lines = $alice->sipLines();
    same(['alice', 'alice2'], array_column($lines, 'name'));
    same(['online', 'offline'], array_column($lines, 'status'));
    check(!isset($lines[0]['secret']), 'no passwords in the list');
    same('Secret-21', $alice->sipSecret(21));
    try {
        $alice->sipSecret(23);
        check(false, "another customer's line");
    } catch (\Gateway\UserError $e) {
        same('not_found', $e->errorCode);
    }
    $_SERVER['HTTP_HOST'] = 'www.example.test:443';
    same(['server' => 'example.test', 'port' => '5060'], $alice->sipServer());
    $app->config['panel']['sip_server'] = 'sip.example.test';
    $app->config['panel']['sip_port'] = '5080';
    same(['server' => 'sip.example.test', 'port' => '5080'], $alice->sipServer());
    unset($_SERVER['HTTP_HOST']);
});

test('panel: website login page found next to the panel', function () {
    [$app] = makeApp();
    $root = sys_get_temp_dir() . '/uc-docroot-' . bin2hex(random_bytes(4));
    mkdir($root . '/login', 0777, true);
    mkdir($root . '/uc-assets');
    $_SERVER['DOCUMENT_ROOT'] = $root;
    same('', $app->siteLoginUrl(), 'no website');
    file_put_contents($root . '/login/index.html', '<!doctype html>');
    file_put_contents($root . '/uc-assets/site.js', '');
    same('/login/', $app->siteLoginUrl());
    $app->config['panel']['site_login_url'] = 'https://www.example.test/login/';
    same('https://www.example.test/login/', $app->siteLoginUrl(), 'setting wins');
    unset($_SERVER['DOCUMENT_ROOT']);
    removeTree($root);
});

test('panel: who is in the panel now, with visits and devices; log out ends it', function () {
    [$app, $fake, $pdo] = adminApp();
    $presence = $app->presence();
    $alice = ['id_user' => 7, 'username' => 'alice', 'is_admin' => false];
    $chrome = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
    $t = time();
    $presence->touch($alice, '203.0.113.5', $chrome, $t - 100);
    $presence->touch($alice, '203.0.113.5', $chrome, $t - 90); // within a minute: nothing written
    same($t - 100, (int) $app->db()->one('SELECT last_seen FROM ' . $app->db()->table('panel_seen') . " WHERE ukey = 'alice'")['last_seen']);
    $presence->touch($alice, '203.0.113.5', $chrome, $t);
    $online = $presence->online($t);
    same([['alice', $t - 100, 'Chrome · Windows', '203.0.113.5']], array_map(function ($r) { return [$r['username'], $r['since'], $r['device'], $r['ip']]; }, $online), 'one visit, still open');
    same([], $presence->online($t + 181), 'gone after 3 minutes without a heartbeat');
    $presence->leave('ALICE', $t + 1);
    same([], $presence->online($t + 2), 'log out ends it at once');
    $presence->touch($alice, '203.0.113.5', $chrome, $t + 30);
    same($t + 30, $presence->online($t + 31)[0]['since'], 'logging in again starts a new visit');
    same('Safari · iPhone', \Gateway\Presence::device('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1'));
    same('Telegram · Android', \Gateway\Presence::device('Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/120 Mobile Safari/537.36 Telegram-Android/10.0'));
    same('Browser', \Gateway\Presence::device(''));

    // Every panel request counts; admins see customers and admins separately.
    panelFor($app, $pdo, 31, 'carol')->seen('198.51.100.7', $chrome);
    panelFor($app, $pdo, 1, 'root', true)->seen('192.0.2.1', $chrome);
    $admin = panelFor($app, $pdo, 1, 'root', true)->admin();
    $o = $admin->online();
    same(['alice', 'carol'], array_column($o['customers'], 'username'), 'newest visit first (alice came back last)');
    same(50.0, $o['customers'][1]['credit']);
    same(['root'], array_column($o['admins'], 'username'));
    $list = $admin->customersList('online', '', 0);
    same(['carol', 'alice'], array_column($list['customers'], 'username'), 'Customers tab filter');
    same(true, $list['customers'][0]['online']);
    same(false, $admin->customersList('all', 'bob', 0)['customers'][0]['online']);
    same(2, count($admin->dashboard()['online']['customers']));
    panelFor($app, $pdo, 31, 'carol')->leave();
    same(['alice'], array_column($admin->online()['customers'], 'username'));
});

test('panel admin: set balances to 0 for accounts that did not log in, checked against the login log', function () {
    [$app, $fake, $pdo] = adminApp();
    $pdo->exec('CREATE TABLE pkg_refill (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user INTEGER, credit REAL, description TEXT, date TEXT)');
    $old = date('Y-m-d H:i:s', strtotime('-200 days'));
    $add = $pdo->prepare('INSERT INTO pkg_user (id, id_group, username, credit, active, creationdate, lastuse) VALUES (?, 3, ?, ?, 1, ?, ?)');
    foreach ([[40, 'dave', 7.25], [44, 'hank', 6], [45, 'ivy', 5]] as $u) {
        $add->execute([$u[0], $u[1], $u[2], $old, '0000-00-00 00:00:00']);
        $fake->users[$u[0]] = ['id' => $u[0], 'username' => $u[1], 'credit' => $u[2], 'active' => 1, 'firstname' => '', 'lastname' => '', 'mix_monitor_format' => 'gsm'];
    }
    $admin = panelFor($app, $pdo, 1, 'root', true)->admin();
    throwsUserError(function () use ($admin) { $admin->clearPreview('nologin', 30); }, 'no_history');

    $pdo->exec('CREATE TABLE pkg_log (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user INTEGER, id_log_actions INTEGER, description TEXT, username TEXT, date TEXT, ip TEXT)');
    $log = $pdo->prepare('INSERT INTO pkg_log (id_user, id_log_actions, description, date) VALUES (?, 1, ?, ?)');
    $log->execute([null, 'Username and password combination is invalid - User: x', date('Y-m-d H:i:s', strtotime('-20 days'))]);
    throwsUserError(function () use ($admin) { $admin->clearPreview('nologin', 30); }, 'no_history'); // history only 20 days long
    $log->execute([44, 'Username Login on the panel - User hank', date('Y-m-d H:i:s', strtotime('-10 days'))]); // hank logged in
    $log->execute([40, 'Username Login on the panel - User dave', date('Y-m-d H:i:s', strtotime('-120 days'))]); // dave long ago
    $log->execute([45, 'Password changed | user=ivy', date('Y-m-d H:i:s', strtotime('-400 days'))]);           // not a login
    $app->presence()->touch(['id_user' => 45, 'username' => 'ivy', 'is_admin' => false], '203.0.113.9', '', time() - 5 * 86400); // ivy used the panel

    $p = $admin->clearPreview('nologin', 30);
    same(['dave', 'bob'], array_column($p['customers'], 'username'), 'no login and no calls; hank logged in, ivy used the panel, the callers are kept');
    same([30, 10.25], [$p['days'], $p['total']]);
    same(substr(date('Y-m-d H:i:s', strtotime('-120 days')), 0, 16), $p['customers'][0]['last_login']);
    same(['carol', 'dave', 'hank', 'bob'], array_column($admin->clearPreview('nologin', 7)['customers'], 'username'), 'at 7 days: carol called 10 days ago, hank logged in 10 days ago');
    same(4, count($admin->clearPreview('idle', 30)['customers']), 'the calls-only choice still takes hank and ivy');

    $run = $admin->clearStart('nologin', 30, 2);
    same([true, 2, 10.25], [$run['finished'], $run['done'], $run['removed']]);
    check(strpos((string) end($fake->refills)['description'], 'balance cleared, no login or calls for 30 days') !== false, 'refill note says why');
    same([6.0, 5.0], [(float) $pdo->query('SELECT credit FROM pkg_user WHERE id = 44')->fetchColumn(), (float) $pdo->query('SELECT credit FROM pkg_user WHERE id = 45')->fetchColumn()]);
});

test('panel admin: customer card with SIP lines and private notes, CSV and the activity list', function () {
    [$app, $fake, $pdo] = adminApp();
    $pdo->exec('ALTER TABLE pkg_user ADD COLUMN id_plan INTEGER DEFAULT 2');
    $pdo->exec('CREATE TABLE pkg_plan (id INTEGER PRIMARY KEY, name TEXT)');
    $pdo->exec("INSERT INTO pkg_plan VALUES (2, 'Retail USD')");
    $pdo->exec('CREATE TABLE pkg_sip (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user INTEGER, name TEXT, callerid TEXT, regseconds INTEGER, ipaddr TEXT, useragent TEXT, secret TEXT)');
    $pdo->prepare('INSERT INTO pkg_sip (id_user, name, callerid, regseconds, ipaddr, useragent, secret) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([7, 'alice-office', '15550001', time() + 300, '203.0.113.20', 'Zoiper rv2.10', 'hidden-secret']);
    $pdo->prepare('INSERT INTO pkg_sip (id_user, name, callerid, regseconds, ipaddr, useragent, secret) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([7, 'alice-home', '', time() - 60, '203.0.113.21', 'old phone', 'hidden-secret']);
    $pdo->exec('CREATE TABLE pkg_refill (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user INTEGER, credit REAL, description TEXT, date TEXT)');
    $pdo->exec("INSERT INTO pkg_refill (id_user, credit, description, date) VALUES (7, 25, 'OxaPay order', '2026-12-01 10:00:00')");
    $admin = panelFor($app, $pdo, 1, 'root', true)->admin();

    $card = $admin->customerCard(7);
    same('alice', $card['customer']['username']);
    same('Retail USD', $card['plan']);
    same([['alice-office', true, '203.0.113.20', 'Zoiper rv2.10'], ['alice-home', false, '', '']], array_map(function ($l) { return [$l['name'], $l['online'], $l['ip'], $l['phone']]; }, $card['lines']), 'phones connected now, no SIP passwords');
    check(strpos((string) json_encode($card), 'hidden-secret') === false, 'never the SIP password');
    same([25.0, 'OxaPay order'], [$card['refills'][0]['amount'], $card['refills'][0]['note']]);
    check(is_array($card['calls']) && isset($card['calls']['today']), 'call totals');
    same(null, $card['note']);
    throwsUserError(function () use ($admin) { $admin->customerCard(1); }, 'not_found'); // admins are not customers

    $note = $admin->saveNote(7, "Pays by bank transfer\r\nCall back Fridays");
    same(["Pays by bank transfer\nCall back Fridays", 'root'], [$note['text'], $note['by']]);
    same($note['text'], $admin->customerCard(7)['note']['text']);
    $viewer = panelFor($app, $pdo, 1, 'root', true, ['user' => 'r', 'call' => 'r'])->admin();
    throwsUserError(function () use ($viewer) { $viewer->saveNote(7, 'x'); }, 'forbidden');
    throwsUserError(function () use ($admin) { $admin->saveNote(7, str_repeat('a', 2001)); }, 'too_long');
    same(null, $admin->saveNote(7, '  '), 'empty text deletes it');
    same(null, $admin->customerCard(7)['note']);

    $rows = iterator_to_array($admin->exportCustomers('all', ''), false);
    same(['Username', 'Name', 'Email'], array_slice($rows[0], 0, 3));
    same(['carol', 'newbie', 'bob', '100234', 'alice'], array_reverse(array_column(array_slice($rows, 1), 0)), 'every customer, no admins');
    same(['bob'], array_column(array_slice(iterator_to_array($admin->exportCustomers('blocked', ''), false), 1), 0));

    // What admins change shows in the activity list, with who, what and for whom.
    $admin->credit(7, '5', 'Goodwill');
    $admin->setCallRecords(31, true);
    $entries = $admin->activity('', 0)['entries'];
    same(['Admin turned customer call records on', 'carol'], [$entries[0]['action'], $entries[0]['target']], 'newest first');
    same(['Admin adjusted credit', 'root', 'alice'], [$entries[1]['action'], $entries[1]['actor'], $entries[1]['target']]);
    check(strpos($entries[1]['detail'], 'amount: 5') !== false && strpos($entries[1]['detail'], 'note: Goodwill') !== false, 'details');
    check(in_array('Panel admin saved a customer note', array_column($entries, 'action'), true), 'notes too');
    same(['carol'], array_values(array_unique(array_column($admin->activity('carol', 0)['entries'], 'target'))), 'search');
    same(true, count($admin->activity('', 0)['entries']) >= 4);
    $app->log('info', 'Order created', ['order' => 'abc']);
    $app->log('warning', 'Something odd', ['admin' => 'root']);
    same(count($entries), count($admin->activity('', 0)['entries']), 'only changes made by someone are listed');
});

test('panel: customers pick their own low-balance alert and change their password', function () {
    [$app, $fake, $pdo] = adminApp();
    $pdo->exec("ALTER TABLE pkg_user ADD COLUMN password TEXT DEFAULT ''");
    $pdo->exec("UPDATE pkg_user SET password = 'OldPass77' WHERE id = 7");
    $alice = panelFor($app, $pdo, 7, 'alice');
    same([2.0, false], [$alice->alert()['level'], $alice->alert()['own']], 'the shop\'s level until they choose');
    same([20.0, true], [$alice->setAlert('20')['level'], $alice->alert()['own']]);
    throwsUserError(function () use ($alice) { $alice->setAlert('7'); }, 'bad_request');
    throwsUserError(function () use ($alice) { $alice->setAlert('abc'); }, 'bad_request');
    same(20.0, $alice->overview()['alert']['level']);

    // The alert job uses each customer's own level, for every linked account.
    linkChat($app, $fake, 555, 'alice');
    $before = count(messagesTo($fake, '555'));
    $app->cron()->lowBalance(); // 12.50 < 20
    $alerts = messagesTo($fake, '555');
    same($before + 1, count($alerts));
    check(strpos(end($alerts)['text'], '12.50') !== false, 'alert with the balance');
    $alice->setAlert('0');
    $app->cron()->lowBalance();
    same($before + 1, count(messagesTo($fake, '555')), 'off: no alert');
    $alice->setAlert('5');
    $app->cron()->lowBalance();
    same($before + 1, count(messagesTo($fake, '555')), '12.50 is above 5');

    throwsUserError(function () use ($alice) { $alice->changePassword('wrong', 'NewPass88'); }, 'wrong_password');
    throwsUserError(function () use ($alice) { $alice->changePassword('OldPass77', 'OldPass77'); }, 'invalid_password');
    throwsUserError(function () use ($alice) { $alice->changePassword('OldPass77', 'a b'); }, 'invalid_password');
    $alice->changePassword('OldPass77', 'NewPass88');
    same('NewPass88', $fake->users[7]['password']);
    $root = panelFor($app, $pdo, 1, 'root', true)->admin();
    $entry = $root->activity('password', 0)['entries'][0];
    same(['Panel password reset', 'customer (panel)', 'alice'], [$entry['action'], $entry['actor'], $entry['target']]);
    for ($i = 0; $i < 3; $i++) {
        try { $alice->changePassword('guess' . $i, 'NewPass99'); } catch (\Gateway\UserError $e) { }
    }
    throwsUserError(function () use ($alice) { $alice->changePassword('NewPass88', 'NewPass99'); }, 'rate_limited');
});

test('caller ID: admins let a customer change it, in the panel and the bot; locked by default', function () {
    [$app, $fake, $pdo] = adminApp();
    $alice = panelFor($app, $pdo, 7, 'alice');
    same(false, $alice->overview()['callerid'], 'locked by default');
    throwsUserError(function () use ($alice) { $alice->setCallerId('alice', '14155550123'); }, 'not_allowed');
    same('15550001', $fake->sips[21]['callerid']);

    // An admin allows it in the panel (needs "update" on Users).
    $viewer = panelFor($app, $pdo, 1, 'root', true, ['user' => 'r'])->admin();
    throwsUserError(function () use ($viewer) { $viewer->setCallerIdAccess(7, true); }, 'forbidden');
    $admin = panelFor($app, $pdo, 1, 'root', true)->admin();
    same(true, $admin->setCallerIdAccess(7, true)['cid']);
    same(true, $alice->overview()['callerid']);

    // The customer changes it for their own lines only, and the admins are told.
    $before = count(messagesTo($fake, '999'));
    $r = $alice->setCallerId('21', '+1 (415) 555-0123');
    same(['alice', '+14155550123'], [$r['name'], $r['callerid']]);
    same('+14155550123', $fake->sips[21]['callerid']);
    $told = messagesTo($fake, '999');
    same($before + 1, count($told));
    check(strpos(end($told)['text'], 'Customer <code>alice</code> changed the caller ID of SIP <code>alice</code> in the panel: <code>15550001</code> → <code>+14155550123</code>') !== false, 'admins told');
    same('Customer changed caller ID', $admin->activity('', 0)['entries'][0]['action'], 'in the activity list');
    same('alice2', $alice->setCallerId('alice2', '442071234567')['name'], 'by line name too');
    throwsUserError(function () use ($alice) { $alice->setCallerId('100234', '14155550123'); }, 'not_found'); // someone else's line
    throwsUserError(function () use ($alice) { $alice->setCallerId('alice', 'abc'); }, 'invalid_callerid');
    throwsUserError(function () use ($alice) { $alice->setCallerId('alice', '+14155550123'); }, 'same_callerid');
    same('100234', $fake->sips[23]['callerid'], 'other accounts untouched');

    // Admins can change a customer's caller ID from the customer card (needs "update" on SIP Users).
    same('15559990000', $admin->sipCallerId(7, 'alice', '15559990000')['callerid']);
    throwsUserError(function () use ($admin) { $admin->sipCallerId(7, '100234', '15559990000'); }, 'not_found');
    $noSip = panelFor($app, $pdo, 1, 'root', true, ['user' => 'crud'])->admin();
    throwsUserError(function () use ($noSip) { $noSip->sipCallerId(7, 'alice', '15559990001'); }, 'forbidden');

    // Locked again: no more changes.
    same(false, $admin->setCallerIdAccess(7, false)['cid']);
    throwsUserError(function () use ($alice) { $alice->setCallerId('alice', '14155550199'); }, 'not_allowed');
});

test('caller ID in the bot: admin button and /cidaccess, customers change it under My account', function () {
    [$app, $fake] = makeApp();
    linkChat($app, $fake, 555, 'alice');

    // Account card shows the switch; the customer has no button yet.
    $card = tgSay($app, $fake, 999, '/account alice');
    check(strpos($card['text'], 'Customer may change caller ID: no') !== false, 'state on the card');
    same('adm:ucid:alice', findButton($card, 'Let customer change caller ID'));
    $mine = tgSay($app, $fake, 555, '👤 My account', 'alice_tg');
    check(strpos(json_encode($mine['reply_markup']), 'mycid') === false, 'no button while locked');
    tgTap($app, $fake, 555, 'mycid', 'alice_tg');
    $last = messagesTo($fake, '555');
    check(strpos(end($last)['text'], 'not turned on for your account') !== false, 'refused while locked');

    // The admin allows it: confirm first, the customer is told.
    $confirm = tgTap($app, $fake, 999, 'adm:ucid:alice');
    check(strpos($confirm['text'], 'change the caller ID of their SIP lines?') !== false, 'asks first');
    tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    same(true, $app->customers()->callerIdAccess('alice'));
    $told = messagesTo($fake, '555');
    check(strpos(end($told)['text'], 'You can now change your caller ID') !== false, 'customer told');
    same('mycid', end($told)['reply_markup']['inline_keyboard'][0][0]['callback_data']);

    // Two lines: pick one, type the number.
    $pick = tgTap($app, $fake, 555, 'mycid', 'alice_tg');
    same(['mycid:alice', 'mycid:alice2'], array_map(function ($row) { return $row[0]['callback_data']; }, $pick['reply_markup']['inline_keyboard']));
    $ask = tgTap($app, $fake, 555, 'mycid:alice2', 'alice_tg');
    check(strpos($ask['text'], 'Send the new number') !== false, 'asks for the number');
    $bad = tgSay($app, $fake, 555, 'hello', 'alice_tg');
    check(strpos($bad['text'], 'Caller ID must be 3 to 20 digits') !== false, 'bad number: try again');
    $done = tgSay($app, $fake, 555, '+44 20 7123 4567', 'alice_tg');
    check(strpos($done['text'], 'is now <code>+442071234567</code>') !== false, 'changed');
    same('+442071234567', $fake->sips[22]['callerid']);
    $admins = messagesTo($fake, '999');
    check(strpos(end($admins)['text'], 'changed the caller ID of SIP <code>alice2</code> in the bot') !== false, 'admins told');

    // /cidaccess turns it off again.
    $confirm = tgSay($app, $fake, 999, '/cidaccess alice off');
    tgTap($app, $fake, 999, findButton($confirm, 'Confirm'));
    same(false, $app->customers()->callerIdAccess('alice'));
    $already = tgSay($app, $fake, 999, '/cidaccess alice off');
    check(strpos($already['text'], 'cannot change their caller ID') !== false, 'already off');
});

test('desk phone status: a secret read-only link with the live numbers, replaced or turned off', function () {
    [$app, $fake, $pdo] = adminApp();
    $admin = panelFor($app, $pdo, 1, 'root', true)->admin();
    same(false, $admin->deviceStatus()['on'], 'off until made');
    $made = $admin->deviceCreate();
    check(preg_match('#/panel/device\.php\?k=([a-f0-9]{48})$#', $made['url'], $m) === 1, 'a link with a 48-character secret: ' . $made['url']);
    $first = $m[1];
    $status = new \Gateway\DeviceStatus($app, new \Gateway\MagnusDb($app, $pdo));
    check($status->check($first), 'the secret works');
    check(!$status->check(str_repeat('a', 48)) && !$status->check('') && !$status->check($first . 'x') && !$status->check(strtoupper($first)), 'nothing else does');
    check(strpos((string) $app->db()->kvGet('device_status'), $first) === false, 'only a hash is stored');

    $iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';
    $presence = $app->presence();
    $presence->touch(['id_user' => 7, 'username' => 'alice', 'is_admin' => false], '203.0.113.5', $iphone, time() - 300);
    $presence->touch(['id_user' => 7, 'username' => 'alice', 'is_admin' => false], '203.0.113.5', $iphone, time() - 10);
    $presence->touch(['id_user' => 1, 'username' => 'root', 'is_admin' => true], '192.0.2.1', 'Chrome/131 Windows', time());
    $app->support()->fromCustomer('carol', 'Can I get a better rate?');
    $text = \Gateway\DeviceStatus::text($status->snapshot());
    foreach (["ok=1\n", "online=1\n", "admins=1\n", "live=1\n", "calls_today=3\n", "support=1\n", "c=alice|Safari/iPhone|5\n"] as $line) {
        check(strpos($text, $line) !== false, 'status line ' . trim($line));
    }
    check(preg_match('/^updated=\d\d:\d\d$/m', $text) === 1, 'with the server time');
    check(strpos($text, '203.0.113.5') === false, 'no IP addresses on the phone');
    same(\Gateway\DeviceStatus::text(['visitors' => [['user' => "evil|x\nok=0", 'device' => 'a=b', 'minutes' => 1]]]) === "ok=1\nonline=\nadmins=\ntoday=\nlive=\ncalls_today=\nminutes_today=\nsupport=\nupdated=\nc=evilx ok0|ab|1\n", true,
        'names cannot break the lines');
    check($admin->deviceStatus()['used'] > 0, 'the panel shows when the phone last read it');

    $second = substr($admin->deviceCreate()['url'], -48);
    check(!$status->check($first) && $status->check($second), 'a new link stops the old one');
    same(['on' => false], $admin->deviceOff());
    check(!$status->check($second), 'turned off');
    $actions = array_column($admin->activity('desk phone', 0)['entries'], 'action');
    check(in_array('Admin made a desk phone status link', $actions, true) && in_array('Admin turned off the desk phone status link', $actions, true), 'in the activity list');
    $billing = panelFor($app, $pdo, 1, 'root', true, ['refill' => 'cr'])->admin();
    throwsUserError(function () use ($billing) { $billing->deviceCreate(); }, 'forbidden');
});

test('desk phone admin screens: money, live and recent calls, support chats and replies with saved messages', function () {
    [$app, $fake, $pdo] = adminApp();
    $fake->liveCalls = [['sip_account' => 'alice-office', 'ndiscado' => '447700900123', 'duration' => 75, 'status' => 'Up']];
    $magnus = new \Gateway\MagnusDb($app, $pdo);
    $admin = panelFor($app, $pdo, 1, 'root', true)->admin();
    $readOnly = substr($admin->deviceCreate(false)['url'], -48);
    $status = new \Gateway\DeviceStatus($app, $magnus);
    $app->support()->fromCustomer('alice', "My calls to the UK fail\nsince this morning");
    $order = $app->payments()->createOrder(['username' => 'alice', 'amount' => '25'], 'web');
    $app->payments()->markPaid((string) $order['id'], 'test');
    $text = \Gateway\DeviceStatus::text($status->snapshot());
    foreach (["pending=1\n", "low=1\n", "topups_today=1\n", "reply=0\n", "l=alice-office|447700900123|75|Up\n"] as $line) {
        check(strpos($text, $line) !== false, 'status line ' . trim($line));
    }
    check(preg_match('/^s=alice\|alice\|\d+\|1\|My calls to the UK fail since this morning$/m', $text) === 1, 'support chat waiting, on one line');
    check(preg_match('/^r=\d\d:\d\d\|alice\|447700900124\|60\|\$0\.15\|United Kingdom$/m', $text) === 1, 'recent call with cost and country');
    check(preg_match('/^last_paid=\d+$/m', $text) === 1 && preg_match('/^last_paid_text=alice \$25\.00$/m', $text) === 1, 'last payment for the chime');
    check(preg_match('/^support_last=[0-9a-z]{6,}$/m', $text) === 1, 'newest support message id');
    check(strpos($text, "\nt=") === false, 'no saved messages for a read-only link');

    $conv = \Gateway\DeviceStatus::conversationText($status->conversation('alice'));
    check(strpos($conv, "name=alice\nphone=+15550001\n") !== false, 'conversation with the phone number to call back');
    check(preg_match('/^m=in\|\d\d:\d\d\|alice\|My calls to the UK fail since this morning$/m', $conv) === 1, 'message on one line');
    throwsUserError(function () use ($status) { $status->conversation('nobody'); }, 'not_found');
    throwsUserError(function () use ($status) { $status->conversation('../etc'); }, 'bad_request');
    throwsUserError(function () use ($status) { $status->reply('alice', '1'); }, 'not_allowed');
    check($status->check($readOnly), 'read-only link works');

    // A link that may reply: saved messages for one customer are offered and can be sent.
    $replyLink = substr($admin->deviceCreate(true)['url'], -48);
    check($status->check($replyLink) && $admin->deviceStatus()['reply'] === true, 'reply link');
    $text = \Gateway\DeviceStatus::text($status->snapshot());
    check(strpos($text, "reply=1\n") !== false && preg_match_all('/^t=[^|]+\|.+$/m', $text) >= 1, 'saved messages listed for the phone');
    $templates = array_values(array_filter((new \Gateway\Templates($app))->all(), function ($t) { return $t['audience'] === 'user'; }));
    $all = array_values(array_filter((new \Gateway\Templates($app))->all(), function ($t) { return !in_array($t['audience'], ['user', ''], true); }));
    $before = count(messagesTo($fake, '555'));
    linkChat($app, $fake, 555, 'alice');
    $status->reply('alice', $templates[0]['id']);
    $thread = $app->support()->thread('alice');
    $last = end($thread['messages']);
    same(['support', $templates[0]['text']], [$last['from'], $last['text']], 'the saved message went to the panel');
    check(strpos(json_encode(messagesTo($fake, '555')), 'Desk phone') !== false || count(messagesTo($fake, '555')) > $before, 'and to the customer\'s Telegram');
    check(in_array('Desk phone answered a support chat with a saved message', array_column($admin->activity('desk phone', 0)['entries'], 'action'), true), 'in the activity list');
    throwsUserError(function () use ($status, $all) { $status->reply('alice', $all[0]['id']); }, 'not_found');  // broadcast texts are not offered
    throwsUserError(function () use ($status) { $status->reply('alice', 'missing'); }, 'not_found');
});

test('web: pages may only run this site\'s scripts and be framed by this site', function () {
    $csp = \Gateway\Web::csp('abc123');
    foreach (["default-src 'self'", "script-src 'self' 'nonce-abc123'", "frame-ancestors 'self'", "object-src 'none'", "base-uri 'none'", "connect-src 'self'"] as $part) {
        check(strpos($csp, $part) !== false, $part);
    }
    check(strpos(\Gateway\Web::csp(), 'nonce') === false, 'no nonce unless given');
    $nonce = \Gateway\Web::nonce();
    check(strlen($nonce) >= 20 && preg_match('/^[A-Za-z0-9_-]+$/', $nonce) === 1 && $nonce !== \Gateway\Web::nonce(), 'fresh, header-safe nonce');
});

// ------------------------------------------------------------------ run

foreach ($tests as $name => $fn) {
    try {
        $fn();
        echo "  ok  {$name}\n";
    } catch (Throwable $e) {
        $failures++;
        echo "FAIL  {$name}\n      " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
}
Http::setTransport(null);

echo "\n" . (count($tests) - $failures) . '/' . count($tests) . " passed\n";
exit($failures > 0 ? 1 : 0);
