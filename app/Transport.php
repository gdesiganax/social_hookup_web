<?php

declare(strict_types=1);

/**
 * Pay transport: one member pays another member's transport fare through
 * Paystack. The money is held by the platform (escrow) and only credited to
 * the recipient's cash wallet after they confirm arrival with the 6-digit
 * arrival code that only the payer can see.
 *
 * Lifecycle (transport_payments.status):
 *   initiated -> awaiting_arrival (Paystack verified; "paid")
 *   (wallet)  -> awaiting_arrival straight away: the fare leaves the payer's
 *                available balance and is held
 *             -> released (arrival confirmed, recipient wallet credited)
 *   awaiting_arrival -> disputed (either party, or too many wrong codes)
 *   awaiting_arrival -> reversed (payer, only TRANSPORT_REVERSAL_HOURS after
 *                paid_at and only while the recipient has not accepted; the
 *                fare returns to the payer's available balance)
 *   disputed / awaiting_arrival -> released | refunded (admin)
 *   initiated -> cancelled (payer) | failed (Paystack failed)
 *
 * The recipient "accepts" (claims) a payment with accepted_at; after that
 * reversal is closed and only arrival confirmation or a dispute apply.
 * All time checks use the server clock (stored times are UTC).
 */

const TRANSPORT_MAX_CODE_ATTEMPTS = 5;
const TRANSPORT_CHECKOUT_REUSE_MINUTES = 30;
const TRANSPORT_REVERSAL_HOURS = 24;

/** True once migration_2026_12_01_transport_reversal.sql has run. */
function transport_reversal_ready(): bool
{
    return transport_ready() && db_column_exists('transport_payments', 'accepted_at');
}

/** Unix time when the payer may reverse, or null when not paid. */
function transport_reversible_at(array $payment): ?int
{
    $paidAt = db_timestamp($payment['paid_at'] ?? null);
    return $paidAt === null ? null : $paidAt + TRANSPORT_REVERSAL_HOURS * 3600;
}

function transport_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool) db()->query("SHOW TABLES LIKE 'transport_payments'")->fetchColumn();
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/** Admin setting (Admin > Settings) wins over TRANSPORT_COMMISSION_PERCENT. */
function transport_commission_percent(): float
{
    $percent = (float) config_value('transport.commission_percent', 10);
    try {
        $setting = trim(get_setting('transport_commission_percent', ''));
        if ($setting !== '' && is_numeric($setting)) {
            $percent = (float) $setting;
        }
    } catch (Throwable $e) {
        // Fall back to the environment value.
    }
    return round(min(50.0, max(0.0, $percent)), 2);
}

function transport_limits(): array
{
    $min = max(100.0, (float) config_value('transport.min_amount', 500));
    $max = max($min, (float) config_value('transport.max_amount', 200000));
    return ['min' => $min, 'max' => $max];
}

function money_string(float $value): string
{
    return number_format($value, 2, '.', '');
}

/** Breakdown shown to the payer before paying and stored with the payment. */
function transport_quote(float $amount): array
{
    $amount = round($amount, 2);
    $limits = transport_limits();
    if ($amount < $limits['min']) {
        throw new InvalidArgumentException('The minimum transport amount is ' . naira($limits['min']) . '.');
    }
    if ($amount > $limits['max']) {
        throw new InvalidArgumentException('The maximum transport amount is ' . naira($limits['max']) . '.');
    }

    $percent = transport_commission_percent();
    $commission = round($amount * $percent / 100, 2);
    $recipientAmount = round($amount - $commission, 2);
    $processingFee = paystack_fee_for($amount);

    return [
        'amount' => $amount,
        'commission_percent' => $percent,
        'commission_amount' => $commission,
        'recipient_amount' => $recipientAmount,
        'processing_fee' => $processingFee,
        'payable_amount' => round($amount + $processingFee, 2),
        'currency' => 'NGN',
    ];
}

function transport_users_share_conversation(int $userId, int $otherUserId, int $conversationId = 0): bool
{
    if ($conversationId > 0) {
        return user_can_access_conversation($conversationId, $userId)
            && user_can_access_conversation($conversationId, $otherUserId);
    }
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM conversation_members a
         JOIN conversation_members b ON b.conversation_id = a.conversation_id AND b.user_id = :other
         WHERE a.user_id = :user'
    );
    $stmt->execute(['user' => $userId, 'other' => $otherUserId]);
    return (int) $stmt->fetchColumn() > 0;
}

