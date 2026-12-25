-- Ejecutar después de 073 y 074. No modifica las relaciones de los usuarios.
ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS password_enabled BOOLEAN;
-- Si el operador fija un límite, detiene la migración ante cambios en el número autorizado.
DO $$
DECLARE
    expected TEXT := current_setting('viax.expected_password_backfill_count', true);
BEGIN
    IF expected IS NOT NULL AND expected <> '' AND
       (SELECT count(*) FROM usuarios WHERE password_enabled IS NULL) <> expected::bigint THEN
        RAISE EXCEPTION 'El número de cuentas por inicializar cambió. Revisa el alcance autorizado.';
    END IF;
END $$;
UPDATE usuarios SET password_enabled = (COALESCE(auth_provider, 'email') = 'email')
WHERE password_enabled IS NULL;
ALTER TABLE usuarios ALTER COLUMN password_enabled SET DEFAULT TRUE;
ALTER TABLE usuarios ALTER COLUMN password_enabled SET NOT NULL;
-- Reutiliza las restricciones únicas existentes en instalaciones que ya las tienen.
DO $$
DECLARE
    provider_column TEXT;
    provider_index TEXT;
    column_number SMALLINT;
BEGIN
    FOREACH provider_column IN ARRAY ARRAY['google_id', 'apple_id'] LOOP
        provider_index := CASE provider_column WHEN 'google_id' THEN 'uq_usuarios_google_identity'
            ELSE 'uq_usuarios_apple_identity' END;
        SELECT attnum INTO column_number FROM pg_attribute
            WHERE attrelid = 'usuarios'::regclass AND attname = provider_column AND NOT attisdropped;
        IF column_number IS NULL THEN RAISE EXCEPTION 'Falta columna de identidad requerida'; END IF;
        IF NOT EXISTS (SELECT 1 FROM pg_index WHERE indrelid = 'usuarios'::regclass
            AND indisunique AND indnkeyatts = 1 AND indkey[0] = column_number AND indpred IS NULL)
            AND to_regclass(provider_index) IS NULL THEN
            EXECUTE format('CREATE UNIQUE INDEX %I ON usuarios (%I) WHERE %I IS NOT NULL',
                provider_index, provider_column, provider_column);
        END IF;
    END LOOP;
END $$;
-- Si hay correos duplicados, la migración se detiene para revisión manual.
CREATE UNIQUE INDEX IF NOT EXISTS uq_usuarios_email_normalized ON usuarios (lower(email)) WHERE email IS NOT NULL;
CREATE TABLE IF NOT EXISTS account_link_challenges (
    token_hash CHAR(64) PRIMARY KEY,
    user_id BIGINT NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    purpose VARCHAR(12) NOT NULL CHECK (purpose IN ('login', 'manage', 'email_login')),
    provider VARCHAR(12) CHECK (provider IN ('google', 'apple')),
    subject VARCHAR(255),
    encrypted_refresh TEXT,
    provider_issued_at BIGINT,
    nonce CHAR(64),
    nonce_purpose VARCHAR(12),
    verified_at TIMESTAMPTZ,
    verified_method VARCHAR(12),
    email_code_hash TEXT,
    email_code_sent_at TIMESTAMPTZ,
    email_verified_at TIMESTAMPTZ,
    email_attempts INTEGER NOT NULL DEFAULT 0,
    attempts INTEGER NOT NULL DEFAULT 0,
    expires_at TIMESTAMPTZ NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_account_link_expiry ON account_link_challenges (expires_at);
CREATE TABLE IF NOT EXISTS account_auth_audit (
    id BIGSERIAL PRIMARY KEY,
    user_id BIGINT NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    action VARCHAR(24) NOT NULL,
    provider VARCHAR(12) NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS idx_account_auth_audit_user ON account_auth_audit (user_id, created_at);
-- Desafíos de recuperación con un permiso separado tras verificar el código.
CREATE TABLE IF NOT EXISTS account_password_resets (
    token_hash CHAR(64) PRIMARY KEY,
    user_id BIGINT NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    code_hash TEXT,
    purpose VARCHAR(8) NOT NULL DEFAULT 'reset' CHECK (purpose IN ('reset', 'link')),
    grant_hash CHAR(64) UNIQUE,
    attempts INTEGER NOT NULL DEFAULT 0,
    expires_at TIMESTAMPTZ NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_account_password_resets_expiry ON account_password_resets (expires_at);
