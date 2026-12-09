BEGIN;

INSERT INTO permission (permission_key, description)
VALUES ('restore_research', 'Restore archived research outputs')
ON CONFLICT (permission_key) DO NOTHING;

INSERT INTO role_permission (user_role, permission_key)
SELECT user_role, 'restore_research'
FROM role_permission
WHERE permission_key = 'archive_research' AND user_role <> 'librarian'
ON CONFLICT (user_role, permission_key) DO NOTHING;

DELETE FROM role_permission
WHERE user_role = 'librarian'
  AND permission_key IN ('update_research', 'restrict_research', 'restore_research');

COMMIT;
