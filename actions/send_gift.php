<?php
require dirname(__DIR__) . '/app/bootstrap.php';

$user = require_auth();
require_post();

$conversationId = int_input('conversation_id');

try {
    wallet_send_gift((int) $user['id'], int_input('recipient_id'), $conversationId, int_input('gift_id'));
    flash('success', 'Gift sent securely.');
} catch (InvalidArgumentException $e) {
    flash('danger', $e->getMessage());
} catch (Throwable $e) {
    error_log('Gift send failed: ' . $e->getMessage());
    flash('danger', 'Gift could not be sent.');
}

redirect('messages.php' . ($conversationId ? '?conversation_id=' . $conversationId : ''));
