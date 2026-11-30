<?php

declare(strict_types=1);

/**
 * Wallet operations shared by the website and the mobile app API, so both
 * platforms apply exactly the same validation, locking and records.
 *
 * Rules enforced here (and by database CHECK constraints underneath):
 *  - amounts are parsed server-side, finite, positive and rounded to kobo;
 *  - every balance change runs in a DB transaction with the wallet row locked
 *    (SELECT ... FOR UPDATE), so concurrent requests are serialised;
 *  - only cash_balance can be withdrawn - escrowed transport money, pending
 *    withdrawals and gift balance are never withdrawable;
 *  - every balance change writes a ledger row with a reference.
 */

/**
 * Parses a money amount from user input. Throws InvalidArgumentException.
 *
 * @param mixed $raw
 */
function parse_money_amount($raw, float $min, float $max, string $label = 'amount'): float
{
    if (is_string($raw)) {
        $raw = trim(str_replace(',', '', $raw));
    }
    if (!is_numeric($raw)) {
        throw new InvalidArgumentException('Enter a valid ' . $label . '.');
    }
    $amount = (float) $raw;
    if (!is_finite($amount)) {
        throw new InvalidArgumentException('Enter a valid ' . $label . '.');
    }
    $amount = round($amount, 2);
    if ($amount < $min) {
        throw new InvalidArgumentException('The minimum ' . $label . ' is ' . naira($min) . '.');
    }
    if ($amount > $max) {
        throw new InvalidArgumentException('The maximum ' . $label . ' is ' . naira($max) . '.');
    }
    return $amount;
}

function wallet_topup_limits(): array
{
    return [
        'min' => 100.0,
        'max' => max(100.0, (float) config_value('wallet.topup_max_amount', 1000000)),
    ];
}

function wallet_withdrawal_limits(): array
{
    return [
        'min' => max(0.01, (float) config_value('wallet.withdrawal_min_amount', 1)),
        'max' => 10000000.0,
    ];
}

/** Locks and returns the member's wallet row. Call inside a transaction. */
function wallet_lock(int $userId): array
{
    // Lock first. Running INSERT IGNORE on an existing row takes a shared
    // lock, and two transactions upgrading shared locks to FOR UPDATE
    // deadlock, so the insert only runs for a member without a wallet yet.
    $stmt = db()->prepare('SELECT * FROM wallet_accounts WHERE user_id = :user_id LIMIT 1 FOR UPDATE');
    $stmt->execute(['user_id' => $userId]);
    $wallet = $stmt->fetch();
    if (!$wallet) {
        db()->prepare('INSERT IGNORE INTO wallet_accounts (user_id) VALUES (:user_id)')->execute(['user_id' => $userId]);
        $stmt->execute(['user_id' => $userId]);
        $wallet = $stmt->fetch();
    }
    if (!$wallet) {
        throw new RuntimeException('Wallet account could not be loaded.');
    }
    return $wallet;
}

/**
 * Locks two wallets in a fixed (user id) order, so two members sending each
 * other money at the same moment cannot deadlock.
 *
 * @return array{0: array, 1: array} wallets for $firstUserId, $secondUserId
 */
function wallet_lock_pair(int $firstUserId, int $secondUserId): array
{
    $locked = [];
    foreach ([min($firstUserId, $secondUserId), max($firstUserId, $secondUserId)] as $userId) {
        $locked[$userId] = wallet_lock($userId);
    }
    return [$locked[$firstUserId], $locked[$secondUserId]];
}

function wallet_ledger(int $walletId, string $type, float $amount, string $balanceType, string $description, ?string $reference = null, ?int $relatedUserId = null, ?int $giftPurchaseId = null): void
{
    $hasReference = db_column_exists('wallet_transactions', 'reference');
    db()->prepare(
        'INSERT INTO wallet_transactions (wallet_account_id, related_user_id, gift_purchase_id, transaction_type, amount, balance_type, description'
        . ($hasReference ? ', reference' : '') . ')
         VALUES (:wallet, :related, :gift, :type, :amount, :balance_type, :description' . ($hasReference ? ', :reference' : '') . ')'
    )->execute([
        'wallet' => $walletId,
        'related' => $relatedUserId,
        'gift' => $giftPurchaseId,
        'type' => $type,
        'amount' => number_format($amount, 2, '.', ''),
        'balance_type' => $balanceType,
        'description' => mb_substr($description, 0, 255),
    ] + ($hasReference ? ['reference' => $reference !== null ? mb_substr($reference, 0, 80) : null] : []));
}

function withdrawal_reference(int $id): string
{
    return 'WR-' . $id;
}

