<?php
require dirname(__DIR__) . '/app/bootstrap.php';

$user = require_auth();
require_post();

$conversationId = int_input('conversation_id');
$back = ($_POST['return'] ?? '') === 'wallet' ? 'wallet.php' : 'messages.php' . ($conversationId ? '?conversation_id=' . $conversationId : '');

try {
    wallet_convert_gifts((int) $user['id'], $_POST['amount'] ?? '');
    flash('success', 'Gift balance converted to cash.');
} catch (InvalidArgumentException $e) {
    flash('danger', $e->getMessage());
} catch (Throwable $e) {
    flash('danger', 'Conversion failed.');
}

redirect($back);
