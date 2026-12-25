<?php

require_once __DIR__ . '/SessionAccess.php';

final class ConductorWriteAccess
{
    public static function requireOwner(PDO $db, mixed $requestedId): int
    {
        $user = SessionAccess::requireUser($db);
        $id = (int)$user['id'];
        // Durante el registro del vehículo el usuario todavía puede ser cliente.
        if (!in_array($user['tipo_usuario'], ['cliente', 'conductor'], true)
            || filter_var($requestedId, FILTER_VALIDATE_INT) !== $id) {
            sendJsonResponse(false, 'Acceso denegado.', [], 403, 'FORBIDDEN');
        }
        return $id;
    }

    // Requiere una transacción abierta. Los nombres provienen del código, nunca de la solicitud.
    public static function resetApprovalIfChanged(PDO $db, int $id, array $fields): bool
    {
        $allowed = [
            'licencia_conduccion', 'licencia_expedicion', 'licencia_vencimiento', 'licencia_categoria',
            'vehiculo_tipo', 'vehiculo_marca', 'vehiculo_modelo', 'vehiculo_anio',
            'vehiculo_color', 'vehiculo_placa', 'soat_numero', 'soat_vencimiento',
            'tecnomecanica_numero', 'tecnomecanica_vencimiento', 'tarjeta_propiedad_numero',
            'aseguradora', 'numero_poliza_seguro', 'vencimiento_seguro',
        ];
        if (!$db->inTransaction() || !$fields || array_diff(array_keys($fields), $allowed)) {
            throw new LogicException('Campos de verificación inválidos.');
        }
        $comparisons = array_map(fn ($column) => "$column IS DISTINCT FROM ?", array_keys($fields));
        $stmt = $db->prepare(
            'SELECT CASE WHEN (' . implode(' OR ', $comparisons) . ') THEN 1 ELSE 0 END
             FROM detalles_conductor WHERE usuario_id = ? FOR UPDATE'
        );
        $stmt->execute([...array_values($fields), $id]);
        if ((int)$stmt->fetchColumn() === 1) {
            self::resetApproval($db, $id);
            return true;
        }
        return false;
    }

    public static function resetApproval(PDO $db, int $id): void
    {
        if (!$db->inTransaction()) {
            throw new LogicException('Se requiere una transacción.');
        }
        $stmt = $db->prepare(
            "UPDATE detalles_conductor SET estado_verificacion = 'pendiente',
             estado_aprobacion = 'pendiente', aprobado = 0, disponible = 0, razon_rechazo = NULL
             WHERE usuario_id = ?"
        );
        $stmt->execute([$id]);
    }
}
