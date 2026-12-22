ALTER TABLE jobs ADD COLUMN poll_started_at DATETIME NULL, ADD INDEX idx_jobs_poll(state, poll_started_at);