/**
 * Creates a withdrawal request. With the same $idempotencyKey a repeated
 * submission returns the original request instead of creating a second one.
 *
 * @return array{id: int, reference: string, duplicate: bool}
 */
function wallet_request_withdrawal(int $userId, $rawAmount, string $payoutMethod, string $payoutDetails, ?string $idempotencyKey = null): array
{
    $limits = wallet_withdrawal_limits();
    $amount = parse_money_amount($rawAmount, $limits['min'], $limits['max'], 'withdrawal amount');
    $payoutMethod = mb_substr(trim($payoutMethod), 0, 80);
    $payoutDetails = mb_substr(trim($payoutDetails), 0, 255);
    if ($payoutMethod === '' || $payoutDetails === '') {
        throw new InvalidArgumentException('Enter your payout method and payout details.');
    }
    // No key (or one that is empty after cleaning) means no idempotency
    // protection for this request - never store an empty key, or every later
    // keyless request would look like a duplicate of the first one.
    $idempotencyKey = $idempotencyKey !== null ? substr((string) preg_replace('/[^A-Za-z0-9_\-]/', '', $idempotencyKey), 0, 64) : '';
    if ($idempotencyKey === '' || !db_column_exists('withdrawal_requests', 'idempotency_key')) {
        $idempotencyKey = null;
    }

    db()->beginTransaction();
    try {
        // Locking the wallet first also serialises duplicate submissions.
        $wallet = wallet_lock($userId);

        if ($idempotencyKey !== null) {
            $existing = db()->prepare('SELECT id FROM withdrawal_requests WHERE user_id = :user_id AND idempotency_key = :key LIMIT 1');
            $existing->execute(['user_id' => $userId, 'key' => $idempotencyKey]);
            $existingId = (int) $existing->fetchColumn();
            if ($existingId > 0) {
                db()->commit();
                return ['id' => $existingId, 'reference' => withdrawal_reference($existingId), 'duplicate' => true];
            }
        }

        if ((float) $wallet['cash_balance'] < $amount) {
            throw new InvalidArgumentException('Insufficient available balance. You can withdraw up to ' . naira((float) $wallet['cash_balance']) . '.');
        }

        db()->prepare('UPDATE wallet_accounts SET cash_balance = cash_balance - :cash_amount, pending_withdrawal = pending_withdrawal + :pending_amount WHERE id = :id')
            ->execute(['cash_amount' => $amount, 'pending_amount' => $amount, 'id' => (int) $wallet['id']]);
        $fields = ['user_id' => $userId, 'wallet_account_id' => (int) $wallet['id'], 'amount' => $amount, 'payout_method' => $payoutMethod, 'payout_details' => $payoutDetails];
        if ($idempotencyKey !== null) {
            $fields['idempotency_key'] = $idempotencyKey;
        }
        db()->prepare('INSERT INTO withdrawal_requests (' . implode(', ', array_keys($fields)) . ') VALUES (:' . implode(', :', array_keys($fields)) . ')')
            ->execute($fields);
        $withdrawalId = (int) db()->lastInsertId();
        wallet_ledger((int) $wallet['id'], 'withdrawal_request', $amount, 'pending_withdrawal', 'Withdrawal requested via ' . $payoutMethod, withdrawal_reference($withdrawalId));
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }

    notify_admins_withdrawal_request($withdrawalId);
    notify_withdrawal_status($withdrawalId, 'requested');
    return ['id' => $withdrawalId, 'reference' => withdrawal_reference($withdrawalId), 'duplicate' => false];
}

