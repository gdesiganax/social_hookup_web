-- Transport payments from the wallet, recipient acceptance and payer reversal.
--
-- * funding_source: 'paystack' (card checkout, existing) or 'wallet' (fare
--   taken from the payer's available balance and held immediately).
-- * accepted_at: set when the recipient accepts (claims) the payment. After
--   that the payer can no longer reverse it; arrival confirmation and
--   disputes apply as before.
-- * reversed_at / status 'reversed': the payer took the fare back into their
--   wallet, allowed only 24 hours after paid_at and before acceptance.
-- * idempotency_key: a retried "pay from wallet" request returns the first
--   payment instead of charging twice.
-- Run after migration_2026_11_30_wallet_audit.sql.

ALTER TABLE transport_payments
  MODIFY status ENUM('initiated', 'paid', 'awaiting_arrival', 'released', 'refunded', 'disputed', 'failed', 'cancelled', 'reversed')
    NOT NULL DEFAULT 'initiated',
  ADD COLUMN funding_source ENUM('paystack', 'wallet') NOT NULL DEFAULT 'paystack' AFTER reference,
  ADD COLUMN accepted_at DATETIME NULL AFTER paid_at,
  ADD COLUMN reversed_at DATETIME NULL AFTER refunded_at,
  ADD COLUMN idempotency_key VARCHAR(64) NULL AFTER funding_source,
  ADD UNIQUE KEY uq_transport_payer_idempotency (payer_id, idempotency_key);

ALTER TABLE wallet_transactions
  MODIFY transaction_type ENUM('seed_credit', 'wallet_funding', 'gift_sent', 'gift_received', 'gift_conversion',
                               'withdrawal_request', 'transport_received', 'transport_payment', 'transport_reversal')
    NOT NULL;
