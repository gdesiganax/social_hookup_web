<?php
require dirname(__DIR__) . '/app/bootstrap.php';

// Opening a notification marks it read (in the shared notifications table, so
// the app sees the same status) and goes to the related page.
$user = require_auth();
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;

if ($id <= 0 || !notifications_ready()) {
    redirect('notifications.php');
}

$stmt = db()->prepare('SELECT data FROM notifications WHERE id = :id AND user_id = :user_id LIMIT 1');
$stmt->execute(['id' => $id, 'user_id' => (int) $user['id']]);
$data = $stmt->fetchColumn();
if ($data === false) {
    // Not this member's notification: never reveal or touch it.
    redirect('notifications.php');
}

notifications_mark_read((int) $user['id'], [$id]);
redirect(notification_web_path(json_decode((string) $data, true) ?: []));
