-- @allow-data-migration
-- Normaliza teléfonos históricos de Colombia agregando +57 cuando no tienen prefijo internacional.

-- Evita choques con el índice único dejando un solo candidato por teléfono normalizado.
WITH usuarios_normalizados AS (
  SELECT
    ctid AS row_ref,
    CASE
      WHEN regexp_replace(telefono, '\D', '', 'g') LIKE '57%' THEN '+' || regexp_replace(telefono, '\D', '', 'g')
      ELSE '+57' || regexp_replace(telefono, '\D', '', 'g')
    END AS telefono_normalizado,
    row_number() OVER (
      PARTITION BY CASE
        WHEN regexp_replace(telefono, '\D', '', 'g') LIKE '57%' THEN '+' || regexp_replace(telefono, '\D', '', 'g')
        ELSE '+57' || regexp_replace(telefono, '\D', '', 'g')
      END
      ORDER BY ctid
    ) AS coincidencia_orden
  FROM usuarios
  WHERE telefono IS NOT NULL
    AND btrim(telefono) <> ''
    AND btrim(telefono) NOT LIKE '+%'
    AND length(regexp_replace(telefono, '\D', '', 'g')) >= 7
)
UPDATE usuarios AS usuarios_actualizados
SET telefono = candidatos.telefono_normalizado
FROM (
  SELECT
    usuarios_normalizados.row_ref,
    usuarios_normalizados.telefono_normalizado
  FROM usuarios_normalizados
  WHERE usuarios_normalizados.coincidencia_orden = 1
    AND NOT EXISTS (
      SELECT 1
      FROM usuarios AS usuarios_existentes
      WHERE usuarios_existentes.telefono = usuarios_normalizados.telefono_normalizado
      AND usuarios_existentes.ctid <> usuarios_normalizados.row_ref
    )
) AS candidatos
WHERE usuarios_actualizados.ctid = candidatos.row_ref;

UPDATE empresas_transporte
SET telefono = CASE
    WHEN regexp_replace(telefono, '\D', '', 'g') LIKE '57%' THEN '+' || regexp_replace(telefono, '\D', '', 'g')
    ELSE '+57' || regexp_replace(telefono, '\D', '', 'g')
END
WHERE telefono IS NOT NULL
  AND btrim(telefono) <> ''
  AND btrim(telefono) NOT LIKE '+%'
  AND length(regexp_replace(telefono, '\D', '', 'g')) >= 7;

UPDATE empresas_transporte
SET telefono_secundario = CASE
    WHEN regexp_replace(telefono_secundario, '\D', '', 'g') LIKE '57%' THEN '+' || regexp_replace(telefono_secundario, '\D', '', 'g')
    ELSE '+57' || regexp_replace(telefono_secundario, '\D', '', 'g')
END
WHERE telefono_secundario IS NOT NULL
  AND btrim(telefono_secundario) <> ''
  AND btrim(telefono_secundario) NOT LIKE '+%'
  AND length(regexp_replace(telefono_secundario, '\D', '', 'g')) >= 7;

UPDATE empresas_transporte
SET representante_telefono = CASE
    WHEN regexp_replace(representante_telefono, '\D', '', 'g') LIKE '57%' THEN '+' || regexp_replace(representante_telefono, '\D', '', 'g')
    ELSE '+57' || regexp_replace(representante_telefono, '\D', '', 'g')
END
WHERE representante_telefono IS NOT NULL
  AND btrim(representante_telefono) <> ''
  AND btrim(representante_telefono) NOT LIKE '+%'
  AND length(regexp_replace(representante_telefono, '\D', '', 'g')) >= 7;
