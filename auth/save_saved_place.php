<?php
require_once '../config/config.php';
require_once __DIR__ . '/saved_places_schema.php';

function resolveSavedPlaceUserId(PDO $db, ?int $userId, ?string $email): ?int
{
    if ($userId !== null && $userId > 0) {
        return $userId;
    }

    if ($email === null || $email === '') {
        return null;
    }

    $stmt = $db->prepare('SELECT id FROM usuarios WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    return $user ? (int) $user['id'] : null;
}

function normalizeSavedPlaceType(?string $rawType): ?string
{
    $type = strtolower(trim((string) $rawType));
    if (in_array($type, ['home', 'work', 'favorite'], true)) {
        return $type;
    }

    return null;
}

function normalizeSavedPlaceText(?string $value): ?string
{
    $normalized = trim((string) $value);
    return $normalized === '' ? null : $normalized;
}

function inferSavedPlaceLocationDetails(
    string $address,
    ?string $city,
    ?string $state,
    ?string $country
): array {
    $parts = array_values(
        array_filter(
            array_map('trim', preg_split('/,/', $address) ?: []),
            static fn(string $part): bool => $part !== ''
        )
    );

    $resolvedCountry = normalizeSavedPlaceText($country);
    if ($resolvedCountry === null && !empty($parts)) {
        $lastPart = mb_strtolower($parts[count($parts) - 1], 'UTF-8');
        if (in_array($lastPart, ['colombia', 'col'], true)) {
            $resolvedCountry = array_pop($parts);
        }
    }
    if ($resolvedCountry === null) {
        $resolvedCountry = 'Colombia';
    }

    $resolvedDepartment = normalizeSavedPlaceText($state);
    if ($resolvedDepartment === null && count($parts) >= 2) {
        $resolvedDepartment = $parts[count($parts) - 1];
    }

    $resolvedCity = normalizeSavedPlaceText($city);
    if ($resolvedCity === null) {
        if (count($parts) >= 3) {
            $resolvedCity = $parts[count($parts) - 2];
        } elseif (count($parts) === 2) {
            $resolvedCity = $parts[1];
        } elseif (count($parts) === 1) {
            $resolvedCity = $parts[0];
        }
    }

    return [$resolvedCity, $resolvedDepartment, $resolvedCountry];
}

function fetchSavedPlace(PDO $db, int $placeId, int $userId): ?array
{
    $stmt = $db->prepare(
        'SELECT id, usuario_id, tipo_guardado, nombre_guardado, latitud, longitud, direccion,
                ciudad, departamento, pais, codigo_postal, creado_en, actualizado_en
           FROM ubicaciones_usuario
          WHERE id = ? AND usuario_id = ?
          LIMIT 1'
    );
    $stmt->execute([$placeId, $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

try {
    $database = new Database();
    $db = $database->getConnection();
    ensureSavedPlacesSchema($db);

    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input) {
        sendJsonResponse(false, 'No input provided');
    }

    $userId = isset($input['userId']) ? intval($input['userId']) : null;
    $email = isset($input['email']) ? trim((string) $input['email']) : null;
    $resolvedUserId = resolveSavedPlaceUserId($db, $userId, $email);

    if ($resolvedUserId === null || $resolvedUserId <= 0) {
        sendJsonResponse(false, 'Se requiere userId o email valido');
    }

    $placeType = normalizeSavedPlaceType($input['place_type'] ?? null);
    if ($placeType === null) {
        sendJsonResponse(false, 'Tipo de direccion invalido');
    }

    $placeId = isset($input['place_id']) ? intval($input['place_id']) : null;
    $direccion = trim((string) ($input['address'] ?? ''));
    if ($direccion === '') {
        sendJsonResponse(false, 'La direccion es obligatoria');
    }

    $latitud = null;
    $longitud = null;
    if (isset($input['lat'])) {
        $latitud = (float) $input['lat'];
    }
    if (isset($input['lng'])) {
        $longitud = (float) $input['lng'];
    }
    if (isset($input['latitude'])) {
        $latitud = (float) $input['latitude'];
    }
    if (isset($input['longitude'])) {
        $longitud = (float) $input['longitude'];
    }

    if ($latitud === null || $longitud === null) {
        sendJsonResponse(false, 'Latitud y longitud son obligatorias');
    }

    $ciudad = isset($input['city']) ? trim((string) $input['city']) : null;
    $departamento = isset($input['state']) ? trim((string) $input['state']) : null;
    $pais = isset($input['country']) && trim((string) $input['country']) !== ''
        ? trim((string) $input['country'])
        : null;
    $codigoPostal = isset($input['postal_code']) ? trim((string) $input['postal_code']) : null;
    $nombreGuardado = isset($input['saved_name']) ? trim((string) $input['saved_name']) : '';

    [$ciudad, $departamento, $pais] = inferSavedPlaceLocationDetails(
        $direccion,
        $ciudad,
        $departamento,
        $pais
    );

    if ($placeType === 'home') {
        $nombreGuardado = 'Casa';
    } elseif ($placeType === 'work') {
        $nombreGuardado = 'Trabajo';
    } elseif ($nombreGuardado === '') {
        $parts = preg_split('/,/', $direccion);
        $nombreGuardado = trim((string) ($parts[0] ?? 'Favorito'));
        if ($nombreGuardado === '') {
            $nombreGuardado = 'Favorito';
        }
    }

    $db->beginTransaction();

    if ($placeType === 'favorite' && $placeId !== null && $placeId > 0) {
        $stmt = $db->prepare(
            'UPDATE ubicaciones_usuario
                SET nombre_guardado = ?,
                    latitud = ?,
                    longitud = ?,
                    direccion = ?,
                    ciudad = ?,
                    departamento = ?,
                    pais = ?,
                    codigo_postal = ?,
                    actualizado_en = NOW()
              WHERE id = ?
                AND usuario_id = ?
                AND tipo_guardado = ?'
        );
        $stmt->execute([
            $nombreGuardado,
            $latitud,
            $longitud,
            $direccion,
            $ciudad,
            $departamento,
            $pais,
            $codigoPostal,
            $placeId,
            $resolvedUserId,
            $placeType,
        ]);

        if ($stmt->rowCount() === 0) {
            throw new RuntimeException('No se encontro el favorito a actualizar');
        }

        $savedPlaceId = $placeId;
    } elseif ($placeType === 'favorite') {
        $stmt = $db->prepare(
            'INSERT INTO ubicaciones_usuario (
                usuario_id,
                latitud,
                longitud,
                direccion,
                ciudad,
                departamento,
                pais,
                codigo_postal,
                es_principal,
                creado_en,
                actualizado_en,
                tipo_guardado,
                nombre_guardado
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, NOW(), NOW(), ?, ?)'
        );
        $stmt->execute([
            $resolvedUserId,
            $latitud,
            $longitud,
            $direccion,
            $ciudad,
            $departamento,
            $pais,
            $codigoPostal,
            $placeType,
            $nombreGuardado,
        ]);

        $savedPlaceId = (int) $db->lastInsertId();
    } else {
        $stmt = $db->prepare(
            'SELECT id
               FROM ubicaciones_usuario
              WHERE usuario_id = ?
                AND tipo_guardado = ?
              LIMIT 1'
        );
        $stmt->execute([$resolvedUserId, $placeType]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            $savedPlaceId = (int) $existing['id'];
            $stmt = $db->prepare(
                'UPDATE ubicaciones_usuario
                    SET nombre_guardado = ?,
                        latitud = ?,
                        longitud = ?,
                        direccion = ?,
                        ciudad = ?,
                        departamento = ?,
                        pais = ?,
                        codigo_postal = ?,
                        es_principal = 0,
                        actualizado_en = NOW()
                  WHERE id = ?'
            );
            $stmt->execute([
                $nombreGuardado,
                $latitud,
                $longitud,
                $direccion,
                $ciudad,
                $departamento,
                $pais,
                $codigoPostal,
                $savedPlaceId,
            ]);
        } else {
            $stmt = $db->prepare(
                'INSERT INTO ubicaciones_usuario (
                    usuario_id,
                    latitud,
                    longitud,
                    direccion,
                    ciudad,
                    departamento,
                    pais,
                    codigo_postal,
                    es_principal,
                    creado_en,
                    actualizado_en,
                    tipo_guardado,
                    nombre_guardado
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, NOW(), NOW(), ?, ?)'
            );
            $stmt->execute([
                $resolvedUserId,
                $latitud,
                $longitud,
                $direccion,
                $ciudad,
                $departamento,
                $pais,
                $codigoPostal,
                $placeType,
                $nombreGuardado,
            ]);

            $savedPlaceId = (int) $db->lastInsertId();
        }
    }

    $savedPlace = fetchSavedPlace($db, $savedPlaceId, $resolvedUserId);
    $db->commit();

    sendJsonResponse(true, 'Direccion guardada', [
        'place' => $savedPlace,
    ]);
} catch (Exception $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    http_response_code(500);
    sendJsonResponse(false, 'Error: ' . $e->getMessage());
}

?>