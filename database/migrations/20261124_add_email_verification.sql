ALTER TABLE users
  ADD COLUMN email_verified_at DATETIME NULL AFTER is_active,
  ADD COLUMN verification_token_hash CHAR(64) NULL AFTER email_verified_at,
  ADD COLUMN verification_token_expires_at DATETIME NULL AFTER verification_token_hash;

UPDATE users
SET email_verified_at = NOW()
WHERE email_verified_at IS NULL;
