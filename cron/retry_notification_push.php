<?php

declare(strict_types=1);

/**
 * Retries phone pushes that failed (for example a temporary FCM outage).
 * Notifications themselves are always saved for the in-app centre; this only
 * re-sends the push for recent ones. CLI only, e.g. every 5 minutes:
 *   php /path/to/Hookup/cron/retry_notification_push.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

if (!notifications_ready() || !PushNotifications::isConfigured()) {
    fwrite(STDOUT, "Notifications table or Firebase credentials missing; nothing to do.\n");
    exit(0);
}

$stmt = db()->prepare(
    'SELECT id FROM notifications
     WHERE push_status = "failed" AND push_attempts < :max_attempts
       AND created_at >= DATE_SUB(NOW(), INTERVAL 30 MINUTE)
     ORDER BY id LIMIT 200'
);
$stmt->execute(['max_attempts' => NOTIFICATION_PUSH_MAX_ATTEMPTS]);
$counts = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
    $result = deliver_notification_push((int) $id);
    $counts[$result] = ($counts[$result] ?? 0) + 1;
}
fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] retried: ' . json_encode($counts) . PHP_EOL);
