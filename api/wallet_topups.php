<?php

declare(strict_types=1);

require __DIR__ . '/_resource.php';

$action = (string) ($_GET['action'] ?? api_input()['action'] ?? '');

if ($action === 'mine' && api_method() === 'GET') {
    $user = api_auth_user(true);
    api_json(['ok' => true, 'data' => get_wallet_topups((int) $user['id'], api_int('limit', 20))]);
}

if ($action === 'fund' && api_method() === 'POST') {
    $user = api_auth_user(true);
    if (paystack_secret_key() === '') {
        api_error('Paystack is not configured.', 503);
    }
    try {
        $limits = wallet_topup_limits();
        $amount = parse_money_amount(api_input()['amount'] ?? null, $limits['min'], $limits['max'], 'top-up amount');
        api_json(['ok' => true, 'data' => initialize_paystack_topup((int) $user['id'], $amount)], 201);
    } catch (InvalidArgumentException $e) {
        api_error($e->getMessage(), 422);
    } catch (Throwable $e) {
        api_error($e->getMessage(), 502);
    }
}

// Re-check one of your own top-ups with Paystack (after returning from the
// checkout page). Crediting is idempotent: a verified payment is credited once.
if ($action === 'verify' && api_method() === 'POST') {
    $user = api_auth_user(true);
    $reference = trim((string) (api_input()['reference'] ?? ''));
    $stmt = db()->prepare('SELECT status FROM wallet_topups WHERE reference = :reference AND user_id = :user_id LIMIT 1');
    $stmt->execute(['reference' => $reference, 'user_id' => (int) $user['id']]);
    $status = $stmt->fetchColumn();
    if ($status === false) {
        api_error('Top-up not found.', 404);
    }
    if ($status !== 'success') {
        try {
            verify_paystack_wallet_topup_and_notify($reference);
        } catch (Throwable $e) {
            api_error('Could not verify the payment right now. Please try again shortly.', 502);
        }
    }
    $stmt = db()->prepare('SELECT reference, amount, fee_amount, payable_amount, status, paid_at, created_at FROM wallet_topups WHERE reference = :reference LIMIT 1');
    $stmt->execute(['reference' => $reference]);
    api_json(['ok' => true, 'data' => $stmt->fetch()]);
}

api_handle_resource([
    'table' => 'wallet_topups',
    'primary_key' => 'id',
    'filters' => ['id', 'user_id', 'reference', 'status', 'paystack_status'],
    'owner_column' => 'user_id',
    'admin_write' => true,
    'create' => ['user_id', 'amount', 'fee_amount', 'payable_amount', 'reference', 'access_code', 'authorization_url', 'status', 'paystack_status', 'provider_payload', 'paid_at'],
    'update' => ['status', 'paystack_status', 'provider_payload', 'paid_at'],
]);

