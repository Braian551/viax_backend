<?php

require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/MailProviderInterface.php';
require_once __DIR__ . '/BrevoMailProvider.php';
require_once __DIR__ . '/EmailTemplate.php';
require_once __DIR__ . '/EmailRateLimiter.php';
require_once __DIR__ . '/SecurityLogger.php';

class EmailService {
    private MailProviderInterface $provider;
    private PDO $db;
    private EmailRateLimiter $rateLimiter;
    private SecurityLogger $logger;

    public function __construct(?PDO $db = null, ?MailProviderInterface $provider = null, ?SecurityLogger $logger = null) {
        $this->logger = $logger ?: new SecurityLogger();

        $connection = $db;
        if (!$connection) {
            $database = new Database();
            $connection = $database->getConnection();
        }

        $this->db = $connection;
        $this->rateLimiter = new EmailRateLimiter($connection, $this->logger);
        $this->provider = $provider ?: $this->buildProvider();
    }

    public function sendVerificationEmail(string $email, string $token): bool {
        $safeName = $this->extractNameFromEmail($email);
        $subject = 'Verifica tu cuenta de VIAX';

        $htmlBody = $this->wrapEmailTemplate(
            "<p>Hola {$safeName},</p>\n             <p>Usa este código para verificar tu cuenta en Viax:</p>\n             <h2 style='letter-spacing:4px'>{$token}</h2>\n             <p>Este código vence en 10 minutos.</p>"
        );

        return $this->sendWithLimit('resend_verification', $email, $safeName, $subject, $htmlBody, "Código de verificación Viax: {$token}");
    }

    public function sendPasswordResetEmail(string $email, string $token): bool {
        $safeName = $this->extractNameFromEmail($email);
        $subject = 'Recupera tu contraseña de VIAX';

        $htmlBody = $this->wrapEmailTemplate(
            "<p>Hola {$safeName},</p>\n             <p>Recibimos una solicitud para restablecer tu contraseña.</p>\n             <h2 style='letter-spacing:4px'>{$token}</h2>\n             <p>Este código vence en 10 minutos.</p>\n             <p>Si no hiciste esta solicitud, ignora este mensaje.</p>"
        );

        return $this->sendWithLimit('password_reset', $email, $safeName, $subject, $htmlBody, "Código de recuperación Viax: {$token}");
    }

    public function sendAccountDeletionVerificationEmail(string $email, string $token): bool {
        $safeName = $this->extractNameFromEmail($email);
        $subject = 'Confirma la eliminación de tu cuenta de VIAX';

        $htmlBody = $this->wrapEmailTemplate(
            "<p>Hola {$safeName},</p>\n             <p>Recibimos una solicitud para eliminar tu cuenta en Viax.</p>\n             <p>Usa este código para confirmar la solicitud:</p>\n             <h2 style='letter-spacing:4px'>{$token}</h2>\n             <p>Este código vence en 10 minutos.</p>\n             <p>Si no hiciste esta solicitud, ignora este mensaje y cambia tu contraseña.</p>"
        );

        return $this->sendWithLimit('account_deletion', $email, $safeName, $subject, $htmlBody, "Código de eliminación de cuenta Viax: {$token}");
    }

    public function sendWelcomeEmail(string $email): bool {
        $safeName = $this->extractNameFromEmail($email);
        $subject = '¡Bienvenido a Viax!';

        $htmlBody = $this->wrapEmailTemplate(
            "<p>Hola {$safeName},</p>\n             <p>Tu cuenta fue creada exitosamente en Viax.</p>\n             <p>Ya puedes empezar a usar la plataforma.</p>"
        );

        return $this->sendWithLimit('registration', $email, $safeName, $subject, $htmlBody, 'Bienvenido a Viax.');
    }

    public function sendCustomEmail(
        string $email,
        string $name,
        string $subject,
        string $htmlBody,
        ?string $altBody = null,
        ?string $limitedAction = null
    ): bool {
        if (!str_contains(strtolower($htmlBody), '<html')) {
            $htmlBody = EmailTemplate::wrap($htmlBody);
        }
        if ($limitedAction !== null) {
            return $this->sendWithLimit($limitedAction, $email, $name, $subject, $htmlBody,
                $altBody ?? EmailTemplate::plainText($htmlBody));
        }
        try {
            $sent = $this->provider->send($email, $name, $subject, $htmlBody, $altBody);
            $this->logger->info('Custom email processed', [
                'email_hash' => hash('sha256', strtolower($email)),
            ]);
            return $sent;
        } catch (Throwable $exception) {
            $this->logger->error('Custom email failure', [
                'email_hash' => hash('sha256', strtolower($email)),
                'error_type' => get_class($exception),
            ]);
            return false;
        }
    }

