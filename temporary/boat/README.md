# Flujo temporal Lancha

Esta carpeta existe para dejar trazabilidad del experimento temporal `Lancha`.

No contiene endpoints nuevos ni cambia el backend activo. La app reutiliza las APIs existentes de:

- busqueda de lugares
- calculo de ruta
- preview/cotizacion de viaje
- consulta de vehiculos y empresas

La diferencia de Lancha es visual y de navegacion en Flutter: el preview dibuja una geometria fluvial temporal y bloquea el arrastre del panel.

## Remocion

Para remover esta prueba, borrar esta carpeta junto con `lib/src/features/user/presentation/temporary/boat/` y quitar los flags `temporaryBoatMode` del cliente Flutter.
