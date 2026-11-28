<?php
require dirname(__DIR__) . '/app/bootstrap.php';

$user = require_auth();
require_post();

$amount = $_POST['amount'] ?? '';
$conversationId = int_input('conversation_id');
$redirectBack = ($_POST['return'] ?? '') === 'wallet' ? 'wallet.php' : 'messages.php' . ($conversationId ? '?conversation_id=' . $conversationId : '');

try {
    $topup = create_wallet_topup($user, $amount);
    if ($topup['authorization_url'] === '') {
        throw new RuntimeException('Paystack did not return a checkout URL.');
    }
    header('Location: ' . $topup['authorization_url']);
    exit;
} catch (Throwable $e) {
    flash('danger', $e instanceof RuntimeException || $e instanceof InvalidArgumentException ? $e->getMessage() : 'Wallet funding could not be started.');
    redirect($redirectBack);
}
