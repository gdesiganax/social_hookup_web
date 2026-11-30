USE hookup;

-- Engagement push notifications.
--
-- Prerequisite: migration_2026_10_13_user_presence.sql (users.last_seen_at).
-- Online detection reuses users.last_seen_at, which the API already updates on
-- every authenticated request (see mark_user_seen()).

-- Per-user preference and cooldown bookkeeping live on the existing users table.
ALTER TABLE users
  ADD COLUMN engagement_notifications_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER last_login_at,
  ADD COLUMN last_engagement_push_at DATETIME NULL AFTER engagement_notifications_enabled,
  ADD INDEX idx_users_engagement_push (engagement_notifications_enabled, last_engagement_push_at);

-- FCM registration tokens. One user can have several devices; one device token
-- belongs to exactly one user (re-registering moves it to the new user).
CREATE TABLE IF NOT EXISTS device_tokens (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  token VARCHAR(255) NOT NULL,
  platform VARCHAR(20) NOT NULL DEFAULT 'android',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_device_tokens_token (token),
  KEY idx_device_tokens_user (user_id),
  CONSTRAINT fk_device_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Make existing upload references host independent. Absolute URLs that were
-- saved with a local development host are converted to relative
-- `assets/uploads/...` paths; the API and web templates rebuild them for the
-- host serving the request (media_public_url()).
UPDATE profiles
  SET avatar_url = SUBSTRING(avatar_url, LOCATE('assets/uploads/', avatar_url))
  WHERE avatar_url REGEXP '^https?://(localhost|127\\.0\\.0\\.1|10\\.0\\.2\\.2)(:[0-9]+)?/'
    AND LOCATE('assets/uploads/', avatar_url) > 0;

UPDATE posts
  SET media_url = SUBSTRING(media_url, LOCATE('assets/uploads/', media_url))
  WHERE media_url REGEXP '^https?://(localhost|127\\.0\\.0\\.1|10\\.0\\.2\\.2)(:[0-9]+)?/'
    AND LOCATE('assets/uploads/', media_url) > 0;

UPDATE profile_media
  SET media_url = SUBSTRING(media_url, LOCATE('assets/uploads/', media_url))
  WHERE media_url REGEXP '^https?://(localhost|127\\.0\\.0\\.1|10\\.0\\.2\\.2)(:[0-9]+)?/'
    AND LOCATE('assets/uploads/', media_url) > 0;
