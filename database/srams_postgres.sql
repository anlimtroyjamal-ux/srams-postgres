-- ============================================================
--  SRAMS — Student Research Archive Management System
--  Holy Name University
--  PostgreSQL 14+ schema. Follows the group's approved ERD.
--  Additions beyond the ERD are marked  -- [ADDED]  with the reason.
--
--  Run:  psql -U postgres -f srams_postgres.sql
-- ============================================================

--DROP DATABASE IF EXISTS srams;
--CREATE DATABASE srams WITH ENCODING 'UTF8';
--\connect srams

-- pg_trgm powers fast ILIKE searching on titles and abstracts.
CREATE EXTENSION IF NOT EXISTS pg_trgm;

-- ------------------------------------------------------------
--  ENUM TYPES
--  PostgreSQL has real enum types, so the values are enforced by
--  the database rather than repeated as CHECK text in every table.
-- ------------------------------------------------------------
CREATE TYPE role_type      AS ENUM ('librarian','program_head','class_adviser',
                                    'technical_adviser','faculty','student','crp');
CREATE TYPE base_role_type AS ENUM ('librarian','program_head','faculty','student','crp');
CREATE TYPE acc_status_t   AS ENUM ('active','inactive','retired');
CREATE TYPE stud_status_t  AS ENUM ('enrolled','graduated','on_leave','dropped');
CREATE TYPE agenda_stat_t  AS ENUM ('active','archived');
CREATE TYPE access_stat_t  AS ENUM ('public','restricted');
CREATE TYPE work_stat_t    AS ENUM ('active','archived');
CREATE TYPE req_stat_t     AS ENUM ('pending','accepted','rejected','expired');
CREATE TYPE ocr_stat_t     AS ENUM ('not_needed','pending','done','failed');
CREATE TYPE search_type_t  AS ENUM ('keyword','semantic');

-- ------------------------------------------------------------
--  ACADEMIC STRUCTURE
-- ------------------------------------------------------------
CREATE TABLE college (
  college_id   INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  college_name VARCHAR(150) NOT NULL UNIQUE
);

CREATE TABLE department (
  dept_id    INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  dept_name  VARCHAR(150) NOT NULL,
  college_id INT NOT NULL REFERENCES college(college_id)
);

CREATE TABLE program (
  prog_id   INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  prog_code VARCHAR(15)  NOT NULL UNIQUE,   -- [ADDED] BSCS, BSIT — needed for filters
  prog_name VARCHAR(150) NOT NULL,
  dept_id   INT NOT NULL REFERENCES department(dept_id)
);

CREATE TABLE course (
  course_id   INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  course_name VARCHAR(150) NOT NULL,
  prog_id     INT NOT NULL REFERENCES program(prog_id)
);

-- ------------------------------------------------------------
--  USERS
--  Named app_user because "user" is a reserved word in PostgreSQL.
-- ------------------------------------------------------------
CREATE TABLE app_user (
  user_id        INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  email          VARCHAR(120) NOT NULL UNIQUE,   -- [ADDED] the login identifier
  user_role      base_role_type NOT NULL,
  password       VARCHAR(255) NOT NULL,          -- a password_hash(), never plain text
  register_date  TIMESTAMPTZ DEFAULT NOW(),
  must_change_pw BOOLEAN DEFAULT TRUE,           -- [ADDED] forces a change on first login
  last_login     TIMESTAMPTZ NULL                -- [ADDED]
);
CREATE INDEX idx_user_role ON app_user (user_role);

-- [ADDED] Sign-in cooldowns apply to both known and unknown email addresses.
CREATE TABLE login_attempt (
  email_key       CHAR(64) PRIMARY KEY,
  failed_attempts INTEGER NOT NULL CHECK (failed_attempts > 0),
  cooldown_until  TIMESTAMPTZ
);

CREATE TABLE password_change_challenge (
  user_id               INT PRIMARY KEY REFERENCES app_user(user_id) ON DELETE CASCADE,
  new_password_hash     VARCHAR(255) NOT NULL,
  verification_code_hash VARCHAR(255) NOT NULL,
  attempts              SMALLINT NOT NULL DEFAULT 0 CHECK (attempts BETWEEN 0 AND 5),
  created_at            TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  expires_at            TIMESTAMPTZ NOT NULL
);

