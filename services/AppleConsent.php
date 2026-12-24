<?php

final class AppleConsent
{
    // Solo después de verificar el token, el nonce y el intercambio del código.
    // Se llama dentro de la transacción que guarda la credencial.
    public static function accept(PDO $db, string $subject, mixed $issuedAt): void
    {
        $hash = hash('sha256', $subject);
        $db->prepare('INSERT INTO apple_notification_state (subject_hash) VALUES (?) ON CONFLICT DO NOTHING')
            ->execute([$hash]);
        $q = $db->prepare('SELECT consent_state, consent_event_time FROM apple_notification_state WHERE subject_hash = ? FOR UPDATE');
        $q->execute([$hash]);
        $state = $q->fetch(PDO::FETCH_ASSOC);
        if ($state['consent_state'] === 'unknown') {
            if ((int)$state['consent_event_time'] > 0
                && (!is_int($issuedAt) || $issuedAt < (int)$state['consent_event_time'])) {
                throw new DomainException('Vuelve a autorizar el acceso con Apple.');
            }
            return;
        }
        if ($state['consent_state'] !== 'revoked' || !is_int($issuedAt)
            || $issuedAt <= (int)$state['consent_event_time'] || $issuedAt < time() - 300 || $issuedAt > time() + 60) {
            throw new DomainException('La autorización de Apple ya no está activa. Vuelve a autorizarla.');
        }
        $db->prepare("UPDATE apple_notification_state SET consent_state = 'unknown', consent_event_time = ?,
            email_enabled = NULL, email_event_time = ?, updated_at = NOW() WHERE subject_hash = ?")
            ->execute([$issuedAt, $issuedAt, $hash]);
    }

    public static function revoke(PDO $db, string $subject): void
    {
        $hash = hash('sha256', $subject);
        $db->prepare('INSERT INTO apple_notification_state (subject_hash) VALUES (?) ON CONFLICT DO NOTHING')
            ->execute([$hash]);
        $db->prepare("UPDATE apple_notification_state SET consent_state = 'revoked',
            consent_event_time = GREATEST(consent_event_time, ?), updated_at = NOW()
            WHERE subject_hash = ? AND consent_state <> 'deleted'")->execute([time(), $hash]);
    }
}
