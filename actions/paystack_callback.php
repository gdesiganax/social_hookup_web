<?php
require dirname(__DIR__) . '/app/bootstrap.php';

// Paystack sends the payer's browser here after checkout. Verification is a
// server-to-server check of the reference with Paystack and is idempotent, so
// it is safe without a website session. That matters for payments started in
// the mobile app, whose users are not signed in to the website.
$reference = trim((string) ($_GET['reference'] ?? $_GET['trxref'] ?? ''));
$isTransport = strpos($reference, 'transport_') === 0;
$ok = false;
$message = 'Payment verification failed.';

try {
    $result = verify_paystack_reference($reference);
    if ($isTransport) {
        $payment = transport_find_by_reference($reference);
        $ok = $payment && in_array($payment['status'], ['awaiting_arrival', 'released'], true);
        $message = $ok
            ? 'Transport payment received. The money is held safely until your recipient confirms arrival with your arrival code.'
            : 'Payment is not complete yet. If you were charged, it will update automatically within a few minutes.';
    } else {
        $ok = $result['newly_paid'];
        $message = $ok ? 'Wallet funded successfully.' : 'Payment already processed or not successful yet.';
    }
} catch (Throwable $e) {
    $message = $e instanceof RuntimeException ? $e->getMessage() : $message;
}

if (!$isTransport && current_user()) {
    flash($ok ? 'success' : 'danger', $message);
    redirect('wallet.php');
}

$siteName = (string) config_value('app.name', 'HookUp');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($siteName) ?> payment</title>
  <style>
    body { font-family: system-ui, Arial, sans-serif; background: #fff5f8; color: #2b1d24; margin: 0; display: grid; place-items: center; min-height: 100vh; }
    .card { background: #fff; max-width: 420px; margin: 24px; padding: 32px 28px; border-radius: 16px; box-shadow: 0 8px 30px rgba(233, 30, 99, .12); text-align: center; }
    .icon { font-size: 48px; }
    h1 { font-size: 22px; margin: 12px 0 8px; }
    p { line-height: 1.5; color: #5b4a52; }
  </style>
</head>
<body>
  <div class="card">
    <div class="icon"><?= $ok ? '&#9989;' : '&#8987;' ?></div>
    <h1><?= $ok ? 'Payment successful' : 'Payment pending' ?></h1>
    <p><?= e($message) ?></p>
    <p>You can close this page and return to the <?= e($siteName) ?> app.</p>
  </div>
</body>
</html>