    /**
     * Envía un resumen de viaje completado al cliente.
     * Reutiliza el layout base del servicio para mantener diseño consistente.
     */
    public function sendTripCompletedSummaryEmail(string $email, string $name, array $summary): bool {
        $safeName = trim($name) !== '' ? $name : $this->extractNameFromEmail($email);
        $safeNameHtml = htmlspecialchars($safeName, ENT_QUOTES, 'UTF-8');

        $tripIdRaw = (string)($summary['trip_id'] ?? '-');
        $origenRaw = (string)($summary['origen'] ?? 'No disponible');
        $destinoRaw = (string)($summary['destino'] ?? 'No disponible');
        $fechaRaw = (string)($summary['fecha'] ?? '');
        $fechaBogotaRaw = $this->formatDateToBogota($fechaRaw);
        $metodoPagoRaw = (string)($summary['metodo_pago'] ?? 'No especificado');

        $tripId = htmlspecialchars($tripIdRaw, ENT_QUOTES, 'UTF-8');
        $origen = htmlspecialchars($origenRaw, ENT_QUOTES, 'UTF-8');
        $destino = htmlspecialchars($destinoRaw, ENT_QUOTES, 'UTF-8');
        $fecha = htmlspecialchars($fechaBogotaRaw, ENT_QUOTES, 'UTF-8');
        $metodoPago = htmlspecialchars($metodoPagoRaw, ENT_QUOTES, 'UTF-8');

        $distanciaKm = number_format((float)($summary['distancia_km'] ?? 0), 2, ',', '.');
        $duracionMin = (int)($summary['duracion_min'] ?? 0);
        $totalCop = number_format((float)($summary['total_cop'] ?? 0), 0, ',', '.');
        $supportUrl = htmlspecialchars((string)env_value('EMAIL_SUPPORT_URL', 'https://viaxcol.online'), ENT_QUOTES, 'UTF-8');

        $isDriver = ($summary['rol'] ?? 'cliente') === 'conductor';
        $subject = $isDriver ? 'Resumen del viaje realizado en VIAX' : 'Resumen de tu viaje en VIAX';
        $totalLabel = $isDriver ? 'Valor del viaje' : 'Total del viaje';

        $htmlBody = $this->wrapEmailTemplate(
            "<p style='margin:0 0 12px 0; font-size:16px; color:#0f172a;'>Hola {$safeNameHtml},</p>\n" .
            "<p style='margin:0 0 16px 0; color:#334155;'>El viaje finalizó correctamente. Aquí tienes el resumen con sus detalles.</p>\n" .
            "<div style='border:1px solid #dbeafe; border-radius:16px; overflow:hidden; margin:0 0 16px 0;'>\n" .
            "  <div style='padding:14px 16px; background:#2196F3; color:#ffffff;'>\n" .
            "    <div style='font-size:12px; opacity:0.9; letter-spacing:0.4px; text-transform:uppercase;'>Comprobante de viaje</div>\n" .
            "    <div style='font-size:20px; font-weight:700; margin-top:4px;'>#{$tripId}</div>\n" .
            "  </div>\n" .
            "  <div style='padding:16px; background:#ffffff;'>\n" .
            "    <table role='presentation' width='100%' cellpadding='0' cellspacing='0' style='border-collapse:collapse;'>\n" .
            "      <tr>\n" .
            "        <td style='font-size:13px; color:#64748b; padding-bottom:6px;'>Origen</td>\n" .
            "        <td style='font-size:14px; color:#0f172a; text-align:right; padding-bottom:6px; font-weight:600;'>{$origen}</td>\n" .
            "      </tr>\n" .
            "      <tr>\n" .
            "        <td style='font-size:13px; color:#64748b; padding:6px 0;'>Destino</td>\n" .
            "        <td style='font-size:14px; color:#0f172a; text-align:right; padding:6px 0; font-weight:600;'>{$destino}</td>\n" .
            "      </tr>\n" .
            "      <tr>\n" .
            "        <td style='font-size:13px; color:#64748b; padding:6px 0;'>Fecha</td>\n" .
            "        <td style='font-size:14px; color:#0f172a; text-align:right; padding:6px 0; font-weight:600;'>{$fecha}</td>\n" .
            "      </tr>\n" .
            "      <tr>\n" .
            "        <td style='font-size:13px; color:#64748b; padding:6px 0;'>Distancia</td>\n" .
            "        <td style='font-size:14px; color:#0f172a; text-align:right; padding:6px 0; font-weight:600;'>{$distanciaKm} km</td>\n" .
            "      </tr>\n" .
            "      <tr>\n" .
            "        <td style='font-size:13px; color:#64748b; padding:6px 0;'>Duración</td>\n" .
            "        <td style='font-size:14px; color:#0f172a; text-align:right; padding:6px 0; font-weight:600;'>{$duracionMin} min</td>\n" .
            "      </tr>\n" .
            "      <tr>\n" .
            "        <td style='font-size:13px; color:#64748b; padding-top:6px;'>Método de pago</td>\n" .
            "        <td style='font-size:14px; color:#0f172a; text-align:right; padding-top:6px; font-weight:600;'>{$metodoPago}</td>\n" .
            "      </tr>\n" .
            "    </table>\n" .
            "  </div>\n" .
            "</div>\n" .
            "<div style='margin:0 0 18px 0; padding:16px; border-radius:14px; background:#E3F2FD; border:1px solid #BBDEFB;'>\n" .
            "  <div style='font-size:12px; text-transform:uppercase; letter-spacing:0.5px; color:#1976D2; margin-bottom:6px;'>{$totalLabel}</div>\n" .
            "  <div style='font-size:30px; line-height:1; font-weight:800; color:#0f172a;'>{$totalCop} <span style='font-size:14px; font-weight:700; color:#1976D2;'>COP</span></div>\n" .
            "</div>\n" .
            "<div style='text-align:center; margin:0 0 6px 0;'>\n" .
            "  <a href='{$supportUrl}' style='display:inline-block; background:#2196F3; color:#ffffff; text-decoration:none; padding:12px 20px; border-radius:999px; font-weight:600; font-size:14px;'>Ver ayuda y soporte</a>\n" .
            "</div>\n" .
            "<p style='margin:0; color:#475569; font-size:13px; text-align:center;'>Gracias por viajar con Viax.</p>"
        );

        $altBody =
            "Resumen de viaje Viax\n" .
            "Viaje #{$tripIdRaw}\n" .
            "Origen: {$origenRaw}\n" .
            "Destino: {$destinoRaw}\n" .
            "Fecha: {$fechaBogotaRaw}\n" .
            "Distancia: {$distanciaKm} km\n" .
            "Duración: {$duracionMin} min\n" .
            "Método de pago: {$metodoPagoRaw}\n" .
            "{$totalLabel}: {$totalCop} COP\n" .
            "Soporte: {$supportUrl}";

        if (filter_var(env_value('BREVO_ASYNC_ENABLED', false), FILTER_VALIDATE_BOOLEAN)) {
            try {
                require_once __DIR__ . '/EmailOutbox.php';
                $outbox = new EmailOutbox($this->db);
                return $outbox->enqueue('trip_completed_summary:' . $tripIdRaw . ':' . strtolower($email), [
                    'email' => $email, 'name' => $safeName, 'subject' => $subject,
                    'html' => $htmlBody, 'text' => $altBody,
                ]);
            } catch (Throwable $error) {
                $this->logger->error('No se pudo encolar el resumen de viaje', ['error_type' => get_class($error)]);
                return false;
            }
        }

        // Los cierres son eventos del servidor y se deduplican por viaje y destinatario.
        try {
            return $this->provider->send($email, $safeName, $subject, $htmlBody, $altBody);
        } catch (Throwable $error) {
            $this->logger->error('No se pudo enviar el resumen de viaje', ['error_type' => get_class($error)]);
            return false;
        }
    }

