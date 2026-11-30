<?php

declare(strict_types=1);

/**
 * Sends "someone is online" engagement push notifications.
 *
 * CLI only. Schedule it with cron / Task Scheduler, for example every 15 minutes:
 *   0,15,30,45 9-21 * * * php /path/to/Hookup/cron/send_engagement_notifications.php >> /path/to/logs/push.log 2>&1
 *
 * Options:
 *   --dry-run   List who would be notified without sending or updating anything.
 *
 * Tunables (environment variables, all optional):
 *   ENGAGEMENT_PUSH_COOLDOWN_MINUTES   Minimum gap between two nudges to one user (default 360).
 *   ENGAGEMENT_PUSH_ONLINE_MINUTES     A user counts as online if seen within this window (default 5,
 *                                      same window as profile_is_online()).
 *   ENGAGEMENT_PUSH_ACTIVE_MINUTES     Skip users who used the app within this window - they are already
 *                                      engaged (default 15).
 *   ENGAGEMENT_PUSH_CHAT_MINUTES       Skip users who sent a chat message within this window (default 60).
 *   ENGAGEMENT_PUSH_BATCH              Maximum users notified per run (default 200).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

function engagement_env_int(string $name, int $default, int $min, int $max): int
{
    $value = getenv($name);
    if ($value === false || $value === '' || !is_numeric($value)) {
        return $default;
    }
    return max($min, min($max, (int) $value));
}

function engagement_log(string $message): void
{
    fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL);
}

$dryRun = in_array('--dry-run', $argv ?? [], true);
$cooldownMinutes = engagement_env_int('ENGAGEMENT_PUSH_COOLDOWN_MINUTES', 360, 30, 10080);
$onlineMinutes = engagement_env_int('ENGAGEMENT_PUSH_ONLINE_MINUTES', 5, 1, 60);
$activeMinutes = max($onlineMinutes + 1, engagement_env_int('ENGAGEMENT_PUSH_ACTIVE_MINUTES', 15, 2, 240));
$chatMinutes = engagement_env_int('ENGAGEMENT_PUSH_CHAT_MINUTES', 60, 0, 1440);
$batchSize = engagement_env_int('ENGAGEMENT_PUSH_BATCH', 200, 1, 2000);

if (!db_column_exists('users', 'last_seen_at')) {
    engagement_log('users.last_seen_at is missing. Run database/migration_2026_10_13_user_presence.sql.');
    exit(1);
}
if (!push_tables_ready()) {
    engagement_log('Push tables are missing. Run database/migration_2026_11_25_push_notifications.sql.');
    exit(1);
}
if (!$dryRun && !PushNotifications::isConfigured()) {
    engagement_log('Firebase credentials are not configured (FIREBASE_CREDENTIALS_PATH). Nothing sent.');
    exit(1);
}

// Prevent overlapping runs from double-sending.
$lockHandle = fopen(APP_ROOT . '/storage/engagement_push.lock', 'c');
if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    engagement_log('Another run is in progress. Exiting.');
    exit(0);
}

$now = time();
// Compared with stored DATETIMEs, which are UTC.
$onlineCutoff = gmdate('Y-m-d H:i:s', $now - $onlineMinutes * 60);
$activeCutoff = gmdate('Y-m-d H:i:s', $now - $activeMinutes * 60);
$cooldownCutoff = gmdate('Y-m-d H:i:s', $now - $cooldownMinutes * 60);
$chatCutoff = gmdate('Y-m-d H:i:s', $now - $chatMinutes * 60);

// Cheap early exit: no notifications when nobody is online.
$onlineStmt = db()->prepare(
    "SELECT COUNT(*) FROM users
     WHERE status = 'active' AND deleted_at IS NULL AND role = 'member' AND last_seen_at >= :online_cutoff"
);
$onlineStmt->execute(['online_cutoff' => $onlineCutoff]);
$onlineCount = (int) $onlineStmt->fetchColumn();
if ($onlineCount === 0) {
    engagement_log('Nobody is online. Nothing to send.');
    exit(0);
}

// Candidates: opted in, have a device, outside their cooldown, not currently
// using the app, not chatting recently, and at least one *other* member online.
$candidateSql =
    "SELECT u.id
     FROM users u
     WHERE u.status = 'active'
       AND u.deleted_at IS NULL
       AND u.engagement_notifications_enabled = 1
       AND (u.last_engagement_push_at IS NULL OR u.last_engagement_push_at < :cooldown_cutoff)
       AND (u.last_seen_at IS NULL OR u.last_seen_at < :active_cutoff)
       AND EXISTS (SELECT 1 FROM device_tokens dt WHERE dt.user_id = u.id)
       AND EXISTS (
         SELECT 1 FROM users o
         WHERE o.id <> u.id AND o.status = 'active' AND o.deleted_at IS NULL
           AND o.role = 'member' AND o.last_seen_at >= :online_cutoff
       )";
$params = [
    'cooldown_cutoff' => $cooldownCutoff,
    'active_cutoff' => $activeCutoff,
    'online_cutoff' => $onlineCutoff,
];
if ($chatMinutes > 0) {
    $candidateSql .= "
       AND NOT EXISTS (
         SELECT 1 FROM messages m
         WHERE m.sender_id = u.id AND m.created_at >= :chat_cutoff
       )";
    $params['chat_cutoff'] = $chatCutoff;
}
$candidateSql .= '
     ORDER BY u.last_engagement_push_at IS NOT NULL, u.last_engagement_push_at ASC
     LIMIT ' . $batchSize;

$candidateStmt = db()->prepare($candidateSql);
$candidateStmt->execute($params);
$candidateIds = array_map('intval', $candidateStmt->fetchAll(PDO::FETCH_COLUMN));

if (!$candidateIds) {
    engagement_log("{$onlineCount} member(s) online, but no eligible recipients.");
    exit(0);
}

if ($dryRun) {
    engagement_log("[dry-run] {$onlineCount} member(s) online. Would notify user ids: " . implode(', ', $candidateIds));
    exit(0);
}

$messages = [
    ['Someone is online!', 'Why not start a conversation?'],
    ['People are online', 'There are people online waiting to connect with you.'],
    ['Say hello', 'Your next interesting conversation could be one message away!'],
    ["Don't miss out!", 'Connect with someone from the community.'],
    ['The community is active', 'Members are online right now. Jump in and say hi!'],
];

// Atomically claims the user's cooldown slot so concurrent runs cannot double-send.
$claimStmt = db()->prepare(
    'UPDATE users SET last_engagement_push_at = NOW()
     WHERE id = :id AND (last_engagement_push_at IS NULL OR last_engagement_push_at < :cooldown_cutoff)'
);
$tokensStmt = db()->prepare('SELECT token FROM device_tokens WHERE user_id = :user_id');

$sent = 0;
$invalid = 0;
$failed = 0;
foreach ($candidateIds as $userId) {
    $claimStmt->execute(['id' => $userId, 'cooldown_cutoff' => $cooldownCutoff]);
    if ($claimStmt->rowCount() !== 1) {
        continue;
    }

    $tokensStmt->execute(['user_id' => $userId]);
    $tokens = $tokensStmt->fetchAll(PDO::FETCH_COLUMN);
    [$title, $body] = $messages[random_int(0, count($messages) - 1)];

    foreach ($tokens as $token) {
        $result = PushNotifications::send((string) $token, $title, $body, [
            'type' => 'engagement',
            'screen' => 'home',
        ]);
        if ($result === 'sent') {
            $sent++;
        } elseif ($result === 'invalid_token') {
            push_delete_token((string) $token);
            $invalid++;
        } else {
            $failed++;
        }
    }
}

engagement_log(sprintf(
    '%d member(s) online, %d candidate(s): %d sent, %d invalid token(s) removed, %d failed.',
    $onlineCount,
    count($candidateIds),
    $sent,
    $invalid,
    $failed
));
