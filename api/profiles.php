<?php

declare(strict_types=1);

require __DIR__ . '/_resource.php';

$action = (string) ($_GET['action'] ?? api_input()['action'] ?? '');

if ($action === 'discovery' && api_method() === 'GET') {
    $gender = in_array(($_GET['gender'] ?? $_GET['meet'] ?? ''), ['female', 'male', 'everyone'], true) ? (string) ($_GET['gender'] ?? $_GET['meet']) : '';
    $city = trim((string) ($_GET['city'] ?? ''));
    $limit = max(1, min(24, api_int('limit', 12)));
    // Paging: pass the same seed with a growing offset.
    $seed = isset($_GET['seed']) && $_GET['seed'] !== '' ? api_int('seed') : null;
    api_json(['ok' => true, 'data' => get_discovery_profiles($gender, $city, $limit, max(0, api_int('offset', 0)), $seed)]);
}

if ($action === 'public' && api_method() === 'GET') {
    $user = api_auth_user(true);
    $search = trim((string) ($_GET['search'] ?? ''));
    $gender = in_array(($_GET['gender'] ?? ''), ['female', 'male', 'everyone'], true) ? (string) $_GET['gender'] : '';
    $city = trim((string) ($_GET['city'] ?? ''));
    api_json(['ok' => true, 'data' => get_public_profiles((int) $user['id'], api_int('limit', 12), $search, $gender, $city)]);
}

if ($action === 'me' && api_method() === 'GET') {
    $user = api_auth_user(true);
    api_json(['ok' => true, 'data' => get_profile((int) $user['id'])]);
}

// Change your own profile photo (multipart field "avatar_file"). Uses the same
// upload checks as the website's profile form: images only, 8MB max, real
// content type verified on the server.
if ($action === 'avatar' && api_method() === 'POST') {
    $user = api_auth_user(true);
    $userId = (int) $user['id'];
    if (!get_profile($userId)) {
        api_error('Complete your profile before adding a photo.', 409);
    }
    try {
        $upload = save_uploaded_media('avatar_file', 'avatars', true);
    } catch (RuntimeException $e) {
        api_error($e->getMessage(), 422);
    }
    if (!$upload) {
        api_error('Choose an image to upload.', 422);
    }
    db()->prepare('UPDATE profiles SET avatar_url = :avatar_url, updated_at = NOW() WHERE user_id = :user_id')
        ->execute(['avatar_url' => $upload['media_url'], 'user_id' => $userId]);
    api_json(['ok' => true, 'data' => get_profile($userId)]);
}

api_handle_resource([
    'table' => 'profiles',
    'primary_key' => 'user_id',
    'public_get' => true,
    'filters' => ['user_id', 'username', 'city', 'gender', 'looking_for', 'is_featured'],
    'owner_column' => 'user_id',
    'create' => ['user_id', 'display_name', 'username', 'age', 'city', 'gender', 'looking_for', 'profile_visibility', 'bio', 'avatar_url', 'is_featured'],
    'update' => ['display_name', 'username', 'age', 'city', 'gender', 'looking_for', 'profile_visibility', 'bio', 'avatar_url'],
]);

