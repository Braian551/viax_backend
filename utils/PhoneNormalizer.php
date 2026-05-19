<?php

class PhoneNormalizer
{
    public static function normalize(?string $phone, string $defaultDialCode = '+57'): ?string
    {
        $value = trim((string)$phone);
        if ($value === '') {
            return null;
        }

        if (strpos($value, '+') === 0) {
            $digits = preg_replace('/\D+/', '', $value);
            return $digits === '' ? null : '+' . $digits;
        }

        if (strpos($value, '00') === 0) {
            $digits = preg_replace('/\D+/', '', substr($value, 2));
            return $digits === '' ? null : '+' . $digits;
        }

        $digits = preg_replace('/\D+/', '', $value);
        $dialDigits = preg_replace('/\D+/', '', $defaultDialCode);

        if ($digits === '' || $dialDigits === '') {
            return null;
        }

        if (strpos($digits, $dialDigits) === 0 && strlen($digits) > strlen($dialDigits) + 6) {
            return '+' . $digits;
        }

        return '+' . $dialDigits . $digits;
    }
}
