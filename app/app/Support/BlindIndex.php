<?php

namespace App\Support;

use RuntimeException;

/**
 * Keyed hashes (HMAC-SHA256) of normalized personal data so encrypted columns
 * can still be searched by exact value. The key must be identical on cloud and
 * on-site servers (EMS_BLIND_INDEX_KEY).
 */
final class BlindIndex
{
    public static function make(string $type, ?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return hash_hmac('sha256', $type.':'.$value, self::key());
    }

    public static function phone(?string $phone): ?string
    {
        return self::make('phone', PhoneNumber::normalize($phone));
    }

    public static function email(?string $email): ?string
    {
        return self::make('email', $email ? mb_strtolower(trim($email)) : null);
    }

    /** Per-event salt given to scanner phones for offline phone lookup. */
    public static function scannerSalt(string $eventId): string
    {
        return substr(hash_hmac('sha256', 'scanner-salt:'.$eventId, self::key()), 0, 32);
    }

    /** What a scanner computes locally: sha256(salt + "+639XXXXXXXXX"). */
    public static function scannerPhoneHash(string $eventId, ?string $e164): ?string
    {
        return $e164 ? hash('sha256', self::scannerSalt($eventId).$e164) : null;
    }

    private static function key(): string
    {
        $key = config('ems.blind_index_key');
        if (! $key) {
            throw new RuntimeException('EMS_BLIND_INDEX_KEY is not set.');
        }

        return $key;
    }
}
