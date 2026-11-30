-- Apply before deploying code that expects users.user_id.
-- Historical Calendar events are intentionally not assigned by email.
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS user_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT (UUID());

ALTER TABLE users
    ADD UNIQUE INDEX IF NOT EXISTS user_id (user_id);
