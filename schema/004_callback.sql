-- Record when a job's callback is due, so it is sent again after a failure or a restart
ALTER TABLE jobs
  ADD COLUMN callback_at DATETIME DEFAULT NULL AFTER callback_url,
  ADD COLUMN callback_tries INT UNSIGNED NOT NULL DEFAULT 0 AFTER callback_at,
  ADD KEY callback_at (callback_at);
