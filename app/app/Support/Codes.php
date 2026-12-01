<?php

namespace App\Support;

/** Human-friendly random codes (Crockford base32: no I, L, O, U). */
final class Codes
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public static function random(int $length): string
    {
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= self::ALPHABET[random_int(0, 31)];
        }

        return $out;
    }

    /** Normalize user-typed codes: uppercase, strip separators, fix look-alikes. */
    public static function normalize(string $code): string
    {
        $code = strtoupper(preg_replace('/[\s\-]+/', '', $code));

        return strtr($code, ['O' => '0', 'I' => '1', 'L' => '1']);
    }
}
