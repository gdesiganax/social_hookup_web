<?php
require dirname(__DIR__) . '/app/bootstrap.php';

// Website actions on a transport payment; the rules (who may do what, code
// attempts, escrow release) live in app/Transport.php and match the app API.
$user = require_auth();
require_post();

$id = int_input('id');
$action = text_input('action', 20);
$back = 'transport.php#payment-' . $id;

try {
    if ($action === 'confirm_arrival') {
        $payment = confirm_transport_arrival($user, $id, text_input('code', 10));
        flash('success', money_naira((float) $payment['recipient_amount']) . ' has been added to your wallet.');
    } elseif ($action === 'dispute') {
        dispute_transport_payment($user, $id, text_input('reason', 255));
        flash('success', 'Sent to support. The money stays on hold until it is resolved.');
    } elseif ($action === 'accept') {
        accept_transport_payment($user, $id);
        flash('success', 'Accepted. Ask for the arrival code when you arrive to receive the money.');
    } elseif ($action === 'reverse') {
        $payment = reverse_transport_payment($user, $id);
        flash('success', money_naira((float) $payment['amount']) . ' is back in your wallet.');
    } elseif ($action === 'cancel') {
        cancel_transport_payment($user, $id);
        flash('success', 'Payment cancelled.');
    } elseif ($action === 'verify') {
        $payment = transport_find($id);
        if (!$payment || (int) $payment['payer_id'] !== (int) $user['id']) {
            throw new InvalidArgumentException('Transport payment not found.');
        }
        verify_transport_payment_and_notify((string) $payment['reference']);
        $row = transport_payment_for_user($id, (int) $user['id']);
        flash(($row['status'] ?? '') === 'initiated' ? 'warning' : 'success', ($row['status'] ?? '') === 'initiated'
            ? 'Payment not received yet. Complete it on the Paystack page.'
            : 'Payment received. Share your arrival code when you meet.');
    } else {
        throw new InvalidArgumentException('Unknown action.');
    }
} catch (InvalidArgumentException $e) {
    flash('danger', $e->getMessage());
} catch (Throwable $e) {
    error_log('Transport web action failed: ' . $e->getMessage());
    flash('danger', 'Something went wrong. Please try again.');
}

redirect($back);
