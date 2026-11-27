-- Allow one research output to include multiple associated files.
CREATE TABLE IF NOT EXISTS research_work_file (
  research_id INT NOT NULL REFERENCES research_work(research_id) ON DELETE CASCADE,
  file_id     INT NOT NULL UNIQUE REFERENCES file(file_id) ON DELETE CASCADE,
  file_order  SMALLINT NOT NULL DEFAULT 1,
  PRIMARY KEY (research_id, file_id)
);

-- Existing primary manuscripts become the first attachment.
INSERT INTO research_work_file (research_id, file_id, file_order)
SELECT research_id, file_id, 1
FROM research_work
WHERE file_id IS NOT NULL
ON CONFLICT DO NOTHING;
