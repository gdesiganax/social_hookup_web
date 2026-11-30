<?php

declare(strict_types=1);

/**
 * In-app notification centre + phone push for activity that concerns a member
 * (messages, likes, comments, matches, gifts, transport payments, wallet and
 * account events).
 *
 * Every notification is one row in `notifications`; the same row is shown in
 * the app's notification centre and pushed through FCM (PushNotifications).
 * A unique (user_id, dedupe_key) makes delivery idempotent: replays of the
 * same event never create a second notification or a second push.
 *
 * Notifying is best effort and never throws, so it can never undo or block
 * the action (message, payment, ...) that triggered it.
 */

const NOTIFICATION_CATEGORIES = ['messages', 'social', 'transactions', 'account'];
const NOTIFICATION_PUSH_MAX_ATTEMPTS = 3;

function notifications_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool) db()->query("SHOW TABLES LIKE 'notifications'")->fetchColumn();
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/** users column holding the push preference for a category; account alerts are always pushed. */
function notification_push_column(string $category): ?string
{
    $columns = [
        'messages' => 'push_messages_enabled',
        'social' => 'push_social_enabled',
        'transactions' => 'push_transactions_enabled',
    ];
    return $columns[$category] ?? null;
}

/**
 * Creates a notification and pushes it to the recipient's devices.
 *
 * @param array{user_id:int, actor_id?:?int, type:string, category:string, title:string,
 *              body:string, data?:array, dedupe_key:string, tag?:string} $n
 * @return int|null The new notification id, or null when skipped/duplicate.
 */
function notify_user(array $n): ?int
{
    try {
        if (!notifications_ready()) {
            return null;
        }
        $userId = (int) $n['user_id'];
        $actorId = isset($n['actor_id']) ? (int) $n['actor_id'] : null;
        if ($userId <= 0 || ($actorId !== null && $actorId === $userId)) {
            return null;
        }
        if (!in_array($n['category'], NOTIFICATION_CATEGORIES, true)) {
            throw new InvalidArgumentException('Unknown notification category ' . $n['category']);
        }

        $recipient = db()->prepare('SELECT id FROM users WHERE id = :id AND deleted_at IS NULL AND status = "active" LIMIT 1');
        $recipient->execute(['id' => $userId]);
        if (!$recipient->fetchColumn()) {
            return null;
        }

        $data = ($n['data'] ?? []) + ['type' => $n['type']];
        $stmt = db()->prepare(
            'INSERT IGNORE INTO notifications (user_id, actor_id, type, category, title, body, data, dedupe_key)
             VALUES (:user_id, :actor_id, :type, :category, :title, :body, :data, :dedupe_key)'
        );
        $stmt->execute([
            'user_id' => $userId,
            'actor_id' => $actorId ?: null,
            'type' => mb_substr((string) $n['type'], 0, 40),
            'category' => $n['category'],
            'title' => mb_substr((string) $n['title'], 0, 150),
            'body' => mb_substr((string) $n['body'], 0, 255),
            'data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'dedupe_key' => mb_substr((string) $n['dedupe_key'], 0, 190),
        ]);
        if ($stmt->rowCount() === 0) {
            return null; // Same event already notified.
        }

        $id = (int) db()->lastInsertId();
        deliver_notification_push($id, $n['tag'] ?? null);
        return $id;
    } catch (Throwable $e) {
        error_log('Notification failed (' . ($n['type'] ?? '?') . '): ' . $e->getMessage());
        return null;
    }
}

/**
 * Pushes one stored notification to every device of its recipient, honouring
 * the category preference. Records the outcome in push_status.
 */
