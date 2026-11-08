INSERT INTO role_permission (user_role, permission_key)
VALUES
  ('librarian', 'manage_agenda'),
  ('librarian', 'archive_agenda')
ON CONFLICT (user_role, permission_key) DO NOTHING;
