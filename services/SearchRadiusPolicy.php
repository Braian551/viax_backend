<?php

/** Define la ampliación del radio según el tiempo transcurrido de búsqueda. */
final class SearchRadiusPolicy
{
    public const INITIAL_KM = 1.0;
    public const MAX_KM = 10.0;
    private const STEP_KM = 1.0;
    private const STEP_SECONDS = 15;

    public static function radiusAtElapsed(float $elapsedSeconds, ?float $requestedMinimum = null): float
    {
        $steps = floor(max(0.0, $elapsedSeconds) / self::STEP_SECONDS);
        $scheduled = self::INITIAL_KM + $steps * self::STEP_KM;
        return min(self::MAX_KM, max($scheduled, $requestedMinimum ?? self::INITIAL_KM));
    }
}
