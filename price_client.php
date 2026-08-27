<?php
// ─────────────────────────────────────────────
//  CargoConnect – price_client.php
//  Shared helper that turns raw booking inputs into an ML price quote.
//
//  It derives the demand-condition features (peak hour, weekend, month-end,
//  demand score) from the pickup date/time, calls the Flask ML service, and
//  falls back to a transparent formula if the service is unreachable.
//
//  Used by get_price.php (live quote) and booking.php (stored quote).
//
//  The demand + multiplier logic here mirrors ml/pricing_config.py so the
//  fallback stays consistent with the trained model.
// ─────────────────────────────────────────────

if (!defined('ML_API_URL')) {
    // Override with the CC_ML_API_URL environment variable if needed.
    define('ML_API_URL', getenv('CC_ML_API_URL') ?: 'http://127.0.0.1:5001/predict');
}

// ── Multiplier tables (mirror of ml/pricing_config.py) ───────────────────
const CC_VEHICLE_MULTIPLIERS = [
    'Pickup Truck'      => 1.0,
    'Minivan'           => 1.2,
    '3-Tonne Truck'     => 1.5,
    '7-Tonne Truck'     => 2.0,
    '14-Tonne Lorry'    => 2.8,
    '30-Tonne Lorry'    => 3.5,
    'Refrigerated Van'  => 1.8,
    'Refrigerated Lorry' => 2.5,
];

// Payload capacity (kg) per vehicle — mirrors ml/pricing_config.py's
// VEHICLE_CAPACITY_KG. Single PHP source of truth for the live matching path.
const CC_VEHICLE_CAPACITY_KG = [
    'Pickup Truck'       => 1000,
    'Minivan'            => 1500,
    '3-Tonne Truck'      => 3000,
    '7-Tonne Truck'      => 7000,
    '14-Tonne Lorry'     => 14000,
    '30-Tonne Lorry'     => 30000,
    'Refrigerated Van'   => 1500,
    'Refrigerated Lorry' => 10000,
];

const CC_CARGO_MULTIPLIERS = [
    'general'      => 1.00,
    'coldchain'    => 1.30,
    'heavy'        => 1.15,
    'hazardous'    => 1.40,
    'electronics'  => 1.20,
    'perishable'   => 1.25,
    'construction' => 1.10,
];

const CC_PRIORITY_MULTIPLIERS = [
    'economy'  => 0.90,
    'standard' => 1.00,
    'express'  => 1.35,
];

const CC_BASE_FARE_KES   = 300.0;
const CC_PER_KM_KES      = 55.0;
const CC_PER_KG_KES      = 1.2;
const CC_DEMAND_SURGE_MAX = 0.50;

/**
 * Normalise a cargo-type label from the booking form into a canonical key.
 */
function cc_normalize_cargo($label): string
{
    $l = strtolower(trim((string)$label));
    if (str_contains($l, 'cold'))         return 'coldchain';
    if (str_contains($l, 'heavy'))        return 'heavy';
    if (str_contains($l, 'hazard'))       return 'hazardous';
    if (str_contains($l, 'electronic'))   return 'electronics';
    if (str_contains($l, 'perish'))       return 'perishable';
    if (str_contains($l, 'construction')) return 'construction';
    return 'general';
}

/**
 * Normalise a priority label ("Express (Next day)") into a canonical key.
 */
function cc_normalize_priority($label): string
{
    $l = strtolower(trim((string)$label));
    if (str_contains($l, 'express') || str_contains($l, 'next')) return 'express';
    if (str_contains($l, 'economy'))                             return 'economy';
    return 'standard';
}

/**
 * Map a vehicle label to a known fleet vehicle that can actually carry the
 * load. A manually chosen vehicle is honoured only if it has enough capacity
 * for weight_kg; otherwise (including "Auto") the tightest-fit vehicle from
 * the relevant fleet is silently substituted — cold/perishable cargo prefers
 * the refrigerated fleet, everything else the general fleet — so a vehicle is
 * never suggested that can't carry the declared load.
 */
function cc_normalize_vehicle($label, string $cargo_key, float $weight_kg): string
{
    $label = trim((string)$label);
    if (isset(CC_VEHICLE_CAPACITY_KG[$label]) && CC_VEHICLE_CAPACITY_KG[$label] >= $weight_kg) {
        return $label;
    }

    $isCold = in_array($cargo_key, ['coldchain', 'perishable'], true);
    $fleet  = [];
    foreach (CC_VEHICLE_CAPACITY_KG as $vehicle => $capacity) {
        $isRefrigerated = str_starts_with($vehicle, 'Refrigerated');
        if ($isCold === $isRefrigerated) {
            $fleet[$vehicle] = $capacity;
        }
    }

    // Smallest-capacity vehicle in the relevant fleet that can still carry the load.
    $fit = null;
    foreach ($fleet as $vehicle => $capacity) {
        if ($capacity >= $weight_kg && ($fit === null || $capacity < $fleet[$fit])) {
            $fit = $vehicle;
        }
    }
    if ($fit !== null) return $fit;

    // Load exceeds every vehicle in the relevant fleet — fall back to the
    // largest available rather than reject (graceful degradation).
    $largest = null;
    foreach ($fleet as $vehicle => $capacity) {
        if ($largest === null || $capacity > $fleet[$largest]) {
            $largest = $vehicle;
        }
    }
    return $largest;
}

/**
 * Parse a pickup-time value into an hour (0–23).
 *
 * Accepts a plain "H:i" string or the booking form's 3-hour window labels
 * (e.g. "06:00 – 09:00 AM"), mapping each window to a representative hour.
 */