function deliver_notification_push(int $notificationId, ?string $tag = null): string
{
    $stmt = db()->prepare(
        'SELECT n.*, u.push_messages_enabled, u.push_social_enabled, u.push_transactions_enabled
         FROM notifications n JOIN users u ON u.id = n.user_id WHERE n.id = :id LIMIT 1'
    );
    $stmt->execute(['id' => $notificationId]);
    $row = $stmt->fetch();
    if (!$row) {
        return 'skipped';
    }

    $status = 'skipped';
    $column = notification_push_column((string) $row['category']);
    $allowed = $column === null || (int) ($row[$column] ?? 1) === 1;

    $tokens = [];
    if ($allowed && push_tables_ready()) {
        $tokenStmt = db()->prepare('SELECT token FROM device_tokens WHERE user_id = :user_id');
        $tokenStmt->execute(['user_id' => (int) $row['user_id']]);
        $tokens = $tokenStmt->fetchAll(PDO::FETCH_COLUMN);
    }

    if ($allowed && $tokens && PushNotifications::isConfigured()) {
        $data = json_decode((string) $row['data'], true) ?: [];
        $data['notification_id'] = (string) $row['id'];
        $data['channel'] = 'activity';
        $sent = 0;
        $failed = 0;
        foreach ($tokens as $token) {
            $result = PushNotifications::send((string) $token, (string) $row['title'], (string) $row['body'], $data, [
                'channel_id' => 'activity',
                'priority' => 'high',
                'ttl' => 86400,
                'tag' => $tag,
            ]);
            if ($result === 'sent') {
                $sent++;
            } elseif ($result === 'invalid_token') {
                push_delete_token((string) $token);
            } else {
                $failed++;
            }
        }
        $status = $sent > 0 ? 'sent' : ($failed > 0 ? 'failed' : 'skipped');
    }

    db()->prepare('UPDATE notifications SET push_status = :status, push_attempts = push_attempts + 1 WHERE id = :id')
        ->execute(['status' => $status, 'id' => $notificationId]);
    return $status;
}

function notification_actor_name(int $userId): string
{
    $stmt = db()->prepare('SELECT display_name FROM profiles WHERE user_id = :id LIMIT 1');
    $stmt->execute(['id' => $userId]);
    $name = trim((string) $stmt->fetchColumn());
    return $name !== '' ? $name : 'Someone';
}

function notification_excerpt(string $text, int $length = 80): string
{
    $text = trim(preg_replace('/\s+/', ' ', $text));
    return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, $length - 1)) . '…' : $text;
}

// --- Activity events ---------------------------------------------------------

function notify_new_message(int $conversationId, int $messageId, int $senderId, string $body): void
{
    $stmt = db()->prepare('SELECT user_id FROM conversation_members WHERE conversation_id = :cid AND user_id <> :sender');
    $stmt->execute(['cid' => $conversationId, 'sender' => $senderId]);
    $sender = notification_actor_name($senderId);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $recipientId) {
        notify_user([
            'user_id' => (int) $recipientId,
            'actor_id' => $senderId,
            'type' => 'message',
            'category' => 'messages',
            'title' => $sender,
            'body' => notification_excerpt($body, 120),
            'data' => ['screen' => 'messages', 'conversation_id' => $conversationId],
            'dedupe_key' => 'message:' . $messageId,
            'tag' => 'conversation-' . $conversationId,
        ]);
    }
}

function notification_post(int $postId): ?array
{
    $stmt = db()->prepare('SELECT id, user_id, body FROM posts WHERE id = :id AND deleted_at IS NULL LIMIT 1');
    $stmt->execute(['id' => $postId]);
    $post = $stmt->fetch();
    return $post ?: null;
}

function notify_post_liked(int $postId, int $actorId): void
{
    $post = notification_post($postId);
    if (!$post) {
        return;
    }
    notify_user([
        'user_id' => (int) $post['user_id'],
        'actor_id' => $actorId,
        'type' => 'post_like',
        'category' => 'social',
        'title' => 'New like',
        'body' => notification_actor_name($actorId) . ' liked your post: "' . notification_excerpt((string) $post['body'], 60) . '"',
        'data' => ['screen' => 'post', 'post_id' => $postId],
        'dedupe_key' => 'post_like:' . $postId . ':' . $actorId,
    ]);
}

