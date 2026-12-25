<?php

require_once __DIR__ . '/../services/SearchRadiusPolicy.php';

$cases = [
    [-1, null, 1.0],
    [0, null, 1.0],
    [14.9, null, 1.0],
    [15, null, 2.0],
    [30, null, 3.0],
    [134, null, 9.0],
    [135, null, 10.0],
    [180, null, 10.0],
    [0, 4.0, 4.0],
    [75, 2.0, 6.0],
    [0, 20.0, 10.0],
];

foreach ($cases as [$elapsed, $minimum, $expected]) {
    $actual = SearchRadiusPolicy::radiusAtElapsed($elapsed, $minimum);
    if ($actual !== $expected) {
        fwrite(STDERR, "Radio incorrecto a los {$elapsed} segundos.\n");
        exit(1);
    }
}

echo "Política de radio verificada.\n";
