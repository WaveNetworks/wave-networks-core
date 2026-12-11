-- Migration 7.3 for Main Database
-- Sign-in brute-force hardening (task #2980 item 1).
--   user.totp_last_step: the newest TOTP time-step accepted at sign-in; a code at or before
--     it is refused, so a used code cannot be replayed (totp_verify_login).
--   login_history idx_ip_created: the per-IP failed-attempt count behind the lockout
--     (wn_login_throttle_refusal).
SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+00:00";

ALTER TABLE `user` ADD COLUMN `totp_last_step` BIGINT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE `login_history` ADD INDEX `idx_ip_created` (`ip_address`, `created`);