function notify_post_commented(int $postId, int $commentId, int $actorId, string $comment): void
{
    $post = notification_post($postId);
    if (!$post) {
        return;
    }
    $name = notification_actor_name($actorId);
    $ownerId = (int) $post['user_id'];
    $data = ['screen' => 'post', 'post_id' => $postId, 'comment_id' => $commentId];

    notify_user([
        'user_id' => $ownerId,
        'actor_id' => $actorId,
        'type' => 'post_comment',
        'category' => 'social',
        'title' => $name . ' commented on your post',
        'body' => notification_excerpt($comment, 120),
        'data' => $data,
        'dedupe_key' => 'comment:' . $commentId,
    ]);

    // Others in the thread get "replied" notifications.
    $others = db()->prepare(
        'SELECT DISTINCT user_id FROM post_comments
         WHERE post_id = :post_id AND deleted_at IS NULL AND user_id NOT IN (:owner, :actor) LIMIT 50'
    );
    $others->execute(['post_id' => $postId, 'owner' => $ownerId, 'actor' => $actorId]);
    foreach ($others->fetchAll(PDO::FETCH_COLUMN) as $userId) {
        notify_user([
            'user_id' => (int) $userId,
            'actor_id' => $actorId,
            'type' => 'comment_reply',
            'category' => 'social',
            'title' => $name . ' replied in a conversation you joined',
            'body' => notification_excerpt($comment, 120),
            'data' => $data,
            'dedupe_key' => 'comment:' . $commentId,
        ]);
    }
}

function notify_new_match(int $actorId, int $targetId): void
{
    notify_user([
        'user_id' => $targetId,
        'actor_id' => $actorId,
        'type' => 'match',
        'category' => 'social',
        'title' => "It's a match!",
        'body' => notification_actor_name($actorId) . ' matched with you. Say hello!',
        'data' => ['screen' => 'matches', 'user_id' => $actorId],
        'dedupe_key' => 'match:' . min($actorId, $targetId) . ':' . max($actorId, $targetId),
    ]);
}

function notify_gift_received(int $purchaseId): void
{
    $stmt = db()->prepare(
        'SELECT gp.*, gc.name AS gift_name FROM gift_purchases gp JOIN gift_catalog gc ON gc.id = gp.gift_id WHERE gp.id = :id'
    );
    $stmt->execute(['id' => $purchaseId]);
    $gift = $stmt->fetch();
    if (!$gift) {
        return;
    }
    notify_user([
        'user_id' => (int) $gift['recipient_id'],
        'actor_id' => (int) $gift['sender_id'],
        'type' => 'gift_received',
        'category' => 'transactions',
        'title' => 'You received a gift',
        'body' => notification_actor_name((int) $gift['sender_id']) . ' sent you ' . $gift['gift_name']
            . ' (' . naira((float) $gift['redeemable_amount']) . ' added to your gift balance).',
        'data' => ['screen' => 'messages', 'conversation_id' => (int) $gift['conversation_id']],
        'dedupe_key' => 'gift:' . $purchaseId,
    ]);
}

/**
 * Transport payment lifecycle: paid, released, disputed, refunded.
 */
