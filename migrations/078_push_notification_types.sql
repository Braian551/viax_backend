-- Tipos para ofertas de viaje y solicitudes de revisión administrativa.
INSERT INTO tipos_notificacion (codigo, nombre, descripcion, icono, color)
VALUES
    ('trip_request', 'Solicitud de viaje', 'Nueva oferta para un conductor', 'local_taxi', '#2196F3'),
    ('driver_verification_submitted', 'Perfil para verificar', 'Un conductor envió su perfil a revisión', 'description', '#FF9800')
ON CONFLICT (codigo) DO NOTHING;
