-- La foto durante la búsqueda se comparte únicamente con autorización expresa.
ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS compartir_foto_busqueda BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS foto_busqueda_autorizada_en TIMESTAMPTZ NULL;
