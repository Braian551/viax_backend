CREATE TABLE IF NOT EXISTS email_rate_limits (
    scope_type VARCHAR(16) NOT NULL,
    scope_hash VARCHAR(64) NOT NULL,
    action VARCHAR(64) NOT NULL,
    window_start TIMESTAMP NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMP NOT NULL DEFAULT NOW(),
    PRIMARY KEY (scope_type, scope_hash, action, window_start)
);

CREATE TABLE IF NOT EXISTS email_ip_blocks (
    ip_hash VARCHAR(64) PRIMARY KEY,
    blocked_until TIMESTAMP NOT NULL,
    reason VARCHAR(128) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMP NOT NULL DEFAULT NOW()
);
