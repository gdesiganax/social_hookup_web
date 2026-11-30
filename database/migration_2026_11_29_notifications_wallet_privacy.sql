USE hookup;

-- Prerequisites: migration_2026_11_25_push_notifications.sql (device_tokens)
-- and migration_2026_11_28_post_locations_transport.sql.

-- 1. Notification centre
--
-- One row per notification a member receives. The same row drives the in-app
-- notification centre and the phone push. dedupe_key is unique per recipient,
-- so retried requests, webhook replays or repeated likes can never create a
-- second notification (or a second push) for the same event.
CREATE TABLE IF NOT EXISTS notifications (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  actor_id BIGINT UNSIGNED NULL,
  type VARCHAR(40) NOT NULL,
  category ENUM('messages', 'social', 'transactions', 'account') NOT NULL,
  title VARCHAR(150) NOT NULL,
  body VARCHAR(255) NOT NULL,
  -- Where a tap should go: {"screen": "...", "conversation_id": ..., ...}
  data JSON NULL,
  dedupe_key VARCHAR(190) NOT NULL,
  push_status ENUM('pending', 'sent', 'skipped', 'failed') NOT NULL DEFAULT 'pending',
  push_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  read_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_notifications_dedupe (user_id, dedupe_key),
  KEY idx_notifications_user_created (user_id, created_at),
  KEY idx_notifications_user_unread (user_id, read_at),
  KEY idx_notifications_push_retry (push_status, created_at),
  CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_notifications_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Push preferences per category (the in-app centre always records
-- everything). The existing engagement_notifications_enabled column keeps
-- controlling "someone is online" nudges.
ALTER TABLE users
  ADD COLUMN push_messages_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER engagement_notifications_enabled,
  ADD COLUMN push_social_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER push_messages_enabled,
  ADD COLUMN push_transactions_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER push_social_enabled;

-- 2. Wallet balance privacy: hidden from other members unless the owner opts in.
ALTER TABLE profiles
  ADD COLUMN show_wallet_balance TINYINT(1) NOT NULL DEFAULT 0 AFTER profile_visibility;
