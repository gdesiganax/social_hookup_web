USE hookup;

-- 1. Post location preferences
--
-- A member's own location (used to decide which location-targeted posts they
-- see). The existing profiles.city is free text and user_verifications.state
-- only exists for verified members, so neither can be matched reliably.
-- country/region/locality is generic: for Nigeria region = state and
-- locality = LGA; other countries can use province/city without new columns.
ALTER TABLE profiles
  ADD COLUMN location_country_code CHAR(2) NULL AFTER city,
  ADD COLUMN location_region VARCHAR(120) NULL AFTER location_country_code,
  ADD COLUMN location_locality VARCHAR(120) NULL AFTER location_region,
  ADD INDEX idx_profiles_location (location_country_code, location_region, location_locality);

-- Who a post is for. 'general' = whole community (the previous behaviour, so
-- every existing post stays visible to everyone). 'location' = members whose
-- profile location matches the target; a NULL region/locality means
-- "anywhere in the country" / "anywhere in the region".
ALTER TABLE posts
  ADD COLUMN audience ENUM('general', 'location') NOT NULL DEFAULT 'general' AFTER media_url,
  ADD COLUMN target_country_code CHAR(2) NULL AFTER audience,
  ADD COLUMN target_region VARCHAR(120) NULL AFTER target_country_code,
  ADD COLUMN target_locality VARCHAR(120) NULL AFTER target_region,
  ADD INDEX idx_posts_audience (audience, target_country_code, target_region, target_locality);

-- 2. Pay transport (escrow until the recipient confirms arrival)
CREATE TABLE IF NOT EXISTS transport_payments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  payer_id BIGINT UNSIGNED NOT NULL,
  recipient_id BIGINT UNSIGNED NOT NULL,
  conversation_id BIGINT UNSIGNED NULL,
  -- Fare chosen by the payer. The recipient receives amount - commission.
  amount DECIMAL(12,2) NOT NULL,
  commission_percent DECIMAL(5,2) NOT NULL,
  commission_amount DECIMAL(12,2) NOT NULL,
  recipient_amount DECIMAL(12,2) NOT NULL,
  -- Card processing fee added on top for the payer (same rule as wallet top-ups).
  processing_fee DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  payable_amount DECIMAL(12,2) NOT NULL,
  reference VARCHAR(80) NOT NULL UNIQUE,
  access_code VARCHAR(120) NULL,
  authorization_url VARCHAR(700) NULL,
  status ENUM('initiated', 'paid', 'awaiting_arrival', 'released', 'refunded', 'disputed', 'failed', 'cancelled') NOT NULL DEFAULT 'initiated',
  paystack_status VARCHAR(80) NULL,
  provider_payload JSON NULL,
  -- Shown only to the payer, who gives it to the recipient on arrival.
  arrival_code CHAR(6) NULL,
  arrival_code_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  dispute_reason VARCHAR(255) NULL,
  disputed_by BIGINT UNSIGNED NULL,
  resolution_note VARCHAR(255) NULL,
  resolved_by BIGINT UNSIGNED NULL,
  paid_at DATETIME NULL,
  arrival_confirmed_at DATETIME NULL,
  released_at DATETIME NULL,
  refunded_at DATETIME NULL,
  disputed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_transport_payer FOREIGN KEY (payer_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_transport_recipient FOREIGN KEY (recipient_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_transport_conversation FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE SET NULL,
  CONSTRAINT fk_transport_disputed_by FOREIGN KEY (disputed_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_transport_resolved_by FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT chk_transport_distinct CHECK (payer_id <> recipient_id),
  CONSTRAINT chk_transport_amounts CHECK (
    amount > 0 AND commission_amount >= 0 AND recipient_amount > 0
    AND commission_amount + recipient_amount = amount
    AND payable_amount >= amount
  ),
  INDEX idx_transport_payer (payer_id, created_at),
  INDEX idx_transport_recipient (recipient_id, created_at),
  INDEX idx_transport_status (status)
) ENGINE=InnoDB;

-- Ledger entry written when escrowed transport money is released to the
-- recipient's cash wallet.
ALTER TABLE wallet_transactions
  MODIFY transaction_type ENUM('seed_credit', 'wallet_funding', 'gift_sent', 'gift_received', 'gift_conversion', 'withdrawal_request', 'transport_received') NOT NULL;
