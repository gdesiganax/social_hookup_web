<?php

declare(strict_types=1);

require __DIR__ . '/_resource.php';

$action = (string) ($_GET['action'] ?? api_input()['action'] ?? '');

if ($action === 'public' && api_method() === 'GET') {
    api_auth_user(true);
    $userId = api_int('user_id');
    if ($userId <= 0) {
        api_error('user_id is required.');
    }
    api_json(['ok' => true, 'data' => get_profile_media($userId, false)]);
}

// Share an image or video on your profile (multipart "media_file", optional
// caption and visibility). Same checks and storage as the website's profile
// form (actions/create_media.php).
if ($action === 'upload' && api_method() === 'POST') {
    $user = api_auth_user(true);
    $caption = mb_substr(trim((string) ($_POST['caption'] ?? '')), 0, 180);
    $visibility = in_array(($_POST['visibility'] ?? ''), ['public', 'private'], true) ? (string) $_POST['visibility'] : 'public';
    try {
        $upload = save_uploaded_media('media_file', 'profiles');
    } catch (RuntimeException $e) {
        api_error($e->getMessage(), 422);
    }
    if (!$upload) {
        api_error('Choose an image or video to upload.', 422);
    }
    db()->prepare(
        'INSERT INTO profile_media (user_id, media_type, media_url, caption, visibility)
         VALUES (:user_id, :media_type, :media_url, :caption, :visibility)'
    )->execute([
        'user_id' => (int) $user['id'],
        'media_type' => $upload['media_type'],
        'media_url' => $upload['media_url'],
        'caption' => $caption,
        'visibility' => $visibility,
    ]);
    $id = (int) db()->lastInsertId();
    api_json(['ok' => true, 'data' => api_row_by_id('profile_media', 'id', $id)], 201);
}

// Public videos from the last 24 hours (Recent Videos). Page with before_id.
if ($action === 'recent_videos' && api_method() === 'GET') {
    $user = api_auth_user(true);
    api_json(['ok' => true, 'data' => get_recent_public_videos((int) $user['id'], api_int('limit', 20), api_int('before_id', 0))]);
}

api_handle_resource([
    'table' => 'profile_media',
    'primary_key' => 'id',
    'filters' => ['id', 'user_id', 'media_type', 'visibility'],
    'owner_column' => 'user_id',
    'create' => ['user_id', 'media_type', 'media_url', 'caption', 'visibility'],
    'update' => ['media_type', 'media_url', 'caption', 'visibility'],
]);
