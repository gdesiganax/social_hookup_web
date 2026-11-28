<?php

declare(strict_types=1);

require __DIR__ . '/_resource.php';

$action = (string) ($_GET['action'] ?? api_input()['action'] ?? '');

if ($action === 'request' && api_method() === 'POST') {
    $user = api_auth_user(true);
    $input = api_input();
    try {
        $result = wallet_request_withdrawal(
            (int) $user['id'],
            $input['amount'] ?? null,
            (string) ($input['payout_method'] ?? ''),
            (string) ($input['payout_details'] ?? ''),
            isset($input['idempotency_key']) ? (string) $input['idempotency_key'] : null
        );
    } catch (InvalidArgumentException $e) {
        api_error($e->getMessage());
    } catch (Throwable $e) {
        error_log('Withdrawal request failed: ' . $e->getMessage());
        api_error('Withdrawal request failed.', 500);
    }
    api_json(['ok' => true, 'id' => $result['id'], 'reference' => $result['reference'], 'duplicate' => $result['duplicate']], $result['duplicate'] ? 200 : 201);
}

api_handle_resource([
    'table' => 'withdrawal_requests',
    'primary_key' => 'id',
    'filters' => ['id', 'user_id', 'wallet_account_id', 'status'],
    'owner_column' => 'user_id',
    'admin_write' => true,
    'create' => ['user_id', 'wallet_account_id', 'amount', 'payout_method', 'payout_details', 'status'],
    'update' => ['status', 'reviewed_at'],
]);

