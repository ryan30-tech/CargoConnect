<?php
// ─────────────────────────────────────────────
//  CargoConnect – mpesa_config.php
//  Daraja API configuration.
//  Place in your project root alongside config.php.
//
//  SANDBOX SETUP
//  ─────────────
//  1. Register at https://developer.safaricom.co.ke
//  2. Create an app — get Consumer Key + Secret
//  3. Use the test shortcode 174379, passkey from the portal
//  4. Set MPESA_SIMULATE = true while in sandbox
//
//  GO LIVE
//  ───────
//  1. Apply for go-live in the Daraja portal
//  2. Replace sandbox credentials with production ones
//  3. Change MPESA_BASE_URL to https://api.safaricom.co.ke
//  4. Set MPESA_SIMULATE = false
// ─────────────────────────────────────────────

// ── Simulation flag ───────────────────────────
// true  = skip real Daraja call, simulate STK push in UI
// false = call real Daraja sandbox/production API
//
// Set to false now that we have real sandbox credentials.
// Switch back to true any time you want to test without
// hitting the Daraja API.
define('MPESA_SIMULATE', true); // flip to false once callback URL is set

// ── Daraja API base URL ───────────────────────
define('MPESA_BASE_URL',     'https://sandbox.safaricom.co.ke');   // sandbox
// define('MPESA_BASE_URL',  'https://api.safaricom.co.ke');       // production — uncomment when going live

// ── App credentials ───────────────────────────
// These are your sandbox credentials from the Daraja portal, used as a local
// fallback. Set MPESA_CONSUMER_KEY/MPESA_CONSUMER_SECRET as real platform env
// vars (e.g. via the Clever Cloud dashboard/CLI) to override with production
// credentials without editing code.
define('MPESA_CONSUMER_KEY',    getenv('MPESA_CONSUMER_KEY') ?: 'uhSo46HAqgWNfRF5GcOwrYQ1plfhCUr7AkWs8bGbxTXAm7OT');
define('MPESA_CONSUMER_SECRET', getenv('MPESA_CONSUMER_SECRET') ?: 'OqSqM1C9AOWRyfXbjmGoAA06AUv8d0lLN3swtkkndaRaRjW5Ak8d6hkvi8NREVyn');

// ── Lipa Na M-Pesa Online (STK Push) ─────────
// Shortcode 174379 is Safaricom's shared sandbox test shortcode.
// Passkey is the standard sandbox passkey — replace with your own on go-live.
define('MPESA_SHORTCODE',  '174379');
define('MPESA_PASSKEY',    'bfb279f9aa9bdbcf158e97dd71a467cd2e0c893059b10f78e6b72ada1ed2c919');

// ── Callback URL ──────────────────────────────
// IMPORTANT: read the callback URL notes below before changing this.
// Must be a publicly reachable HTTPS URL — Safaricom's servers POST here.
// For local dev use ngrok (see notes below).
define('MPESA_CALLBACK_URL', getenv('MPESA_CALLBACK_URL') ?: 'https://yourdomain.co.ke/mpesa_callback.php');

// ── Business logic ────────────────────────────
define('PLATFORM_FEE_PERCENT', 10);   // CargoConnect takes 10%
define('DRIVER_PAYOUT_PERCENT', 90);  // Driver receives 90%

/**
 * Get a Daraja OAuth access token.
 * Returns the token string or false on failure.
 */
function mpesa_get_token(): string|false
{
    $credentials = base64_encode(MPESA_CONSUMER_KEY . ':' . MPESA_CONSUMER_SECRET);
    $ch = curl_init(MPESA_BASE_URL . '/oauth/v1/generate?grant_type=client_credentials');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Authorization: Basic ' . $credentials],
        CURLOPT_TIMEOUT        => 10,
    ]);
    $response = curl_exec($ch);
    curl_close($ch);
    if (!$response) return false;
    $data = json_decode($response, true);
    return $data['access_token'] ?? false;
}

/**
 * Initiate an STK Push to the customer's phone.
 *
 * @param string $phone      E.g. "254712345678" (no +, no leading 0)
 * @param float  $amount     Full amount in KES (rounded up to nearest 1)
 * @param string $account_ref  Booking ref number e.g. "CC-123456"
 * @return array             Daraja response decoded
 */
function mpesa_stk_push(string $phone, float $amount, string $account_ref): array
{
    $token = mpesa_get_token();
    if (!$token) return ['success' => false, 'message' => 'Could not connect to M-Pesa. Please try again.'];

    $timestamp = date('YmdHis');
    $password  = base64_encode(MPESA_SHORTCODE . MPESA_PASSKEY . $timestamp);
    $amount    = (int)ceil($amount);  // M-Pesa requires whole numbers

    $payload = [
        'BusinessShortCode' => MPESA_SHORTCODE,
        'Password'          => $password,
        'Timestamp'         => $timestamp,
        'TransactionType'   => 'CustomerPayBillOnline',
        'Amount'            => $amount,
        'PartyA'            => $phone,
        'PartyB'            => MPESA_SHORTCODE,
        'PhoneNumber'       => $phone,
        'CallBackURL'       => MPESA_CALLBACK_URL,
        'AccountReference'  => $account_ref,
        'TransactionDesc'   => 'CargoConnect booking ' . $account_ref,
    ];

    $ch = curl_init(MPESA_BASE_URL . '/mpesa/stkpush/v1/processrequest');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ],
        CURLOPT_TIMEOUT        => 30,
    ]);
    $response = curl_exec($ch);
    curl_close($ch);

    if (!$response) return ['success' => false, 'message' => 'M-Pesa request timed out. Please try again.'];

    $data = json_decode($response, true);
    if (isset($data['ResponseCode']) && $data['ResponseCode'] === '0') {
        return [
            'success'             => true,
            'merchant_request_id' => $data['MerchantRequestID'] ?? null,
            'checkout_request_id' => $data['CheckoutRequestID'] ?? null,
            'message'             => $data['CustomerMessage']   ?? 'Check your phone for the M-Pesa prompt.',
        ];
    }

    return [
        'success' => false,
        'message' => $data['errorMessage'] ?? $data['ResultDesc'] ?? 'M-Pesa request failed. Please try again.',
    ];
}