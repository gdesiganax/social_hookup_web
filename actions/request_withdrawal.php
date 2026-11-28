<?php
require dirname(__DIR__) . '/app/bootstrap.php';

$user = require_auth();
require_post();

$conversationId = int_input('conversation_id');
$back = ($_POST['return'] ?? '') === 'wallet' ? 'wallet.php' : 'messages.php' . ($conversationId ? '?conversation_id=' . $conversationId : '');

try {
    $result = wallet_request_withdrawal(
        (int) $user['id'],
        $_POST['amount'] ?? '',
        text_input('payout_method', 80),
        text_input('payout_details', 255),
        text_input('idempotency_key', 64) ?: null
    );
    flash('success', $result['duplicate']
        ? 'This withdrawal request was already submitted (' . $result['reference'] . ').'
        : 'Withdrawal request ' . $result['reference'] . ' submitted for review.');
} catch (InvalidArgumentException $e) {
    flash('danger', $e->getMessage());
} catch (Throwable $e) {
    error_log('Withdrawal request failed: ' . $e->getMessage());
    flash('danger', 'Withdrawal request failed.');
}

redirect($back);
