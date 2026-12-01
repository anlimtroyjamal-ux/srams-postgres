BEGIN;

ALTER TABLE research_agenda
  ADD COLUMN IF NOT EXISTS approval_status VARCHAR(20) NOT NULL DEFAULT 'approved',
  ADD COLUMN IF NOT EXISTS reviewed_by INT NULL REFERENCES app_user(user_id),
  ADD COLUMN IF NOT EXISTS reviewed_at TIMESTAMPTZ NULL;

DO $$
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM pg_constraint WHERE conname = 'research_agenda_approval_status_check'
  ) THEN
    ALTER TABLE research_agenda
      ADD CONSTRAINT research_agenda_approval_status_check
      CHECK (approval_status IN ('pending','approved','denied'));
  END IF;
END $$;

INSERT INTO permission (permission_key, description) VALUES
  ('review_agenda', 'Review, approve, or deny research agenda tags'),
  ('grant_crp', 'Grant or revoke the CRP role')
ON CONFLICT (permission_key) DO NOTHING;

INSERT INTO role_permission (user_role, permission_key) VALUES
  ('librarian', 'grant_crp'),
  ('crp', 'view_agenda'),
  ('crp', 'review_agenda'),
  ('crp', 'view_dashboard'),
  ('crp', 'change_password')
ON CONFLICT (user_role, permission_key) DO NOTHING;

DELETE FROM role_permission
WHERE user_role = 'crp'
  AND permission_key NOT IN ('view_agenda','review_agenda','view_dashboard','change_password');

COMMIT;
