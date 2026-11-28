<?php

declare(strict_types=1);

require __DIR__ . '/_resource.php';

$action = (string) ($_GET['action'] ?? api_input()['action'] ?? '');

if ($action === 'feed' && api_method() === 'GET') {
    $viewer = api_auth_user(true);
    $limit = max(1, min(50, api_int('limit', 10)));
    $offset = max(0, api_int('offset', 0));
    api_json(['ok' => true, 'data' => get_posts($limit, $offset, (int) $viewer['id']), 'limit' => $limit, 'offset' => $offset]);
}

if ($action === 'show' && api_method() === 'GET') {
    $viewer = api_auth_user(true);
    $post = get_post_for_viewer(api_int('id'), (int) $viewer['id']);
    if (!$post) {
        api_error('Post not found.', 404);
    }
    api_json(['ok' => true, 'data' => $post]);
}

/** Audience fields for a new or edited post; responds 422 on invalid input. */
function api_post_audience(array $input): array
{
    if (!locations_ready()) {
        return [];
    }
    try {
        return post_audience_from_input($input);
    } catch (InvalidArgumentException $e) {
        api_error($e->getMessage(), 422);
    }
}

function api_insert_post(array $user, string $body, ?array $upload, array $audience): void
{
    $data = [
        'user_id' => (int) $user['id'],
        'body' => $body,
        'media_type' => $upload['media_type'] ?? null,
        'media_url' => $upload['media_url'] ?? null,
    ] + $audience;
    $fields = array_keys($data);
    $stmt = db()->prepare(
        'INSERT INTO posts (' . implode(', ', $fields) . ') VALUES (:' . implode(', :', $fields) . ')'
    );
    $stmt->execute($data);
    $row = api_row_by_id('posts', 'id', (int) db()->lastInsertId()) ?: [];
    if ($audience) {
        $row['audience_label'] = post_audience_label($row);
    }
    api_json(['ok' => true, 'data' => $row], 201);
}

// Create a post (with or without an image). Members always post as
// themselves; the audience is validated against the location catalog.
if (api_method() === 'POST' && ($action === 'create' || !empty($_FILES['post_media']) || ($action === '' && api_int('id') === 0))) {
    $user = api_auth_user(true);
    $input = api_input();
    $body = trim((string) ($input['body'] ?? $input['content'] ?? ''));
    if (mb_strlen($body) < 3) {
        api_error('Write a little more before posting.');
    }
    $audience = api_post_audience($input);

    $upload = null;
    if (!empty($_FILES['post_media'])) {
        try {
            $upload = save_uploaded_media('post_media', 'posts', true);
        } catch (RuntimeException $e) {
            api_error($e->getMessage(), 422);
        }
        if (!$upload) {
            api_error('Choose an image to upload.');
        }
    }

    api_insert_post($user, $body, $upload, $audience);
}

// Change who can see one of your posts.
if ($action === 'audience' && in_array(api_method(), ['POST', 'PATCH'], true)) {
    $user = api_auth_user(true);
    $postId = api_int('id') ?: api_int('post_id');
    $post = $postId > 0 ? api_row_by_id('posts', 'id', $postId) : null;
    if (!$post || $post['deleted_at'] !== null) {
        api_error('Post not found.', 404);
    }
    if ((int) $post['user_id'] !== (int) $user['id'] && !api_is_admin($user)) {
        api_error('You can only change your own posts.', 403);
    }
    if (!locations_ready()) {
        api_error('Post locations are not available yet.', 503);
    }
    $audience = api_post_audience(api_input());
    db()->prepare(
        'UPDATE posts SET audience = :audience, target_country_code = :target_country_code,
                target_region = :target_region, target_locality = :target_locality
         WHERE id = :id'
    )->execute($audience + ['id' => $postId]);
    $row = api_row_by_id('posts', 'id', $postId) ?: [];
    $row['audience_label'] = post_audience_label($row);
    api_json(['ok' => true, 'data' => $row]);
}

api_handle_resource([
    'table' => 'posts',
    'primary_key' => 'id',
    'filters' => ['id', 'user_id', 'media_type'],
    'owner_column' => 'user_id',
    'create' => ['user_id', 'body', 'media_type', 'media_url'],
    'update' => ['body', 'media_type', 'media_url'],
]);
