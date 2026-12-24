<?php

// El cierre de un registro incompleto nunca debe eliminar una cuenta por ID.
require_once __DIR__ . '/../../config/config.php';
sendJsonResponse(false, 'Esta operación ya no está disponible.', [], 410, 'OPERATION_RETIRED');