function transport_find_by_reference(string $reference, bool $lock = false): ?array
{
    $stmt = db()->prepare('SELECT * FROM transport_payments WHERE reference = :reference LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute(['reference' => $reference]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function transport_find(int $id, bool $lock = false): ?array
{
    $stmt = db()->prepare('SELECT * FROM transport_payments WHERE id = :id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Creates (or reuses) a pending transport payment and returns the Paystack
 * checkout URL.
 */
function transport_check_recipient(int $payerId, int $recipientId, int $conversationId): void
{
    if ($recipientId <= 0 || $recipientId === $payerId) {
        throw new InvalidArgumentException('Choose another member to pay transport for.');
    }
    $recipient = get_profile($recipientId);
    if (!$recipient || ($recipient['status'] ?? '') !== 'active') {
        throw new InvalidArgumentException('That member is not available.');
    }
    if (!transport_users_share_conversation($payerId, $recipientId, $conversationId)) {
        throw new InvalidArgumentException('You can only pay transport for someone you are chatting with.');
    }
}

/** Caller holds the payer's users row lock. */
function transport_check_no_open_payment(int $payerId, int $recipientId): void
{
    $pending = db()->prepare(
        'SELECT COUNT(*) FROM transport_payments
         WHERE payer_id = :payer AND recipient_id = :recipient AND status IN ("paid", "awaiting_arrival")'
    );
    $pending->execute(['payer' => $payerId, 'recipient' => $recipientId]);
    if ((int) $pending->fetchColumn() > 0) {
        throw new InvalidArgumentException(
            'You already have a transport payment for this member awaiting arrival. It must be confirmed or disputed first.'
        );
    }
}

/**
 * Pays transport from the payer's available wallet balance. The fare is
 * deducted and held at once (status awaiting_arrival); no card fee applies.
 * A repeated request with the same idempotency key returns the first payment.
 * Returns the public row plus 'duplicate' => bool.
 */
function pay_transport_from_wallet(array $payer, int $recipientId, float $amount, int $conversationId = 0, ?string $idempotencyKey = null): array
{
    if (!transport_reversal_ready()) {
        throw new RuntimeException('Wallet transport payments are not available yet.');
    }
    $payerId = (int) $payer['id'];
    $key = $idempotencyKey === null ? '' : substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', $idempotencyKey), 0, 64);
    $key = $key === '' ? null : $key;
    transport_check_recipient($payerId, $recipientId, $conversationId);
    $quote = transport_quote($amount);
    $fare = (float) $quote['amount'];

    db()->beginTransaction();
    try {
        db()->prepare('SELECT id FROM users WHERE id = :id FOR UPDATE')->execute(['id' => $payerId]);

        if ($key !== null) {
            $existing = db()->prepare('SELECT * FROM transport_payments WHERE payer_id = :payer AND idempotency_key = :k LIMIT 1');
            $existing->execute(['payer' => $payerId, 'k' => $key]);
            $row = $existing->fetch();
            if ($row) {
                db()->commit();
                return transport_public_row($row, $payerId) + ['duplicate' => true];
            }
        }
        transport_check_no_open_payment($payerId, $recipientId);

        $wallet = wallet_lock($payerId);
        if ((float) $wallet['cash_balance'] < $fare) {
            throw new InvalidArgumentException(
                'Your available wallet balance (' . naira((float) $wallet['cash_balance']) . ') is not enough for this '
                . naira($fare) . ' fare. Fund your wallet or pay by card.'
            );
        }
        $debit = db()->prepare('UPDATE wallet_accounts SET cash_balance = cash_balance - :amount WHERE id = :id AND cash_balance >= :amount2');
        $debit->execute(['amount' => money_string($fare), 'amount2' => money_string($fare), 'id' => (int) $wallet['id']]);
        if ($debit->rowCount() !== 1) {
            throw new InvalidArgumentException('Your available wallet balance is not enough for this fare.');
        }

        $reference = 'transport_' . $payerId . '_' . bin2hex(random_bytes(10));
        db()->prepare(
            'INSERT INTO transport_payments
                (payer_id, recipient_id, conversation_id, amount, commission_percent, commission_amount,
                 recipient_amount, processing_fee, payable_amount, reference, funding_source, idempotency_key,
                 status, paid_at, arrival_code, arrival_code_attempts)
             VALUES (:payer, :recipient, :conversation, :amount, :percent, :commission,
                     :recipient_amount, 0, :payable, :reference, "wallet", :k,
                     "awaiting_arrival", NOW(), :code, 0)'
        )->execute([
            'payer' => $payerId,
            'recipient' => $recipientId,
            'conversation' => $conversationId > 0 ? $conversationId : null,
            'amount' => money_string($fare),
            'percent' => money_string($quote['commission_percent']),
            'commission' => money_string($quote['commission_amount']),
            'recipient_amount' => money_string($quote['recipient_amount']),
            'payable' => money_string($fare),
            'reference' => $reference,
            'k' => $key,
            'code' => str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
        ]);
        $paymentId = (int) db()->lastInsertId();
        wallet_ledger((int) $wallet['id'], 'transport_payment', -$fare, 'cash',
            'Transport payment held for ' . notification_actor_name($recipientId) . ' (' . $reference . ')', $reference, $recipientId);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }

    notify_admins_transport_payment($reference);
    notify_transport_event($paymentId, 'paid');
    return transport_public_row(transport_find($paymentId) ?: [], $payerId) + ['duplicate' => false];
}

function initiate_transport_payment(array $payer, int $recipientId, float $amount, int $conversationId = 0): array
{
    $payerId = (int) $payer['id'];
    transport_check_recipient($payerId, $recipientId, $conversationId);
    if (paystack_secret_key() === '') {
        throw new RuntimeException('Payments are not configured yet.');
    }

    $quote = transport_quote($amount);

    db()->beginTransaction();
    try {
        // Serialises concurrent requests from the same payer so the duplicate
        // checks below cannot race.
        db()->prepare('SELECT id FROM users WHERE id = :id FOR UPDATE')->execute(['id' => $payerId]);
        transport_check_no_open_payment($payerId, $recipientId);

        // Tapping "Pay" twice reuses the open checkout instead of creating a
        // second charge.
        $reuse = db()->prepare(
            'SELECT * FROM transport_payments
             WHERE payer_id = :payer AND recipient_id = :recipient AND status = "initiated"
               AND amount = :amount AND payable_amount = :payable AND authorization_url IS NOT NULL AND authorization_url <> ""
               AND created_at >= DATE_SUB(NOW(), INTERVAL ' . TRANSPORT_CHECKOUT_REUSE_MINUTES . ' MINUTE)
             ORDER BY id DESC LIMIT 1'
        );
        $reuse->execute([
            'payer' => $payerId,
            'recipient' => $recipientId,
            'amount' => money_string($quote['amount']),
            'payable' => money_string($quote['payable_amount']),
        ]);
        $existing = $reuse->fetch();
        if ($existing) {
            db()->commit();
            return transport_public_row($existing, $payerId);
        }

        $reference = 'transport_' . $payerId . '_' . bin2hex(random_bytes(10));
        db()->prepare(
            'INSERT INTO transport_payments
                (payer_id, recipient_id, conversation_id, amount, commission_percent, commission_amount,
                 recipient_amount, processing_fee, payable_amount, reference, status)
             VALUES (:payer, :recipient, :conversation, :amount, :percent, :commission,
                     :recipient_amount, :fee, :payable, :reference, "initiated")'
        )->execute([
            'payer' => $payerId,
            'recipient' => $recipientId,
            'conversation' => $conversationId > 0 ? $conversationId : null,
            'amount' => money_string($quote['amount']),
            'percent' => money_string($quote['commission_percent']),
            'commission' => money_string($quote['commission_amount']),
            'recipient_amount' => money_string($quote['recipient_amount']),
            'fee' => money_string($quote['processing_fee']),
            'payable' => money_string($quote['payable_amount']),
            'reference' => $reference,
        ]);
        $paymentId = (int) db()->lastInsertId();
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }

    try {
        $response = paystack_request('POST', '/transaction/initialize', [
            'email' => (string) $payer['email'],
            'amount' => (string) ((int) round($quote['payable_amount'] * 100)),
            'currency' => 'NGN',
            'reference' => $reference,
            'callback_url' => url('actions/paystack_callback.php'),
            'metadata' => [
                'purpose' => 'transport_payment',
                'transport_payment_id' => $paymentId,
                'payer_id' => $payerId,
                'recipient_id' => $recipientId,
                'fare_amount' => $quote['amount'],
                'commission_amount' => $quote['commission_amount'],
                'recipient_amount' => $quote['recipient_amount'],
                'processing_fee' => $quote['processing_fee'],
            ],
        ]);
    } catch (Throwable $e) {
        db()->prepare('UPDATE transport_payments SET status = "failed", paystack_status = :message WHERE id = :id')->execute([
            'message' => mb_substr($e->getMessage(), 0, 80),
            'id' => $paymentId,
        ]);
        throw $e;
    }

    $data = $response['data'] ?? [];
    $authorizationUrl = (string) ($data['authorization_url'] ?? '');
    if ($authorizationUrl === '') {
        db()->prepare('UPDATE transport_payments SET status = "failed", paystack_status = "no_checkout_url" WHERE id = :id')
            ->execute(['id' => $paymentId]);
        throw new RuntimeException('Paystack did not return a checkout URL.');
    }
    db()->prepare(
        'UPDATE transport_payments SET access_code = :access_code, authorization_url = :url, provider_payload = :payload WHERE id = :id'
    )->execute([
        'access_code' => (string) ($data['access_code'] ?? ''),
        'url' => $authorizationUrl,
        'payload' => json_encode($response),
        'id' => $paymentId,
    ]);

    return transport_public_row(transport_find($paymentId) ?: [], $payerId);
}

/**
 * Verifies a transport payment with Paystack (server to server). Safe to call
 * repeatedly from the webhook, the browser callback and the app: the row is
 * locked and only an unpaid payment can become paid, so money is never
 * counted twice. Returns true only when this call marked it paid.
 */
function verify_transport_payment(string $reference): bool
{
    $reference = trim($reference);
    if ($reference === '' || strpos($reference, 'transport_') !== 0) {
        throw new RuntimeException('Transport payment reference is invalid.');
    }

    $response = paystack_request('GET', '/transaction/verify/' . rawurlencode($reference));
    $data = $response['data'] ?? [];
    $paystackStatus = (string) ($data['status'] ?? '');

    db()->beginTransaction();
    try {
        $payment = transport_find_by_reference($reference, true);
        if (!$payment) {
            throw new RuntimeException('Transport payment record was not found.');
        }

        // Money received after a cancel/failed mark is still honoured.
        if (!in_array($payment['status'], ['initiated', 'cancelled', 'failed'], true)) {
            db()->commit();
            return false;
        }

        $expectedKobo = (int) round((float) $payment['payable_amount'] * 100);
        $paidKobo = (int) ($data['amount'] ?? 0);
        $currency = strtoupper((string) ($data['currency'] ?? 'NGN'));
        $referenceMatches = (string) ($data['reference'] ?? '') === $reference;

        if ($paystackStatus !== 'success' || !$referenceMatches || $currency !== 'NGN' || $paidKobo < $expectedKobo) {
            // "abandoned"/"ongoing" may still succeed later: only mark failed
            // when Paystack says so definitively.
            $definitive = in_array($paystackStatus, ['failed', 'reversed'], true)
                || ($paystackStatus === 'success' && (!$referenceMatches || $currency !== 'NGN' || $paidKobo < $expectedKobo));
            db()->prepare(
                'UPDATE transport_payments SET paystack_status = :paystack_status, provider_payload = :payload'
                . ($definitive && $payment['status'] === 'initiated' ? ', status = "failed"' : '') . ' WHERE id = :id'
            )->execute([
                'paystack_status' => $paystackStatus !== '' ? $paystackStatus : 'not_successful',
                'payload' => json_encode($response),
                'id' => (int) $payment['id'],
            ]);
            db()->commit();
            return false;
        }

        db()->prepare(
            'UPDATE transport_payments
             SET status = "awaiting_arrival", paystack_status = :paystack_status, provider_payload = :payload,
                 paid_at = NOW(), arrival_code = :code, arrival_code_attempts = 0
             WHERE id = :id'
        )->execute([
            'paystack_status' => $paystackStatus,
            'payload' => json_encode($response),
            'code' => str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
            'id' => (int) $payment['id'],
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

/** Verifies and, when newly paid, alerts administrators. */
function verify_transport_payment_and_notify(string $reference): bool
{
    $paid = verify_transport_payment($reference);
    if ($paid) {
        notify_admins_transport_payment($reference);
        $payment = transport_find_by_reference($reference);
        if ($payment) {
            notify_transport_event((int) $payment['id'], 'paid');
        }
    }
    return $paid;
}

/** Credits the recipient. Caller must hold a FOR UPDATE lock on $payment. */
function transport_release_locked(array $payment, ?int $resolvedBy = null, string $note = ''): void
{
    $wallet = wallet_lock((int) $payment['recipient_id']);

    $credit = (float) $payment['recipient_amount'];
    db()->prepare('UPDATE wallet_accounts SET cash_balance = cash_balance + :amount WHERE id = :id')->execute([
        'amount' => money_string($credit),
        'id' => (int) $wallet['id'],
    ]);
    wallet_ledger((int) $wallet['id'], 'transport_received', $credit, 'cash', 'Transport payment released (' . $payment['reference'] . ')', (string) $payment['reference'], (int) $payment['payer_id']);
    db()->prepare(
        'UPDATE transport_payments
         SET status = "released", released_at = NOW(),'
             . (transport_reversal_ready() ? ' accepted_at = COALESCE(accepted_at, NOW()),' : '') . '
             arrival_confirmed_at = COALESCE(arrival_confirmed_at, IF(:by_admin = 0, NOW(), NULL)),
             resolved_by = :resolved_by, resolution_note = :note
         WHERE id = :id'
    )->execute([
        'by_admin' => $resolvedBy === null ? 0 : 1,
        'resolved_by' => $resolvedBy,
        'note' => $note !== '' ? mb_substr($note, 0, 255) : null,
        'id' => (int) $payment['id'],
    ]);
}

/**
 * Recipient confirms arrival with the payer's code; releases the escrow.
 */
function confirm_transport_arrival(array $user, int $paymentId, string $code): array
{
    $code = preg_replace('/\D/', '', $code);
    $disputedNow = false;

    db()->beginTransaction();
    try {
        $payment = transport_find($paymentId, true);
        if (!$payment || (int) $payment['recipient_id'] !== (int) $user['id']) {
            throw new InvalidArgumentException('Transport payment not found.');
        }
        if ($payment['status'] !== 'awaiting_arrival') {
            throw new InvalidArgumentException('This payment is not awaiting arrival confirmation.');
        }

        if ($code === '' || !hash_equals((string) $payment['arrival_code'], $code)) {
            $attempts = (int) $payment['arrival_code_attempts'] + 1;
            if ($attempts >= TRANSPORT_MAX_CODE_ATTEMPTS) {
                db()->prepare(
                    'UPDATE transport_payments SET arrival_code_attempts = :attempts, status = "disputed", disputed_at = NOW(),
                            dispute_reason = "Too many incorrect arrival codes", disputed_by = NULL
                     WHERE id = :id'
                )->execute(['attempts' => $attempts, 'id' => $paymentId]);
                $disputedNow = true;
            } else {
                db()->prepare('UPDATE transport_payments SET arrival_code_attempts = :attempts WHERE id = :id')
                    ->execute(['attempts' => $attempts, 'id' => $paymentId]);
            }
            db()->commit();
            if ($disputedNow) {
                notify_admins_transport_dispute($paymentId);
                notify_transport_event($paymentId, 'disputed');
                throw new InvalidArgumentException('Too many incorrect codes. The payment has been sent to support for review.');
            }
            $left = TRANSPORT_MAX_CODE_ATTEMPTS - $attempts;
            throw new InvalidArgumentException('Incorrect arrival code. ' . $left . ' attempt' . ($left === 1 ? '' : 's') . ' left.');
        }

        transport_release_locked($payment);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }

    notify_transport_event($paymentId, 'released');
    return transport_public_row(transport_find($paymentId) ?: [], (int) $user['id']);
}

function dispute_transport_payment(array $user, int $paymentId, string $reason): array
{
    $reason = trim($reason);
    if (mb_strlen($reason) < 5) {
        throw new InvalidArgumentException('Tell us briefly what went wrong.');
    }

    db()->beginTransaction();
    try {
        $payment = transport_find($paymentId, true);
        $userId = (int) $user['id'];
        if (!$payment || ((int) $payment['payer_id'] !== $userId && (int) $payment['recipient_id'] !== $userId)) {
            throw new InvalidArgumentException('Transport payment not found.');
        }
        if ($payment['status'] !== 'awaiting_arrival') {
            throw new InvalidArgumentException('Only payments awaiting arrival can be disputed.');
        }
        db()->prepare(
            'UPDATE transport_payments SET status = "disputed", disputed_at = NOW(), disputed_by = :user, dispute_reason = :reason
             WHERE id = :id'
        )->execute(['user' => $userId, 'reason' => mb_substr($reason, 0, 255), 'id' => $paymentId]);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }

    notify_admins_transport_dispute($paymentId);
    notify_transport_event($paymentId, 'disputed');
    return transport_public_row(transport_find($paymentId) ?: [], (int) $user['id']);
}

function cancel_transport_payment(array $user, int $paymentId): array
{
    $stmt = db()->prepare(
        'UPDATE transport_payments SET status = "cancelled" WHERE id = :id AND payer_id = :payer AND status = "initiated"'
    );
    $stmt->execute(['id' => $paymentId, 'payer' => (int) $user['id']]);
    if ($stmt->rowCount() === 0) {
        throw new InvalidArgumentException('Only an unpaid payment can be cancelled.');
    }
    return transport_public_row(transport_find($paymentId) ?: [], (int) $user['id']);
}

/**
 * Recipient accepts (claims) the payment. From then on the payer cannot
 * reverse it. Accepting twice is harmless.
 */
function accept_transport_payment(array $user, int $paymentId): array
{
    if (!transport_reversal_ready()) {
        throw new RuntimeException('Accepting transport payments is not available yet.');
    }
    $newlyAccepted = false;
    db()->beginTransaction();
    try {
        $payment = transport_find($paymentId, true);
        if (!$payment || (int) $payment['recipient_id'] !== (int) $user['id']) {
            throw new InvalidArgumentException('Transport payment not found.');
        }
        if ($payment['status'] !== 'awaiting_arrival') {
            throw new InvalidArgumentException('Only a paid transport payment awaiting arrival can be accepted.');
        }
        if ($payment['accepted_at'] === null) {
            db()->prepare('UPDATE transport_payments SET accepted_at = NOW() WHERE id = :id')->execute(['id' => $paymentId]);
            $newlyAccepted = true;
        }
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
    if ($newlyAccepted) {
        notify_transport_event($paymentId, 'accepted');
    }
    return transport_public_row(transport_find($paymentId) ?: [], (int) $user['id']);
}

/**
 * Payer takes the fare back into their available wallet balance. Allowed
 * only TRANSPORT_REVERSAL_HOURS after the server recorded the payment, while
 * it is still awaiting arrival and the recipient has not accepted it. The row
 * lock makes a second (or concurrent) reversal, acceptance or release see the
 * first one's result, so the money moves once.
 */
function reverse_transport_payment(array $user, int $paymentId): array
{
    if (!transport_reversal_ready()) {
        throw new RuntimeException('Reversing transport payments is not available yet.');
    }
    db()->beginTransaction();
    try {
        // The 24-hour check uses the database clock (UTC), never the device.
        $stmt = db()->prepare(
            'SELECT tp.*, (tp.paid_at IS NOT NULL AND tp.paid_at <= NOW() - INTERVAL ' . TRANSPORT_REVERSAL_HOURS . ' HOUR) AS window_open
             FROM transport_payments tp WHERE tp.id = :id LIMIT 1 FOR UPDATE'
        );
        $stmt->execute(['id' => $paymentId]);
        $payment = $stmt->fetch();
        if (!$payment || (int) $payment['payer_id'] !== (int) $user['id']) {
            throw new InvalidArgumentException('Transport payment not found.');
        }
        if ($payment['status'] === 'reversed') {
            throw new InvalidArgumentException('This payment has already been reversed to your wallet.');
        }
        if ($payment['status'] !== 'awaiting_arrival') {
            throw new InvalidArgumentException('This payment can no longer be reversed (' . strtolower(transport_status_label((string) $payment['status'])) . ').');
        }
        if ($payment['accepted_at'] !== null) {
            throw new InvalidArgumentException('The recipient has accepted this payment, so it can no longer be reversed. Use Report a problem if something went wrong.');
        }
        if ((int) $payment['window_open'] !== 1) {
            $at = transport_reversible_at($payment);
            throw new InvalidArgumentException('You can reverse this payment from ' . local_datetime(gmdate('Y-m-d H:i:s', (int) $at), 'M j, g:ia T')
                . ', ' . TRANSPORT_REVERSAL_HOURS . ' hours after payment, if it has not been accepted by then.');
        }

        $fare = (float) $payment['amount'];
        $wallet = wallet_lock((int) $payment['payer_id']);
        db()->prepare('UPDATE wallet_accounts SET cash_balance = cash_balance + :amount WHERE id = :id')->execute([
            'amount' => money_string($fare),
            'id' => (int) $wallet['id'],
        ]);
        wallet_ledger((int) $wallet['id'], 'transport_reversal', $fare, 'cash',
            'Transport payment reversed (' . $payment['reference'] . ')', (string) $payment['reference'], (int) $payment['recipient_id']);
        db()->prepare(
            'UPDATE transport_payments SET status = "reversed", reversed_at = NOW(), resolution_note = :note WHERE id = :id'
        )->execute([
            'note' => 'Reversed by payer to wallet (not accepted within ' . TRANSPORT_REVERSAL_HOURS . ' hours)',
            'id' => $paymentId,
        ]);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
    notify_transport_event($paymentId, 'reversed');
    return transport_public_row(transport_find($paymentId) ?: [], (int) $user['id']);
}

/** Admin: release escrow to the recipient (e.g. after a dispute review). */
function admin_release_transport_payment(array $admin, int $paymentId, string $note): void
{
    db()->beginTransaction();
    try {
        $payment = transport_find($paymentId, true);
        if (!$payment || !in_array($payment['status'], ['awaiting_arrival', 'disputed'], true)) {
            throw new RuntimeException('Only payments awaiting arrival or in dispute can be released.');
        }
        transport_release_locked($payment, (int) $admin['id'], $note !== '' ? $note : 'Released by admin');
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
    notify_transport_event($paymentId, 'released');
}

/** Admin: refund the payer in full through Paystack. */
function admin_refund_transport_payment(array $admin, int $paymentId, string $note): void
{
    db()->beginTransaction();
    try {
        $payment = transport_find($paymentId, true);
        if (!$payment || !in_array($payment['status'], ['awaiting_arrival', 'disputed'], true)) {
            throw new RuntimeException('Only payments awaiting arrival or in dispute can be refunded.');
        }
        if (($payment['funding_source'] ?? 'paystack') === 'wallet') {
            // Paid from the wallet: return the fare to the wallet.
            $wallet = wallet_lock((int) $payment['payer_id']);
            db()->prepare('UPDATE wallet_accounts SET cash_balance = cash_balance + :amount WHERE id = :id')->execute([
                'amount' => money_string((float) $payment['amount']),
                'id' => (int) $wallet['id'],
            ]);
            wallet_ledger((int) $wallet['id'], 'transport_reversal', (float) $payment['amount'], 'cash',
                'Transport payment refunded by support (' . $payment['reference'] . ')', (string) $payment['reference'], (int) $payment['recipient_id']);
            db()->prepare(
                'UPDATE transport_payments SET status = "refunded", refunded_at = NOW(), resolved_by = :admin, resolution_note = :note,
                        paystack_status = "refund_wallet" WHERE id = :id'
            )->execute([
                'admin' => (int) $admin['id'],
                'note' => mb_substr($note !== '' ? $note : 'Refunded to wallet by admin', 0, 255),
                'id' => $paymentId,
            ]);
            db()->commit();
            notify_transport_event($paymentId, 'refunded');
            return;
        }
        // The row stays locked during the call so a release cannot run at the
        // same time.
        $response = paystack_request('POST', '/refund', [
            'transaction' => (string) $payment['reference'],
            'merchant_note' => mb_substr($note !== '' ? $note : 'Transport payment refunded', 0, 200),
        ]);
        db()->prepare(
            'UPDATE transport_payments
             SET status = "refunded", refunded_at = NOW(), resolved_by = :admin, resolution_note = :note,
                 paystack_status = :paystack_status
             WHERE id = :id'
        )->execute([
            'admin' => (int) $admin['id'],
            'note' => mb_substr($note !== '' ? $note : 'Refunded by admin', 0, 255),
            'paystack_status' => 'refund_' . mb_substr((string) ($response['data']['status'] ?? 'pending'), 0, 60),
            'id' => $paymentId,
        ]);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
    notify_transport_event($paymentId, 'refunded');
}

function transport_status_label(string $status): string
{
    $labels = [
        'initiated' => 'Awaiting payment',
        'paid' => 'Paid',
        'awaiting_arrival' => 'Paid - awaiting arrival',
        'released' => 'Released',
        'refunded' => 'Refunded',
        'disputed' => 'In dispute',
        'failed' => 'Payment failed',
        'cancelled' => 'Cancelled',
        'reversed' => 'Reversed to payer',
    ];
    return $labels[$status] ?? ucfirst($status);
}

/** Row shape returned to members: hides provider data and, from the recipient, the arrival code. */
function transport_public_row(array $row, int $viewerId): array
{
    if (!$row) {
        return [];
    }
    $isPayer = (int) $row['payer_id'] === $viewerId;
    $public = [
        'id' => (int) $row['id'],
        'role' => $isPayer ? 'payer' : 'recipient',
        'payer_id' => (int) $row['payer_id'],
        'recipient_id' => (int) $row['recipient_id'],
        'conversation_id' => $row['conversation_id'] !== null ? (int) $row['conversation_id'] : null,
        'amount' => (float) $row['amount'],
        'commission_percent' => (float) $row['commission_percent'],
        'commission_amount' => (float) $row['commission_amount'],
        'recipient_amount' => (float) $row['recipient_amount'],
        'processing_fee' => (float) $row['processing_fee'],
        'payable_amount' => (float) $row['payable_amount'],
        'reference' => (string) $row['reference'],
        'status' => (string) $row['status'],
        'status_label' => transport_status_label((string) $row['status']),
        'dispute_reason' => $row['dispute_reason'],
        'resolution_note' => $row['resolution_note'],
        'paid_at' => $row['paid_at'],
        'released_at' => $row['released_at'],
        'refunded_at' => $row['refunded_at'],
        'disputed_at' => $row['disputed_at'],
        'created_at' => $row['created_at'],
        'counterparty_name' => $row[$isPayer ? 'recipient_name' : 'payer_name'] ?? null,
        'counterparty_avatar_url' => $row[$isPayer ? 'recipient_avatar_url' : 'payer_avatar_url'] ?? null,
    ];
    $public['funding_source'] = (string) ($row['funding_source'] ?? 'paystack');
    $public['accepted_at'] = $row['accepted_at'] ?? null;
    $public['reversed_at'] = $row['reversed_at'] ?? null;
    if (transport_reversal_ready()) {
        // Reversal state from the server clock; clients only count down.
        $awaiting = $row['status'] === 'awaiting_arrival';
        $accepted = ($row['accepted_at'] ?? null) !== null;
        $reversibleAt = transport_reversible_at($row);
        $secondsLeft = $reversibleAt === null ? null : max(0, $reversibleAt - time());
        if (!$awaiting) {
            $reversal = 'closed';
        } elseif ($accepted) {
            $reversal = 'accepted';
        } elseif ($secondsLeft !== null && $secondsLeft > 0) {
            $reversal = 'locked';
        } else {
            $reversal = 'available';
        }
        $public['reversal_status'] = $reversal;
        $public['reversible_at'] = $reversibleAt === null ? null : gmdate('Y-m-d H:i:s', $reversibleAt);
        $public['seconds_until_reversible'] = $awaiting && !$accepted ? $secondsLeft : null;
        $public['can_reverse'] = $isPayer && $reversal === 'available';
        $public['can_accept'] = !$isPayer && $awaiting && !$accepted;
        if ($awaiting && $accepted) {
            $public['status_label'] = 'Accepted - awaiting arrival';
        }
    }
    if ($isPayer && $row['status'] === 'initiated') {
        $public['authorization_url'] = $row['authorization_url'];
    }
    if ($isPayer && $row['status'] === 'awaiting_arrival') {
        $public['arrival_code'] = $row['arrival_code'];
    }
    if (!$isPayer && $row['status'] === 'awaiting_arrival') {
        $public['code_attempts_left'] = max(0, TRANSPORT_MAX_CODE_ATTEMPTS - (int) $row['arrival_code_attempts']);
    }
    return $public;
}

function transport_payments_for_user(int $userId, int $limit = 30): array
{
    $stmt = db()->prepare(
        'SELECT tp.*, payer.display_name AS payer_name, payer.avatar_url AS payer_avatar_url,
                recipient.display_name AS recipient_name, recipient.avatar_url AS recipient_avatar_url
         FROM transport_payments tp
         LEFT JOIN profiles payer ON payer.user_id = tp.payer_id
         LEFT JOIN profiles recipient ON recipient.user_id = tp.recipient_id
         WHERE (tp.payer_id = :payer OR tp.recipient_id = :recipient)
           AND NOT (tp.recipient_id = :recipient_hide AND tp.status IN ("initiated", "failed", "cancelled"))
         ORDER BY tp.created_at DESC, tp.id DESC
         LIMIT ' . max(1, min(100, $limit))
    );
    $stmt->execute(['payer' => $userId, 'recipient' => $userId, 'recipient_hide' => $userId]);
    return array_map(function (array $row) use ($userId) {
        return transport_public_row($row, $userId);
    }, $stmt->fetchAll());
}

function transport_payment_for_user(int $paymentId, int $userId): ?array
{
    foreach (transport_payments_for_user($userId, 100) as $row) {
        if ($row['id'] === $paymentId) {
            return $row;
        }
    }
    return null;
}

function admin_transport_payments(string $search = '', string $status = ''): array
{
    $statuses = ['initiated', 'paid', 'awaiting_arrival', 'released', 'refunded', 'disputed', 'failed', 'cancelled', 'reversed'];
    $sql = 'SELECT tp.*, payer_user.email AS payer_email, payer.display_name AS payer_name,
                   recipient_user.email AS recipient_email, recipient.display_name AS recipient_name
            FROM transport_payments tp
            JOIN users payer_user ON payer_user.id = tp.payer_id
            JOIN users recipient_user ON recipient_user.id = tp.recipient_id
            LEFT JOIN profiles payer ON payer.user_id = tp.payer_id
            LEFT JOIN profiles recipient ON recipient.user_id = tp.recipient_id
            WHERE 1 = 1';
    $params = [];
    if ($search !== '') {
        $sql .= ' AND (tp.reference LIKE :s1 OR payer_user.email LIKE :s2 OR recipient_user.email LIKE :s3
                       OR payer.display_name LIKE :s4 OR recipient.display_name LIKE :s5)';
        $needle = '%' . $search . '%';
        foreach (['s1', 's2', 's3', 's4', 's5'] as $key) {
            $params[$key] = $needle;
        }
    }
    if (in_array($status, $statuses, true)) {
        $sql .= ' AND tp.status = :status';
        $params['status'] = $status;
    }
    $sql .= ' ORDER BY FIELD(tp.status, "disputed", "awaiting_arrival", "initiated", "released", "refunded", "reversed", "failed", "cancelled", "paid"),
              tp.created_at DESC LIMIT 200';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function admin_transport_totals(): array
{
    $row = db()->query(
        'SELECT
            COALESCE(SUM(CASE WHEN status IN ("awaiting_arrival", "disputed") THEN amount END), 0) AS held,
            COALESCE(SUM(CASE WHEN status = "released" THEN commission_amount END), 0) AS commission_earned,
            COALESCE(SUM(CASE WHEN status = "released" THEN recipient_amount END), 0) AS released,
            SUM(status = "disputed") AS disputed
         FROM transport_payments'
    )->fetch() ?: [];
    return [
        'held' => (float) ($row['held'] ?? 0),
        'commission_earned' => (float) ($row['commission_earned'] ?? 0),
        'released' => (float) ($row['released'] ?? 0),
        'disputed' => (int) ($row['disputed'] ?? 0),
    ];
}

function notify_admins_transport_payment(string $reference): void
{
    $payment = transport_find_by_reference($reference);
    if (!$payment || $payment['status'] !== 'awaiting_arrival') {
        return;
    }
    $fromWallet = ($payment['funding_source'] ?? 'paystack') === 'wallet';
    notify_admins('Payment received: transport ' . naira((float) $payment['amount']), $fromWallet
        ? 'A transport payment was made from the payer\'s wallet and is held until the recipient confirms arrival.'
        : 'A transport payment was verified with Paystack and is held until the recipient confirms arrival.', [
        'Type' => 'Transport payment',
        'Status' => 'Paid - awaiting arrival confirmation',
        'Payer' => admin_user_label((int) $payment['payer_id']),
        'Recipient' => admin_user_label((int) $payment['recipient_id']),
        'Transport fare' => naira((float) $payment['amount']),
        'Platform commission' => naira((float) $payment['commission_amount']) . ' (' . rtrim(rtrim(money_string((float) $payment['commission_percent']), '0'), '.') . '%)',
        'Recipient receives' => naira((float) $payment['recipient_amount']),
        'Processing fee' => naira((float) $payment['processing_fee']),
        'Amount charged' => naira((float) $payment['payable_amount']) . ($fromWallet ? ' (from wallet)' : ''),
        'Reference' => (string) $payment['reference'],
        'Paid at' => local_datetime((string) $payment['paid_at'], 'M j, Y g:ia T'),
        'Review' => url('admin/transport-payments.php'),
    ]);
}

function notify_admins_transport_dispute(int $paymentId): void
{
    $payment = transport_find($paymentId);
    if (!$payment) {
        return;
    }
    notify_admins('Transport payment disputed: ' . naira((float) $payment['amount']), 'A transport payment needs review. Release it to the recipient or refund the payer in Admin > Transport Payments.', [
        'Type' => 'Transport payment dispute',
        'Status' => transport_status_label((string) $payment['status']),
        'Reason' => (string) $payment['dispute_reason'],
        'Raised by' => $payment['disputed_by'] ? admin_user_label((int) $payment['disputed_by']) : 'System (too many incorrect arrival codes)',
        'Payer' => admin_user_label((int) $payment['payer_id']),
        'Recipient' => admin_user_label((int) $payment['recipient_id']),
        'Transport fare' => naira((float) $payment['amount']),
        'Reference' => (string) $payment['reference'],
        'Review' => url('admin/transport-payments.php'),
    ]);
}
