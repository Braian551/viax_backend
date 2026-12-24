CREATE TABLE IF NOT EXISTS apple_auth_credentials (
    user_id BIGINT PRIMARY KEY REFERENCES usuarios(id),
    encrypted_refresh_token TEXT NOT NULL,
    revoke_pending BOOLEAN NOT NULL DEFAULT FALSE,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_apple_auth_revoke_pending
    ON apple_auth_credentials (user_id) WHERE revoke_pending = TRUE;
