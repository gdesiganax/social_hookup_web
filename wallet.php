<?php
require __DIR__ . '/app/bootstrap.php';

// Wallet overview: same authoritative data as the app's Wallet screen
// (api/wallet_accounts.php?action=overview -> wallet_overview()).
$user = require_auth();
$wallet = wallet_overview((int) $user['id'], 50);
$withdrawKey = bin2hex(random_bytes(16));

$statusBadge = function (string $status): string {
    $map = [
        'success' => 'bg-success', 'paid' => 'bg-success', 'approved' => 'bg-primary',
        'pending' => 'bg-warning text-dark', 'failed' => 'bg-danger', 'rejected' => 'bg-danger',
    ];
    return '<span class="badge ' . ($map[$status] ?? 'bg-secondary') . '">' . e(ucfirst($status)) . '</span>';
};

$pageTitle = 'Wallet';
$activePage = 'wallet';
require APP_ROOT . '/app/layout-header.php';
?>

<h1 class="h3 fw-bold mb-3"><i class="bi bi-wallet2 me-2"></i>Wallet</h1>

<div class="row g-3 mb-4">
  <?php foreach ([
      ['Available balance', $wallet['available_balance'], 'Can be withdrawn or spent', 'bi-cash-coin text-success'],
      ['Unreleased transport', $wallet['unreleased_transport'], $wallet['unreleased_transport_count'] . ' payment(s) awaiting arrival or review', 'bi-shield-lock text-primary'],
      ['Pending withdrawal', $wallet['pending_withdrawal'], 'Requested, awaiting payout', 'bi-hourglass-split text-warning'],
      ['Held for transport', $wallet['held_transport'] ?? 0, 'Fares you paid from your wallet, held until arrival or reversal', 'bi-car-front text-primary'],
      ['Gift balance', $wallet['gift_balance'], 'Convert to cash to withdraw', 'bi-gift text-danger'],
      ['Total funded', $wallet['total_funded'], 'Successful Paystack top-ups', 'bi-arrow-down-circle text-info'],
      ['Total withdrawn', $wallet['total_withdrawn'], 'Paid withdrawals', 'bi-bank text-secondary'],
  ] as [$label, $value, $hint, $icon]): ?>
    <div class="col-6 col-lg-4">
      <div class="card p-3 h-100" data-wallet-metric="<?= e($label) ?>">
        <div class="d-flex align-items-center gap-2 text-muted small"><i class="bi <?= e($icon) ?>"></i><?= e($label) ?></div>
        <div class="fs-4 fw-bold mt-1"><?= e(money_naira((float) $value)) ?></div>
        <div class="small text-muted"><?= e($hint) ?></div>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<div class="row g-3 mb-4">
  <div class="col-lg-4">
    <div class="card p-3 h-100">
      <h2 class="h6 fw-bold"><i class="bi bi-plus-circle me-1"></i>Fund wallet</h2>
      <form method="post" action="<?= e(url('actions/fund_wallet.php')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="return" value="wallet">
        <input class="form-control mb-2" type="number" step="0.01" min="<?= e((string) $wallet['topup_limits']['min']) ?>" max="<?= e((string) $wallet['topup_limits']['max']) ?>" name="amount" placeholder="Amount (NGN)" required>
        <button class="btn btn-primary rounded-pill w-100">Pay with Paystack</button>
        <div class="form-text">Credited only after Paystack confirms the payment. A <?= e(rtrim(rtrim(number_format((float) config_value('paystack.transaction_charge_percent', 3), 2), '0'), '.')) ?>% processing fee is added.</div>
      </form>
    </div>
  </div>
  <div class="col-lg-4">
    <div class="card p-3 h-100">
      <h2 class="h6 fw-bold"><i class="bi bi-bank me-1"></i>Request withdrawal</h2>
      <form method="post" action="<?= e(url('actions/request_withdrawal.php')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="return" value="wallet">
        <input type="hidden" name="idempotency_key" value="<?= e($withdrawKey) ?>">
        <input class="form-control mb-2" type="number" step="0.01" min="<?= e((string) $wallet['withdrawal_limits']['min']) ?>" max="<?= e((string) $wallet['available_balance']) ?>" name="amount" placeholder="Amount (max <?= e(money_naira($wallet['available_balance'])) ?>)" required>
        <input class="form-control mb-2" name="payout_method" maxlength="80" placeholder="Payout method (e.g. Bank transfer)" required>
        <input class="form-control mb-2" name="payout_details" maxlength="255" placeholder="Bank, account number, account name" required>
        <button class="btn btn-outline-primary rounded-pill w-100" <?= $wallet['available_balance'] <= 0 ? 'disabled' : '' ?>>Request withdrawal</button>
        <div class="form-text">Only your available balance can be withdrawn.</div>
      </form>
    </div>
  </div>
  <div class="col-lg-4">
    <div class="card p-3 h-100">
      <h2 class="h6 fw-bold"><i class="bi bi-arrow-left-right me-1"></i>Convert gifts to cash</h2>
      <form method="post" action="<?= e(url('actions/convert_gifts.php')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="return" value="wallet">
        <input class="form-control mb-2" type="number" step="0.01" min="0.01" max="<?= e((string) $wallet['gift_balance']) ?>" name="amount" placeholder="Amount (max <?= e(money_naira($wallet['gift_balance'])) ?>)" required>
        <button class="btn btn-outline-secondary rounded-pill w-100" <?= $wallet['gift_balance'] <= 0 ? 'disabled' : '' ?>>Convert</button>
      </form>
    </div>
  </div>
