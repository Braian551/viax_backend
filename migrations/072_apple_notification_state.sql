-- Estado y recibos seudonimizados de notificaciones firmadas de Apple.
-- Recuperación de código: conservar estas tablas al volver al release anterior.
CREATE TABLE IF NOT EXISTS apple_notification_state (
    subject_hash CHAR(64) PRIMARY KEY,
    email_hash CHAR(64),
    email_enabled SMALLINT CHECK (email_enabled IN (0, 1)),
    email_event_time BIGINT NOT NULL DEFAULT 0,
    consent_state VARCHAR(16) NOT NULL DEFAULT 'unknown'
        CHECK (consent_state IN ('unknown', 'revoked', 'deleted')),
    consent_event_time BIGINT NOT NULL DEFAULT 0,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_apple_notification_email_hash
    ON apple_notification_state (email_hash) WHERE email_hash IS NOT NULL;

CREATE TABLE IF NOT EXISTS apple_notification_receipts (
    jti_hash CHAR(64) PRIMARY KEY,
    subject_hash CHAR(64) NOT NULL REFERENCES apple_notification_state(subject_hash),
    payload_hash CHAR(64) NOT NULL,
    event_type VARCHAR(24) NOT NULL CHECK (event_type IN
        ('email-enabled', 'email-disabled', 'consent-revoked', 'account-deleted')),
    event_time BIGINT NOT NULL,
    outcome VARCHAR(16) NOT NULL CHECK (outcome IN ('applied', 'stale')),
    received_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
