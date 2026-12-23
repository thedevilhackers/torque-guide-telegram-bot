<?php

/**
 * Live admin numbers for the Unity Carrier desk phone (unitycarrier-esp32-phone), read-only.
 *
 *   GET device.php?k=<secret>     (or the header X-Device-Key: <secret>)
 *
 * The secret comes from the admin panel: 🔐 Security → 📟 Desk phone status. Answers "key=value" lines:
 * ok, online, admins, today, live, calls_today, minutes_today, support, updated, and c=user|device|minutes per
 * customer in the panel now.
 */

declare(strict_types=1);

use Gateway\DeviceStatus;
use Gateway\Web;

require __DIR__ . '/../../app/bootstrap.php';

$app = Web::boot();
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    exit("error=method\n");
}
if (!$app->db()->rateLimit('device_status:' . Web::clientIp($app), 120, 600)) {
    http_response_code(429);
    exit("error=busy\n");
}
$token = (string) ($_GET['k'] ?? (Web::header('X-Device-Key') ?? ''));
$status = new DeviceStatus($app);
if (!$status->check($token)) {
    http_response_code(403);
    exit("error=refused\n");
}
try {
    echo DeviceStatus::text($status->snapshot());
} catch (\Throwable $e) {
    $app->log('error', 'Desk phone status failed', ['error' => $e->getMessage()]);
    http_response_code(500);
    echo "error=server\n";
}
