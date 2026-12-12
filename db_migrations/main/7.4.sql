-- Migration 7.4 for Main Database
-- SAML account-takeover hardening (nokemo task #2980 item 6).
--   saml_provider.allowed_email_domains: the email domains this IdP may assert (comma/space
--     separated, subdomains included). Empty = any domain, but an existing account is still only
--     signed in when it is already linked to this provider + NameID (else: emailed-code link).
--   saml_assertion_seen: every accepted assertion ID until it expires, so a captured
--     SAMLResponse cannot be posted again (saml_claim_assertion).
SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+00:00";

ALTER TABLE `saml_provider` ADD COLUMN `allowed_email_domains` VARCHAR(1000) NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS `saml_assertion_seen` (
  `assertion_id`  VARCHAR(191) NOT NULL,
  `provider_slug` VARCHAR(50)  NOT NULL,
  `expires_at`    DATETIME     NOT NULL,
  `created`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`assertion_id`),
  KEY `idx_expires` (`expires_at`)
) ENGINE=InnoDB;