function cc_parse_hour($time): int
{
    $t = trim((string)$time);
    if ($t === '') return 12;

    // Strict "HH:MM" (24-hour) value.
    if (preg_match('/^(\d{1,2}):(\d{2})$/', $t, $m)) {
        return max(0, min(23, (int)$m[1]));
    }

    // Known booking form windows -> representative hour.
    $windows = [
        '06:00 – 09:00 AM' => 7,
        '09:00 – 12:00 PM' => 10,
        '12:00 – 03:00 PM' => 13,
        '03:00 – 06:00 PM' => 16,
        '06:00 – 09:00 PM' => 19,
    ];
    foreach ($windows as $label => $hour) {
        if (str_replace(['–', '-'], '–', $t) === $label) return $hour;
    }

    // Best-effort fallback: first hour token + AM/PM heuristic.
    if (preg_match('/(\d{1,2}):?(\d{2})?\s*(AM|PM)?/i', $t, $m)) {
        $h = (int)$m[1];
        $mer = strtoupper($m[3] ?? '');
        if ($mer === 'PM' && $h < 12) $h += 12;
        if ($mer === 'AM' && $h === 12) $h = 0;
        return max(0, min(23, $h));
    }
    return 12;
}

function cc_is_peak_hour(int $hour, bool $weekend): int
{
    if ($weekend) return 0;
    return (($hour >= 6 && $hour <= 9) || ($hour >= 17 && $hour <= 20)) ? 1 : 0;
}

/**
 * Simulated demand index in [0, 1] – mirrors compute_demand_score in Python.
 */
function cc_demand_score(int $hour, int $dow, int $dom): float
{
    $weekend = $dow >= 5;            // 0=Mon ... 6=Sun
    if ($weekend) {
        $base = 0.35;
    } elseif (cc_is_peak_hour($hour, $weekend)) {
        $base = 0.90;
    } else {
        $base = 0.55;
    }
    if ($dom >= 25) {
        $base += 0.20;
    }
    return round(min($base, 1.0), 4);
}

/**
 * Build the full ML feature set from raw booking inputs.
 *
 * @param array $in keys: distance_km, load_weight_kg, vehicle_type, cargo_type,
 *                  priority, pickup_date (Y-m-d), pickup_time (H:i)
 */
function cc_build_features(array $in): array
{
    $distance = (float)($in['distance_km'] ?? 0);
    $weight   = (float)($in['load_weight_kg'] ?? 0);
    $cargoKey = cc_normalize_cargo($in['cargo_type'] ?? 'general');
    $priority = cc_normalize_priority($in['priority'] ?? 'standard');
    $vehicle  = cc_normalize_vehicle($in['vehicle_type'] ?? '', $cargoKey, $weight);

    // Derive time-based demand features from the pickup date/time.
    $date = trim((string)($in['pickup_date'] ?? ''));
    $hour = cc_parse_hour($in['pickup_time'] ?? '');
    $ts   = $date ? strtotime($date) : time();
    if ($ts === false) $ts = time();

    $dow     = (int)date('N', $ts) - 1;     // date('N'): 1=Mon..7=Sun -> 0..6
    $dom     = (int)date('j', $ts);
    $weekend = $dow >= 5;

    return [
        'distance_km'    => $distance,
        'load_weight_kg' => $weight,
        'vehicle_type'   => $vehicle,
        'cargo_type'     => $cargoKey,
        'priority'       => $priority,
        'hour_of_day'    => $hour,
        'day_of_week'    => $dow,
        'is_peak_hour'   => cc_is_peak_hour($hour, $weekend),
        'is_weekend'     => $weekend ? 1 : 0,
        'is_month_end'   => $dom >= 25 ? 1 : 0,
        'demand_score'   => cc_demand_score($hour, $dow, $dom),
    ];
}

/**
 * Transparent fallback price used when the ML service is unavailable.
 */
function cc_fallback_price(array $f): float
{
    $base = CC_BASE_FARE_KES
        + $f['distance_km'] * CC_PER_KM_KES
        + $f['load_weight_kg'] * CC_PER_KG_KES;

    $mult = (CC_VEHICLE_MULTIPLIERS[$f['vehicle_type']] ?? 1.0)
        * (CC_CARGO_MULTIPLIERS[$f['cargo_type']] ?? 1.0)
        * (CC_PRIORITY_MULTIPLIERS[$f['priority']] ?? 1.0);

    $demandMult = 1.0 + $f['demand_score'] * CC_DEMAND_SURGE_MAX;

    $price = $base * $mult * $demandMult;
    return round($price / 10.0) * 10.0;
}

/**
 * Predict a price (KES) for a booking. Returns:
 *   ['success'=>bool, 'price_kes'=>float, 'source'=>'ml'|'fallback', 'features'=>array]
 */
function cc_predict_price(array $in): array
{
    $features = cc_build_features($in);

    // Try the ML service first.
    $payload = json_encode($features);
    $ch = curl_init(ML_API_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT        => 4,
        CURLOPT_CONNECTTIMEOUT => 2,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp && $code === 200) {
        $data = json_decode($resp, true);
        if (is_array($data) && !empty($data['success']) && isset($data['price_kes'])) {
            return [
                'success'   => true,
                'price_kes' => (float)$data['price_kes'],
                'source'    => 'ml',
                'features'  => $features,
            ];
        }
    }

    // Fallback: transparent formula so bookings never block on the ML service.
    return [
        'success'   => true,
        'price_kes' => cc_fallback_price($features),
        'source'    => 'fallback',
        'features'  => $features,
    ];
}