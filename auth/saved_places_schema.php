<?php

function ensureSavedPlacesSchema(PDO $db): void
{
    static $schemaReady = false;
    if ($schemaReady) {
        return;
    }

    $stmt = $db->query(
        "SELECT column_name
           FROM information_schema.columns
          WHERE table_name = 'ubicaciones_usuario'
            AND column_name IN ('tipo_guardado', 'nombre_guardado')"
    );
    $columns = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

    if (!in_array('tipo_guardado', $columns, true)) {
        $db->exec("ALTER TABLE ubicaciones_usuario ADD COLUMN IF NOT EXISTS tipo_guardado VARCHAR(16) NULL");
    }

    if (!in_array('nombre_guardado', $columns, true)) {
        $db->exec("ALTER TABLE ubicaciones_usuario ADD COLUMN IF NOT EXISTS nombre_guardado VARCHAR(120) NULL");
    }

    $schemaReady = true;
}
