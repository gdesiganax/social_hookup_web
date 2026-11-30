USE hookup;

-- Wallet & transaction security audit. Run after
-- migration_2026_11_29_notifications_wallet_privacy.sql.

-- Every ledger entry can carry the reference of the money movement it belongs
-- to (Paystack reference, WR-<id> withdrawal, transport reference, GIFT-<id>),
-- so app and website show the same references and admins can trace entries.
ALTER TABLE wallet_transactions
  ADD COLUMN reference VARCHAR(80) NULL AFTER description,
  ADD INDEX idx_wallet_transactions_reference (reference);

-- Withdrawals: an idempotency key per request stops a double-tap or
-- re-submitted form from creating two withdrawals; reviewed_by records which
-- admin approved/paid/rejected it; amounts must be positive at database level.
ALTER TABLE withdrawal_requests
  ADD COLUMN idempotency_key VARCHAR(64) NULL AFTER payout_details,
  ADD COLUMN reviewed_by BIGINT UNSIGNED NULL AFTER reviewed_at,
  ADD UNIQUE KEY uq_withdrawals_idempotency (user_id, idempotency_key),
  ADD CONSTRAINT fk_withdrawals_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL,
  ADD CONSTRAINT chk_withdrawals_amount CHECK (amount > 0);

-- Top-ups: positive amounts, and the charged amount covers the wallet credit.
ALTER TABLE wallet_topups
  ADD CONSTRAINT chk_wallet_topups_amounts CHECK (amount > 0 AND fee_amount >= 0 AND payable_amount >= amount);
