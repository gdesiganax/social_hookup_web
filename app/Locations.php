<?php

declare(strict_types=1);

/**
 * Location catalog (country -> region -> locality) used for location-targeted
 * posts. Data lives in app/data/locations.json; adding a country there (with
 * its own region/locality labels, e.g. Province/City) needs no code changes.
 */

function locations_catalog(): array
{
    static $catalog = null;
    if ($catalog === null) {
        $raw = @file_get_contents(APP_ROOT . '/app/data/locations.json');
        $decoded = $raw ? json_decode($raw, true) : null;
        $catalog = is_array($decoded) && isset($decoded['countries']) ? $decoded : ['version' => 0, 'countries' => []];
    }
    return $catalog;
}

function location_country(string $code): ?array
{
    $code = strtoupper(trim($code));
    foreach (locations_catalog()['countries'] as $country) {
        if (($country['code'] ?? '') === $code) {
            return $country;
        }
    }
    return null;
}

/** Case-insensitive lookup that returns the catalog's spelling. */
function location_match_name(array $names, string $value): ?string
{
    $needle = mb_strtolower(trim($value));
    foreach ($names as $name) {
        if (mb_strtolower((string) $name) === $needle) {
            return (string) $name;
        }
    }
    return null;
}

/**
 * Validates a location against the catalog and returns canonical values.
 * Region and locality are optional (country-wide / region-wide), but a
 * locality requires a region.
 *
 * @return array{country_code: string, region: ?string, locality: ?string}
 */
function normalize_location($countryCode, $region = null, $locality = null): array
{
    $country = location_country((string) $countryCode);
    if (!$country) {
        throw new InvalidArgumentException('Choose a supported country.');
    }

    $region = trim((string) $region);
    $locality = trim((string) $locality);
    $canonicalRegion = null;
    $canonicalLocality = null;

    if ($region !== '') {
        $regionRow = null;
        foreach ($country['regions'] as $candidate) {
            if (mb_strtolower($candidate['name']) === mb_strtolower($region)) {
                $regionRow = $candidate;
                break;
            }
        }
        if (!$regionRow) {
            throw new InvalidArgumentException('Choose a valid ' . strtolower($country['region_label']) . ' in ' . $country['name'] . '.');
        }
        $canonicalRegion = $regionRow['name'];

        if ($locality !== '') {
            $canonicalLocality = location_match_name($regionRow['localities'], $locality);
            if ($canonicalLocality === null) {
                throw new InvalidArgumentException('Choose a valid ' . strtolower($country['locality_label']) . ' in ' . $canonicalRegion . '.');
            }
        }
    } elseif ($locality !== '') {
        throw new InvalidArgumentException('Choose a ' . strtolower($country['region_label']) . ' before choosing a ' . strtolower($country['locality_label']) . '.');
    }

    return [
        'country_code' => $country['code'],
        'region' => $canonicalRegion,
        'locality' => $canonicalLocality,
    ];
}

/**
 * Reads post audience fields from request input.
 *
 * @return array{audience: string, target_country_code: ?string, target_region: ?string, target_locality: ?string}
 */
function post_audience_from_input(array $input): array
{
    $audience = strtolower(trim((string) ($input['audience'] ?? 'general')));
    if ($audience === '' || $audience === 'general' || $audience === 'public') {
        return ['audience' => 'general', 'target_country_code' => null, 'target_region' => null, 'target_locality' => null];
    }
    if ($audience !== 'location') {
        throw new InvalidArgumentException('Audience must be "general" or "location".');
    }

    $location = normalize_location(
        $input['target_country_code'] ?? '',
        $input['target_region'] ?? null,
        $input['target_locality'] ?? null
    );
    return [
        'audience' => 'location',
        'target_country_code' => $location['country_code'],
        'target_region' => $location['region'],
        'target_locality' => $location['locality'],
    ];
}

