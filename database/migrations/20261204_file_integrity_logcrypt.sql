BEGIN;

ALTER TABLE file
  ADD COLUMN IF NOT EXISTS source_sha256 VARCHAR(64) NULL,
  ADD COLUMN IF NOT EXISTS content_sha256 VARCHAR(64) NULL;

ALTER TABLE file
  ADD CONSTRAINT file_source_sha256_format
    CHECK (source_sha256 IS NULL OR source_sha256 ~ '^[a-f0-9]{64}$'),
  ADD CONSTRAINT file_content_sha256_format
    CHECK (content_sha256 IS NULL OR content_sha256 ~ '^[a-f0-9]{64}$');

ALTER TABLE activity_log
  ADD COLUMN IF NOT EXISTS log_prev_hash VARCHAR(64) NULL,
  ADD COLUMN IF NOT EXISTS log_hash VARCHAR(64) NULL;

UPDATE activity_log SET log_date = NOW() WHERE log_date IS NULL;
ALTER TABLE activity_log ALTER COLUMN log_date SET NOT NULL;

-- Audit history remains attributable by its original user ID after account deletion.
ALTER TABLE activity_log DROP CONSTRAINT IF EXISTS activity_log_user_id_fkey;

CREATE TABLE IF NOT EXISTS logcrypt_state (
  singleton_id SMALLINT PRIMARY KEY CHECK (singleton_id = 1),
  latest_hash  VARCHAR(64) NOT NULL
);
INSERT INTO logcrypt_state (singleton_id, latest_hash)
VALUES (1, repeat('0', 64)) ON CONFLICT (singleton_id) DO NOTHING;

CREATE OR REPLACE FUNCTION enforce_logcrypt_append_only() RETURNS trigger AS $$
BEGIN
  IF TG_OP = 'INSERT' THEN
    IF NEW.log_prev_hash IS NULL OR NEW.log_hash IS NULL THEN
      RAISE EXCEPTION 'Activity log entries must be sealed by LogCrypt';
    END IF;
    RETURN NEW;
  END IF;

  IF TG_OP = 'UPDATE' THEN
    IF OLD.log_prev_hash IS NOT NULL OR OLD.log_hash IS NOT NULL THEN
      RAISE EXCEPTION 'Sealed activity log entries are immutable';
    END IF;
    IF ROW(NEW.log_id, NEW.user_id, NEW.action, NEW.entity_type, NEW.entity_id,
           NEW.details, NEW.ip_address, NEW.log_date)
       IS DISTINCT FROM
       ROW(OLD.log_id, OLD.user_id, OLD.action, OLD.entity_type, OLD.entity_id,
           OLD.details, OLD.ip_address, OLD.log_date) THEN
      RAISE EXCEPTION 'LogCrypt only permits sealing legacy activity log entries';
    END IF;
    IF NEW.log_prev_hash IS NULL OR NEW.log_hash IS NULL THEN
      RAISE EXCEPTION 'Legacy activity log entries must be fully sealed';
    END IF;
    RETURN NEW;
  END IF;

  RAISE EXCEPTION 'Activity log entries cannot be deleted';
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_activity_log_logcrypt ON activity_log;
CREATE TRIGGER trg_activity_log_logcrypt
  BEFORE INSERT OR UPDATE OR DELETE ON activity_log
  FOR EACH ROW EXECUTE FUNCTION enforce_logcrypt_append_only();

CREATE TABLE IF NOT EXISTS file_integrity_state (
  singleton_id SMALLINT PRIMARY KEY CHECK (singleton_id = 1),
  latest_hash  VARCHAR(64) NOT NULL
);
INSERT INTO file_integrity_state (singleton_id, latest_hash)
VALUES (1, repeat('0', 64)) ON CONFLICT (singleton_id) DO NOTHING;

-- This database-backed chain is the local integrity ledger. It stores no files,
-- names, or email addresses; entry hashes are SHA-256 and are also HMAC-sealed.
CREATE TABLE IF NOT EXISTS file_integrity_ledger (
  entry_id      BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  research_id   INT NOT NULL,
  file_id       INT NOT NULL,
  event_type    VARCHAR(30) NOT NULL CHECK (event_type IN ('uploaded', 'ocr_derivative', 'baseline')),
  sha256        VARCHAR(64) NOT NULL CHECK (sha256 ~ '^[a-f0-9]{64}$'),
  uploader_id   INT NULL,
  recorded_at   TIMESTAMPTZ NOT NULL,
  previous_hash VARCHAR(64) NOT NULL CHECK (previous_hash ~ '^[a-f0-9]{64}$'),
  entry_hash    VARCHAR(64) NOT NULL UNIQUE CHECK (entry_hash ~ '^[a-f0-9]{64}$'),
  entry_hmac    VARCHAR(64) NOT NULL CHECK (entry_hmac ~ '^[a-f0-9]{64}$')
);
CREATE INDEX IF NOT EXISTS idx_file_integrity_file
  ON file_integrity_ledger (research_id, file_id, entry_id DESC);

CREATE OR REPLACE FUNCTION prevent_file_integrity_mutation() RETURNS trigger AS $$
BEGIN
  RAISE EXCEPTION 'File integrity ledger entries are immutable';
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_file_integrity_immutable ON file_integrity_ledger;
CREATE TRIGGER trg_file_integrity_immutable
  BEFORE UPDATE OR DELETE ON file_integrity_ledger
  FOR EACH ROW EXECUTE FUNCTION prevent_file_integrity_mutation();

COMMIT;
