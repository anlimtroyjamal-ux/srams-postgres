CREATE TABLE IF NOT EXISTS login_attempt (
  email_key       CHAR(64) PRIMARY KEY,
  failed_attempts INTEGER NOT NULL CHECK (failed_attempts > 0),
  cooldown_until  TIMESTAMPTZ
);
