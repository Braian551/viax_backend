<?php

/**
 * Calcula la deuda que comparten el conductor y la empresa.
 */
final class CommissionDebt
{
    public static function amountExpression(): string
    {
        return "ROUND(CAST((CASE
            WHEN vrt.comision_plataforma_valor > 0 THEN vrt.comision_plataforma_valor
            WHEN vrt.comision_plataforma_porcentaje > 0 THEN
                COALESCE(NULLIF(vrt.precio_final_aplicado, 0), NULLIF(s.precio_final, 0), s.precio_estimado, 0)
                * (vrt.comision_plataforma_porcentaje / 100.0)
            ELSE 0 END) AS NUMERIC), 2)";
    }

    public static function summary(PDO $db, int $conductorId): array
    {
        static $hasCompletedAt = null;
        if ($hasCompletedAt === null) {
            $hasCompletedAt = (bool)$db->query("SELECT 1 FROM information_schema.columns
                WHERE table_schema = 'public' AND table_name = 'solicitudes_servicio'
                  AND column_name = 'completed_at' LIMIT 1")->fetchColumn();
        }
        $date = $hasCompletedAt
            ? "COALESCE(s.completed_at, s.completado_en, s.solicitado_en, s.fecha_creacion, '1970-01-01')"
            : "COALESCE(s.completado_en, s.solicitado_en, s.fecha_creacion, '1970-01-01')";

        // Ordenar cargos y pagos permite conservar abonos parciales sin aplicar
        // un sobrepago antiguo a viajes posteriores.
        $commission = self::amountExpression();
        $sql = "WITH eventos AS (
            SELECT $date AS fecha, 0 AS tipo, s.id AS referencia,
                $commission AS monto
            FROM solicitudes_servicio s
            INNER JOIN asignaciones_conductor ac ON s.id = ac.solicitud_id
            LEFT JOIN viaje_resumen_tracking vrt ON s.id = vrt.solicitud_id
            WHERE ac.conductor_id = :conductor_viajes
              AND LOWER(COALESCE(s.estado, '')) IN ('completada', 'completado', 'entregado', 'finalizada', 'finalizado')
            UNION ALL
            SELECT COALESCE(fecha_pago, '1970-01-01'), 1, id, -monto
            FROM pagos_comision WHERE conductor_id = :conductor_pagos
        ), acumulados AS (
            SELECT *, ROW_NUMBER() OVER (ORDER BY fecha, tipo, referencia) AS posicion,
                SUM(monto) OVER (ORDER BY fecha, tipo, referencia ROWS UNBOUNDED PRECEDING) AS bruto
            FROM eventos
        ), saldos AS (
            SELECT *, bruto - LEAST(0, MIN(bruto) OVER (
                ORDER BY fecha, tipo, referencia ROWS UNBOUNDED PRECEDING
            )) AS saldo
            FROM acumulados
        ), corte AS (
            SELECT COALESCE(MAX(posicion), 0) AS ultimo
            FROM saldos WHERE tipo = 1 AND saldo <= 0
        )
        SELECT
            COALESCE(SUM(CASE WHEN tipo = 0 AND posicion > ultimo THEN monto ELSE 0 END), 0) AS total_comision,
            COALESCE(SUM(CASE WHEN tipo = 1 AND posicion > ultimo THEN -monto ELSE 0 END), 0) AS total_pagado
        FROM saldos CROSS JOIN corte";

        $stmt = $db->prepare($sql);
        $stmt->execute([':conductor_viajes' => $conductorId, ':conductor_pagos' => $conductorId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $commission = (float)($result['total_comision'] ?? 0);
        $paid = (float)($result['total_pagado'] ?? 0);

        return [
            'total_comision' => $commission,
            'total_pagado' => $paid,
            'deuda_actual' => max(0, round($commission - $paid, 2)),
        ];
    }
}
