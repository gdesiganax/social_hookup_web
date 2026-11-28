<?php

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

// Public, non-secret settings the mobile app needs at runtime. Values come
// from environment variables / admin settings, so they can change without a
// new app release.
$limits = transport_limits();
api_json(['ok' => true, 'data' => [
    'app_name' => (string) config_value('app.name', 'HookUp'),
    'app_download_url' => trim((string) config_value('app_download_url', '')),
    'currency' => 'NGN',
    'payments_enabled' => paystack_secret_key() !== '',
    'transport' => [
        'enabled' => transport_ready() && paystack_secret_key() !== '',
        'commission_percent' => transport_commission_percent(),
        'processing_fee_percent' => max(0.0, (float) config_value('paystack.transaction_charge_percent', 3)),
        'min_amount' => $limits['min'],
        'max_amount' => $limits['max'],
    ],
]]);
