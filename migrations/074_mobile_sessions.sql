-- Sesiones móviles persistentes. Los tokens de renovación se guardan como hashes.
ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS mobile_auth_revoked_at TIMESTAMPTZ;
CREATE TABLE IF NOT EXISTS mobile_auth_sessions (
    id BIGSERIAL PRIMARY KEY,
    user_id BIGINT NOT NULL REFERENCES usuarios(id),
    refresh_hash CHAR(64) NOT NULL UNIQUE,
    previous_refresh_hash CHAR(64) UNIQUE,
    previous_request_hash CHAR(64),
    previous_valid_until TIMESTAMPTZ,
    previous_response TEXT,
    device_uuid VARCHAR(100),
    auth_provider VARCHAR(20) NOT NULL,
    persistent BOOLEAN NOT NULL DEFAULT FALSE,
    expires_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    last_used_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    revoked_at TIMESTAMPTZ
);
CREATE INDEX IF NOT EXISTS idx_mobile_auth_sessions_user
    ON mobile_auth_sessions (user_id) WHERE revoked_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_mobile_auth_sessions_retry
    ON mobile_auth_sessions (previous_valid_until) WHERE previous_response IS NOT NULL;
