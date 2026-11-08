CREATE TABLE IF NOT EXISTS password_change_challenge (
  user_id                INT PRIMARY KEY REFERENCES app_user(user_id) ON DELETE CASCADE,
  new_password_hash      VARCHAR(255) NOT NULL,
  verification_code_hash VARCHAR(255) NOT NULL,
  attempts               SMALLINT NOT NULL DEFAULT 0 CHECK (attempts BETWEEN 0 AND 5),
  created_at             TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  expires_at             TIMESTAMPTZ NOT NULL
);
