-- Try a failed stage again: how often the current stage has failed, when its next try is due,
-- and the last message whose failure was counted, so a repeated event does not count twice
ALTER TABLE jobs
  ADD COLUMN stage_tries INT UNSIGNED NOT NULL DEFAULT 0 AFTER stage_at,
  ADD COLUMN retry_at DATETIME DEFAULT NULL AFTER stage_tries,
  ADD COLUMN failed_seq BIGINT UNSIGNED DEFAULT NULL AFTER retry_at;
