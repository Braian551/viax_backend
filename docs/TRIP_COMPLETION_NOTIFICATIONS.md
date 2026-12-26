# Avisos de cierre de viaje

Al confirmar el estado completado, los endpoints de seguimiento y de cambio de estado coordinan un aviso para el cliente y otro para el conductor. Cada aviso referencia el identificador de la solicitud y permite abrir el historial correspondiente.

El resumen por correo respeta las preferencias de correo y viajes. El servicio registra la aceptación del correo para evitar repetirlo en reintentos. Cuando está habilitada la cola de correo, el envío se procesa mediante la infraestructura existente. La entrega depende del proveedor y de la configuración de notificaciones.

Los historiales admiten un filtro opcional por solicitud. Ambos historiales validan la sesión y limitan las consultas al participante autenticado. La ruta pública del historial del cliente está registrada en el proxy.
