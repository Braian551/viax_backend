<?php

final class EmailTemplate
{
    public static function publicLogoUrl($url): string
    {
        if (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            return '';
        }
        return htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    }

    public static function wrap(string $content): string
    {
        $logo = (string)env_value('EMAIL_LOGO_URL', 'https://viaxcol.online/logo.png?v=20260315');
        if (parse_url($logo, PHP_URL_SCHEME) !== 'https' || !filter_var($logo, FILTER_VALIDATE_URL)) {
            $logo = 'https://viaxcol.online/logo.png?v=20260315';
        }
        $logo = htmlspecialchars($logo, ENT_QUOTES, 'UTF-8');
        $year = date('Y');
        $styles = [
            'greeting' => 'font-size:20px;font-weight:700;color:#172b4d;margin:0 0 16px;',
            'message' => 'font-size:16px;line-height:1.6;color:#334155;margin:0 0 16px;',
            'note' => 'font-size:14px;line-height:1.5;color:#475569;margin:12px 0;',
            'code-container' => 'padding:16px;background:#e3f2fd;text-align:center;',
            'code' => 'font-size:28px;font-weight:700;letter-spacing:4px;color:#0d47a1;',
        ];
        foreach ($styles as $class => $style) {
            $content = str_replace("class='$class'", "style='$style'", $content);
        }
        return "<!DOCTYPE html><html lang='es'><head><meta charset='UTF-8'>"
            . "<meta name='viewport' content='width=device-width, initial-scale=1.0'></head>"
            . "<body style='margin:0;padding:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#172b4d;'>"
            . "<table role='presentation' width='100%' cellpadding='0' cellspacing='0' style='background:#f1f5f9;'><tr><td align='center' style='padding:20px 10px;'>"
            . "<table role='presentation' width='100%' cellpadding='0' cellspacing='0' style='max-width:640px;background:#ffffff;border:1px solid #dbe5ef;'>"
            . "<tr><td style='background:#1976d2;padding:20px 24px;color:#ffffff;'>"
            . "<img src='$logo' alt='VIAX' width='48' height='48' style='display:block;background:#ffffff;'>"
            . "<p style='font-size:22px;font-weight:700;margin:10px 0 0;color:#ffffff;'>VIAX</p></td></tr>"
            . "<tr><td style='padding:24px;color:#172b4d;font-size:16px;line-height:1.6;'>$content</td></tr>"
            . "<tr><td style='padding:16px 24px;background:#eaf2fa;color:#334155;font-size:13px;line-height:1.5;'>"
            . "Correo automático de VIAX. Si no reconoces esta solicitud, puedes ignorarla.<br>"
            . "&copy; $year VIAX Technology S.A.S. · <a href='https://viaxcol.online' style='color:#1565c0;'>viaxcol.online</a>"
            . "</td></tr></table></td></tr></table></body></html>";
    }

    public static function plainText(string $html): string
    {
        $html = preg_replace('~<(style|script|head)\b[^>]*>.*?</\1>~is', '', $html);
        // Los enlaces de acción también deben funcionar en la versión de texto.
        $html = preg_replace_callback('~<a\b[^>]*\bhref=([\'\"])(.*?)\1[^>]*>(.*?)</a>~is', static function (array $match): string {
            $url = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!preg_match('~^https?://~i', $url)) {
                return $match[3];
            }
            return $match[3] . ' (' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . ')';
        }, $html);
        $html = preg_replace('~<(br\s*/?|/p|/div|/h[1-6]|/tr)>~i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace("/\n[ \t]*\n[ \t]*\n+/", "\n\n", $text));
    }
}
