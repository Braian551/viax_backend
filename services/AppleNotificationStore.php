<?php

final class AppleNotificationStore
{
    public function __construct(private PDO $db) {}

    public function apply(array $event): string
    {
        $subject = hash('sha256', $event['sub']);
        $jti = hash('sha256', $event['jti']);
        $digest = hash('sha256', json_encode([$subject, $event['type'], $event['time'], $event['email_hash']], JSON_THROW_ON_ERROR));
        $this->db->beginTransaction();
        try {
            $this->db->prepare('INSERT INTO apple_notification_state (subject_hash) VALUES (?) ON CONFLICT DO NOTHING')->execute([$subject]);
            $stmt = $this->db->prepare('SELECT * FROM apple_notification_state WHERE subject_hash = ? FOR UPDATE');
            $stmt->execute([$subject]);
            $state = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$state) {
                throw new RuntimeException('Missing Apple state');
            }
            $stmt = $this->db->prepare('SELECT payload_hash FROM apple_notification_receipts WHERE jti_hash = ?');
            $stmt->execute([$jti]);
            $previous = $stmt->fetchColumn();
            if ($previous !== false) {
                if (!hash_equals((string)$previous, $digest)) {
                    throw new UnexpectedValueException('Conflicting notification identifier');
                }
                $this->db->commit();
                return 'duplicate';
            }

            $time = $event['time'];
            $type = $event['type'];
            $outcome = 'stale';
            if ($type === 'email-enabled' || $type === 'email-disabled') {
                $enabled = $type === 'email-enabled' ? 1 : 0;
                $last = (int)$state['email_event_time'];
                // En empate, deshabilitar tiene prioridad.
                if ($state['consent_state'] === 'unknown' && ($time > $last
                    || ($time === $last && $enabled === 0 && (int)$state['email_enabled'] !== 0))) {
                    $state['email_enabled'] = $enabled;
                    $state['email_event_time'] = $time;
                    $state['email_hash'] = $event['email_hash'] ?? $state['email_hash'];
                    $outcome = 'applied';
                }
            } elseif ($type === 'account-deleted' && $state['consent_state'] !== 'deleted') {
                $state['consent_state'] = 'deleted';
                $state['consent_event_time'] = max($time, (int)$state['consent_event_time']);
                $outcome = 'applied';
            } elseif ($type === 'consent-revoked' && $state['consent_state'] === 'unknown'
                && $time >= (int)$state['consent_event_time']) {
                $state['consent_state'] = 'revoked';
                $state['consent_event_time'] = $time;
                $outcome = 'applied';
            }

            if ($outcome === 'applied') {
                // Solo se consulta una vinculación existente por el identificador ya verificado.
                if ($state['email_hash'] === null && in_array($state['consent_state'], ['revoked', 'deleted'], true)) {
                    $stmt = $this->db->prepare('SELECT email FROM usuarios WHERE apple_id = ?');
                    $stmt->execute([$event['sub']]);
                    $email = strtolower(trim((string)($stmt->fetchColumn() ?: '')));
                    if (str_ends_with($email, '@privaterelay.appleid.com')) {
                        $state['email_hash'] = hash('sha256', $email);
                    }
                }
                $stmt = $this->db->prepare('UPDATE apple_notification_state SET email_hash = ?, email_enabled = ?,
                    email_event_time = ?, consent_state = ?, consent_event_time = ?, updated_at = NOW() WHERE subject_hash = ?');
                $stmt->execute([$state['email_hash'], $state['email_enabled'], $state['email_event_time'],
                    $state['consent_state'], $state['consent_event_time'], $subject]);
            }
            $stmt = $this->db->prepare('INSERT INTO apple_notification_receipts
                (jti_hash, subject_hash, payload_hash, event_type, event_time, outcome) VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->execute([$jti, $subject, $digest, $type, $time, $outcome]);
            $this->db->commit();
            return $outcome;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    public function allowsAppleSession(int $userId): bool
    {
        $stmt = $this->db->prepare('SELECT apple_id FROM usuarios WHERE id = ?');
        $stmt->execute([$userId]);
        $subject = $stmt->fetchColumn();
        if (!is_string($subject) || $subject === '') {
            return false;
        }
        $stmt = $this->db->prepare('SELECT consent_state FROM apple_notification_state WHERE subject_hash = ?');
        $stmt->execute([hash('sha256', $subject)]);
        $state = $stmt->fetchColumn();
        return $state === false || $state === 'unknown';
    }

    public function allowsRelayEmail(string $email): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM apple_notification_state WHERE email_hash = ?
            AND (email_enabled = 0 OR consent_state IN ('revoked', 'deleted')) LIMIT 1");
        $stmt->execute([hash('sha256', strtolower(trim($email)))]);
        return $stmt->fetchColumn() === false;
    }
}
