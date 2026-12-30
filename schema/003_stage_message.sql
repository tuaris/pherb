-- Record which stage message a job waits for, so a lost stage can be told from a slow one
ALTER TABLE jobs
  ADD COLUMN stage_seq BIGINT UNSIGNED DEFAULT NULL AFTER current_stage,
  ADD COLUMN stage_at DATETIME DEFAULT NULL AFTER stage_seq,
  ADD COLUMN attempt INT UNSIGNED NOT NULL DEFAULT 0 AFTER stage_at;