/** Moves gift balance to cash. Returns the reference. */
function wallet_convert_gifts(int $userId, $rawAmount): string
{
    $amount = parse_money_amount($rawAmount, 0.01, 10000000, 'amount to convert');
    db()->beginTransaction();
    try {
        $wallet = wallet_lock($userId);
        if ((float) $wallet['gift_balance'] < $amount) {
            throw new InvalidArgumentException('Insufficient gift balance.');
        }
        db()->prepare('UPDATE wallet_accounts SET gift_balance = gift_balance - :gift_amount, cash_balance = cash_balance + :cash_amount WHERE id = :id')
            ->execute(['gift_amount' => $amount, 'cash_amount' => $amount, 'id' => (int) $wallet['id']]);
        $reference = 'CONV-' . (int) $wallet['id'] . '-' . bin2hex(random_bytes(5));
        wallet_ledger((int) $wallet['id'], 'gift_conversion', -$amount, 'gift', 'Converted gifts to cash', $reference);
        wallet_ledger((int) $wallet['id'], 'gift_conversion', $amount, 'cash', 'Cash from gift conversion', $reference);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
    notify_admins_financial('Gift balance converted: ' . naira($amount), 'A member converted gift balance to cash.', [
        'Type' => 'Gift conversion',
        'Status' => 'Completed',
        'User' => admin_user_label($userId),
        'Amount' => naira($amount),
        'Reference' => $reference,
    ]);
    return $reference;
}

/**
 * Sends a catalog gift: sender cash -> recipient gift balance.
 *
 * @return int gift purchase id
 */
function wallet_send_gift(int $senderId, int $recipientId, int $conversationId, int $giftId): int
{
    if ($giftId <= 0 || $recipientId <= 0 || $recipientId === $senderId) {
        throw new InvalidArgumentException('Choose a valid gift and recipient.');
    }
    if ($conversationId <= 0 || !user_can_access_conversation($conversationId, $senderId) || !user_can_access_conversation($conversationId, $recipientId)) {
        throw new InvalidArgumentException('You can only send gifts inside your own conversations.');
    }

    db()->beginTransaction();
    try {
        $giftStmt = db()->prepare('SELECT * FROM gift_catalog WHERE id = :id AND is_active = 1 LIMIT 1');
        $giftStmt->execute(['id' => $giftId]);
        $gift = $giftStmt->fetch();
        if (!$gift) {
            throw new InvalidArgumentException('Gift is unavailable.');
        }
        [$senderWallet, $recipientWallet] = wallet_lock_pair($senderId, $recipientId);

        $price = (float) $gift['price'];
        $redeemable = (float) $gift['redeemable_amount'];
        if ((float) $senderWallet['cash_balance'] < $price) {
            throw new InvalidArgumentException('Insufficient wallet balance.');
        }

        db()->prepare('UPDATE wallet_accounts SET cash_balance = cash_balance - :amount WHERE id = :id')
            ->execute(['amount' => $price, 'id' => (int) $senderWallet['id']]);
        db()->prepare('UPDATE wallet_accounts SET gift_balance = gift_balance + :amount WHERE id = :id')
            ->execute(['amount' => $redeemable, 'id' => (int) $recipientWallet['id']]);
        db()->prepare(
            'INSERT INTO gift_purchases (conversation_id, gift_id, sender_id, recipient_id, price, redeemable_amount)
             VALUES (:conversation_id, :gift_id, :sender_id, :recipient_id, :price, :redeemable_amount)'
        )->execute([
            'conversation_id' => $conversationId,
            'gift_id' => $giftId,
            'sender_id' => $senderId,
            'recipient_id' => $recipientId,
            'price' => $price,
            'redeemable_amount' => $redeemable,
        ]);
        $purchaseId = (int) db()->lastInsertId();
        $reference = 'GIFT-' . $purchaseId;
        wallet_ledger((int) $senderWallet['id'], 'gift_sent', -$price, 'cash', 'Gift sent: ' . $gift['name'], $reference, $recipientId, $purchaseId);
        wallet_ledger((int) $recipientWallet['id'], 'gift_received', $redeemable, 'gift', 'Gift received: ' . $gift['name'], $reference, $senderId, $purchaseId);

        $recipientProfile = get_profile($recipientId);
        db()->prepare('INSERT INTO messages (conversation_id, sender_id, body) VALUES (:conversation_id, :sender_id, :body)')->execute([
            'conversation_id' => $conversationId,
            'sender_id' => $senderId,
            'body' => '[gift:' . (int) $gift['id'] . '] Sent ' . $gift['name'] . ' to ' . ($recipientProfile['display_name'] ?? 'a match') . '.',
        ]);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }

    notify_gift_received($purchaseId);
    notify_admins_financial('Gift purchased: ' . naira($price), 'A member sent a paid gift.', [
        'Type' => 'Gift purchase',
        'Status' => 'Completed',
        'Sender' => admin_user_label($senderId),
        'Recipient' => admin_user_label($recipientId),
        'Gift' => (string) $gift['name'],
        'Paid by sender' => naira($price),
        'Credited to recipient (gift balance)' => naira($redeemable),
        'Platform share' => naira($price - $redeemable),
        'Reference' => $reference,
    ]);
    return $purchaseId;
}

/** Admin alert for a completed financial transaction (best effort, never throws). */
function notify_admins_financial(string $subject, string $intro, array $details): void
{
    try {
        notify_admins($subject, $intro, $details);
    } catch (Throwable $e) {
        error_log('Admin financial alert failed: ' . $e->getMessage());
    }
}

/**
 * Everything the wallet screens show, from the authoritative records. Used by
 * the website wallet page and api/wallet_accounts.php?action=overview.
 */
function wallet_overview(int $userId, int $limit = 50): array
{
    $wallet = ensure_wallet_account($userId);
    $limit = max(1, min(100, $limit));

    $unreleased = 0.0;
    $unreleasedCount = 0;
    if (transport_ready()) {
        $stmt = db()->prepare(
            'SELECT COALESCE(SUM(recipient_amount), 0) AS total, COUNT(*) AS count FROM transport_payments
             WHERE recipient_id = :user_id AND status IN ("awaiting_arrival", "disputed")'
        );
        $stmt->execute(['user_id' => $userId]);
        $row = $stmt->fetch() ?: [];
        $unreleased = (float) ($row['total'] ?? 0);
        $unreleasedCount = (int) ($row['count'] ?? 0);
    }
    // Transport fares this member paid from the wallet that are still held.
    $heldTransport = 0.0;
    if (transport_reversal_ready()) {
        $stmt = db()->prepare(
            'SELECT COALESCE(SUM(amount), 0) FROM transport_payments
             WHERE payer_id = :user_id AND funding_source = "wallet" AND status IN ("awaiting_arrival", "disputed")'
        );
        $stmt->execute(['user_id' => $userId]);
        $heldTransport = (float) $stmt->fetchColumn();
    }

    $funded = db()->prepare('SELECT COALESCE(SUM(amount), 0) FROM wallet_topups WHERE user_id = :user_id AND status = "success"');
    $funded->execute(['user_id' => $userId]);
    $withdrawn = db()->prepare('SELECT COALESCE(SUM(amount), 0) FROM withdrawal_requests WHERE user_id = :user_id AND status = "paid"');
    $withdrawn->execute(['user_id' => $userId]);

    $hasReference = db_column_exists('wallet_transactions', 'reference');
    $ledger = db()->prepare(
        'SELECT id, transaction_type, amount, balance_type, description, ' . ($hasReference ? 'reference' : 'NULL AS reference') . ', created_at
         FROM wallet_transactions WHERE wallet_account_id = :wallet ORDER BY created_at DESC, id DESC LIMIT ' . $limit
    );
    $ledger->execute(['wallet' => (int) $wallet['id']]);

    $withdrawals = db()->prepare(
        'SELECT id, amount, payout_method, status, requested_at, reviewed_at FROM withdrawal_requests
         WHERE user_id = :user_id ORDER BY requested_at DESC, id DESC LIMIT ' . $limit
    );
    $withdrawals->execute(['user_id' => $userId]);

    $topups = db()->prepare(
        'SELECT id, reference, amount, fee_amount, payable_amount, status, paystack_status, paid_at, created_at FROM wallet_topups
         WHERE user_id = :user_id ORDER BY created_at DESC, id DESC LIMIT ' . $limit
    );
    $topups->execute(['user_id' => $userId]);

    return [
        'available_balance' => (float) $wallet['cash_balance'],
        'gift_balance' => (float) $wallet['gift_balance'],
        'pending_withdrawal' => (float) $wallet['pending_withdrawal'],
        'unreleased_transport' => $unreleased,
        'unreleased_transport_count' => $unreleasedCount,
        'held_transport' => $heldTransport,
        'total_funded' => (float) $funded->fetchColumn(),
        'total_withdrawn' => (float) $withdrawn->fetchColumn(),
        'currency' => 'NGN',
        'withdrawal_limits' => wallet_withdrawal_limits(),
        'topup_limits' => wallet_topup_limits(),
        'transactions' => array_map(function (array $row) {
            return [
                'id' => (int) $row['id'],
                'type' => $row['transaction_type'],
                'amount' => (float) $row['amount'],
                'balance_type' => $row['balance_type'],
                'description' => $row['description'],
                'reference' => $row['reference'],
                'created_at' => $row['created_at'],
            ];
        }, $ledger->fetchAll()),
        'withdrawals' => array_map(function (array $row) {
            return [
                'id' => (int) $row['id'],
                'reference' => withdrawal_reference((int) $row['id']),
                'amount' => (float) $row['amount'],
                'payout_method' => $row['payout_method'],
                'status' => $row['status'],
                'requested_at' => $row['requested_at'],
                'reviewed_at' => $row['reviewed_at'],
            ];
        }, $withdrawals->fetchAll()),
        'topups' => array_map(function (array $row) {
            return [
                'id' => (int) $row['id'],
                'reference' => $row['reference'],
                'amount' => (float) $row['amount'],
                'fee_amount' => (float) $row['fee_amount'],
                'payable_amount' => (float) $row['payable_amount'],
                'status' => $row['status'],
                'paid_at' => $row['paid_at'],
                'created_at' => $row['created_at'],
            ];
        }, $topups->fetchAll()),
    ];
}