CREATE TABLE admin_head (
  admin_id_no VARCHAR(20) PRIMARY KEY,
  name        VARCHAR(120) NOT NULL,
  admin_email VARCHAR(120) NOT NULL,
  prog_id     INT NULL REFERENCES program(prog_id),   -- NULL for the university-wide librarian
  acc_status  acc_status_t DEFAULT 'active',
  user_id     INT NOT NULL UNIQUE REFERENCES app_user(user_id) ON DELETE CASCADE
);

CREATE TABLE faculty (
  fac_id_no  VARCHAR(20) PRIMARY KEY,
  name       VARCHAR(120) NOT NULL,
  prog_id    INT NULL REFERENCES program(prog_id),
  acc_status acc_status_t DEFAULT 'active',
  user_id    INT NOT NULL UNIQUE REFERENCES app_user(user_id) ON DELETE CASCADE,
  -- [ADDED] The ERD ties Class Adviser and Technical Adviser back to Faculty.
  -- These flags record the explicit grant, so "grant or revoke the class
  -- adviser role" is a real action with a real audit entry.
  is_class_adviser     BOOLEAN DEFAULT FALSE,
  is_technical_adviser BOOLEAN DEFAULT FALSE
);

CREATE TABLE section (
  sec_id      INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  sec_code    VARCHAR(30) NOT NULL,
  CA_id_no    VARCHAR(20) NULL REFERENCES faculty(fac_id_no),
  course_id   INT NULL REFERENCES course(course_id),
  sched_days  VARCHAR(30) NULL,
  sched_time  VARCHAR(30) NULL,
  school_year VARCHAR(20) NULL
);

CREATE TABLE student (
  stud_id_no  VARCHAR(20) PRIMARY KEY,
  name        VARCHAR(120) NOT NULL,
  sec_id      INT NULL REFERENCES section(sec_id),
  acc_status  acc_status_t  DEFAULT 'active',
  stud_status stud_status_t DEFAULT 'enrolled',  -- [ADDED] "change student account status"
  user_id     INT NOT NULL UNIQUE REFERENCES app_user(user_id) ON DELETE CASCADE
);

-- ------------------------------------------------------------
--  RESEARCH AGENDA
-- ------------------------------------------------------------
CREATE TABLE research_agenda (
  agenda_id     INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY, -- [ADDED] a text title breaks references when renamed
  agenda_title  VARCHAR(150) NOT NULL UNIQUE,
  agenda_desc   VARCHAR(255) NULL,
  upload_date   TIMESTAMPTZ DEFAULT NOW(),
  admin_id_no   VARCHAR(20) NULL REFERENCES admin_head(admin_id_no),
  agenda_status agenda_stat_t DEFAULT 'active',
  approval_status VARCHAR(20) NOT NULL DEFAULT 'approved'
    CHECK (approval_status IN ('pending','approved','denied')),
  reviewed_by INT NULL REFERENCES app_user(user_id),
  reviewed_at TIMESTAMPTZ NULL
);

-- ------------------------------------------------------------
--  RESEARCH GROUP
-- ------------------------------------------------------------
CREATE TABLE research_group_seq (
  group_id   INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  created_at TIMESTAMPTZ DEFAULT NOW()
);

CREATE TABLE research_group (
  group_id   INT NOT NULL REFERENCES research_group_seq(group_id),
  stud_id_no VARCHAR(20) NOT NULL REFERENCES student(stud_id_no),
  TA_id_no   VARCHAR(20) NULL REFERENCES faculty(fac_id_no),
  PRIMARY KEY (group_id, stud_id_no)   -- [FIXED] was group_id alone, allowing only one member
);

-- ------------------------------------------------------------
--  FILE
-- ------------------------------------------------------------
CREATE TABLE file (
  file_id      INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  file_name    VARCHAR(255) NOT NULL,
  file_type    VARCHAR(100) NOT NULL,
  -- [CHANGED] The ERD stored the document itself in file_data. A 100-page PDF
  -- times 1,200 theses makes the database several gigabytes, which slows every
  -- backup and breaks pg_dump restores on a student machine. The bytes live on
  -- disk under /uploads and the row keeps the path.
  file_path    VARCHAR(400) NOT NULL,
  file_size_kb INT NULL,
  page_count   INT NULL,
  is_scanned   BOOLEAN DEFAULT FALSE,
  ocr_status   ocr_stat_t DEFAULT 'not_needed',
  ocr_text     TEXT NULL,                    -- [ADDED] makes scanned manuscripts searchable
  source_sha256 VARCHAR(64) NULL CHECK (source_sha256 IS NULL OR source_sha256 ~ '^[a-f0-9]{64}$'),
  content_sha256 VARCHAR(64) NULL CHECK (content_sha256 IS NULL OR content_sha256 ~ '^[a-f0-9]{64}$'),
  upload_date  TIMESTAMPTZ DEFAULT NOW()
);

