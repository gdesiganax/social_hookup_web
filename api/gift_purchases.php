<?php

declare(strict_types=1);

require __DIR__ . '/_resource.php';

$action = (string) ($_GET['action'] ?? api_input()['action'] ?? '');

if ($action === 'conversation' && api_method() === 'GET') {
    $user = api_auth_user(true);
    $conversationId = api_int('conversation_id');
    if ($conversationId <= 0 || !user_can_access_conversation($conversationId, (int) $user['id'])) {
        api_error('Conversation not found.', 404);
    }
    api_json(['ok' => true, 'data' => get_conversation_gifts($conversationId, (int) $user['id'])]);
}

if ($action === 'send' && api_method() === 'POST') {
    $user = api_auth_user(true);
    $input = api_input();
    try {
        $purchaseId = wallet_send_gift(
            (int) $user['id'],
            (int) ($input['recipient_id'] ?? 0),
            (int) ($input['conversation_id'] ?? 0),
            (int) ($input['gift_id'] ?? 0)
        );
    } catch (InvalidArgumentException $e) {
        api_error($e->getMessage(), 422);
    } catch (Throwable $e) {
        error_log('Gift send failed: ' . $e->getMessage());
        api_error('Gift could not be sent.', 500);
    }
    api_json(['ok' => true, 'gift_purchase_id' => $purchaseId], 201);
}

api_handle_resource([
    'table' => 'gift_purchases',
    'primary_key' => 'id',
    'admin_only' => true,
    'filters' => ['id', 'conversation_id', 'gift_id', 'sender_id', 'recipient_id', 'status'],
    'owner_column' => 'sender_id',
    'create' => ['conversation_id', 'gift_id', 'sender_id', 'recipient_id', 'price', 'redeemable_amount', 'status'],
    'update' => ['status'],
]);
