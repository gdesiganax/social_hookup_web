<?php
require dirname(__DIR__) . '/app/bootstrap.php';

// JSON for the header bell: unread count + latest items. Polled by
// assets/js/notifications.js so the badge stays in step with reads made in
// the app (same notifications table).
header('Content-Type: application/json');
header('Cache-Control: no-store');

$user = current_user();
if (!$user) {
    http_response_code(401);
    echo json_encode(['ok' => false]);
    exit;
}
if (!notifications_ready()) {
    echo json_encode(['ok' => true, 'unread_count' => 0, 'items' => []]);
    exit;
}

$items = array_map(function (array $row) {
    $data = is_array($row['data']) ? $row['data'] : [];
    return [
        'id' => $row['id'],
        'title' => $row['title'],
        'body' => $row['body'],
        'icon' => notification_icon($row),
        'is_read' => $row['is_read'],
        'time_ago' => time_ago((string) $row['created_at']),
        'url' => url('actions/open_notification.php?id=' . $row['id']),
        'actor_avatar' => $row['actor_id'] ? profile_avatar(['display_name' => $row['actor_name'], 'avatar_url' => $row['actor_avatar_url']], '', ['size' => 36, 'alt' => (string) $row['actor_name']]) : null,
    ];
}, notifications_for_user((int) $user['id'], 6));

echo json_encode([
    'ok' => true,
    'unread_count' => notifications_unread_count((int) $user['id']),
    'items' => $items,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