-- ------------------------------------------------------------
--  RESEARCH WORK
-- ------------------------------------------------------------
CREATE TABLE research_work (
  research_id    INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  research_title VARCHAR(400) NOT NULL,
  abstract       TEXT NULL,
  keywords       VARCHAR(500) NULL,          -- [ADDED] feeds the search index
  year_completed SMALLINT NOT NULL CHECK (year_completed BETWEEN 1900 AND 2200), -- [ADDED] the year filter had no column
  file_id        INT NULL REFERENCES file(file_id),
  CA_id_no       VARCHAR(20) NULL REFERENCES faculty(fac_id_no),
  TA_id_no       VARCHAR(20) NULL REFERENCES faculty(fac_id_no),
  group_id       INT NULL,
  prog_id        INT NOT NULL REFERENCES program(prog_id),  -- [ADDED] the program filter had no column
  access_status  access_stat_t DEFAULT 'public',
  work_status    work_stat_t   DEFAULT 'active',            -- [ADDED] "archive research outputs"
  view_count     INT DEFAULT 0,                             -- [ADDED] most-viewed dashboard card
  uploaded_by    INT NULL REFERENCES app_user(user_id),
  upload_date    TIMESTAMPTZ DEFAULT NOW(),
  updated_by     INT NULL REFERENCES app_user(user_id),
  updated_at     TIMESTAMPTZ DEFAULT NOW(),
  archived_by    INT NULL REFERENCES app_user(user_id),
  archived_at    TIMESTAMPTZ NULL,
  qr_code_path   VARCHAR(255) NULL -- [ADDED] stores the generated QR code asset
);
CREATE INDEX idx_rw_year   ON research_work (year_completed);
CREATE INDEX idx_rw_status ON research_work (work_status, access_status);

-- PostgreSQL full text search. tsvector understands word stems, so a search
-- for "farming" also matches "farmers" — MySQL FULLTEXT does not do this.
ALTER TABLE research_work ADD COLUMN search_vector tsvector
  GENERATED ALWAYS AS (
    setweight(to_tsvector('english', coalesce(research_title,'')), 'A') ||
    setweight(to_tsvector('english', coalesce(keywords,'')),       'B') ||
    setweight(to_tsvector('english', coalesce(abstract,'')),       'C')
  ) STORED;
CREATE INDEX idx_rw_search ON research_work USING GIN (search_vector);
CREATE INDEX idx_rw_title_trgm ON research_work USING GIN (research_title gin_trgm_ops);

-- PostgreSQL has no ON UPDATE CURRENT_TIMESTAMP, so a trigger keeps
-- updated_at accurate.
CREATE OR REPLACE FUNCTION touch_updated_at() RETURNS trigger AS $$
BEGIN
  NEW.updated_at = NOW();
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trg_rw_touch BEFORE UPDATE ON research_work
  FOR EACH ROW EXECUTE FUNCTION touch_updated_at();

-- [ADDED] The requirement is "upload AND TAG the research output", but the ERD
-- had no link between Research Work and Research Agenda.
CREATE TABLE research_agenda_tag (
  research_id INT NOT NULL REFERENCES research_work(research_id) ON DELETE CASCADE,
  agenda_id   INT NOT NULL REFERENCES research_agenda(agenda_id),
  PRIMARY KEY (research_id, agenda_id)
);

-- [ADDED] Older theses have authors who never had an account, so the printed
-- name is always stored and the student link is optional.
CREATE TABLE research_author (
  research_id  INT NOT NULL REFERENCES research_work(research_id) ON DELETE CASCADE,
  author_order SMALLINT NOT NULL,
  author_name  VARCHAR(120) NOT NULL,
  stud_id_no   VARCHAR(20) NULL REFERENCES student(stud_id_no),
  author_user_id INT NULL REFERENCES app_user(user_id) ON DELETE SET NULL,
  PRIMARY KEY (research_id, author_order)
);

