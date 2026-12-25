<?php

/** Serializa los reportes de un conductor dentro de la transacción de envío. */
final class CommissionReportAccess
{
    public static function lockAndHasPending(PDO $db, int $driverId): bool
    {
        if (!$db->inTransaction() || $driverId < 1) {
            throw new LogicException('Se requiere una transacción y un conductor válido.');
        }
        $lock = $db->prepare('SELECT id FROM usuarios WHERE id = ? FOR UPDATE');
        $lock->execute([$driverId]);
        if ($lock->fetchColumn() === false) {
            throw new InvalidArgumentException('Conductor no encontrado.');
        }
        $pending = $db->prepare("SELECT id FROM pagos_comision_reportes
            WHERE conductor_id = ? AND estado IN ('pendiente_revision', 'comprobante_aprobado') LIMIT 1");
        $pending->execute([$driverId]);
        return $pending->fetchColumn() !== false;
    }
}
