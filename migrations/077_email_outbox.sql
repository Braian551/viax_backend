CREATE TABLE IF NOT EXISTS email_outbox (
    id UUID PRIMARY KEY,
    payload TEXT NULL,
    status VARCHAR(16) NOT NULL CHECK (status IN ('pending', 'processing', 'sent', 'failed')),
    attempts INTEGER NOT NULL DEFAULT 0,
    available_at TIMESTAMP NOT NULL DEFAULT NOW(),
    locked_until TIMESTAMP NULL,
    created_at TIMESTAMP NOT NULL DEFAULT NOW(),
    completed_at TIMESTAMP NULL
);
CREATE INDEX IF NOT EXISTS email_outbox_available_idx ON email_outbox (status, available_at);
