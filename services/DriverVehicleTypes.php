<?php

/** Tipos equivalentes usados al seleccionar y consultar ofertas. */
final class DriverVehicleTypes
{
    public static function aliases(?string $type): array
    {
        $type = strtolower(trim((string)$type));
        if ($type === '') return ['moto', 'moto_standard'];
        foreach ([
            ['moto', 'moto_standard'],
            ['mototaxi', 'moto_taxi', 'moto taxi', 'motocarro'],
            ['auto', 'carro', 'automovil', 'carro_carga', 'sedan'],
            ['taxi'],
        ] as $aliases) {
            if (in_array($type, $aliases, true)) return $aliases;
        }
        return [$type];
    }
}
