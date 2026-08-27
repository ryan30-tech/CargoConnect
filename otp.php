<?php
// ─────────────────────────────────────────────
//  CargoConnect – otp.php
//  Shared OTP generation / verification helpers,
//  used by registration and forgot-password flows
//  for both customers and drivers.
//
//  Functions
//  ──────────
//  cc_otp_request(...)              generate + email a fresh code
//  cc_otp_verify(...)                check a submitted code
//  cc_otp_issue_reset_token(...)     turn a verified reset OTP into a short-lived token
//  cc_otp_consume_reset_token(...)   redeem that token exactly once
// ─────────────────────────────────────────────

require_once __DIR__ . '/notifications.php';

define('OTP_TTL_SECONDS', 600);              // 10 minutes
define('OTP_MAX_ATTEMPTS', 5);
define('OTP_RESEND_COOLDOWN_SECONDS', 60);
define('OTP_RESET_TOKEN_TTL_SECONDS', 300);  // 5 minutes

/**
 * Generate a 6-digit numeric OTP, store its hash, and email it.
 *
 * @return array{success:bool, message?:string, cooldown_seconds?:int}
 */
function cc_otp_request(mysqli $conn, string $accountType, string $email, string $purpose, string $recipientName): array
{
    $stmt = $conn->prepare("SELECT last_sent_at FROM otp_codes WHERE account_type = ? AND email = ? AND purpose = ?");
    $stmt->bind_param("sss", $accountType, $email, $purpose);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($row) {
        $elapsed = time() - strtotime($row['last_sent_at']);
        if ($elapsed < OTP_RESEND_COOLDOWN_SECONDS) {
            return [
                'success'          => false,
                'message'          => 'Please wait before requesting another code.',
                'cooldown_seconds' => OTP_RESEND_COOLDOWN_SECONDS - $elapsed,
            ];
        }
    }

    $otp     = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $otpHash = password_hash($otp, PASSWORD_BCRYPT);
    $now       = date('Y-m-d H:i:s');
    $expiresAt = date('Y-m-d H:i:s', time() + OTP_TTL_SECONDS);

    // Timestamps are computed in PHP (not MySQL NOW()) so they stay consistent
    // with the time()/strtotime() comparisons below, even if the DB server's
    // clock/timezone differs from PHP's.
    $stmt = $conn->prepare(
        "INSERT INTO otp_codes (account_type, email, purpose, otp_hash, expires_at, attempts, consumed_at, reset_token_hash, reset_token_expires_at, last_sent_at)
         VALUES (?, ?, ?, ?, ?, 0, NULL, NULL, NULL, ?)
         ON DUPLICATE KEY UPDATE
           otp_hash = VALUES(otp_hash),
           expires_at = VALUES(expires_at),
           attempts = 0,
           consumed_at = NULL,
           reset_token_hash = NULL,
           reset_token_expires_at = NULL,
           last_sent_at = VALUES(last_sent_at)"
    );
    $stmt->bind_param("ssssss", $accountType, $email, $purpose, $otpHash, $expiresAt, $now);
    $stmt->execute();
    $stmt->close();

    $sent = cc_notify_otp_code(['full_name' => $recipientName, 'email' => $email], $otp, $purpose);
    if (!$sent) {
        return ['success' => false, 'message' => 'Could not send the verification email. Please try again shortly.'];
    }

    return ['success' => true, 'message' => 'Verification code sent to your email.'];
}

/**
 * Verify a submitted OTP for the given identity/purpose.
 *
 * @return array{success:bool, message?:string, attempts_remaining?:int}
 */
function cc_otp_verify(mysqli $conn, string $accountType, string $email, string $purpose, string $code): array
{
    $stmt = $conn->prepare(
        "SELECT otp_hash, expires_at, attempts, consumed_at FROM otp_codes
         WHERE account_type = ? AND email = ? AND purpose = ?"
    );
    $stmt->bind_param("sss", $accountType, $email, $purpose);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return ['success' => false, 'message' => 'No verification code found. Please request a new one.'];
    }
    if ($row['consumed_at'] !== null) {
        return ['success' => false, 'message' => 'This code has already been used. Please request a new one.'];
    }
    if (strtotime($row['expires_at']) < time()) {
        return ['success' => false, 'message' => 'This code has expired. Please request a new one.'];
    }
    if ((int)$row['attempts'] >= OTP_MAX_ATTEMPTS) {
        return ['success' => false, 'message' => 'Too many incorrect attempts. Please request a new code.'];
    }

    if (!password_verify($code, $row['otp_hash'])) {
        $stmt = $conn->prepare(
            "UPDATE otp_codes SET attempts = attempts + 1 WHERE account_type = ? AND email = ? AND purpose = ?"
        );
        $stmt->bind_param("sss", $accountType, $email, $purpose);
        $stmt->execute();
        $stmt->close();

        $remaining = OTP_MAX_ATTEMPTS - ((int)$row['attempts'] + 1);
        return [
            'success'             => false,
            'message'             => 'Incorrect code.' . ($remaining > 0 ? " {$remaining} attempt(s) remaining." : ' Please request a new code.'),
            'attempts_remaining'  => max(0, $remaining),
        ];
    }

    $stmt = $conn->prepare(
        "UPDATE otp_codes SET consumed_at = NOW() WHERE account_type = ? AND email = ? AND purpose = ?"
    );
    $stmt->bind_param("sss", $accountType, $email, $purpose);
    $stmt->execute();
    $stmt->close();

    return ['success' => true];
}

/**
 * Turn a just-verified password-reset OTP into a short-lived one-time
 * reset token, so the client doesn't have to keep resubmitting the OTP.
 */
function cc_otp_issue_reset_token(mysqli $conn, string $accountType, string $email): string
{
    $token     = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $expiresAt = date('Y-m-d H:i:s', time() + OTP_RESET_TOKEN_TTL_SECONDS);

    $stmt = $conn->prepare(
        "UPDATE otp_codes SET reset_token_hash = ?, reset_token_expires_at = ?
         WHERE account_type = ? AND email = ? AND purpose = 'password_reset'"
    );
    $stmt->bind_param("ssss", $tokenHash, $expiresAt, $accountType, $email);
    $stmt->execute();
    $stmt->close();

    return $token;
}

/**
 * Redeem a reset token exactly once. Returns false if missing/expired/mismatched.
 */
function cc_otp_consume_reset_token(mysqli $conn, string $accountType, string $email, string $token): bool
{
    $stmt = $conn->prepare(
        "SELECT reset_token_hash, reset_token_expires_at FROM otp_codes
         WHERE account_type = ? AND email = ? AND purpose = 'password_reset'"
    );
    $stmt->bind_param("ss", $accountType, $email);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row || !$row['reset_token_hash'] || strtotime($row['reset_token_expires_at']) < time()) {
        return false;
    }
    if (!hash_equals($row['reset_token_hash'], hash('sha256', $token))) {
        return false;
    }

    $stmt = $conn->prepare(
        "UPDATE otp_codes SET reset_token_hash = NULL, reset_token_expires_at = NULL
         WHERE account_type = ? AND email = ? AND purpose = 'password_reset'"
    );
    $stmt->bind_param("ss", $accountType, $email);
    $stmt->execute();
    $stmt->close();

    return true;
}
