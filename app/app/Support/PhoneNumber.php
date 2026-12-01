<?php

namespace App\Support;

/** Philippine mobile numbers, normalized to E.164 (+639XXXXXXXXX). */
final class PhoneNumber
{
    public static function normalize(?string $input): ?string
    {
        if ($input === null) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $input);

        $national = match (true) {
            strlen($digits) === 12 && str_starts_with($digits, '639') => substr($digits, 2),
            strlen($digits) === 11 && str_starts_with($digits, '09') => substr($digits, 1),
            strlen($digits) === 10 && str_starts_with($digits, '9') => $digits,
            default => null,
        };

        return $national === null ? null : '+63'.$national;
    }

    public static function isValid(?string $input): bool
    {
        return self::normalize($input) !== null;
    }

    /** 09171234567 style for display / SMS providers. */
    public static function toLocal(string $e164): string
    {
        return '0'.substr($e164, 3);
    }

    /** 0917***4567 — safe to show on scanner phones. */
    public static function mask(?string $e164): ?string
    {
        if (! $e164) {
            return null;
        }
        $local = self::toLocal($e164);

        return substr($local, 0, 4).'***'.substr($local, -4);
    }
}
