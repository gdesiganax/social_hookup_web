<?php
require dirname(__DIR__) . '/app/bootstrap.php';

$user = require_admin();
$statuses = ['initiated', 'awaiting_arrival', 'disputed', 'released', 'refunded', 'reversed', 'failed', 'cancelled'];
$search = trim((string) ($_GET['search'] ?? ''));
$status = in_array(($_GET['status'] ?? ''), $statuses, true) ? (string) $_GET['status'] : '';
$ready = transport_ready();
$payments = $ready ? admin_transport_payments($search, $status) : [];
$totals = $ready ? admin_transport_totals() : ['held' => 0, 'commission_earned' => 0, 'released' => 0, 'disputed' => 0];

$pageTitle = 'Transport payments';
$activePage = 'admin-transport-payments';
require APP_ROOT . '/app/layout-header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
  <div>
    <h1 class="h2 fw-bold mb-1"><i class="bi bi-car-front me-2"></i>Transport payments</h1>
    <p class="text-muted mb-0">Escrowed transport fares. Funds reach the recipient's wallet only after arrival is confirmed. Commission: <?= e(rtrim(rtrim(money_string(transport_commission_percent()), '0'), '.')) ?>%.</p>
  </div>
  <a class="btn btn-outline-primary rounded-pill" href="<?= e(url('admin/settings.php')) ?>"><i class="bi bi-gear me-1"></i>Commission setting</a>
</div>

<?php if (!$ready): ?>
  <div class="alert alert-warning">Run <code>database/migration_2026_11_28_post_locations_transport.sql</code> to enable transport payments.</div>
<?php endif; ?>

<div class="row g-4 mb-4">
  <?php foreach ([
      ['Held in escrow', money_naira($totals['held']), 'bi-shield-lock text-primary'],
      ['Open disputes', (string) $totals['disputed'], 'bi-exclamation-triangle text-danger'],
      ['Released to members', money_naira($totals['released']), 'bi-wallet2 text-success'],
      ['Commission earned', money_naira($totals['commission_earned']), 'bi-graph-up-arrow text-warning'],
  ] as [$label, $value, $icon]): ?>
    <div class="col-sm-6 col-lg-3">
      <div class="card metric-card p-3 text-center">
        <i class="bi <?= e($icon) ?> fs-2"></i>
        <h2 class="fw-bold mt-2 h4"><?= e($value) ?></h2>
        <span class="text-muted"><?= e($label) ?></span>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<div class="card p-4">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
    <h2 class="h5 fw-bold mb-0"><i class="bi bi-list-check me-2"></i>Payments</h2>
    <form class="d-flex flex-wrap gap-2" method="get">
      <input type="text" class="form-control" name="search" value="<?= e($search) ?>" placeholder="Reference, name or email">
      <select class="form-select" name="status">
        <option value="">All statuses</option>
        <?php foreach ($statuses as $option): ?>
          <option value="<?= e($option) ?>" <?= $status === $option ? 'selected' : '' ?>><?= e(transport_status_label($option)) ?></option>
        <?php endforeach; ?>
      </select>
      <button class="btn btn-primary rounded-pill" title="Filter"><i class="bi bi-search"></i></button>
    </form>
  </div>

  <div class="table-responsive">
    <table class="table admin-table align-middle">
      <thead class="table-light">
        <tr>
          <th>Payer &rarr; Recipient</th>
          <th class="text-end">Fare</th>
          <th class="text-end">Commission</th>
          <th class="text-end">Recipient gets</th>
          <th>Status</th>
          <th>Reference</th>
          <th class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($payments as $payment): ?>
          <?php
            $badge = [
                'awaiting_arrival' => 'bg-primary', 'disputed' => 'bg-danger', 'released' => 'bg-success',
                'refunded' => 'bg-secondary', 'reversed' => 'bg-secondary', 'initiated' => 'bg-warning text-dark',
            ][$payment['status']] ?? 'bg-light text-dark';
            $canResolve = in_array($payment['status'], ['awaiting_arrival', 'disputed'], true);
          ?>
          <tr>
            <td class="small">
              <strong><?= e($payment['payer_name'] ?: $payment['payer_email']) ?></strong> <span class="text-muted"><?= e($payment['payer_email']) ?></span><br>
              &rarr; <strong><?= e($payment['recipient_name'] ?: $payment['recipient_email']) ?></strong> <span class="text-muted"><?= e($payment['recipient_email']) ?></span>
            </td>
            <td class="text-end fw-semibold"><?= e(money_naira((float) $payment['amount'])) ?><div class="small text-muted">charged <?= e(money_naira((float) $payment['payable_amount'])) ?></div></td>
            <td class="text-end"><?= e(money_naira((float) $payment['commission_amount'])) ?><div class="small text-muted"><?= e(rtrim(rtrim(money_string((float) $payment['commission_percent']), '0'), '.')) ?>%</div></td>
            <td class="text-end"><?= e(money_naira((float) $payment['recipient_amount'])) ?></td>
            <td>
              <span class="badge <?= e($badge) ?> status-badge"><?= e(transport_status_label((string) $payment['status'])) ?></span>
              <?php if ($payment['dispute_reason']): ?><div class="small text-danger mt-1"><?= e($payment['dispute_reason']) ?></div><?php endif; ?>
              <?php if ($payment['resolution_note']): ?><div class="small text-muted mt-1"><?= e($payment['resolution_note']) ?></div><?php endif; ?>
              <div class="small text-muted mt-1"><?= time_tag($payment['paid_at'] ?: $payment['created_at']) ?></div>
            </td>
            <td class="small"><code><?= e($payment['reference']) ?></code></td>
            <td class="text-end">
              <?php if ($canResolve): ?>
                <form method="post" action="<?= e(url('actions/admin_transport_payment.php')) ?>" class="d-flex flex-column gap-1 align-items-end">
                  <?= csrf_field() ?>
                  <input type="hidden" name="payment_id" value="<?= (int) $payment['id'] ?>">
                  <input type="text" class="form-control form-control-sm" name="note" maxlength="255" placeholder="Resolution note">
                  <div>
                    <button class="btn btn-sm btn-success rounded-pill" name="action" value="release" data-confirm="Release <?= e(money_naira((float) $payment['recipient_amount'])) ?> to the recipient's wallet?" title="Release to recipient"><i class="bi bi-wallet2"></i> Release</button>
                    <button class="btn btn-sm btn-outline-danger rounded-pill" name="action" value="refund" data-confirm="Refund <?= e(money_naira((float) $payment['payable_amount'])) ?> to the payer through Paystack?" title="Refund payer"><i class="bi bi-arrow-counterclockwise"></i> Refund</button>
                  </div>
                </form>
              <?php else: ?>
                <span class="text-muted small">&mdash;</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$payments): ?>
          <tr><td colspan="7" class="text-center text-muted py-4">No transport payments match this filter.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php require APP_ROOT . '/app/layout-footer.php'; ?>
