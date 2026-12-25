<?php

require_once __DIR__ . '/DriverDocumentFile.php';

/** Resuelve documentos desde el perfil y la relación vigente con la empresa. */
final class DriverDocumentAccess
{
    private const COLUMNS = [
        'licencia' => 'licencia_foto_url',
        'vehiculo' => 'foto_vehiculo',
        'soat' => 'soat_foto_url',
        'tecnomecanica' => 'tecnomecanica_foto_url',
        'tarjeta_propiedad' => 'tarjeta_propiedad_foto_url',
    ];

    public static function supports(string $kind): bool
    {
        return isset(self::COLUMNS[$kind]);
    }

    public static function resolve(PDO $db, int $companyId, int $driverId, string $kind): ?string
    {
        if ($companyId < 1 || $driverId < 1 || !self::supports($kind)) return null;
        $column = self::COLUMNS[$kind];
        $stmt = $db->prepare("SELECT dc.{$column} FROM usuarios u
            JOIN detalles_conductor dc ON dc.usuario_id = u.id
            WHERE u.id = :driver AND (
                (u.tipo_usuario = 'conductor' AND u.empresa_id = :linked_company)
                OR EXISTS (SELECT 1 FROM solicitudes_vinculacion_conductor sv
                    WHERE sv.conductor_id = u.id AND sv.empresa_id = :request_company
                      AND sv.estado = 'pendiente'
                      AND (u.empresa_id IS NULL OR u.empresa_id = sv.empresa_id))
            )");
        $stmt->execute(['driver' => $driverId, 'linked_company' => $companyId, 'request_company' => $companyId]);
        return DriverDocumentFile::storageKey($stmt->fetchColumn(), $driverId, $kind);
    }
}
