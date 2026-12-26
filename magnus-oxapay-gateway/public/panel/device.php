<?php

/**
 * Admin screens of the Unity Carrier desk phone (unitycarrier-esp32-phone).
 *
 *   GET  device.php?k=<secret>                     the numbers and lists (see DeviceStatus::text)
 *   GET  device.php?k=<secret>&thread=<thread>     one support conversation
 *   POST device.php  k, action=reply, thread, template   answer it with a saved message (only if the link allows replies)
 *
 * The secret (also accepted as the header X-Device-Key) comes from the admin panel: 🔐 Security → 📟 Desk phone status.
 * Answers are "key=value" lines; errors are "error=<code>" with a matching HTTP status.
 */

declare(strict_types=1);

use Gateway\DeviceStatus;
use Gateway\UserError;
use Gateway\Web;

require __DIR__ . '/../../app/bootstrap.php';

$app = Web::boot();
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    http_response_code(405);
    exit("error=method\n");
}
if (!$app->db()->rateLimit('device_status:' . Web::clientIp($app), 240, 600)) {
    http_response_code(429);
    exit("error=busy\n");
}
$token = (string) ($_POST['k'] ?? ($_GET['k'] ?? (Web::header('X-Device-Key') ?? '')));
$status = new DeviceStatus($app);
if (!$status->check($token)) {
    http_response_code(403);
    exit("error=refused\n");
}
try {
    if ($method === 'POST') {
        if ((string) ($_POST['action'] ?? '') !== 'reply') {
            throw new UserError('bad_request', 'Unknown action.');
        }
        $status->reply((string) ($_POST['thread'] ?? ''), (string) ($_POST['template'] ?? ''));
        echo "ok=1\n";
    } elseif (isset($_GET['thread'])) {
        echo DeviceStatus::conversationText($status->conversation((string) $_GET['thread']));
    } else {
        echo DeviceStatus::text($status->snapshot());
    }
} catch (UserError $e) {
    http_response_code($e->httpStatus);
    echo 'error=' . $e->errorCode . "\nmessage=" . str_replace(["\n", '='], ' ', $e->getMessage()) . "\n";
} catch (\Throwable $e) {
    $app->log('error', 'Desk phone status failed', ['error' => $e->getMessage()]);
    http_response_code(500);
    echo "error=server\n";
}