-- [ADDED] A research output may include a manuscript and supporting files.
CREATE TABLE research_work_file (
  research_id INT NOT NULL REFERENCES research_work(research_id) ON DELETE CASCADE,
  file_id     INT NOT NULL UNIQUE REFERENCES file(file_id) ON DELETE CASCADE,
  file_order  SMALLINT NOT NULL DEFAULT 1,
  PRIMARY KEY (research_id, file_id)
);

-- ------------------------------------------------------------
--  REQUEST
-- ------------------------------------------------------------
CREATE TABLE request (
  request_id     INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  research_id    INT NOT NULL REFERENCES research_work(research_id) ON DELETE CASCADE,
  sender_id      INT NOT NULL REFERENCES app_user(user_id),
  receiver_id    INT NULL REFERENCES app_user(user_id),
  purpose        VARCHAR(500) NOT NULL,      -- [ADDED] the adviser needs a reason to judge
  request_date   TIMESTAMPTZ DEFAULT NOW(),
  -- [ADDED] Without these, "accept view requests" and "reject view requests"
  -- have nowhere to record the decision.
  req_status     req_stat_t DEFAULT 'pending',
  decided_by     INT NULL REFERENCES app_user(user_id),
  decided_date   TIMESTAMPTZ NULL,
  decision_note  VARCHAR(400) NULL,
  access_expires TIMESTAMPTZ NULL
);
CREATE INDEX idx_req_status ON request (req_status, request_date);

-- ------------------------------------------------------------
--  AUDIT AND ANALYTICS   [ADDED]
-- ------------------------------------------------------------
CREATE TABLE activity_log (
  log_id      BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  user_id     INT NULL,
  action      VARCHAR(60) NOT NULL,
  entity_type VARCHAR(40) NULL,
  entity_id   INT NULL,
  details     VARCHAR(500) NULL,
  ip_address  INET NULL,                     -- PostgreSQL validates IP addresses natively
  log_date    TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  log_prev_hash VARCHAR(64) NULL,
  log_hash      VARCHAR(64) NULL
);
CREATE INDEX idx_log_date   ON activity_log (log_date DESC);
CREATE INDEX idx_log_action ON activity_log (action);

CREATE TABLE logcrypt_state (
  singleton_id SMALLINT PRIMARY KEY CHECK (singleton_id = 1),
  latest_hash  VARCHAR(64) NOT NULL
);
INSERT INTO logcrypt_state VALUES (1, repeat('0', 64));

CREATE OR REPLACE FUNCTION enforce_logcrypt_append_only() RETURNS trigger AS $$
BEGIN
  IF TG_OP = 'INSERT' THEN
    IF NEW.log_prev_hash IS NULL OR NEW.log_hash IS NULL THEN
      RAISE EXCEPTION 'Activity log entries must be sealed by LogCrypt';
    END IF;
    RETURN NEW;
  END IF;
  IF TG_OP = 'UPDATE' THEN
    IF OLD.log_prev_hash IS NOT NULL OR OLD.log_hash IS NOT NULL
       OR ROW(NEW.log_id, NEW.user_id, NEW.action, NEW.entity_type, NEW.entity_id,
              NEW.details, NEW.ip_address, NEW.log_date)
          IS DISTINCT FROM
          ROW(OLD.log_id, OLD.user_id, OLD.action, OLD.entity_type, OLD.entity_id,
              OLD.details, OLD.ip_address, OLD.log_date)
       OR NEW.log_prev_hash IS NULL OR NEW.log_hash IS NULL THEN
      RAISE EXCEPTION 'Sealed activity log entries are immutable';
    END IF;
    RETURN NEW;
  END IF;
  RAISE EXCEPTION 'Activity log entries cannot be deleted';
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER trg_activity_log_logcrypt
  BEFORE INSERT OR UPDATE OR DELETE ON activity_log
  FOR EACH ROW EXECUTE FUNCTION enforce_logcrypt_append_only();

CREATE TABLE file_integrity_state (
  singleton_id SMALLINT PRIMARY KEY CHECK (singleton_id = 1),
  latest_hash  VARCHAR(64) NOT NULL
);
INSERT INTO file_integrity_state VALUES (1, repeat('0', 64));

