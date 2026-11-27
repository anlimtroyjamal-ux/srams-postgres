-- Expand the HNU program catalog and associate every program with a college.
-- The old general BSBA entry is retained so existing accounts and research
-- records keep their program reference; new records can use the three majors.
BEGIN;

INSERT INTO college (college_name) VALUES
  ('College of Arts and Sciences'),
  ('College of Business and Accountancy'),
  ('College of Education'),
  ('College of Engineering and Computer Studies'),
  ('College of Health Sciences'),
  ('College of Law')
ON CONFLICT (college_name) DO NOTHING;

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
JOIN college ON college.college_name = requested.college_name
WHERE NOT EXISTS (
  SELECT 1
  FROM department AS existing
  WHERE existing.dept_name = requested.dept_name
    AND existing.college_id = college.college_id
);

-- Preserve existing foreign keys while correcting the catalog's BSED casing.
UPDATE program AS old_program
SET prog_code = 'BSEd'
WHERE old_program.prog_code = 'BSED'
  AND NOT EXISTS (SELECT 1 FROM program WHERE prog_code = 'BSEd');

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
SELECT DISTINCT ON (catalog.prog_code)
       catalog.prog_code, catalog.prog_name, department.dept_id
FROM catalog
JOIN college ON college.college_name = catalog.college_name
JOIN department ON department.college_id = college.college_id
               AND department.dept_name = catalog.dept_name
ORDER BY catalog.prog_code, department.dept_id
ON CONFLICT (prog_code) DO UPDATE
SET prog_name = EXCLUDED.prog_name,
    dept_id = EXCLUDED.dept_id;

COMMIT;