</div>

<div class="card p-3 mb-4">
  <h2 class="h6 fw-bold mb-3">Transaction history</h2>
  <div class="table-responsive">
    <table class="table table-sm align-middle mb-0" data-wallet-transactions>
      <thead class="table-light"><tr><th>Date</th><th>Description</th><th>Reference</th><th>Balance</th><th class="text-end">Amount</th></tr></thead>
      <tbody>
        <?php foreach ($wallet['transactions'] as $tx): ?>
          <tr>
            <td class="small text-nowrap"><?= time_tag($tx['created_at']) ?></td>
            <td><?= e($tx['description']) ?></td>
            <td class="small"><code><?= e((string) ($tx['reference'] ?? '')) ?></code></td>
            <td class="small"><?= e(str_replace('_', ' ', $tx['balance_type'])) ?></td>
            <td class="text-end fw-semibold <?= $tx['amount'] < 0 ? 'text-danger' : 'text-success' ?>"><?= $tx['amount'] >= 0 ? '+' : '' ?><?= e(money_naira($tx['amount'])) ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$wallet['transactions']): ?><tr><td colspan="5" class="text-center text-muted py-3">No transactions yet.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="row g-3">
  <div class="col-lg-6">
    <div class="card p-3 h-100">
      <h2 class="h6 fw-bold mb-3">Withdrawal history</h2>
      <table class="table table-sm align-middle mb-0" data-wallet-withdrawals>
        <thead class="table-light"><tr><th>Reference</th><th>Requested</th><th>Status</th><th class="text-end">Amount</th></tr></thead>
        <tbody>
          <?php foreach ($wallet['withdrawals'] as $w): ?>
            <tr>
              <td class="small"><code><?= e($w['reference']) ?></code><div class="text-muted"><?= e($w['payout_method']) ?></div></td>
              <td class="small"><?= time_tag($w['requested_at'], 'date') ?></td>
              <td><?= $statusBadge($w['status']) ?></td>
              <td class="text-end"><?= e(money_naira($w['amount'])) ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$wallet['withdrawals']): ?><tr><td colspan="4" class="text-center text-muted py-3">No withdrawals yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
  <div class="col-lg-6">
    <div class="card p-3 h-100">
      <h2 class="h6 fw-bold mb-3">Top-ups</h2>
      <table class="table table-sm align-middle mb-0" data-wallet-topups>
        <thead class="table-light"><tr><th>Reference</th><th>Date</th><th>Status</th><th class="text-end">Credited</th></tr></thead>
        <tbody>
          <?php foreach ($wallet['topups'] as $t): ?>
            <tr>
              <td class="small"><code><?= e($t['reference']) ?></code></td>
              <td class="small"><?= time_tag($t['paid_at'] ?: $t['created_at'], 'date') ?></td>
              <td><?= $statusBadge($t['status']) ?></td>
              <td class="text-end"><?= e(money_naira($t['amount'])) ?><div class="small text-muted">charged <?= e(money_naira($t['payable_amount'])) ?></div></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$wallet['topups']): ?><tr><td colspan="4" class="text-center text-muted py-3">No top-ups yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php require APP_ROOT . '/app/layout-footer.php'; ?>
