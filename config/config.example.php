<?php

return [
    'app' => [
        'name' => 'HookUp',
        'env' => 'production',
        'url' => 'https://example.com',
        'timezone' => 'UTC',
    ],
    'database' => [
        'host' => '127.0.0.1',
        'port' => '3306',
        'name' => 'hookup',
        'user' => 'hookup_user',
        'pass' => 'use-a-long-random-password',
        'charset' => 'utf8mb4',
    ],
    'paystack' => [
        'public_key' => 'pk_live_or_test_key',
        'secret_key' => 'sk_live_or_test_key',
        'transaction_charge_percent' => 3,
    ],
    // Push notifications (FCM HTTP v1). Point this at a Firebase service account
    // JSON stored OUTSIDE the web root, or set FIREBASE_CREDENTIALS_PATH instead.
    'firebase' => [
        'credentials_path' => getenv('FIREBASE_CREDENTIALS_PATH') ?: '',
        'project_id' => getenv('FIREBASE_PROJECT_ID') ?: '',
    ],
    // Pay transport (escrow). Commission is a percentage of the fare kept by
    // the platform; an admin can override it in Admin > Settings.
    'transport' => [
        'commission_percent' => getenv('TRANSPORT_COMMISSION_PERCENT') !== false && getenv('TRANSPORT_COMMISSION_PERCENT') !== ''
            ? (float) getenv('TRANSPORT_COMMISSION_PERCENT') : 10.0,
        'min_amount' => (float) (getenv('TRANSPORT_MIN_AMOUNT') ?: 500),
        'max_amount' => (float) (getenv('TRANSPORT_MAX_AMOUNT') ?: 200000),
    ],
    // Outgoing email (SMTP). Used for administrator payment/withdrawal alerts.
    'mail' => [
        'host' => getenv('MAIL_HOST') ?: '',
        'port' => (int) (getenv('MAIL_PORT') ?: 587),
        'username' => getenv('MAIL_USERNAME') ?: '',
        'password' => getenv('MAIL_PASSWORD') ?: '',
        // tls (STARTTLS, usually port 587), ssl (usually 465) or none.
        'encryption' => strtolower((string) (getenv('MAIL_ENCRYPTION') ?: 'tls')),
        'from_address' => getenv('MAIL_FROM_ADDRESS') ?: '',
        'from_name' => getenv('MAIL_FROM_NAME') ?: 'HookUp',
    ],
    // Comma-separated extra recipients for admin alerts. The Support email from
    // Admin > Settings is always included as well.
    'admin_notifications' => [
        'emails' => getenv('ADMIN_NOTIFICATION_EMAILS') ?: '',
    ],
    // Wallet limits (naira).
    'wallet' => [
        'topup_max_amount' => (float) (getenv('WALLET_TOPUP_MAX_AMOUNT') ?: 1000000),
        'withdrawal_min_amount' => (float) (getenv('WITHDRAWAL_MIN_AMOUNT') ?: 1),
    ],
    // Public app download link used in invitations shared from the app.
    'app_download_url' => getenv('APP_DOWNLOAD_URL') ?: '',
];
