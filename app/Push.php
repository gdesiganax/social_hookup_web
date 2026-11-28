<?php

declare(strict_types=1);

/**
 * Firebase Cloud Messaging (HTTP v1) sender.
 *
 * Credentials never leave the server. Configure either in config/config.php:
 *   'firebase' => ['credentials_path' => '/secure/path/service-account.json', 'project_id' => '...']
 * or with the environment variables FIREBASE_CREDENTIALS_PATH / FIREBASE_PROJECT_ID.
 * Keep the service account JSON outside the web root.
 */
final class PushNotifications
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const FCM_BASE_URL = 'https://fcm.googleapis.com';
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /** @var array|null */
    private static $credentials = null;

    public static function credentialsPath(): string
    {
        $path = (string) config_value('firebase.credentials_path', '');
        if ($path === '') {
            $path = (string) (getenv('FIREBASE_CREDENTIALS_PATH') ?: '');
        }
        return $path;
    }

    public static function isConfigured(): bool
    {
        $path = self::credentialsPath();
        return $path !== '' && is_readable($path);
    }

    private static function credentials(): array
    {
        if (is_array(self::$credentials)) {
            return self::$credentials;
        }

        $path = self::credentialsPath();
        if ($path === '' || !is_readable($path)) {
            throw new RuntimeException('Firebase credentials are not configured (FIREBASE_CREDENTIALS_PATH).');
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded) || empty($decoded['client_email']) || empty($decoded['private_key'])) {
            throw new RuntimeException('Firebase credentials file is not a valid service account JSON.');
        }

        self::$credentials = $decoded;
        return $decoded;
    }

    private static function projectId(): string
    {
        $projectId = (string) config_value('firebase.project_id', '');
        if ($projectId === '') {
            $projectId = (string) (getenv('FIREBASE_PROJECT_ID') ?: '');
        }
        if ($projectId === '') {
            $projectId = (string) (self::credentials()['project_id'] ?? '');
        }
        if ($projectId === '') {
            throw new RuntimeException('Firebase project id is not configured.');
        }
        return $projectId;
    }

    private static function b64url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function cachePath(): string
    {
        return APP_ROOT . '/storage/fcm_access_token.json';
    }

    /** FIREBASE_OAUTH_TOKEN_URL / FCM_API_BASE_URL exist only for tests against a mock; leave unset. */
    private static function tokenUrl(): string
    {
        return (string) (getenv('FIREBASE_OAUTH_TOKEN_URL') ?: self::TOKEN_URL);
    }

    private static function fcmBaseUrl(): string
    {
        return rtrim((string) (getenv('FCM_API_BASE_URL') ?: self::FCM_BASE_URL), '/');
    }

    /**
     * Returns an OAuth2 access token, cached on disk until shortly before expiry.
     */
    private static function accessToken(): string
    {
        $cacheFile = self::cachePath();
        if (is_readable($cacheFile)) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached['access_token']) && (int) ($cached['expires_at'] ?? 0) > time() + 60) {
                return (string) $cached['access_token'];
            }
        }

        $credentials = self::credentials();
        $now = time();
        $header = self::b64url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = self::b64url((string) json_encode([
            'iss' => $credentials['client_email'],
            'scope' => self::SCOPE,
            'aud' => self::TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 3600,
        ]));

        $signature = '';
        $key = openssl_pkey_get_private((string) $credentials['private_key']);
        if ($key === false || !openssl_sign($header . '.' . $claims, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign the Firebase access token request.');
        }
        $jwt = $header . '.' . $claims . '.' . self::b64url($signature);

        [$status, $body] = self::http(self::tokenUrl(), [
            'Content-Type: application/x-www-form-urlencoded',
        ], http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]));

        $decoded = json_decode($body, true);
        if ($status !== 200 || !is_array($decoded) || empty($decoded['access_token'])) {
            throw new RuntimeException('Firebase OAuth token request failed (HTTP ' . $status . ').');
        }

        $token = (string) $decoded['access_token'];
        $expiresAt = $now + (int) ($decoded['expires_in'] ?? 3600);
        if (is_dir(dirname($cacheFile)) && is_writable(dirname($cacheFile))) {
            @file_put_contents($cacheFile, json_encode(['access_token' => $token, 'expires_at' => $expiresAt]), LOCK_EX);
            @chmod($cacheFile, 0600);
        }

        return $token;
    }

    /**
     * @return array{0:int,1:string}
     */
    private static function http(string $url, array $headers, string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            throw new RuntimeException('FCM request failed: ' . $error);
        }

        return [$status, (string) $response];
    }

    /**
     * Sends one notification to one device token.
     *
     * $options: channel_id (default "engagement"), priority ("normal"/"high"),
     * ttl (seconds), tag (a newer notification with the same tag replaces the
     * older one on the device).
     *
     * Returns 'sent', 'invalid_token' (the token should be deleted) or 'failed'.
     */
    public static function send(string $deviceToken, string $title, string $body, array $data = [], array $options = []): string
    {
        $stringData = [];
        foreach ($data as $key => $value) {
            $stringData[(string) $key] = (string) $value;
        }

        $message = [
            'message' => [
                'token' => $deviceToken,
                'notification' => ['title' => $title, 'body' => $body],
                'data' => (object) $stringData,
                'android' => [
                    'priority' => ($options['priority'] ?? 'normal') === 'high' ? 'high' : 'normal',
                    // Lets FCM drop the message instead of delivering a stale nudge hours later.
                    'ttl' => max(0, (int) ($options['ttl'] ?? 1800)) . 's',
                    'notification' => array_filter([
                        'channel_id' => (string) ($options['channel_id'] ?? 'engagement'),
                        'click_action' => 'FLUTTER_NOTIFICATION_CLICK',
                        'tag' => isset($options['tag']) ? (string) $options['tag'] : null,
                    ], function ($value) {
                        return $value !== null;
                    }),
                ],
            ],
        ];

        try {
            [$status, $response] = self::http(
                self::fcmBaseUrl() . '/v1/projects/' . rawurlencode(self::projectId()) . '/messages:send',
                [
                    'Authorization: Bearer ' . self::accessToken(),
                    'Content-Type: application/json; charset=UTF-8',
                ],
                (string) json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            );
        } catch (RuntimeException $e) {
            error_log('[push] ' . $e->getMessage());
            return 'failed';
        }

        if ($status === 200) {
            return 'sent';
        }

        $decoded = json_decode($response, true);
        $errorCode = '';
        foreach (($decoded['error']['details'] ?? []) as $detail) {
            if (!empty($detail['errorCode'])) {
                $errorCode = (string) $detail['errorCode'];
            }
        }
        if ($status === 404 || $errorCode === 'UNREGISTERED' || ($status === 400 && $errorCode === 'INVALID_ARGUMENT')) {
            return 'invalid_token';
        }

        error_log('[push] FCM send failed (HTTP ' . $status . '): ' . mb_substr($response, 0, 500));
        return 'failed';
    }
}

function push_register_device(int $userId, string $token, string $platform = 'android'): void
{
    $token = trim($token);
    if ($userId <= 0 || $token === '' || strlen($token) > 255) {
        throw new InvalidArgumentException('A valid device token is required.');
    }
    $platform = in_array($platform, ['android', 'ios', 'web'], true) ? $platform : 'android';

    // A device token identifies an app install; if another account used this
    // device before, the token moves to the account that is signed in now.
    db()->prepare(
        'INSERT INTO device_tokens (user_id, token, platform) VALUES (:user_id, :token, :platform)
         ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), platform = VALUES(platform), updated_at = NOW()'
    )->execute(['user_id' => $userId, 'token' => $token, 'platform' => $platform]);
}

function push_unregister_device(int $userId, string $token): void
{
    db()->prepare('DELETE FROM device_tokens WHERE user_id = :user_id AND token = :token')
        ->execute(['user_id' => $userId, 'token' => trim($token)]);
}

function push_delete_token(string $token): void
{
    db()->prepare('DELETE FROM device_tokens WHERE token = :token')->execute(['token' => $token]);
}

function push_tables_ready(): bool
{
    return db_column_exists('users', 'engagement_notifications_enabled')
        && db_column_exists('device_tokens', 'token');
}