function notify_transport_event(int $paymentId, string $event): void
{
    if ($event === 'released' || $event === 'refunded' || $event === 'reversed') {
        notify_admins_transport_completed($paymentId, $event);
    }
    try {
        $payment = transport_find($paymentId);
    } catch (Throwable $e) {
        return;
    }
    if (!$payment) {
        return;
    }
    $payerId = (int) $payment['payer_id'];
    $recipientId = (int) $payment['recipient_id'];
    $payer = notification_actor_name($payerId);
    $recipient = notification_actor_name($recipientId);
    $fare = naira((float) $payment['amount']);
    $net = naira((float) $payment['recipient_amount']);
    $data = ['screen' => 'transport', 'transport_payment_id' => $paymentId];

    $messages = [];
    if ($event === 'paid') {
        $messages[] = [$recipientId, $payerId, 'transport_paid', $payer . ' paid for your transport',
            $payer . ' paid ' . $fare . ' for your ride. ' . $net . ' reaches your wallet once you confirm arrival with their code.'];
        $messages[] = [$payerId, null, 'transport_payment_confirmed', 'Transport payment confirmed',
            'Your ' . $fare . ' payment for ' . $recipient . ' is held safely. Open the app to see your arrival code.'];
    } elseif ($event === 'released') {
        $messages[] = [$recipientId, null, 'transport_released', $net . ' added to your wallet',
            'Arrival confirmed. The transport payment from ' . $payer . ' is now in your wallet.'];
        $messages[] = [$payerId, $recipientId, 'transport_arrived', $recipient . ' has arrived',
            $recipient . ' confirmed arrival and your ' . $fare . ' transport payment was released.'];
    } elseif ($event === 'disputed') {
        foreach ([$payerId, $recipientId] as $userId) {
            $messages[] = [$userId, null, 'transport_disputed', 'Transport payment under review',
                'The ' . $fare . ' transport payment between ' . $payer . ' and ' . $recipient
                . ' is on hold while our team reviews it.'];
        }
    } elseif ($event === 'accepted') {
        $messages[] = [$payerId, $recipientId, 'transport_accepted', $recipient . ' accepted your transport payment',
            $recipient . ' accepted your ' . $fare . ' transport payment. Give them your arrival code when they arrive.'];
    } elseif ($event === 'reversed') {
        $messages[] = [$payerId, null, 'transport_reversed', $fare . ' returned to your wallet',
            'Your transport payment for ' . $recipient . ' was not accepted, so ' . $fare . ' is back in your available balance.'];
        $messages[] = [$recipientId, $payerId, 'transport_reversed', 'Transport payment reversed',
            $payer . ' reversed the ' . $fare . ' transport payment because it was not accepted within ' . TRANSPORT_REVERSAL_HOURS . ' hours.'];
    } elseif ($event === 'refunded') {
        $messages[] = [$payerId, null, 'transport_refunded', 'Transport payment refunded',
            (($payment['funding_source'] ?? 'paystack') === 'wallet'
                ? 'Your ' . $fare . ' transport payment was returned to your wallet after review.'
                : 'Your ' . naira((float) $payment['payable_amount']) . ' payment is being refunded to your original payment method.')];
        $messages[] = [$recipientId, null, 'transport_refunded', 'Transport payment refunded',
            'The ' . $fare . ' transport payment from ' . $payer . ' was refunded after review.'];
    } else {
        return;
    }

    foreach ($messages as [$userId, $actorId, $type, $title, $body]) {
        notify_user([
            'user_id' => $userId,
            'actor_id' => $actorId,
            'type' => $type,
            'category' => 'transactions',
            'title' => $title,
            'body' => $body,
            'data' => $data,
            'dedupe_key' => 'transport:' . $paymentId . ':' . $event,
            'tag' => 'transport-' . $paymentId,
        ]);
    }
}

function notify_wallet_topup(string $reference): void
{
    $stmt = db()->prepare('SELECT * FROM wallet_topups WHERE reference = :reference AND status = "success" LIMIT 1');
    $stmt->execute(['reference' => $reference]);
    $topup = $stmt->fetch();
    if (!$topup) {
        return;
    }
    notify_user([
        'user_id' => (int) $topup['user_id'],
        'type' => 'wallet_funded',
        'category' => 'transactions',
        'title' => 'Wallet funded',
        'body' => naira((float) $topup['amount']) . ' was added to your wallet.',
        'data' => ['screen' => 'wallet'],
        'dedupe_key' => 'topup:' . $reference,
    ]);
}

