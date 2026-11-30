<?php
require __DIR__ . '/app/bootstrap.php';

// Transport payments you made or received (same data and rules as the app's
// Transport payments screen). New payments are started from a chat in the app.
$user = require_auth();
$ready = transport_ready();
$payments = $ready ? transport_payments_for_user((int) $user['id'], 50) : [];

$pageTitle = 'Transport payments';
$activePage = 'transport';
require APP_ROOT . '/app/layout-header.php';
?>

<div class="row justify-content-center">
  <div class="col-lg-8">
    <h1 class="h3 fw-bold mb-1"><i class="bi bi-car-front me-2"></i>Transport payments</h1>
    <p class="text-muted">Money is held safely until the recipient confirms arrival with the payer's arrival code.
      If the recipient hasn't accepted a payment <?= (int) TRANSPORT_REVERSAL_HOURS ?> hours after it was made, the payer can reverse it back to their wallet.</p>

    <?php foreach ($payments as $payment): ?>
      <?php
        $isPayer = $payment['role'] === 'payer';
        $name = $payment['counterparty_name'] ?: 'Member';
        $badge = [
            'awaiting_arrival' => 'bg-primary', 'disputed' => 'bg-danger', 'released' => 'bg-success',
            'initiated' => 'bg-warning text-dark', 'refunded' => 'bg-secondary', 'reversed' => 'bg-secondary',
        ][$payment['status']] ?? 'bg-light text-dark';
        $reversal = $payment['reversal_status'] ?? null;
        $countdown = $payment['seconds_until_reversible'] ?? null;
      ?>
      <div class="card p-4 mb-3 transport-card" id="payment-<?= (int) $payment['id'] ?>">
        <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
          <h2 class="h6 fw-bold mb-0">
            <i class="bi <?= $isPayer ? 'bi-arrow-up-right' : 'bi-arrow-down-left' ?> me-1 text-primary"></i>
            <?= e($isPayer ? 'You paid for ' . $name : $name . ' paid for you') ?>
          </h2>
          <span class="badge <?= e($badge) ?>"><?= e($payment['status_label']) ?></span>
        </div>
        <div class="small">
          <div class="d-flex justify-content-between"><span>Transport fare</span><span><?= e(money_naira($payment['amount'])) ?></span></div>
          <div class="d-flex justify-content-between"><span>Platform commission (<?= e(rtrim(rtrim(money_string($payment['commission_percent']), '0'), '.')) ?>%)</span><span>- <?= e(money_naira($payment['commission_amount'])) ?></span></div>
          <div class="d-flex justify-content-between fw-bold"><span><?= $isPayer ? 'Recipient receives' : 'You receive' ?></span><span><?= e(money_naira($payment['recipient_amount'])) ?></span></div>
          <?php if ($isPayer): ?>
            <?php if (($payment['funding_source'] ?? '') === 'wallet'): ?>
              <div class="d-flex justify-content-between text-muted"><span>Paid from your wallet</span><span><?= e(money_naira($payment['payable_amount'])) ?></span></div>
            <?php else: ?>
              <div class="d-flex justify-content-between text-muted"><span>You were charged (incl. processing)</span><span><?= e(money_naira($payment['payable_amount'])) ?></span></div>
            <?php endif; ?>
          <?php endif; ?>
          <?php if ($payment['paid_at']): ?>
            <div class="d-flex justify-content-between text-muted"><span>Paid</span><span><?= time_tag($payment['paid_at']) ?></span></div>
          <?php endif; ?>
          <?php if (!empty($payment['accepted_at'])): ?>
            <div class="d-flex justify-content-between text-muted"><span>Accepted</span><span><?= time_tag($payment['accepted_at']) ?></span></div>
          <?php endif; ?>
          <?php if (!empty($payment['reversed_at'])): ?>
            <div class="d-flex justify-content-between text-muted"><span>Reversed to payer's wallet</span><span><?= time_tag($payment['reversed_at']) ?></span></div>
          <?php endif; ?>
        </div>

        <?php if ($payment['status'] === 'awaiting_arrival' && $reversal !== null): ?>
          <div class="alert <?= $reversal === 'available' ? 'alert-warning' : 'alert-light' ?> border small mt-3 mb-0" data-reversal-status="<?= e($reversal) ?>">
            <?php if ($reversal === 'accepted'): ?>
              <i class="bi bi-check2-circle me-1"></i><?= $isPayer
                  ? e($name) . ' accepted this payment, so it can no longer be reversed. Use Report a problem if something goes wrong.'
                  : "You accepted this payment. Enter the payer's arrival code when you arrive to receive the money." ?>
            <?php elseif ($reversal === 'locked'): ?>
              <i class="bi bi-hourglass-split me-1"></i><?= $isPayer
                  ? 'If ' . e($name) . " hasn't accepted by " . time_tag($payment['reversible_at']) . ', you can reverse it back to your wallet.'
                  : "Accept to claim this payment. If you don't accept by " . time_tag($payment['reversible_at']) . ', ' . e($name) . ' can reverse it.' ?>
              <span class="fw-semibold" data-countdown-seconds="<?= (int) $countdown ?>"></span>
            <?php else: ?>
              <i class="bi bi-arrow-counterclockwise me-1"></i><?= $isPayer
                  ? e($name) . " hasn't accepted within " . (int) TRANSPORT_REVERSAL_HOURS . ' hours. You can reverse it and get ' . e(money_naira($payment['amount'])) . ' back in your wallet.'
                  : "You haven't accepted this payment and " . e($name) . ' can now reverse it. Accept to claim it.' ?>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <?php if (!empty($payment['arrival_code'])): ?>
          <div class="alert alert-light border mt-3 mb-0 text-center">
            <div class="small text-muted">Arrival code</div>
            <div class="fs-3 fw-bold" style="letter-spacing: .4em"><?= e($payment['arrival_code']) ?></div>
            <div class="small text-muted">Give this to <?= e($name) ?> only when they arrive. Sharing it releases the money.</div>
          </div>
        <?php endif; ?>
        <?php if ($payment['dispute_reason']): ?><div class="small text-danger mt-2">Issue: <?= e($payment['dispute_reason']) ?></div><?php endif; ?>
        <?php if ($payment['resolution_note']): ?><div class="small mt-1">Support: <?= e($payment['resolution_note']) ?></div><?php endif; ?>

        <div class="d-flex flex-wrap gap-2 justify-content-end mt-3">
          <?php if ($isPayer && $payment['status'] === 'initiated'): ?>
            <form method="post" action="<?= e(url('actions/transport_action.php')) ?>" class="m-0">
              <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $payment['id'] ?>">
              <button class="btn btn-sm btn-link" name="action" value="cancel">Cancel</button>
              <button class="btn btn-sm btn-outline-primary rounded-pill" name="action" value="verify">I've paid</button>
            </form>
            <?php if (!empty($payment['authorization_url'])): ?>
              <a class="btn btn-sm btn-primary rounded-pill" href="<?= e($payment['authorization_url']) ?>">Pay now</a>
            <?php endif; ?>
          <?php endif; ?>
          <?php if ($payment['status'] === 'awaiting_arrival'): ?>
            <?php if (!empty($payment['can_accept'])): ?>
              <form method="post" action="<?= e(url('actions/transport_action.php')) ?>" class="m-0">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $payment['id'] ?>">
                <button class="btn btn-sm btn-success rounded-pill" name="action" value="accept">Accept payment</button>
              </form>
            <?php endif; ?>
            <?php if (!empty($payment['can_reverse'])): ?>
              <form method="post" action="<?= e(url('actions/transport_action.php')) ?>" class="m-0"
                    onsubmit="return confirm('Reverse this payment? <?= e(money_naira($payment['amount'])) ?> goes back to your wallet.');">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $payment['id'] ?>">
                <button class="btn btn-sm btn-warning rounded-pill" name="action" value="reverse">Reverse to my wallet</button>
              </form>
            <?php endif; ?>
            <?php if (!$isPayer): ?>
              <form method="post" action="<?= e(url('actions/transport_action.php')) ?>" class="d-flex gap-2 m-0">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $payment['id'] ?>">
                <input class="form-control form-control-sm" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" placeholder="Arrival code" required style="max-width: 9rem">
                <button class="btn btn-sm btn-primary rounded-pill" name="action" value="confirm_arrival">Confirm arrival</button>
              </form>
            <?php endif; ?>
            <button class="btn btn-sm btn-outline-danger rounded-pill" type="button" data-bs-toggle="collapse" data-bs-target="#dispute-<?= (int) $payment['id'] ?>">Report a problem</button>
          <?php endif; ?>
        </div>
        <?php if ($payment['status'] === 'awaiting_arrival'): ?>
          <form method="post" action="<?= e(url('actions/transport_action.php')) ?>" class="collapse mt-2" id="dispute-<?= (int) $payment['id'] ?>">
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $payment['id'] ?>">
            <textarea class="form-control form-control-sm mb-2" name="reason" maxlength="255" rows="2" placeholder="What went wrong?" required></textarea>
            <button class="btn btn-sm btn-danger rounded-pill" name="action" value="dispute">Send to support</button>
          </form>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>

    <?php if (!$payments): ?>
      <div class="card p-5 text-center text-muted">No transport payments yet. Open a chat in the app to pay for someone's ride.</div>
    <?php endif; ?>
  </div>
</div>

<?php require APP_ROOT . '/app/layout-footer.php'; ?>
