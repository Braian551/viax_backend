<?php

/// Estado compartido por la revisión de documentos y la disponibilidad.
final class DriverVerification
{
    private const REQUIRED = [
        'licencia_conduccion' => 'Número de licencia',
        'licencia_expedicion' => 'Fecha de expedición de licencia',
        'licencia_vencimiento' => 'Vencimiento de licencia',
        'licencia_categoria' => 'Categoría de licencia',
        'licencia_foto_url' => 'Archivo de licencia',
        'vehiculo_tipo' => 'Tipo de vehículo',
        'vehiculo_marca' => 'Marca del vehículo',
        'vehiculo_modelo' => 'Modelo del vehículo',
        'vehiculo_anio' => 'Año del vehículo',
        'vehiculo_color' => 'Color del vehículo',
        'vehiculo_placa' => 'Placa del vehículo',
        'foto_vehiculo' => 'Foto del vehículo',
        'soat_numero' => 'Número de SOAT',
        'soat_vencimiento' => 'Vencimiento de SOAT',
        'soat_foto_url' => 'Archivo de SOAT',
        'tecnomecanica_numero' => 'Número de tecnomecánica',
        'tecnomecanica_vencimiento' => 'Vencimiento de tecnomecánica',
        'tecnomecanica_foto_url' => 'Archivo de tecnomecánica',
        'tarjeta_propiedad_numero' => 'Número de tarjeta de propiedad',
        'tarjeta_propiedad_foto_url' => 'Archivo de tarjeta de propiedad',
    ];

    private const EXPIRY = [
        'licencia_vencimiento' => 'Licencia de conducción',
        'soat_vencimiento' => 'SOAT',
        'tecnomecanica_vencimiento' => 'Tecnomecánica',
    ];

    public static function requiredFields(): array
    {
        return self::REQUIRED;
    }

    public static function load(PDO $db, int $id, bool $lock = false): ?array
    {
        $sql = 'SELECT * FROM detalles_conductor WHERE usuario_id = :id';
        $stmt = $db->prepare($sql . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function evaluate(?array $row, ?string $today = null): array
    {
        $row ??= [];
        $today ??= date('Y-m-d');
        $missing = [];
        $expired = [];
        foreach (self::REQUIRED as $field => $label) {
            $value = $row[$field] ?? null;
            if ($value === null || trim((string)$value) === '' || $value === false) {
                $missing[] = $label;
            }
        }
        foreach (self::EXPIRY as $field => $label) {
            $value = trim((string)($row[$field] ?? ''));
            if ($value === '') continue;
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (!$date || $date->format('Y-m-d') !== $value) {
                if (!in_array(self::REQUIRED[$field], $missing, true)) {
                    $missing[] = self::REQUIRED[$field];
                }
            } elseif ($value < $today) {
                $expired[] = $label;
            }
        }

        $verification = strtolower(trim((string)($row['estado_verificacion'] ?? '')));
        $approval = strtolower(trim((string)($row['estado_aprobacion'] ?? '')));
        $flag = (int)($row['aprobado'] ?? 0) === 1;
        $complete = !$missing && !$expired;
        $approved = $flag && $verification === 'aprobado' && $approval === 'aprobado';
        if (!$complete) {
            $state = 'incompleto';
        } elseif ($verification === 'rechazado' || $approval === 'rechazado') {
            $state = 'rechazado';
        } elseif ($approved) {
            $state = 'aprobado';
        } elseif ($flag || $verification === 'en_revision' || $verification === 'aprobado' || $approval === 'aprobado') {
            $state = 'en_revision';
        } else {
            $state = 'pendiente';
        }

        return [
            'estado_operativo' => $state,
            'puede_operar' => $state === 'aprobado',
            'perfil_completo' => $complete,
            'documentos_pendientes' => $missing,
            'documentos_vencidos' => $expired,
        ];
    }

    public static function requireComplete(PDO $db, int $id): void
    {
        $result = self::evaluate(self::load($db, $id, true));
        if (!$result['perfil_completo']) {
            $details = array_merge($result['documentos_pendientes'], $result['documentos_vencidos']);
            throw new DomainException('Completa o actualiza estos datos antes de aprobar: ' . implode(', ', $details) . '.');
        }
    }

    /// Expresión equivalente para listados y búsquedas en PostgreSQL.
    public static function sqlState(string $alias = 'dc'): string
    {
        if (!preg_match('/^[a-z][a-z0-9_]*$/i', $alias)) {
            throw new InvalidArgumentException('Alias inválido');
        }
        $conditions = [];
        foreach (array_keys(self::REQUIRED) as $field) {
            $conditions[] = "COALESCE(BTRIM(CAST($alias.$field AS TEXT)), '') <> ''";
        }
        foreach (array_keys(self::EXPIRY) as $field) {
            $conditions[] = "CAST($alias.$field AS TEXT) ~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}$'";
            $conditions[] = "CAST($alias.$field AS TEXT) >= CAST(CURRENT_DATE AS TEXT)";
        }
        $complete = implode(' AND ', $conditions);
        $verification = "LOWER(BTRIM(COALESCE($alias.estado_verificacion, '')))";
        $approval = "LOWER(BTRIM(COALESCE($alias.estado_aprobacion, '')))";
        $flag = "COALESCE($alias.aprobado, 0) = 1";
        return "(CASE WHEN NOT ($complete) THEN 'incompleto'
            WHEN $verification = 'rechazado' OR $approval = 'rechazado' THEN 'rechazado'
            WHEN $flag AND $verification = 'aprobado' AND $approval = 'aprobado' THEN 'aprobado'
            WHEN $flag OR $verification IN ('en_revision', 'aprobado') OR $approval = 'aprobado' THEN 'en_revision'
            ELSE 'pendiente' END)";
    }

    public static function sqlEligible(string $alias = 'dc'): string
    {
        return self::sqlState($alias) . " = 'aprobado'";
    }
}