    private function sendWithLimit(
        string $action,
        string $email,
        string $name,
        string $subject,
        string $htmlBody,
        string $altBody
    ): bool {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

        try {
            $this->rateLimiter->assertAllowed($action, $ip, $email);
            $sent = $this->provider->send($email, $name, $subject, $htmlBody, $altBody);

            $this->logger->info($sent ? 'Email sent' : 'Email suppressed', [
                'action' => $action,
                'email_hash' => hash('sha256', strtolower($email)),
            ]);

            return $sent;
        } catch (Throwable $exception) {
            $this->logger->error('Email sending failure', [
                'action' => $action,
                'email_hash' => hash('sha256', strtolower($email)),
                'ip_hash' => hash('sha256', $ip),
                'error_type' => get_class($exception),
            ]);

            return false;
        }
    }

    private function buildProvider(): MailProviderInterface {
        return new BrevoMailProvider();
    }

    private function extractNameFromEmail(string $email): string {
        $name = explode('@', $email)[0] ?? 'Usuario';
        $name = preg_replace('/[^a-zA-Z0-9._-]/', '', $name);
        return $name !== '' ? $name : 'Usuario';
    }

    private function formatDateToBogota(string $rawDate): string {
        $tzBogota = new DateTimeZone('America/Bogota');
        $clean = trim($rawDate);

        if ($clean === '') {
            $now = new DateTimeImmutable('now', $tzBogota);
            return str_replace([' am', ' pm'], [' a. m.', ' p. m.'], $now->format('d/m/Y h:i a'));
        }

        try {
            // Si viene con offset/zona horaria, DateTime la respeta; si no, se asume UTC.
            if (preg_match('/(Z|[+-]\d{2}:\d{2})$/i', $clean) === 1) {
                $date = new DateTimeImmutable($clean);
            } else {
                $date = new DateTimeImmutable($clean, new DateTimeZone('UTC'));
            }

            $dateBogota = $date->setTimezone($tzBogota);
            return str_replace([' am', ' pm'], [' a. m.', ' p. m.'], $dateBogota->format('d/m/Y h:i a'));
        } catch (Throwable $e) {
            return $clean;
        }
    }

    private function wrapEmailTemplate(string $content): string {
        return EmailTemplate::wrap($content);
    }
}
