<?php

declare(strict_types=1);

function paystack_secret_key(): string
{
    return trim((string) config_value('paystack.secret_key', ''));
}

function paystack_fee_for(float $amount): float
{
    $percent = max(0.0, (float) config_value('paystack.transaction_charge_percent', 3));
    return round($amount * ($percent / 100), 2);
}

function paystack_request(string $method, string $endpoint, ?array $payload = null): array
{
    $secret = paystack_secret_key();
    if ($secret === '') {
        throw new RuntimeException('Paystack secret key is not configured.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('PHP cURL is required for Paystack payments.');
    }

    // PAYSTACK_BASE_URL exists only so the payment flow can be tested against
    // a local mock; leave it unset in production.
    $baseUrl = rtrim((string) (getenv('PAYSTACK_BASE_URL') ?: 'https://api.paystack.co'), '/');
    $ch = curl_init($baseUrl . $endpoint);
    $headers = [
        'Authorization: Bearer ' . $secret,
        'Cache-Control: no-cache',
    ];

    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);

    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    }

    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($raw === false || $raw === '') {
        throw new RuntimeException($error ?: 'Paystack did not return a response.');
    }

    $response = json_decode($raw, true);
    if (!is_array($response)) {
        throw new RuntimeException('Paystack returned an invalid response.');
    }

    if ($status < 200 || $status >= 300 || empty($response['status'])) {
        throw new RuntimeException((string) ($response['message'] ?? 'Paystack request failed.'));
    }

    return $response;
}

function create_wallet_topup(array $user, $amount): array
{
    $limits = wallet_topup_limits();
    $amount = parse_money_amount($amount, $limits['min'], $limits['max'], 'top-up amount');

    $fee = paystack_fee_for($amount);
    $payable = round($amount + $fee, 2);
    $reference = 'wallet_' . (int) $user['id'] . '_' . bin2hex(random_bytes(10));

    $stmt = db()->prepare(
        'INSERT INTO wallet_topups (user_id, amount, fee_amount, payable_amount, reference, status)
         VALUES (:user_id, :amount, :fee_amount, :payable_amount, :reference, "pending")'
    );
    $stmt->execute([
        'user_id' => (int) $user['id'],
        'amount' => $amount,
        'fee_amount' => $fee,
        'payable_amount' => $payable,
        'reference' => $reference,
    ]);
    $topupId = (int) db()->lastInsertId();

    try {
        $response = paystack_request('POST', '/transaction/initialize', [
            'email' => (string) $user['email'],
            'amount' => (string) ((int) round($payable * 100)),
            'currency' => 'NGN',
            'reference' => $reference,
            'callback_url' => url('actions/paystack_callback.php'),
            'metadata' => [
                'purpose' => 'wallet_topup',
                'user_id' => (int) $user['id'],
                'wallet_credit_amount' => $amount,
                'paystack_fee_amount' => $fee,
            ],
        ]);
    } catch (Throwable $e) {
        db()->prepare('UPDATE wallet_topups SET status = "failed", paystack_status = :message WHERE id = :id')->execute([
            'message' => mb_substr($e->getMessage(), 0, 120),
            'id' => $topupId,
        ]);
        throw $e;
    }

    $data = $response['data'] ?? [];
    db()->prepare(
        'UPDATE wallet_topups
         SET access_code = :access_code, authorization_url = :authorization_url, provider_payload = :provider_payload
         WHERE id = :id'
    )->execute([
        'access_code' => (string) ($data['access_code'] ?? ''),
        'authorization_url' => (string) ($data['authorization_url'] ?? ''),
        'provider_payload' => json_encode($response),
        'id' => $topupId,
    ]);

    return [
        'id' => $topupId,
        'authorization_url' => (string) ($data['authorization_url'] ?? ''),
        'reference' => $reference,
    ];
}

