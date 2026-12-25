<?php

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/MailProviderInterface.php';
require_once __DIR__ . '/EmailTemplate.php';

final class BrevoDeliveryException extends RuntimeException
{
    public function __construct(string $message, public bool $retryable)
    {
        parent::__construct($message);
    }
}

final class BrevoMailProvider implements MailProviderInterface
{
    private string $apiKey;
    private string $senderEmail;
    private string $senderName;
    private string $url;
    private string $base;
    private $transport;
    private $wait;
    private $record;

    public function __construct(?array $config = null, ?callable $transport = null, ?callable $wait = null, ?callable $record = null)
    {
        $this->apiKey = (string)($config['key'] ?? env_value('BREVO_API_KEY', ''));
        $this->senderEmail = (string)($config['email'] ?? env_value('BREVO_SENDER_EMAIL', 'no-reply@viaxcol.online'));
        $this->senderName = (string)($config['name'] ?? env_value('BREVO_SENDER_NAME', 'VIAX'));
        $base = rtrim((string)($config['url'] ?? env_value('BREVO_API_URL', 'https://api.brevo.com/v3')), '/');
        $this->base = $base;
        $this->url = $base . '/smtp/email';
        $this->transport = $transport ?? [self::class, 'httpRequest'];
        $this->wait = $wait ?? static function (int $seconds): void { sleep($seconds); };
        $this->record = $record ?? static function (array $event): void {
            error_log('[brevo] ' . json_encode($event, JSON_UNESCAPED_SLASHES));
        };
    }

    public function send(string $toEmail, string $toName, string $subject, string $htmlBody, ?string $altBody = null, array $attachments = [], ?string $idempotencyKey = null): bool
    {
        // La clave solo puede enviarse al servidor oficial.
        if ($this->base !== 'https://api.brevo.com/v3') {
            throw new RuntimeException('La dirección de la API de Brevo no es válida.');
        }
        if ($this->apiKey === '' || str_starts_with($this->apiKey, 'xsmtpsib-') || preg_match('/[\r\n]/', $this->apiKey)) {
            throw new RuntimeException('Configura una clave API de Brevo en el servidor.');
        }
        if (!filter_var($this->senderEmail, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('El remitente de Brevo no es válido.');
        }
        $toEmail = trim($toEmail);
        if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $subject . $toName)) {
            throw new RuntimeException('El destinatario o asunto no es válido.');
        }
        // Se respetan las preferencias de reenvío de Apple en todos los flujos.
        if (str_ends_with(strtolower($toEmail), '@privaterelay.appleid.com')) {
            require_once __DIR__ . '/../config/database.php';
            require_once __DIR__ . '/AppleNotificationStore.php';
            $store = new AppleNotificationStore((new Database())->getConnection());
            if (!$store->allowsRelayEmail($toEmail)) {
                return false;
            }
        }
        $files = [];
        foreach ($attachments as $attachment) {
            $path = $attachment['path'] ?? '';
            if (!is_string($path) || !is_file($path) || !is_readable($path)) {
                throw new RuntimeException('No se pudo leer un archivo adjunto.');
            }
            if (!empty($attachment['cid'])) {
                // Brevo no admite las imágenes CID de PHPMailer. El logo de VIAX usa una URL pública.
                $cid = (string)$attachment['cid'];
                $htmlBody = preg_replace(
                    "~<img\b[^>]*\bsrc=(['\"])cid:" . preg_quote($cid, '~') . "\\1[^>]*>~i",
                    '',
                    $htmlBody
                );
                continue;
            }
            if (filesize($path) > 15 * 1024 * 1024) {
                throw new RuntimeException('El archivo adjunto supera el límite permitido.');
            }
            $content = file_get_contents($path);
            if ($content === false) {
                throw new RuntimeException('No se pudo leer un archivo adjunto.');
            }
            $files[] = ['name' => basename((string)($attachment['name'] ?? $path)), 'content' => base64_encode($content)];
        }
        $payload = [
            'sender' => ['email' => $this->senderEmail, 'name' => $this->senderName],
            'to' => [['email' => $toEmail, 'name' => $toName]],
            'subject' => $subject,
            'htmlContent' => $htmlBody,
            'textContent' => $altBody ?: EmailTemplate::plainText($htmlBody),
        ];
        if ($files) {
            $payload['attachment'] = $files;
        }
        // Una misma petición durante diez minutos comparte la clave entre procesos y reintentos.
        $digest = hash_hmac('sha256', (string)intdiv(time(), 600) . '|' . json_encode($payload, JSON_THROW_ON_ERROR), $this->apiKey);
        $hex = substr($digest, 0, 32);
        $id = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3)
            . '-' . dechex((hexdec($hex[16]) & 3) | 8) . substr($hex, 17, 3) . '-' . substr($hex, 20, 12);
        if ($idempotencyKey !== null && !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $idempotencyKey)) {
            throw new RuntimeException('La clave de idempotencia no es válida.');
        }
        $payload['headers'] = ['IdempotencyKey' => $idempotencyKey ?? $id];
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $headers = ['Accept: application/json', 'Content-Type: application/json', 'api-key: ' . $this->apiKey];

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $started = microtime(true);
            $response = ($this->transport)($this->url, $headers, $body);
            $status = (int)($response['status'] ?? 0);
            $data = json_decode((string)($response['body'] ?? ''), true);
            $event = ['status' => $status, 'attempt' => $attempt + 1, 'duration_ms' => (int)((microtime(true) - $started) * 1000)];
            if ($status === 201) {
                if (is_string($data['messageId'] ?? null)) {
                    $event['message_id'] = substr(preg_replace('/[^a-zA-Z0-9@._<>-]/', '', $data['messageId']), 0, 250);
                }
                $event['outcome'] = 'accepted';
                ($this->record)($event);
                return true;
            }
            if ($status === 400 && ($data['code'] ?? '') === 'duplicate_parameter'
                && str_contains(strtolower((string)($data['message'] ?? '')), 'idempotency')) {
                $event['outcome'] = 'duplicate';
                ($this->record)($event);
                return true;
            }
            $temporary = $status === 0 || $status === 429 || $status >= 500;
            $event['outcome'] = $temporary ? 'temporary_error' : 'permanent_error';
            ($this->record)($event);
            if (!$temporary || $attempt === 2) {
                throw new BrevoDeliveryException($temporary ? 'Brevo no está disponible temporalmente.' : 'Brevo rechazó el envío.', $temporary);
            }
            $retryAfter = max(0, (int)($response['retry_after'] ?? 0));
            if ($retryAfter > 5) {
                throw new BrevoDeliveryException('Brevo solicitó esperar antes de reintentar.', true);
            }
            ($this->wait)(max(1 << $attempt, min(5, $retryAfter)));
        }
        return false;
    }

    public static function httpRequest(string $url, array $headers, string $body): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('La extensión cURL es necesaria para enviar correo.');
        }
        $retryAfter = 0;
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$retryAfter): int {
                if (stripos($line, 'Retry-After:') === 0) {
                    $retryAfter = (int)trim(substr($line, 12));
                }
                return strlen($line);
            },
        ]);
        $result = curl_exec($curl);
        $status = $result === false ? 0 : (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        return ['status' => $status, 'body' => $result === false ? '' : $result, 'retry_after' => $retryAfter];
    }
}