CREATE TABLE file_integrity_ledger (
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
CREATE INDEX idx_file_integrity_file
  ON file_integrity_ledger (research_id, file_id, entry_id DESC);
CREATE OR REPLACE FUNCTION prevent_file_integrity_mutation() RETURNS trigger AS $$
BEGIN
  RAISE EXCEPTION 'File integrity ledger entries are immutable';
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER trg_file_integrity_immutable
  BEFORE UPDATE OR DELETE ON file_integrity_ledger
  FOR EACH ROW EXECUTE FUNCTION prevent_file_integrity_mutation();

CREATE TABLE search_log (
  search_id    BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  user_id      INT NULL REFERENCES app_user(user_id),
  query_text   VARCHAR(400) NOT NULL,
  search_type  search_type_t NOT NULL,
  result_count INT DEFAULT 0,
  search_date  TIMESTAMPTZ DEFAULT NOW()
);
CREATE INDEX idx_search_date ON search_log (search_date DESC);

CREATE TABLE research_view (
  view_id     BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  research_id INT NOT NULL REFERENCES research_work(research_id) ON DELETE CASCADE,
  user_id     INT NULL REFERENCES app_user(user_id),
  view_date   TIMESTAMPTZ DEFAULT NOW()
);

-- ------------------------------------------------------------
--  PERMISSIONS   [ADDED]
--  Rights live in a table, so a change of policy is one row and not
--  an edit to PHP.
-- ------------------------------------------------------------
CREATE TABLE permission (
  permission_key VARCHAR(60) PRIMARY KEY,
  description    VARCHAR(255) NOT NULL
);

CREATE TABLE role_permission (
  user_role      role_type   NOT NULL,
  permission_key VARCHAR(60) NOT NULL REFERENCES permission(permission_key) ON DELETE CASCADE,
  PRIMARY KEY (user_role, permission_key)
);

-- ------------------------------------------------------------
--  SEMANTIC SEARCH   [ADDED]
--
--  all-MiniLM-L6-v2 produces 384-value embeddings. JSONB keeps these vectors
--  portable without requiring pgvector; api/semantic_search.php ranks them.
--  If pgvector is available, this table can instead use a vector column:
--      CREATE EXTENSION vector;
--      ALTER TABLE research_embedding ADD COLUMN vec vector(384);
--      CREATE INDEX ON research_embedding USING hnsw (vec vector_cosine_ops);
--  and rank with ORDER BY vec <=> $1 for larger archives.
-- ------------------------------------------------------------
CREATE TABLE research_embedding (
  embedding_id INT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  research_id  INT NOT NULL REFERENCES research_work(research_id) ON DELETE CASCADE,
  chunk_index  INT DEFAULT 0,
  chunk_text   TEXT NULL,
  embedding    JSONB NOT NULL,
  model_name   VARCHAR(80) NOT NULL,
  dimensions   SMALLINT NOT NULL,
  generated_at TIMESTAMPTZ DEFAULT NOW(),
  UNIQUE (research_id, chunk_index, model_name)
);

-- ============================================================
--  SEED DATA
-- ============================================================
INSERT INTO permission (permission_key, description) VALUES
 ('upload_research',        'Upload and tag the research output softcopy or scan'),
 ('update_research',        'Update research information'),
 ('restrict_research',      'Restrict research output'),
 ('archive_research',       'Archive research outputs'),
 ('restore_research',       'Restore archived research outputs'),
 ('accept_view_request',    'Accept view requests'),
 ('reject_view_request',    'Reject view requests'),
 ('request_view',           'Request to view published works'),
 ('view_research',          'View research outputs'),
 ('search_keyword',         'Search using a traditional search tool'),
 ('filter_results',         'Filter search results'),
 ('search_semantic',        'Use the intelligent search tool'),
 ('view_agenda',            'View research agenda tags'),
 ('manage_agenda',          'Create or update research agenda tags'),
 ('review_agenda',          'Review, approve, or deny research agenda tags'),
 ('archive_agenda',         'Archive outdated research agenda tags'),
 ('grant_admin',            'Grant or revoke admin role'),
 ('grant_crp',              'Grant or revoke the CRP role'),
 ('grant_program_head',     'Grant or revoke the program head role'),
 ('grant_class_adviser',    'Grant or revoke class adviser role'),
 ('grant_technical_adviser','Grant or revoke technical advisers'),
 ('create_faculty',         'Create faculty accounts'),
 ('upload_class_list',      'Add new student accounts by uploading a class list'),
 ('toggle_student',         'Activate or deactivate student accounts'),
 ('change_student_status',  'Change student account status'),
 ('change_password',        'Change account password'),
 ('view_logs',              'View activity logs'),
 ('view_dashboard',         'View the analytics dashboard and generate reports');

INSERT INTO role_permission (user_role, permission_key) VALUES
 -- Librarian (Admin)
 ('librarian','archive_research'),('librarian','grant_admin'),
 ('librarian','grant_program_head'),('librarian','create_faculty'),
 ('librarian','grant_crp'),
 ('librarian','view_agenda'),('librarian','manage_agenda'),
 ('librarian','archive_agenda'),
 ('librarian','view_logs'),('librarian','view_dashboard'),
 ('librarian','view_research'),('librarian','search_keyword'),
 ('librarian','filter_results'),('librarian','search_semantic'),
 ('librarian','change_password'),
 -- Program Head
 ('program_head','archive_research'),('program_head','restore_research'),('program_head','view_agenda'),
 ('program_head','manage_agenda'),('program_head','archive_agenda'),
 ('program_head','create_faculty'),('program_head','grant_class_adviser'),
 ('program_head','view_logs'),('program_head','view_dashboard'),
 ('program_head','view_research'),('program_head','search_keyword'),
 ('program_head','filter_results'),('program_head','search_semantic'),
 ('program_head','change_password'),
 -- Class Adviser
 ('class_adviser','upload_research'),('class_adviser','update_research'),
 ('class_adviser','restrict_research'),('class_adviser','accept_view_request'),
 ('class_adviser','reject_view_request'),('class_adviser','upload_class_list'),
 ('class_adviser','grant_technical_adviser'),('class_adviser','toggle_student'),
 ('class_adviser','change_student_status'),('class_adviser','view_dashboard'),
 ('class_adviser','view_agenda'),('class_adviser','view_research'),
 ('class_adviser','search_keyword'),('class_adviser','filter_results'),
 ('class_adviser','search_semantic'),('class_adviser','change_password'),
 -- Technical Adviser
 ('technical_adviser','upload_research'),('technical_adviser','update_research'),
 ('technical_adviser','restrict_research'),('technical_adviser','accept_view_request'),
 ('technical_adviser','reject_view_request'),('technical_adviser','view_dashboard'),
 ('technical_adviser','view_agenda'),('technical_adviser','view_research'),
 ('technical_adviser','search_keyword'),('technical_adviser','filter_results'),
 ('technical_adviser','search_semantic'),('technical_adviser','change_password'),
 -- Faculty and Students
 ('faculty','search_keyword'),('faculty','filter_results'),('faculty','search_semantic'),
 ('faculty','view_research'),('faculty','request_view'),('faculty','change_password'),
 ('student','search_keyword'),('student','filter_results'),('student','search_semantic'),
 ('student','view_research'),('student','request_view'),('student','change_password'),
 -- Center for Research and Publications
 ('crp','view_agenda'),('crp','review_agenda'),('crp','view_dashboard'),('crp','change_password');

INSERT INTO college (college_name) VALUES
 ('College of Arts and Sciences'),
 ('College of Engineering and Computer Studies'),
 ('College of Health Sciences'),
 ('College of Business and Accountancy'),
 ('College of Education'),
 ('College of Law');

WITH requested_departments (dept_name, college_name) AS (VALUES
  ('Communication', 'College of Arts and Sciences'),
  ('Political Science', 'College of Arts and Sciences'),
  ('Biology', 'College of Arts and Sciences'),
  ('Criminology', 'College of Arts and Sciences'),
  ('Psychology', 'College of Arts and Sciences'),
  ('Public Administration', 'College of Arts and Sciences'),
  ('Philosophy', 'College of Arts and Sciences'),
  ('Literature', 'College of Arts and Sciences'),
  ('Accountancy', 'College of Business and Accountancy'),
  ('Management Accounting', 'College of Business and Accountancy'),
  ('Business Administration', 'College of Business and Accountancy'),
  ('Hospitality Management', 'College of Business and Accountancy'),
  ('Tourism Management', 'College of Business and Accountancy'),
  ('Graduate Business Studies', 'College of Business and Accountancy'),
  ('Human Resource Management', 'College of Business and Accountancy'),
  ('Elementary Education', 'College of Education'),
  ('Secondary Education', 'College of Education'),
  ('Physical Education', 'College of Education'),
  ('Technology and Livelihood Education', 'College of Education'),
  ('Special Needs Education', 'College of Education'),
  ('Culture and Arts Education', 'College of Education'),
  ('Graduate Education', 'College of Education'),
  ('English Language Teaching', 'College of Education'),
  ('Educational Management', 'College of Education'),
  ('Civil Engineering', 'College of Engineering and Computer Studies'),
  ('Computer Engineering', 'College of Engineering and Computer Studies'),
  ('Electronics Engineering', 'College of Engineering and Computer Studies'),
  ('Computer Studies', 'College of Engineering and Computer Studies'),
  ('Nursing', 'College of Health Sciences'),
  ('Medical Technology', 'College of Health Sciences'),
  ('Radiologic Technology', 'College of Health Sciences'),
  ('Graduate Nursing', 'College of Health Sciences'),
  ('Law', 'College of Law')
)
INSERT INTO department (dept_name, college_id)
SELECT requested.dept_name, college.college_id
FROM requested_departments AS requested
JOIN college ON college.college_name = requested.college_name;

WITH catalog (prog_code, prog_name, dept_name, college_name) AS (VALUES
  ('BA Comm', 'Bachelor of Arts in Communication', 'Communication', 'College of Arts and Sciences'),
  ('BA PolSci', 'Bachelor of Arts in Political Science', 'Political Science', 'College of Arts and Sciences'),
  ('BS Bio', 'Bachelor of Science in Biology', 'Biology', 'College of Arts and Sciences'),
  ('BS Crim', 'Bachelor of Science in Criminology', 'Criminology', 'College of Arts and Sciences'),
  ('BS Psych', 'Bachelor of Science in Psychology', 'Psychology', 'College of Arts and Sciences'),
  ('MPA', 'Master in Public Administration', 'Public Administration', 'College of Arts and Sciences'),
  ('MA Philo', 'Master of Arts in Philosophy', 'Philosophy', 'College of Arts and Sciences'),
  ('PhD Lit', 'Doctor of Philosophy in Literature', 'Literature', 'College of Arts and Sciences'),
  ('BSA', 'Bachelor of Science in Accountancy', 'Accountancy', 'College of Business and Accountancy'),
  ('BSMA', 'Bachelor of Science in Management Accounting', 'Management Accounting', 'College of Business and Accountancy'),
  ('BSBA-FM', 'Bachelor of Science in Business Administration major in Financial Management', 'Business Administration', 'College of Business and Accountancy'),
  ('BSBA-HRM', 'Bachelor of Science in Business Administration major in Human Resource Management', 'Human Resource Management', 'College of Business and Accountancy'),
  ('BSBA-MM', 'Bachelor of Science in Business Administration major in Marketing Management', 'Business Administration', 'College of Business and Accountancy'),
  ('BSHM', 'Bachelor of Science in Hospitality Management', 'Hospitality Management', 'College of Business and Accountancy'),
  ('BSTM', 'Bachelor of Science in Tourism Management', 'Tourism Management', 'College of Business and Accountancy'),
  ('MBA', 'Master in Business Administration', 'Graduate Business Studies', 'College of Business and Accountancy'),
  ('DMHRM', 'Doctor of Management major in Human Resource Management', 'Human Resource Management', 'College of Business and Accountancy'),
  ('BEEd', 'Bachelor of Elementary Education', 'Elementary Education', 'College of Education'),
  ('BSEd', 'Bachelor of Secondary Education (majors: English, Filipino, Mathematics, Science, Social Studies)', 'Secondary Education', 'College of Education'),
  ('BPEd', 'Bachelor of Physical Education', 'Physical Education', 'College of Education'),
  ('BTLEd', 'Bachelor of Technology and Livelihood Education (major: Home Economics)', 'Technology and Livelihood Education', 'College of Education'),
  ('BSNEd', 'Bachelor of Special Needs Education', 'Special Needs Education', 'College of Education'),
  ('BCAEd', 'Bachelor of Culture and Arts Education', 'Culture and Arts Education', 'College of Education'),
  ('MAEd', 'Master of Arts in Education', 'Graduate Education', 'College of Education'),
  ('MAPE', 'Master of Arts in Physical Education', 'Physical Education', 'College of Education'),
  ('PhD ELT', 'Doctor of Philosophy in English Language Teaching', 'English Language Teaching', 'College of Education'),
  ('PhD EdM', 'Doctor of Philosophy in Educational Management', 'Educational Management', 'College of Education'),
  ('BSCE', 'Bachelor of Science in Civil Engineering', 'Civil Engineering', 'College of Engineering and Computer Studies'),
  ('BSCpE', 'Bachelor of Science in Computer Engineering', 'Computer Engineering', 'College of Engineering and Computer Studies'),
  ('BSECE', 'Bachelor of Science in Electronics Engineering', 'Electronics Engineering', 'College of Engineering and Computer Studies'),
  ('BSCS', 'Bachelor of Science in Computer Science', 'Computer Studies', 'College of Engineering and Computer Studies'),
  ('BSIT', 'Bachelor of Science in Information Technology', 'Computer Studies', 'College of Engineering and Computer Studies'),
  ('BSN', 'Bachelor of Science in Nursing', 'Nursing', 'College of Health Sciences'),
  ('BSMT', 'Bachelor of Science in Medical Technology', 'Medical Technology', 'College of Health Sciences'),
  ('BSRT', 'Bachelor of Science in Radiologic Technology', 'Radiologic Technology', 'College of Health Sciences'),
  ('MAN', 'Master of Arts in Nursing', 'Graduate Nursing', 'College of Health Sciences'),
  ('JD', 'Juris Doctor', 'Law', 'College of Law'),
  ('BSBA', 'Bachelor of Science in Business Administration (legacy; major unspecified)', 'Business Administration', 'College of Business and Accountancy')
)
INSERT INTO program (prog_code, prog_name, dept_id)
SELECT catalog.prog_code, catalog.prog_name, department.dept_id
FROM catalog
JOIN college ON college.college_name = catalog.college_name
JOIN department ON department.college_id = college.college_id
               AND department.dept_name = catalog.dept_name;

INSERT INTO course (course_name, prog_id)
SELECT requested.course_name, program.prog_id
FROM (VALUES
  ('Capstone Project 2', 'BSCS'),
  ('Systems Integration', 'BSIT'),
  ('Nursing Research', 'BSN'),
  ('Business Research', 'BSBA'),
  ('Thesis Writing', 'BSEd')
) AS requested(course_name, prog_code)
JOIN program ON program.prog_code = requested.prog_code;

INSERT INTO research_agenda (agenda_title, agenda_desc) VALUES
 ('Digital Innovation',     'ICT, software, and emerging technology studies'),
 ('Community Health',       'Public health, nursing, and wellness research'),
 ('Sustainable Livelihood', 'Agriculture, fisheries, and local enterprise'),
 ('Education and Literacy', 'Pedagogy, learning tools, and literacy programs');

-- ============================================================
--  FIRST ADMIN
--  Email:    admin@hnu.edu.ph
--  Password: Admin12345      (change it from Account settings)
-- ============================================================
WITH new_user AS (
  INSERT INTO app_user (email, user_role, password, must_change_pw)
  VALUES ('admin@hnu.edu.ph', 'librarian',
          '$2y$10$tzl84XaxA9DlTVMaZW1BYOCJjJYe8ATmomfIhbfi2V63FgOKccSDm', FALSE)
  RETURNING user_id
)
INSERT INTO admin_head (admin_id_no, name, admin_email, prog_id, user_id)
SELECT 'LIB-001', 'Rita Mendez', 'admin@hnu.edu.ph', NULL, user_id FROM new_user;

-- ============================================================
--  REFERENCE QUERIES
-- ============================================================

-- Effective role, used by includes/auth.php
-- SELECT CASE
--          WHEN f.is_class_adviser     THEN 'class_adviser'
--          WHEN f.is_technical_adviser THEN 'technical_adviser'
--          ELSE u.user_role::text
--        END AS effective_role
-- FROM app_user u LEFT JOIN faculty f ON f.user_id = u.user_id
-- WHERE u.user_id = $1;

-- Ranked full-text search, which is what the tsvector column is for.
-- Swap this in when the archive grows past a few hundred records:
-- SELECT research_id, research_title,
--        ts_rank(search_vector, websearch_to_tsquery('english', $1)) AS rank
-- FROM research_work
-- WHERE work_status = 'active'
--   AND search_vector @@ websearch_to_tsquery('english', $1)
-- ORDER BY rank DESC LIMIT 60;
