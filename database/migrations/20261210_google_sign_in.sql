-- Sign in / sign up with Google (2026-12-10).
-- google_sub is Google's permanent account id; NULL for password-only accounts.
ALTER TABLE users
  ADD COLUMN google_sub VARCHAR(64) NULL AFTER verification_token_expires_at,
  ADD UNIQUE KEY uq_users_google_sub (google_sub);