<?php
require dirname(__DIR__) . '/app/bootstrap.php';

$user = require_auth();
require_post();

$body = text_input('body', 1000);
$upload = null;

if ($body === '' || mb_strlen($body) < 3) {
    flash('danger', 'Write a little more before posting.');
    redirect('dashboard.php');
}

$audience = [];
if (locations_ready()) {
    try {
        $audience = post_audience_from_input($_POST);
    } catch (InvalidArgumentException $e) {
        flash('danger', $e->getMessage());
        redirect('dashboard.php');
    }
}

try {
    $upload = save_uploaded_media('post_media', 'posts');
} catch (RuntimeException $e) {
    flash('danger', $e->getMessage());
    redirect('dashboard.php');
}

$data = [
    'user_id' => (int) $user['id'],
    'body' => $body,
    'media_type' => $upload['media_type'] ?? null,
    'media_url' => $upload['media_url'] ?? null,
] + $audience;
$fields = array_keys($data);
$stmt = db()->prepare('INSERT INTO posts (' . implode(', ', $fields) . ') VALUES (:' . implode(', :', $fields) . ')');
$stmt->execute($data);

flash('success', ($audience['audience'] ?? 'general') === 'location'
    ? 'Your post is live for members in ' . post_audience_label($audience) . '.'
    : 'Your post is live.');
redirect('dashboard.php');
