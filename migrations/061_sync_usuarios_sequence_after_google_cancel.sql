-- Re-sincroniza la secuencia de usuarios tras rechazos del alta efímera con Google.

DO $$
DECLARE
    seq_name text;
    next_value bigint;
BEGIN
    seq_name := pg_get_serial_sequence('public.usuarios', 'id');

    IF seq_name IS NULL THEN
        CREATE SEQUENCE IF NOT EXISTS public.usuarios_id_seq;

        ALTER TABLE public.usuarios
            ALTER COLUMN id SET DEFAULT nextval('public.usuarios_id_seq');

        ALTER SEQUENCE public.usuarios_id_seq OWNED BY public.usuarios.id;
        seq_name := 'public.usuarios_id_seq';
    END IF;

    SELECT COALESCE(MAX(id), 0) + 1
    INTO next_value
    FROM public.usuarios;

    PERFORM setval(seq_name::regclass, next_value, false);
END $$;