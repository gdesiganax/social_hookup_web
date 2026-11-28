<?php

declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

$action = (string) ($_GET['action'] ?? api_input()['action'] ?? 'catalog');

// GET /api/locations.php                    -> countries, regions, localities
// GET /api/locations.php?action=mine        -> the member's saved location
// POST /api/locations.php?action=mine       -> save it (country_code, region, locality)
if ($action === 'catalog' && api_method() === 'GET') {
    header('Cache-Control: public, max-age=86400');
    api_json(['ok' => true, 'data' => locations_catalog()]);
}

if ($action === 'mine') {
    $user = api_auth_user(true);
    if (!locations_ready()) {
        api_error('Locations are not available yet.', 503);
    }

    if (api_method() === 'POST' || api_method() === 'PATCH') {
        $input = api_input();
        $clear = trim((string) ($input['country_code'] ?? '')) === '';
        try {
            $location = $clear
                ? ['country_code' => null, 'region' => null, 'locality' => null]
                : normalize_location($input['country_code'], $input['region'] ?? null, $input['locality'] ?? null);
        } catch (InvalidArgumentException $e) {
            api_error($e->getMessage(), 422);
        }
        $stmt = db()->prepare(
            'UPDATE profiles SET location_country_code = :country, location_region = :region, location_locality = :locality
             WHERE user_id = :user_id'
        );
        $stmt->execute([
            'country' => $location['country_code'],
            'region' => $location['region'],
            'locality' => $location['locality'],
            'user_id' => (int) $user['id'],
        ]);
    }

    $stmt = db()->prepare(
        'SELECT location_country_code, location_region, location_locality FROM profiles WHERE user_id = :user_id LIMIT 1'
    );
    $stmt->execute(['user_id' => (int) $user['id']]);
    $row = $stmt->fetch() ?: [];
    $country = $row['location_country_code'] ?? null;
    api_json(['ok' => true, 'data' => [
        'country_code' => $country,
        'region' => $row['location_region'] ?? null,
        'locality' => $row['location_locality'] ?? null,
        'label' => $country ? location_label($country, $row['location_region'] ?? null, $row['location_locality'] ?? null) : null,
    ]]);
}

api_error('Unknown action.', 404);