/** Human readable label such as "Nigeria", "Lagos, Nigeria" or "Ikeja, Lagos". */
function location_label(?string $countryCode, ?string $region, ?string $locality): string
{
    $country = $countryCode ? location_country($countryCode) : null;
    $countryName = $country['name'] ?? (string) $countryCode;
    if ($locality) {
        return $locality . ', ' . $region;
    }
    if ($region) {
        return $region . ', ' . $countryName;
    }
    return $countryName;
}

function post_audience_label(array $post): string
{
    if (($post['audience'] ?? 'general') !== 'location') {
        return 'Everyone';
    }
    return location_label($post['target_country_code'] ?? null, $post['target_region'] ?? null, $post['target_locality'] ?? null);
}

function locations_ready(): bool
{
    return db_column_exists('posts', 'audience') && db_column_exists('profiles', 'location_country_code');
}

/** Embeds the location catalog once per page for the website pickers (assets/js/locations.js). */
function location_catalog_script(): string
{
    static $printed = false;
    if ($printed) {
        return '';
    }
    $printed = true;
    $json = json_encode(locations_catalog(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    return '<script type="application/json" id="location-catalog">' . $json . '</script>'
        . '<script src="' . e(public_path('assets/js/locations.js?v=20261128')) . '" defer></script>';
}

/**
 * Country / region / locality selects for website forms.
 *
 * @param string[] $names    field names for country, region, locality
 * @param array    $selected [country_code, region, locality]
 * @param bool     $allowBroad true for post audiences ("All of Nigeria", "All of Lagos")
 */
function location_picker_html(array $names, array $selected, bool $allowBroad): string
{
    $catalog = locations_catalog()['countries'];
    if (!$catalog) {
        return '';
    }
    [$countryCode, $region, $locality] = array_pad($selected, 3, null);
    $country = location_country((string) $countryCode) ?: $catalog[0];
    $regionRow = null;
    foreach ($country['regions'] as $candidate) {
        if ($candidate['name'] === $region) {
            $regionRow = $candidate;
        }
    }

    $countryOptions = '';
    foreach ($catalog as $option) {
        $countryOptions .= '<option value="' . e($option['code']) . '"' . ($option['code'] === $country['code'] ? ' selected' : '') . '>' . e($option['name']) . '</option>';
    }
    $regionOptions = '<option value="">' . e($allowBroad ? 'All of ' . $country['name'] : 'Choose ' . strtolower($country['region_label'])) . '</option>';
    foreach ($country['regions'] as $option) {
        $regionOptions .= '<option value="' . e($option['name']) . '"' . ($regionRow && $option['name'] === $regionRow['name'] ? ' selected' : '') . '>' . e($option['name']) . '</option>';
    }
    $localityOptions = '<option value="">' . e($regionRow ? 'All of ' . $regionRow['name'] : 'Choose a ' . strtolower($country['region_label']) . ' first') . '</option>';
    foreach (($regionRow['localities'] ?? []) as $option) {
        $localityOptions .= '<option value="' . e($option) . '"' . ($option === $locality ? ' selected' : '') . '>' . e($option) . '</option>';
    }

    return location_catalog_script()
        . '<div class="row g-2" data-location-picker data-allow-broad="' . ($allowBroad ? '1' : '0') . '">'
        . '<div class="col-md-4"><label class="form-label small fw-semibold">Country</label>'
        . '<select class="form-select" name="' . e($names[0]) . '" data-location-country>' . $countryOptions . '</select></div>'
        . '<div class="col-md-4"><label class="form-label small fw-semibold" data-region-label>' . e($country['region_label']) . '</label>'
        . '<select class="form-select" name="' . e($names[1]) . '" data-location-region' . ($allowBroad ? '' : ' required') . '>' . $regionOptions . '</select></div>'
        . '<div class="col-md-4"><label class="form-label small fw-semibold" data-locality-label>' . e($country['locality_label']) . ' (optional)</label>'
        . '<select class="form-select" name="' . e($names[2]) . '" data-location-locality' . ($regionRow ? '' : ' disabled') . '>' . $localityOptions . '</select></div>'
        . '</div>';
}
