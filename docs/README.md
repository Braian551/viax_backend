# Backend Viax - Arquitectura de Microservicios

## 📋 Descripción

Backend de Viax organizado en **microservicios modulares** para facilitar el escalamiento, mantenimiento y desarrollo paralelo.

---

## 🏗️ Estructura de Microservicios

```
backend/
├── auth/                          ✅ Microservicio de Autenticación y Usuarios
│   ├── check_user.php            → Verificar si usuario existe
│   ├── email_service.php         → Envío de correos (verificación)
│   ├── login.php                 → Iniciar sesión
│   ├── profile.php               → Obtener perfil de usuario
│   ├── profile_update.php        → Actualizar perfil/ubicación
│   ├── register.php              → Registrar nuevo usuario
│   ├── verify_code.php           → Verificar código de email
│   └── README_USER_MICROSERVICE.md
│
├── conductor/                     ✅ Microservicio de Conductores
│   ├── actualizar_disponibilidad.php  → Cambiar disponibilidad
│   ├── actualizar_ubicacion.php       → Actualizar GPS
│   ├── get_estadisticas.php           → Estadísticas del conductor
│   ├── get_ganancias.php              → Ganancias por periodo
│   ├── get_historial.php              → Historial de viajes
│   ├── get_info.php                   → Info completa del conductor
│   ├── get_profile.php                → Perfil de conductor
│   ├── get_viajes_activos.php         → Viajes en curso
│   ├── submit_verification.php        → Enviar para verificación
│   ├── update_license.php             → Actualizar licencia
│   ├── update_profile.php             → Actualizar perfil
│   ├── update_vehicle.php             → Actualizar vehículo
│   └── README_CONDUCTOR_MICROSERVICE.md
│
├── admin/                         ✅ Microservicio de Administración
│   ├── app_config.php            → Configuración de la app
│   ├── audit_logs.php            → Logs de auditoría
│   ├── dashboard_stats.php       → Estadísticas del dashboard
│   ├── user_management.php       → Gestión de usuarios
│   └── DEBUG_ADMIN.md
│
├── config/                        🔧 Configuración Compartida
│   ├── config.php                → Configuración general
│   └── database.php              → Conexión a base de datos
│
└── migrations/                    📦 Migraciones de Base de Datos
    ├── 001_create_admin_tables.sql
    ├── 002_conductor_fields.sql
    ├── 003_fix_usuarios_columns.sql
    └── README.md
```

---

## 🎯 Microservicios

### 1. Auth Service (`/auth`)

**Responsabilidad**: Autenticación, registro y gestión de usuarios.

**Endpoints principales**:
- `POST /auth/register.php` - Registrar usuario
- `POST /auth/login.php` - Iniciar sesión
- `GET /auth/profile.php` - Obtener perfil
- `POST /auth/profile_update.php` - Actualizar perfil/ubicación
- `POST /auth/check_user.php` - Verificar existencia
- `POST /auth/email_service.php` - Enviar código por email con Brevo; publicado como `/api/auth/email_service.php` en el mapa público
- `POST /auth/verify_code.php` - Verificar código de email

**Base de datos**: Tabla `usuarios`, `direcciones_usuarios`

📚 [Documentación completa](./auth/README_USER_MICROSERVICE.md)

---

### 2. Conductor Service (`/conductor`)

**Responsabilidad**: Gestión de conductores, vehículos y viajes.

**Endpoints principales**:
- `GET /conductor/get_profile.php` - Perfil completo
- `POST /conductor/update_profile.php` - Actualizar perfil
- `POST /conductor/update_license.php` - Actualizar licencia
- `POST /conductor/update_vehicle.php` - Actualizar vehículo
- `GET /conductor/get_historial.php` - Historial de viajes
- `GET /conductor/get_ganancias.php` - Ganancias
- `POST /conductor/actualizar_disponibilidad.php` - Estado disponible/ocupado
- `POST /conductor/actualizar_ubicacion.php` - Ubicación GPS

**Base de datos**: Tablas `conductores`, `vehiculos`, `licencias`, `viajes`

📚 [Documentación completa](./conductor/README_CONDUCTOR_MICROSERVICE.md)

---

### 3. Admin Service (`/admin`)

**Responsabilidad**: Panel administrativo y gestión del sistema.

**Endpoints principales**:
- `GET /admin/dashboard_stats.php` - Estadísticas generales
- `GET /admin/user_management.php` - Gestión de usuarios
- `GET /admin/audit_logs.php` - Logs de auditoría
- `GET /admin/app_config.php` - Configuración de la app

**Base de datos**: Tablas `admins`, `audit_logs`, `app_config`

📚 [Documentación de debug](./admin/DEBUG_ADMIN.md)

---

## 🚀 Cómo Usar

### Desarrollo Local

**Base URL**: `http://10.0.2.2/viax/backend` (Android Emulator)  
**Base URL**: `http://localhost/viax/backend` (Navegador/Postman)
**Base URL**: `http://192.168.18.68/viax/backend` (Dispositivo Físico)

#### Ejemplos de uso:

```bash
# Login
curl -X POST http://localhost/viax/backend/auth/login.php \
  -H "Content-Type: application/json" \
  -d '{"email":"test@test.com","password":"123456"}'

# Perfil de conductor
curl http://localhost/viax/backend/conductor/get_profile.php?conductor_id=1

# Stats de admin
curl http://localhost/viax/backend/admin/dashboard_stats.php?admin_id=1
```

---

## 🔧 Configuración

### Base de Datos

Configurar en `config/database.php`:

```php
define('DB_HOST', 'localhost');
define('DB_NAME', 'viax');
define('DB_USER', 'viax_user');
define('DB_PASS', 'password');
```

---

## 📊 Respuestas Estándar

### Éxito

```json
{
  "success": true,
  "message": "Operación exitosa",
  "data": { ... }
}
```

### Error

```json
{
  "success": false,
  "message": "Descripción del error",
  "error": "Detalles técnicos"
}
```

---

## 📞 Soporte

- **Documentación completa**: `/docs/`
- **Equipo**: Viax Development Team

---

**Última actualización**: Enero 2026
**Versión**: 1.0.1
**Estado**: ✅ Microservicios organizados y documentados
