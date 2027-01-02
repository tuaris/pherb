-- Pipelines: jobs name theirs, and the state of every stage and the files they wrote are recorded.
-- The job's columns stage_seq, stage_at, stage_tries and failed_seq are no longer used. They stay
-- for version 0.8. current_stage and retry_at follow from job_stages.
ALTER TABLE jobs
  ADD COLUMN IF NOT EXISTS pipeline VARCHAR(32) NOT NULL DEFAULT 'transcribe' AFTER id,
  ADD COLUMN IF NOT EXISTS inputs JSON DEFAULT NULL AFTER audio_path,
  MODIFY COLUMN status ENUM('queued','processing','completed','failed','cancelled') DEFAULT 'queued';
-- These tables are new, so leftovers can only come from an interrupted run of this file. Taking
-- job_id from the table jobs gives it the same collation, which a foreign key needs.
DROP TABLE IF EXISTS job_stages, artifacts;
CREATE TABLE job_stages ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 SELECT id AS job_id FROM jobs LIMIT 0;
ALTER TABLE job_stages
  ADD COLUMN stage VARCHAR(32) NOT NULL,
  ADD COLUMN position SMALLINT UNSIGNED NOT NULL,
  ADD COLUMN uses VARCHAR(32) NOT NULL,
  ADD COLUMN state ENUM('pending','ready','sent','retrying','completed','skipped','failed','stopping','cancelled') NOT NULL,
  ADD COLUMN attempt INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN tries INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN seq BIGINT UNSIGNED DEFAULT NULL,
  ADD COLUMN ended_seq BIGINT UNSIGNED DEFAULT NULL,
  ADD COLUMN since DATETIME DEFAULT NULL,
  ADD COLUMN retry_at DATETIME DEFAULT NULL,
  ADD COLUMN progress TINYINT UNSIGNED DEFAULT NULL,
  ADD COLUMN error TEXT DEFAULT NULL,
  ADD PRIMARY KEY (job_id, stage),
  ADD KEY state (state),
  ADD FOREIGN KEY (job_id) REFERENCES jobs (id) ON DELETE CASCADE;
CREATE TABLE artifacts ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 SELECT id AS job_id FROM jobs LIMIT 0;
ALTER TABLE artifacts
  ADD COLUMN stage VARCHAR(32) NOT NULL,
  ADD COLUMN name VARCHAR(32) NOT NULL,
  ADD COLUMN path VARCHAR(512) NOT NULL,
  ADD COLUMN type VARCHAR(64) NOT NULL,
  ADD COLUMN size BIGINT UNSIGNED DEFAULT NULL,
  ADD COLUMN is_result BOOLEAN NOT NULL DEFAULT FALSE,
  ADD COLUMN created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  ADD PRIMARY KEY (job_id, stage, name),
  ADD FOREIGN KEY (job_id) REFERENCES jobs (id) ON DELETE CASCADE;
INSERT INTO artifacts (job_id, stage, name, path, type, is_result, created_at)
  SELECT id, 'finalize', 'result', result_path,
    CASE SUBSTRING_INDEX(result_path, '.', -1) WHEN 'srt' THEN 'application/x-subrip' WHEN 'vtt' THEN 'text/vtt' ELSE 'application/json' END,
    TRUE, completed_at
  FROM jobs WHERE status = 'completed' AND result_path IS NOT NULL;
