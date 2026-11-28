<?php

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

/*
 * Notification centre (bearer token required).
 *
 * GET  ?action=list&limit=30&before_id=123   newest first; unread_count included
 * GET  ?action=unread_count
 * POST ?action=read      {ids: [1, 2]}        mark some read; omit ids to mark all
 * GET  ?action=preferences
 * POST ?action=preferences {messages, social, transactions, engagement}  (booleans)
 */

$user = api_auth_user(true);
if (!notifications_ready()) {
    api_error('Notifications are not available yet.', 503);
}
$userId = (int) $user['id'];
$action = (string) ($_GET['action'] ?? api_input()['action'] ?? 'list');
$method = api_method();

if ($action === 'list' && $method === 'GET') {
    api_json([
        'ok' => true,
        'data' => notifications_for_user($userId, api_int('limit', 30), api_int('before_id', 0)),
        'unread_count' => notifications_unread_count($userId),
    ]);
}

if ($action === 'unread_count' && $method === 'GET') {
    api_json(['ok' => true, 'unread_count' => notifications_unread_count($userId)]);
}

if ($action === 'read' && $method === 'POST') {
    $ids = api_input()['ids'] ?? [];
    $updated = notifications_mark_read($userId, is_array($ids) ? $ids : [$ids]);
    api_json(['ok' => true, 'updated' => $updated, 'unread_count' => notifications_unread_count($userId)]);
}

if ($action === 'preferences') {
    $columns = [
        'messages' => 'push_messages_enabled',
        'social' => 'push_social_enabled',
        'transactions' => 'push_transactions_enabled',
        'engagement' => 'engagement_notifications_enabled',
    ];

    if ($method === 'POST' || $method === 'PATCH') {
        $input = api_input();
        $sets = [];
        $params = ['id' => $userId];
        foreach ($columns as $key => $column) {
            if (array_key_exists($key, $input)) {
                $sets[] = $column . ' = :' . $key;
                $params[$key] = filter_var($input[$key], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
            }
        }
        if (!$sets) {
            api_error('Send at least one of: ' . implode(', ', array_keys($columns)) . '.');
        }
        db()->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = :id')->execute($params);
    } elseif ($method !== 'GET') {
        api_error('Method not allowed.', 405);
    }

    $stmt = db()->prepare('SELECT ' . implode(', ', $columns) . ' FROM users WHERE id = :id');
    $stmt->execute(['id' => $userId]);
    $row = $stmt->fetch() ?: [];
    $data = [];
    foreach ($columns as $key => $column) {
        $data[$key] = (bool) ($row[$column] ?? true);
    }
    api_json(['ok' => true, 'data' => $data]);
}

api_error('Unknown action.', 404);
