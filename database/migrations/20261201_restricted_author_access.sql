BEGIN;

ALTER TABLE research_author
  ADD COLUMN IF NOT EXISTS author_user_id INT NULL
    REFERENCES app_user(user_id) ON DELETE SET NULL;

-- Preserve direct access for existing student authors using their student ID.
UPDATE research_author ra
   SET author_user_id = s.user_id
  FROM student s
 WHERE ra.author_user_id IS NULL
   AND ra.stud_id_no = s.stud_id_no;

-- Link legacy author names only where they identify exactly one account.
WITH profiles AS (
  SELECT user_id, name FROM student
  UNION
  SELECT user_id, name FROM faculty
  UNION
  SELECT user_id, name FROM admin_head
), unique_names AS (
  SELECT name, MIN(user_id) AS user_id
    FROM profiles
   GROUP BY name
  HAVING COUNT(DISTINCT user_id) = 1
)
UPDATE research_author ra
   SET author_user_id = un.user_id
  FROM unique_names un
 WHERE ra.author_user_id IS NULL
   AND ra.author_name = un.name;

COMMIT;
