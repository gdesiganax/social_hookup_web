<?php

declare(strict_types=1);

require __DIR__ . '/_resource.php';

$action = (string) ($_GET['action'] ?? api_input()['action'] ?? '');

function wallet_balance_is_public(int $userId): bool
{
    if (!db_column_exists('profiles', 'show_wallet_balance')) {
        return false;
    }
    $stmt = db()->prepare('SELECT show_wallet_balance FROM profiles WHERE user_id = :id LIMIT 1');
    $stmt->execute(['id' => $userId]);
    return (int) $stmt->fetchColumn() === 1;
}

if ($action === 'mine' && api_method() === 'GET') {
    $user = api_auth_user(true);
    $wallet = ensure_wallet_account((int) $user['id']);
    $wallet['show_wallet_balance'] = wallet_balance_is_public((int) $user['id']);
    api_json(['ok' => true, 'data' => $wallet]);
}

// Balances of another member: only when they chose to show them. The owner
// and admins always see them.
if ($action === 'summary' && api_method() === 'GET') {
    $viewer = api_auth_user(true);
    $userId = api_int('user_id');
    if ($userId <= 0) {
        api_error('user_id is required.');
    }
    $isOwner = $userId === (int) $viewer['id'];
    $isPublic = wallet_balance_is_public($userId);
    if (!$isOwner && !api_is_admin($viewer) && !$isPublic) {
        api_json(['ok' => true, 'data' => ['user_id' => $userId, 'visible' => false]]);
    }
    $wallet = ensure_wallet_account($userId);
    api_json(['ok' => true, 'data' => [
        'user_id' => (int) $wallet['user_id'],
        'visible' => true,
        'is_public' => $isPublic,
        'cash_balance' => (float) $wallet['cash_balance'],
        'gift_balance' => (float) $wallet['gift_balance'],
        'pending_withdrawal' => (float) $wallet['pending_withdrawal'],
    ]]);
}

if ($action === 'privacy' && in_array(api_method(), ['POST', 'PATCH'], true)) {
    $user = api_auth_user(true);
    if (!db_column_exists('profiles', 'show_wallet_balance')) {
        api_error('Wallet privacy is not available yet.', 503);
    }
    $input = api_input();
    if (!array_key_exists('show_wallet_balance', $input)) {
        api_error('show_wallet_balance is required.');
    }
    $show = filter_var($input['show_wallet_balance'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    db()->prepare('UPDATE profiles SET show_wallet_balance = :show WHERE user_id = :id')
        ->execute(['show' => $show, 'id' => (int) $user['id']]);
    api_json(['ok' => true, 'data' => ['show_wallet_balance' => (bool) $show]]);
}

if ($action === 'convert_gifts' && api_method() === 'POST') {
    $user = api_auth_user(true);
    try {
        wallet_convert_gifts((int) $user['id'], api_input()['amount'] ?? null);
    } catch (InvalidArgumentException $e) {
        api_error($e->getMessage(), 422);
    } catch (Throwable $e) {
        api_error('Conversion failed.', 500);
    }
    api_json(['ok' => true, 'data' => ensure_wallet_account((int) $user['id'])]);
}

// Balances, unreleased funds, totals and history - the same data the website
// wallet page shows.
if ($action === 'overview' && api_method() === 'GET') {
    $user = api_auth_user(true);
    api_json(['ok' => true, 'data' => wallet_overview((int) $user['id'], api_int('limit', 50))]);
}

api_handle_resource([
    'table' => 'wallet_accounts',
    'primary_key' => 'id',
    'filters' => ['id', 'user_id'],
    'owner_column' => 'user_id',
    'admin_write' => true,
    'create' => ['user_id', 'cash_balance', 'gift_balance', 'pending_withdrawal'],
    'update' => ['cash_balance', 'gift_balance', 'pending_withdrawal'],
]);