function verify_paystack_wallet_topup(string $reference): bool
{
    $reference = trim($reference);
    if ($reference === '') {
        throw new RuntimeException('Payment reference is missing.');
    }

    $response = paystack_request('GET', '/transaction/verify/' . rawurlencode($reference));
    $data = $response['data'] ?? [];
    $paystackStatus = (string) ($data['status'] ?? '');

    db()->beginTransaction();
    try {
        $stmt = db()->prepare('SELECT * FROM wallet_topups WHERE reference = :reference LIMIT 1 FOR UPDATE');
        $stmt->execute(['reference' => $reference]);
        $topup = $stmt->fetch();

        if (!$topup) {
            throw new RuntimeException('Wallet payment record was not found.');
        }

        if ($topup['status'] === 'success') {
            db()->commit();
            return false;
        }

        $expectedKobo = (int) round((float) $topup['payable_amount'] * 100);
        $paidKobo = (int) ($data['amount'] ?? 0);
        $currency = strtoupper((string) ($data['currency'] ?? 'NGN'));
        $referenceMatches = (string) ($data['reference'] ?? '') === $reference;
        $verified = $paystackStatus === 'success' && $referenceMatches && $currency === 'NGN' && $paidKobo >= $expectedKobo;

        if (!$verified) {
            // Only a definitive answer marks the top-up failed; "abandoned" or
            // "ongoing" checkouts stay pending and can still succeed later.
            // Nothing is ever credited here.
            $definitive = in_array($paystackStatus, ['failed', 'reversed'], true) || $paystackStatus === 'success';
            db()->prepare(
                'UPDATE wallet_topups SET status = IF(:definitive = 1, "failed", status), paystack_status = :paystack_status, provider_payload = :payload WHERE id = :id'
            )->execute([
                'definitive' => $definitive ? 1 : 0,
                'paystack_status' => $paystackStatus ?: 'not_successful',
                'payload' => json_encode($response),
                'id' => (int) $topup['id'],
            ]);
            db()->commit();
            return false;
        }

        $wallet = wallet_lock((int) $topup['user_id']);
        $creditAmount = (float) $topup['amount'];
        db()->prepare('UPDATE wallet_accounts SET cash_balance = cash_balance + :amount WHERE id = :id')->execute([
            'amount' => $creditAmount,
            'id' => (int) $wallet['id'],
        ]);
        wallet_ledger((int) $wallet['id'], 'wallet_funding', $creditAmount, 'cash', 'Wallet funded via Paystack (' . $reference . ')', $reference);

        db()->prepare(
            'UPDATE wallet_topups
             SET status = "success", paystack_status = :paystack_status, provider_payload = :payload, paid_at = NOW()
             WHERE id = :id'
        )->execute([
            'paystack_status' => $paystackStatus,
            'payload' => json_encode($response),
            'id' => (int) $topup['id'],
        ]);

        db()->commit();
        return true;
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

/**
 * Used by api/wallet_topups.php?action=fund (the mobile app). The endpoint
 * called this function but it did not exist, so app top-ups failed.
 */
function initialize_paystack_topup(int $userId, $amount): array
{
    $stmt = db()->prepare('SELECT id, email FROM users WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $userId]);
    $user = $stmt->fetch();
    if (!$user) {
        throw new RuntimeException('User not found.');
    }
    return create_wallet_topup($user, $amount);
}

/** Verifies a wallet top-up and alerts administrators when it was newly credited. */
function verify_paystack_wallet_topup_and_notify(string $reference): bool
{
    $credited = verify_paystack_wallet_topup($reference);
    if ($credited) {
        notify_admins_wallet_topup($reference);
        notify_wallet_topup($reference);
    }
    return $credited;
}

/**
 * Routes a Paystack reference to the right verifier. Admin emails are sent
 * only after Paystack confirms the payment and it is recorded.
 *
 * @return array{type: string, newly_paid: bool}
 */
function verify_paystack_reference(string $reference): array
{
    $reference = trim($reference);
    if (strpos($reference, 'transport_') === 0) {
        return ['type' => 'transport', 'newly_paid' => verify_transport_payment_and_notify($reference)];
    }
    return ['type' => 'wallet_topup', 'newly_paid' => verify_paystack_wallet_topup_and_notify($reference)];
}
