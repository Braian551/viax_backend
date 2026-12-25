<?php

require_once __DIR__ . '/../config/bootstrap.php';

use Firebase\JWT\JWT;

/** Envía notificaciones a dispositivos registrados mediante FCM HTTP v1. */
class PushNotificationService
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';
    private static ?string $accessToken = null;
    private static int $tokenExpiresAt = 0;
    private static bool $missingConfigLogged = false;

    public function sendToUser(
        PDO $conn,
        int $usuarioId,
        int $notificationId,
        string $tipo,
        string $titulo,
        string $mensaje,
        array $data = []
    ): bool {
        if (!$this->isPushEnabledForType($conn, $usuarioId, $tipo)) {
            return false;
        }

        $tokens = $this->getActiveTokens($conn, $usuarioId);
        if (!$tokens) {
            return false;
        }

        $credentials = $this->credentials();
        if ($credentials === null) {
            return false;
        }

        $accessToken = $this->accessToken($credentials);
        if ($accessToken === null) {
            return false;
        }

        $data['notification_id'] = (string) $notificationId;
        $data['tipo'] = $tipo;
        $data['usuario_id'] = (string) $usuarioId;
        $data['title'] = $titulo;
        $data['body'] = $mensaje;
        $payloadData = $this->stringData($data);
        $delivered = false;

        foreach ($tokens as $token) {
            $response = $this->sendToToken(
                $credentials['project_id'], $accessToken, $token, $titulo, $mensaje, $payloadData
            );
            if ($response['http'] === 401) {
                self::$accessToken = null;
                self::$tokenExpiresAt = 0;
                $accessToken = $this->accessToken($credentials);
                if ($accessToken === null) {
                    break;
                }
                $response = $this->sendToToken(
                    $credentials['project_id'], $accessToken, $token, $titulo, $mensaje, $payloadData
                );
            }
            if ($response['success']) {
                $delivered = true;
            } elseif ($response['error'] === 'UNREGISTERED') {
                $this->deactivateToken($conn, $usuarioId, $token);
            } else {
                // No registrar tokens, credenciales ni contenido de mensajes.
                error_log(sprintf(
                    '[push] FCM rechazó el envío: HTTP %d, código %s',
                    $response['http'], $response['error']
                ));
            }
        }

        if ($delivered) {
            $stmt = $conn->prepare(
                'UPDATE notificaciones_usuario
                 SET push_enviada = TRUE, push_enviada_en = NOW()
                 WHERE id = :id'
            );
            $stmt->execute([':id' => $notificationId]);
        }

        return $delivered;
    }

    /** Lee la cuenta de servicio desde la configuración privada del servidor. */
    private function credentials(): ?array
    {
        try {
            $json = env_value('FCM_SERVICE_ACCOUNT_JSON');
            if ($json === null) {
                $path = env_value('GOOGLE_APPLICATION_CREDENTIALS');
                if (!is_string($path) || !is_file($path) || !is_readable($path)
                    || filesize($path) > 65536) {
                    throw new RuntimeException('Configuración no disponible');
                }
                $json = file_get_contents($path);
            }
            $account = is_string($json) ? json_decode($json, true) : null;
            if (!is_array($account) || ($account['type'] ?? '') !== 'service_account'
                || !is_string($account['project_id'] ?? null)
                || !preg_match('/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/', $account['project_id'])
                || !is_string($account['client_email'] ?? null)
                || !filter_var($account['client_email'], FILTER_VALIDATE_EMAIL)
                || !is_string($account['private_key'] ?? null)
                || $account['private_key'] === '') {
                throw new RuntimeException('Configuración inválida');
            }
            return $account;
        } catch (Throwable $error) {
            if (!self::$missingConfigLogged) {
                error_log('[push] Configura GOOGLE_APPLICATION_CREDENTIALS o FCM_SERVICE_ACCOUNT_JSON con una cuenta de servicio válida.');
                self::$missingConfigLogged = true;
            }
            return null;
        }
    }

    private function accessToken(array $account): ?string
    {
        if (self::$accessToken !== null && self::$tokenExpiresAt > time() + 60) {
            return self::$accessToken;
        }

        try {
            $now = time();
            $assertion = JWT::encode([
                'iss' => $account['client_email'],
                'scope' => self::SCOPE,
                'aud' => self::TOKEN_URL,
                'iat' => $now,
                'exp' => $now + 3600,
            ], $account['private_key'], 'RS256');
            [$status, $body] = $this->post(
                self::TOKEN_URL,
                ['Content-Type: application/x-www-form-urlencoded'],
                http_build_query([
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $assertion,
                ])
            );
            $result = json_decode($body, true);
            if ($status !== 200 || !is_string($result['access_token'] ?? null)
                || $result['access_token'] === '' || (int) ($result['expires_in'] ?? 0) <= 0) {
                error_log('[push] No se pudo obtener acceso OAuth para FCM. HTTP ' . $status);
                return null;
            }
            self::$accessToken = $result['access_token'];
            self::$tokenExpiresAt = $now + (int) $result['expires_in'];
            return self::$accessToken;
        } catch (Throwable $error) {
            error_log('[push] No se pudo autenticar la cuenta de servicio para FCM.');
            return null;
        }
    }

    private function stringData(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $key = (string) $key;
            if ($value === null || $key === '' || $key === 'from' || $key === 'message_type'
                || str_starts_with($key, 'google.') || str_starts_with($key, 'gcm.')) {
                continue;
            }
            $result[$key] = is_string($value) ? $value : (
                is_scalar($value) ? (string) $value : (json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE) ?: '')
            );
        }
        return $result;
    }

    private function sendToToken(
        string $projectId, string $accessToken, string $token, string $title, string $body, array $data
    ): array {
        $type = $data['tipo'] ?? '';
        $channel = $type === 'chat_message' ? 'chat_messages'
            : ($type === 'trip_request' ? 'trip_requests' : 'viax_events');
        $message = [
            'token' => $token,
            'notification' => ['title' => $title, 'body' => $body],
            'data' => $data,
            'android' => [
                'priority' => 'HIGH',
                'notification' => ['channel_id' => $channel, 'sound' => 'default'],
            ],
            'apns' => ['payload' => ['aps' => ['sound' => 'default']]],
        ];
        $webUrl = (string) env_value('FCM_WEB_APP_URL', 'https://viaxcol.online/');
        if (filter_var($webUrl, FILTER_VALIDATE_URL) && parse_url($webUrl, PHP_URL_SCHEME) === 'https') {
            $message['webpush']['fcm_options']['link'] = $webUrl;
        }
        if ($type === 'trip_request' && isset($data['expires_at']) && ctype_digit($data['expires_at'])) {
            $remaining = (int) $data['expires_at'] - time();
            if ($remaining <= 0) {
                return ['success' => false, 'http' => 0, 'error' => 'EXPIRED'];
            }
            $message['android']['ttl'] = $remaining . 's';
            $message['apns']['headers']['apns-expiration'] = $data['expires_at'];
            $message['webpush']['headers']['TTL'] = (string) $remaining;
        }
        [$status, $bodyResponse] = $this->post(
            'https://fcm.googleapis.com/v1/projects/' . rawurlencode($projectId) . '/messages:send',
            ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json'],
            json_encode(['message' => $message], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)
        );
        $result = json_decode($bodyResponse, true);
        $error = $result['error']['status'] ?? 'UNKNOWN';
        foreach (($result['error']['details'] ?? []) as $detail) {
            if (is_array($detail) && isset($detail['errorCode'])) {
                $error = $detail['errorCode'];
            }
        }
        $error = is_string($error) && preg_match('/^[A-Z_]{1,60}$/', $error) ? $error : 'UNKNOWN';
        return [
            'success' => $status === 200 && is_string($result['name'] ?? null),
            'http' => $status,
            'error' => $error,
        ];
    }

    private function post(string $url, array $headers, string $body): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return [0, ''];
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_POSTFIELDS => $body,
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$status, is_string($response) ? $response : ''];
    }

    private function isPushEnabledForType(PDO $conn, int $usuarioId, string $tipo): bool
    {
        $field = match ($tipo) {
            'trip_request', 'trip_accepted', 'trip_cancelled', 'trip_completed',
            'driver_arrived', 'driver_waiting' => 'notif_viajes',
            'payment_received', 'payment_pending', 'debt_payment_submitted',
            'debt_payment_approved', 'debt_payment_rejected', 'debt_payment_confirmed',
            'debt_payment_reminder', 'debt_payment_mandatory', 'empresa_payment_submitted',
            'empresa_payment_approved', 'empresa_payment_rejected', 'empresa_payment_confirmed',
            'invoice_generated' => 'notif_pagos',
            'promo' => 'notif_promociones',
            'chat_message' => 'notif_chat',
            default => 'notif_sistema',
        };
        // La preferencia de empresa se configura por separado de la del usuario.
        $stmt = $conn->prepare(
            "SELECT CASE WHEN COALESCE(c.push_enabled, TRUE)
                     AND COALESCE(c.$field, TRUE)
                     AND (u.tipo_usuario <> 'empresa' OR COALESCE(ec.notificaciones_push, TRUE))
                    THEN 1 ELSE 0 END
             FROM usuarios u
             LEFT JOIN configuracion_notificaciones_usuario c ON c.usuario_id = u.id
             LEFT JOIN empresas_configuracion ec ON ec.empresa_id = u.empresa_id
             WHERE u.id = :usuario_id"
        );
        $stmt->execute([':usuario_id' => $usuarioId]);
        return (int) $stmt->fetchColumn() === 1;
    }

    private function getActiveTokens(PDO $conn, int $usuarioId): array
    {
        $stmt = $conn->prepare(
            'SELECT DISTINCT token FROM tokens_push_usuario
             WHERE usuario_id = :usuario_id AND activo = TRUE'
        );
        $stmt->execute([':usuario_id' => $usuarioId]);
        return array_values(array_filter($stmt->fetchAll(PDO::FETCH_COLUMN), 'is_string'));
    }

    private function deactivateToken(PDO $conn, int $usuarioId, string $token): void
    {
        $stmt = $conn->prepare(
            'UPDATE tokens_push_usuario SET activo = FALSE, updated_at = NOW()
             WHERE usuario_id = :usuario_id AND token = :token'
        );
        $stmt->execute([':usuario_id' => $usuarioId, ':token' => $token]);
    }
}
