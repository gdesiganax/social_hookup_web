<?php
require dirname(__DIR__) . '/app/bootstrap.php';

// Mark one notification (id) or all of them read. Accepts normal form posts
// and fetch() calls (X-Requested-With), both CSRF protected by require_post().
$user = require_auth();
require_post();

$id = int_input('id');
$updated = notifications_ready() ? notifications_mark_read((int) $user['id'], $id > 0 ? [$id] : []) : 0;

if (strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'updated' => $updated, 'unread_count' => notifications_unread_count((int) $user['id'])]);
    exit;
}

flash('success', $id > 0 ? 'Notification marked as read.' : 'All notifications marked as read.');
$back = (string) ($_POST['return'] ?? 'notifications.php');
redirect(preg_match('#^[a-z0-9_\-/]+\.php(\?[A-Za-z0-9_=&\-]*)?$#i', $back) ? $back : 'notifications.php');
