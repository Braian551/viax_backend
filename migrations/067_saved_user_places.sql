-- 067_saved_user_places.sql
-- Soporta casa, trabajo y favoritos reutilizando ubicaciones_usuario.

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM information_schema.columns
        WHERE table_name = 'ubicaciones_usuario'
          AND column_name = 'tipo_guardado'
    ) THEN
        ALTER TABLE ubicaciones_usuario
            ADD COLUMN tipo_guardado VARCHAR(16) NULL;
    END IF;
END $$;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM information_schema.columns
        WHERE table_name = 'ubicaciones_usuario'
          AND column_name = 'nombre_guardado'
    ) THEN
        ALTER TABLE ubicaciones_usuario
            ADD COLUMN nombre_guardado VARCHAR(120) NULL;
    END IF;
END $$;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'chk_ubicaciones_usuario_tipo_guardado'
    ) THEN
        ALTER TABLE ubicaciones_usuario
            ADD CONSTRAINT chk_ubicaciones_usuario_tipo_guardado
            CHECK (
                tipo_guardado IS NULL
                OR tipo_guardado IN ('home', 'work', 'favorite')
            )
            NOT VALID;
    END IF;
END $$;

CREATE INDEX IF NOT EXISTS idx_ubicaciones_usuario_usuario_tipo_guardado
    ON ubicaciones_usuario (usuario_id, tipo_guardado);

CREATE UNIQUE INDEX IF NOT EXISTS uq_ubicaciones_usuario_home
    ON ubicaciones_usuario (usuario_id)
    WHERE tipo_guardado = 'home';

CREATE UNIQUE INDEX IF NOT EXISTS uq_ubicaciones_usuario_work
    ON ubicaciones_usuario (usuario_id)
    WHERE tipo_guardado = 'work';

CREATE INDEX IF NOT EXISTS idx_ubicaciones_usuario_favorites_nombre
    ON ubicaciones_usuario (usuario_id, nombre_guardado)
    WHERE tipo_guardado = 'favorite';