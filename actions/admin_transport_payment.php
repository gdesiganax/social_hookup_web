<?php
require dirname(__DIR__) . '/app/bootstrap.php';

$admin = require_admin();
require_post();

$paymentId = int_input('payment_id');
$action = text_input('action', 20);
$note = text_input('note', 255);

if ($paymentId <= 0 || !in_array($action, ['release', 'refund'], true)) {
    flash('danger', 'Invalid transport payment action.');
    redirect('admin/transport-payments.php');
}

try {
    if ($action === 'release') {
        admin_release_transport_payment($admin, $paymentId, $note);
        flash('success', 'Transport payment released to the recipient\'s wallet.');
    } else {
        admin_refund_transport_payment($admin, $paymentId, $note);
        flash('success', 'Refund requested from Paystack. The payer will be refunded to their original payment method.');
    }
} catch (Throwable $e) {
    flash('danger', $e instanceof RuntimeException ? $e->getMessage() : 'Transport payment could not be updated.');
}

redirect('admin/transport-payments.php');
