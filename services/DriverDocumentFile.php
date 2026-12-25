<?php

final class DriverDocumentFile
{
    // Solo se aceptan claves de documentos o del vehículo del conductor consultado.
    public static function storageKey($reference, int $driverId, string $kind): ?string
    {
        if (!is_string($reference) || $driverId < 1) {
            return null;
        }

        $key = trim($reference);
        for ($depth = 0; $depth < 4 && $key !== ''; $depth++) {
            $parts = parse_url($key);
            if ($parts === false) {
                return null;
            }
            if (isset($parts['path']) && preg_match('~(?:^|/)r2_proxy\\.php$~i', $parts['path'])) {
                parse_str($parts['query'] ?? '', $query);
                $key = is_string($query['key'] ?? null) ? trim($query['key']) : '';
                continue;
            }
            if (isset($parts['scheme']) || isset($parts['host']) || isset($parts['query']) || isset($parts['fragment'])) {
                return null;
            }
            if (str_contains($key, '%')) {
                $decoded = rawurldecode($key);
                if ($decoded === $key) {
                    return null;
                }
                $key = $decoded;
                continue;
            }
            break;
        }

        $image = 'jpe?g|png|webp|gif|avif';
        $pattern = $kind === 'vehiculo'
            ? "~^vehicle/{$driverId}_[A-Za-z0-9_-]+\\.(?:{$image})$~iD"
            : "~^(?:(?:imagenes|pdfs)/)?documents/{$driverId}/[A-Za-z0-9_-]+\\.(?:{$image}|pdf)$~iD";
        return preg_match($pattern, $key) === 1 ? $key : null;
    }
}
