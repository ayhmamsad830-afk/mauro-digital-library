-- Two-step verification (TOTP, RFC 6238) for administrators, and site pages editable from the dashboard.
-- Additive and backward-compatible: existing administrators keep signing in exactly as before until
-- they turn two-step verification on themselves (Admin → Security).
--   totp_secret          AES-256-GCM ciphertext of the base32 secret, keyed from APP_KEY (never plaintext)
--   totp_enabled_at      set when the administrator confirmed a first code; NULL = 2FA off
--   totp_recovery_codes  JSON list of SHA-256 hashes of the unused one-time recovery codes
--   totp_last_step       last accepted 30-second time step (a code can never be used twice)
ALTER TABLE users ADD COLUMN totp_secret VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER password_changed_at;
ALTER TABLE users ADD COLUMN totp_enabled_at DATETIME NULL AFTER totp_secret;
ALTER TABLE users ADD COLUMN totp_recovery_codes TEXT NULL AFTER totp_enabled_at;
ALTER TABLE users ADD COLUMN totp_last_step BIGINT NULL AFTER totp_recovery_codes;

-- Owner-written text for About / Privacy / Terms / Copyright, one row per page and language.
-- No row = the built-in default text. Body is plain text with a tiny markup ("## " heading,
-- "- " list item, blank line = new paragraph); it is always escaped, never rendered as HTML.
CREATE TABLE site_pages (
    page_key VARCHAR(32) CHARACTER SET ascii NOT NULL,
    locale ENUM('ar', 'en') NOT NULL,
    title VARCHAR(200) NOT NULL,
    body MEDIUMTEXT NOT NULL,
    updated_by BIGINT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (page_key, locale),
    CONSTRAINT fk_site_pages_updated_by FOREIGN KEY (updated_by) REFERENCES users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
