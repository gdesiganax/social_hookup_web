<?php

declare(strict_types=1);

require __DIR__ . '/_resource.php';

$action = (string) ($_GET['action'] ?? api_input()['action'] ?? '');

if ($action === 'for_post' && api_method() === 'GET') {
    $viewer = api_auth_user(true);
    $postId = api_int('post_id');
    if ($postId <= 0) {
        api_error('post_id is required.');
    }
    if (!viewer_can_see_post($postId, (int) $viewer['id'])) {
        api_error('Post not found.', 404);
    }
    api_json(['ok' => true, 'data' => get_post_comments($postId, api_int('limit', 25))]);
}

if (api_method() === 'POST' && api_int('id') === 0) {
    $user = api_auth_user(true);
    $input = api_input();
    $postId = (int) ($input['post_id'] ?? 0);
    $body = mb_substr(trim((string) ($input['body'] ?? '')), 0, 500);
    if ($postId <= 0 || $body === '') {
        api_error('post_id and body are required.');
    }
    if (!viewer_can_see_post($postId, (int) $user['id'])) {
        api_error('Post not found.', 404);
    }
    db()->prepare('INSERT INTO post_comments (post_id, user_id, body) VALUES (:post_id, :user_id, :body)')
        ->execute(['post_id' => $postId, 'user_id' => (int) $user['id'], 'body' => $body]);
    $commentId = (int) db()->lastInsertId();
    notify_post_commented($postId, $commentId, (int) $user['id'], $body);
    api_json(['ok' => true, 'data' => api_row_by_id('post_comments', 'id', $commentId)], 201);
}

api_handle_resource([
    'table' => 'post_comments',
    'primary_key' => 'id',
    'filters' => ['id', 'post_id', 'user_id'],
    'owner_column' => 'user_id',
    'create' => ['post_id', 'user_id', 'body'],
    'update' => ['body'],
]);

