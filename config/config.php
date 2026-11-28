<?php

return [
    'app' => [
        'name' => getenv('APP_NAME') ?: 'HookUp',
        'env' => getenv('APP_ENV') ?: 'development',
        'url' => getenv('APP_URL') ?: 'http://localhost/Hookup/',
        'timezone' => getenv('APP_TIMEZONE') ?: 'Africa/Lagos',
    ],
    'database' => [
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => getenv('DB_PORT') ?: '3306',
        'name' => getenv('DB_DATABASE') ?: 'hookup',
        'user' => getenv('DB_USERNAME') ?: 'root',
        'pass' => getenv('DB_PASSWORD') ?: '',
        'charset' => 'utf8mb4',
    ],
    'paystack' => [
        'public_key' => getenv('PAYSTACK_PUBLIC_KEY') ?: '',
        'secret_key' => getenv('PAYSTACK_SECRET_KEY') ?: '',
        'transaction_charge_percent' => (float) (getenv('PAYSTACK_TRANSACTION_CHARGE_PERCENT') ?: 3),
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