/** $status: requested, approved, paid or rejected. */
function notify_withdrawal_status(int $withdrawalId, string $status): void
{
    $stmt = db()->prepare('SELECT * FROM withdrawal_requests WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $withdrawalId]);
    $request = $stmt->fetch();
    if (!$request) {
        return;
    }
    $amount = naira((float) $request['amount']);
    $texts = [
        'requested' => ['Withdrawal request received', 'We received your ' . $amount . ' withdrawal request and will review it shortly.'],
        'approved' => ['Withdrawal approved', 'Your ' . $amount . ' withdrawal was approved and will be paid soon.'],
        'paid' => ['Withdrawal paid', 'Your ' . $amount . ' withdrawal has been paid to ' . $request['payout_method'] . '.'],
        'rejected' => ['Withdrawal rejected', 'Your ' . $amount . ' withdrawal was rejected and the money is back in your cash wallet.'],
    ];
    if (!isset($texts[$status])) {
        return;
    }
    notify_user([
        'user_id' => (int) $request['user_id'],
        'type' => 'withdrawal_' . $status,
        'category' => 'transactions',
        'title' => $texts[$status][0],
        'body' => $texts[$status][1],
        'data' => ['screen' => 'wallet', 'withdrawal_id' => $withdrawalId],
        'dedupe_key' => 'withdrawal:' . $withdrawalId . ':' . $status,
    ]);
}

function notify_verification_result(int $userId, bool $approved, string $reason = ''): void
{
    notify_user([
        'user_id' => $userId,
        'type' => $approved ? 'verification_approved' : 'verification_rejected',
        'category' => 'account',
        'title' => $approved ? 'You are verified' : 'Verification not approved',
        'body' => $approved
            ? 'Your identity verification was approved. A verified badge now shows on your profile.'
            : 'Your verification was not approved' . ($reason !== '' ? ': ' . $reason : '.') . ' You can submit it again.',
        'data' => ['screen' => 'profile'],
        // Each review is its own event.
        'dedupe_key' => 'verification:' . ($approved ? 'approved' : 'rejected') . ':' . date('YmdHis'),
    ]);
}

// --- Notification centre queries ------------------------------------------

function notifications_for_user(int $userId, int $limit = 30, int $beforeId = 0): array
{
    $sql = 'SELECT n.id, n.type, n.category, n.title, n.body, n.data, n.read_at, n.created_at,
                   n.actor_id, p.display_name AS actor_name, p.avatar_url AS actor_avatar_url
            FROM notifications n
            LEFT JOIN profiles p ON p.user_id = n.actor_id
            WHERE n.user_id = :user_id' . ($beforeId > 0 ? ' AND n.id < :before_id' : '') . '
            ORDER BY n.id DESC LIMIT ' . max(1, min(100, $limit));
    $params = ['user_id' => $userId];
    if ($beforeId > 0) {
        $params['before_id'] = $beforeId;
    }
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return array_map(function (array $row) {
        $row['id'] = (int) $row['id'];
        $row['actor_id'] = $row['actor_id'] !== null ? (int) $row['actor_id'] : null;
        $row['data'] = json_decode((string) $row['data'], true) ?: new stdClass();
        $row['is_read'] = $row['read_at'] !== null;
        return $row;
    }, $stmt->fetchAll());
}

function notifications_unread_count(int $userId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND read_at IS NULL');
    $stmt->execute(['user_id' => $userId]);
    return (int) $stmt->fetchColumn();
}

/** Marks the given ids (or all, when empty) as read. Only the owner's rows are touched. */
function notifications_mark_read(int $userId, array $ids = []): int
{
    $ids = array_values(array_filter(array_map('intval', $ids), function ($id) {
        return $id > 0;
    }));
    if (!$ids) {
        $stmt = db()->prepare('UPDATE notifications SET read_at = NOW() WHERE user_id = :user_id AND read_at IS NULL');
        $stmt->execute(['user_id' => $userId]);
        return $stmt->rowCount();
    }
    $ids = array_slice($ids, 0, 200);
    $placeholders = [];
    $params = ['user_id' => $userId];
    foreach ($ids as $index => $id) {
        $placeholders[] = ':id' . $index;
        $params['id' . $index] = $id;
    }
    $stmt = db()->prepare(
        'UPDATE notifications SET read_at = NOW()
         WHERE user_id = :user_id AND read_at IS NULL AND id IN (' . implode(', ', $placeholders) . ')'
    );
    $stmt->execute($params);
    return $stmt->rowCount();
}

/**
 * Website page for a notification, from the same `data` the app navigates
 * with (screen + ids), so both platforms open the same activity.
 */
function notification_web_path(array $data): string
{
    $screen = (string) ($data['screen'] ?? '');
    $id = function (string $key) use ($data): int {
        return max(0, (int) ($data[$key] ?? 0));
    };
    switch ($screen) {
        case 'messages':
            return $id('conversation_id') > 0 ? 'messages.php?conversation_id=' . $id('conversation_id') : 'messages.php';
        case 'post':
            return $id('post_id') > 0 ? 'post.php?id=' . $id('post_id') : 'dashboard.php';
        case 'transport':
            return 'transport.php' . ($id('transport_payment_id') > 0 ? '#payment-' . $id('transport_payment_id') : '');
        case 'wallet':
            return 'wallet.php';
        case 'matches':
            return 'matches.php';
        case 'profile':
            return 'profile.php';
        case 'dashboard':
            return 'dashboard.php';
        default:
            return 'notifications.php';
    }
}

/** Bootstrap icon for a notification row (website). */
function notification_icon(array $row): string
{
    $type = (string) ($row['type'] ?? '');
    if (strpos($type, 'transport') === 0) {
        return 'bi-car-front';
    }
    $icons = [
        'message' => 'bi-chat-heart',
        'post_like' => 'bi-hand-thumbs-up',
        'post_comment' => 'bi-chat-left-text',
        'comment_reply' => 'bi-reply',
        'match' => 'bi-heart',
        'gift_received' => 'bi-gift',
        'wallet_funded' => 'bi-wallet2',
    ];
    if (isset($icons[$type])) {
        return $icons[$type];
    }
    if (strpos($type, 'withdrawal') === 0) {
        return 'bi-bank';
    }
    return ($row['category'] ?? '') === 'account' ? 'bi-shield-check' : 'bi-bell';
}


/** Admin alert when a transport payment completes (released) or is refunded. */
function notify_admins_transport_completed(int $paymentId, string $event): void
{
    try {
        $payment = transport_find($paymentId);
        if (!$payment) {
            return;
        }
        $summaries = [
            'released' => 'A transport payment was completed and released to the recipient\'s wallet.',
            'refunded' => 'A transport payment was refunded to the payer.',
            'reversed' => 'The payer reversed a transport payment that was not accepted within ' . TRANSPORT_REVERSAL_HOURS . ' hours; the fare went back to their wallet.',
        ];
        notify_admins_financial('Transport payment ' . $event . ': ' . naira((float) $payment['amount']), $summaries[$event] ?? ('Transport payment ' . $event . '.'), [
            'Type' => 'Transport payment',
            'Status' => ucfirst($event),
            'Payer' => admin_user_label((int) $payment['payer_id']),
            'Recipient' => admin_user_label((int) $payment['recipient_id']),
            'Transport fare' => naira((float) $payment['amount']),
            'Platform commission' => naira((float) $payment['commission_amount']),
            'Recipient received' => $event === 'released' ? naira((float) $payment['recipient_amount']) : naira(0),
            'Paid from' => ($payment['funding_source'] ?? 'paystack') === 'wallet' ? 'Wallet' : 'Card (Paystack)',
            'Reference' => (string) $payment['reference'],
        ]);
    } catch (Throwable $e) {
        error_log('Transport admin alert failed: ' . $e->getMessage());
    }
}
