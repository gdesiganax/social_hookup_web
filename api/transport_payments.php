<?php

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

/*
 * Pay transport (escrow). All actions need a bearer token.
 *
 * GET  ?action=quote&amount=5000              fare breakdown (commission, fees, net)
 * GET  ?action=mine                           payments you made or received
 * GET  ?action=show&id=1
 * POST ?action=initiate   {recipient_id, amount, conversation_id?}  -> Paystack checkout URL
 *      with funding_source=wallet (+ idempotency_key): fare taken from the
 *      available wallet balance and held at once; 201 new, 200 duplicate
 * POST ?action=accept     {id}                recipient only; closes reversal
 * POST ?action=reverse    {id}                payer only; 24 h after payment,
 *                                             if not accepted; fare back to wallet
 * POST ?action=verify     {id}                re-check payment with Paystack
 * POST ?action=confirm_arrival {id, code}     recipient only; releases funds
 * POST ?action=dispute    {id, reason}        payer or recipient
 * POST ?action=cancel     {id}                payer only, unpaid payments
 */

$user = api_auth_user(true);
if (!transport_ready()) {
    api_error('Transport payments are not available yet.', 503);
}

$action = (string) ($_GET['action'] ?? api_input()['action'] ?? 'mine');
$method = api_method();
$input = api_input();
$userId = (int) $user['id'];

/** Runs a member action, mapping validation errors to 422. */
function transport_api_run(callable $callback)
{
    try {
        return $callback();
    } catch (InvalidArgumentException $e) {
        api_error($e->getMessage(), 422);
    } catch (RuntimeException $e) {
        api_error($e->getMessage(), 502);
    } catch (Throwable $e) {
        error_log('Transport API error: ' . $e->getMessage());
        api_error('Something went wrong. Please try again.', 500);
    }
}

function transport_api_id(array $input): int
{
    $id = (int) ($input['id'] ?? $_GET['id'] ?? 0);
    if ($id <= 0) {
        api_error('id is required.');
    }
    return $id;
}

if ($action === 'quote' && $method === 'GET') {
    $amount = (float) ($_GET['amount'] ?? 0);
    $quote = transport_api_run(function () use ($amount) {
        return transport_quote($amount);
    });
    api_json(['ok' => true, 'data' => $quote + ['limits' => transport_limits()]]);
}

if ($action === 'mine' && $method === 'GET') {
    api_json(['ok' => true, 'data' => transport_payments_for_user($userId, api_int('limit', 30))]);
}

if ($action === 'show' && $method === 'GET') {
    $row = transport_payment_for_user(transport_api_id($input), $userId);
    if (!$row) {
        api_error('Transport payment not found.', 404);
    }
    api_json(['ok' => true, 'data' => $row]);
}

if ($method !== 'POST') {
    api_error('Method not allowed.', 405);
}

if ($action === 'initiate' && ($input['funding_source'] ?? '') === 'wallet') {
    $row = transport_api_run(function () use ($user, $input) {
        return pay_transport_from_wallet(
            $user,
            (int) ($input['recipient_id'] ?? 0),
            (float) ($input['amount'] ?? 0),
            (int) ($input['conversation_id'] ?? 0),
            isset($input['idempotency_key']) ? (string) $input['idempotency_key'] : null
        );
    });
    $duplicate = !empty($row['duplicate']);
    unset($row['duplicate']);
    api_json(['ok' => true, 'data' => $row, 'duplicate' => $duplicate], $duplicate ? 200 : 201);
}

if ($action === 'initiate') {
    $row = transport_api_run(function () use ($user, $input) {
        return initiate_transport_payment(
            $user,
            (int) ($input['recipient_id'] ?? 0),
            (float) ($input['amount'] ?? 0),
            (int) ($input['conversation_id'] ?? 0)
        );
    });
    api_json(['ok' => true, 'data' => $row], 201);
}

if ($action === 'verify') {
    $id = transport_api_id($input);
    $payment = transport_find($id);
    if (!$payment || (int) $payment['payer_id'] !== $userId) {
        api_error('Transport payment not found.', 404);
    }
    if (in_array($payment['status'], ['initiated', 'cancelled', 'failed'], true)) {
        transport_api_run(function () use ($payment) {
            return verify_transport_payment_and_notify((string) $payment['reference']);
        });
    }
    api_json(['ok' => true, 'data' => transport_payment_for_user($id, $userId)]);
}

if ($action === 'confirm_arrival') {
    $id = transport_api_id($input);
    $row = transport_api_run(function () use ($user, $id, $input) {
        return confirm_transport_arrival($user, $id, (string) ($input['code'] ?? ''));
    });
    api_json(['ok' => true, 'data' => $row]);
}

if ($action === 'dispute') {
    $id = transport_api_id($input);
    $row = transport_api_run(function () use ($user, $id, $input) {
        return dispute_transport_payment($user, $id, (string) ($input['reason'] ?? ''));
    });
    api_json(['ok' => true, 'data' => $row]);
}

if ($action === 'accept') {
    $id = transport_api_id($input);
    $row = transport_api_run(function () use ($user, $id) {
        return accept_transport_payment($user, $id);
    });
    api_json(['ok' => true, 'data' => $row]);
}

if ($action === 'reverse') {
    $id = transport_api_id($input);
    $row = transport_api_run(function () use ($user, $id) {
        return reverse_transport_payment($user, $id);
    });
    api_json(['ok' => true, 'data' => $row]);
}

if ($action === 'cancel') {
    $id = transport_api_id($input);
    $row = transport_api_run(function () use ($user, $id) {
        return cancel_transport_payment($user, $id);
    });
    api_json(['ok' => true, 'data' => $row]);
}

api_error('Unknown action.', 404);
