-- When each person was last active (not just their last sign-in), so the developer portal can show
-- who is online now and when everyone was last online. Updated at most once a minute per person.
ALTER TABLE users ADD COLUMN last_seen_at DATETIME NULL AFTER last_login_at;
ALTER TABLE users ADD KEY idx_users_last_seen (last_seen_at);
