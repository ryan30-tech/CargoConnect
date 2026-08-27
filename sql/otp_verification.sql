-- OTP email verification (registration + password reset)
-- Safe to re-run (CREATE TABLE IF NOT EXISTS / ADD COLUMN IF NOT EXISTS).
-- Run this manually against the local XAMPP `cargoconnect` database
-- (phpMyAdmin > SQL tab, or `mysql -u root cargoconnect < sql/otp_verification.sql`).
-- ADD COLUMN IF NOT EXISTS requires MariaDB 10.0.2+ / MySQL 8.0.29+.
-- If your server is older, run `SHOW COLUMNS FROM users LIKE 'email_verified'`
-- first and drop the IF NOT EXISTS clause if it errors.

CREATE TABLE IF NOT EXISTS otp_codes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  account_type ENUM('customer','driver') NOT NULL,
  email VARCHAR(191) NOT NULL,
  purpose ENUM('register','password_reset') NOT NULL,
  otp_hash VARCHAR(255) NOT NULL,
  expires_at DATETIME NOT NULL,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  consumed_at DATETIME NULL,
  reset_token_hash VARCHAR(255) NULL,
  reset_token_expires_at DATETIME NULL,
  last_sent_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_otp_identity (account_type, email, purpose)
);

-- Existing accounts are grandfathered in as verified so nobody currently
-- registered gets locked out of login.
ALTER TABLE users   ADD COLUMN IF NOT EXISTS email_verified TINYINT(1) NOT NULL DEFAULT 1;
ALTER TABLE drivers ADD COLUMN IF NOT EXISTS email_verified TINYINT(1) NOT NULL DEFAULT 1;
