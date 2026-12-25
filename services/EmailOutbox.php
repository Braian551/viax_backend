<?php

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/BrevoMailProvider.php';

final class EmailOutbox
{
    private string $key;

    public function __construct(private PDO $db)
    {
        $key = base64_decode((string)env_value('EMAIL_QUEUE_ENCRYPTION_KEY', ''), true);
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('Configura la clave de cifrado de la cola de correo.');
        }
        $this->key = $key;
    }

    public function enqueue(string $event, array $message): bool
    {
        $hex = hash_hmac('sha256', $event, $this->key);
        $id = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3)
            . '-' . dechex((hexdec($hex[16]) & 3) | 8) . substr($hex, 17, 3) . '-' . substr($hex, 20, 12);
        $nonce = random_bytes(12);
        $tag = '';
        $encrypted = openssl_encrypt(json_encode($message, JSON_THROW_ON_ERROR), 'aes-256-gcm', $this->key,
            OPENSSL_RAW_DATA, $nonce, $tag, $id);
        if ($encrypted === false) {
            throw new RuntimeException('No se pudo cifrar el correo.');
        }
        $payload = base64_encode($nonce . $tag . $encrypted);
        $stmt = $this->db->prepare("INSERT INTO email_outbox (id, payload, status)
            VALUES (?, ?, 'pending') ON CONFLICT (id) DO NOTHING");
        $stmt->execute([$id, $payload]);
        return true;
    }

    public function processOne(BrevoMailProvider $provider): bool
    {
        // La reserva vence si el proceso se interrumpe y otro trabajador puede recuperar el mensaje.
        $stmt = $this->db->query("WITH next AS (
            SELECT id FROM email_outbox
            WHERE (status = 'pending' AND available_at <= NOW())
               OR (status = 'processing' AND locked_until < NOW())
            ORDER BY available_at FOR UPDATE SKIP LOCKED LIMIT 1
        ) UPDATE email_outbox q SET status = 'processing', attempts = attempts + 1,
            locked_until = NOW() + INTERVAL '5 minutes'
          FROM next WHERE q.id = next.id RETURNING q.id, q.payload, q.attempts,
            CASE WHEN q.created_at < NOW() - INTERVAL '20 minutes' THEN 1 ELSE 0 END AS retry_window_expired");
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        // Tras la ventana de Brevo se requiere revisión manual para evitar duplicados.
        if ((int)$row['attempts'] > 1 && (int)$row['retry_window_expired'] === 1) {
            $this->db->prepare("UPDATE email_outbox SET status = 'failed', payload = NULL,
                locked_until = NULL, completed_at = NOW() WHERE id = ?")->execute([$row['id']]);
            error_log('[email-outbox] ventana de reintento vencida ' . $row['id']);
            return true;
        }
        try {
            $bytes = base64_decode($row['payload'], true);
            if ($bytes === false || strlen($bytes) < 29) {
                throw new RuntimeException('Contenido de cola inválido.');
            }
            $plain = openssl_decrypt(substr($bytes, 28), 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA,
                substr($bytes, 0, 12), substr($bytes, 12, 16), $row['id']);
            if ($plain === false) {
                throw new RuntimeException('No se pudo descifrar el correo.');
            }
            $message = json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
            if (!$provider->send($message['email'], $message['name'], $message['subject'],
                $message['html'], $message['text'], [], $row['id'])) {
                throw new RuntimeException('Envío suprimido.');
            }
            $this->db->prepare("UPDATE email_outbox SET status = 'sent', payload = NULL,
                locked_until = NULL, completed_at = NOW() WHERE id = ?")->execute([$row['id']]);
        } catch (Throwable $error) {
            $attempts = (int)$row['attempts'];
            $permanent = $error instanceof BrevoDeliveryException && !$error->retryable;
            $status = $permanent || $attempts >= 5 ? 'failed' : 'pending';
            $delay = min(3600, 60 * (2 ** min(6, $attempts - 1)));
            $this->db->prepare("UPDATE email_outbox SET status = ?, locked_until = NULL,
                available_at = NOW() + (? * INTERVAL '1 second'),
                payload = CASE WHEN ? = 'failed' THEN NULL ELSE payload END WHERE id = ?")
                ->execute([$status, $delay, $status, $row['id']]);
            error_log('[email-outbox] fallo ' . $row['id'] . ' ' . get_class($error));
        }
        return true;
    }
}
