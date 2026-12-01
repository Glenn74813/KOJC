<?php

namespace App\Services\Credentials;

use Symfony\Component\Uid\Ulid;

/**
 * QR credential format v1 (see docs/qr-format.md):
 *
 *   "K1." + base64url( message || ed25519_signature )
 *   message = ver(1) kid(1) flags(1) ticket(16) event(16) seat_group(16) cred_version(2, BE) expires(4, BE unix)
 *
 * The payload carries identifiers only — never personal data. Gate access is
 * resolved from the signed event configuration downloaded by each scanner.
 */
class QrCodec
{
    public const PREFIX = 'K1.';

    public const VERSION = 1;

    public const FLAG_WALKIN = 0x01;

    public const MESSAGE_BYTES = 57;

    public static function message(
        int $kid, int $flags, string $ticketId, string $eventId, string $seatGroupId, int $credentialVersion, int $expiresAt,
    ): string {
        return pack('CCC', self::VERSION, $kid, $flags)
            .self::ulidToBinary($ticketId)
            .self::ulidToBinary($eventId)
            .self::ulidToBinary($seatGroupId)
            .pack('nN', $credentialVersion, $expiresAt);
    }

    public static function encode(string $message, string $signature): string
    {
        return self::PREFIX.self::b64urlEncode($message.$signature);
    }

    /** @return array<string, mixed>|null */
    public static function decode(string $payload): ?array
    {
        if (! str_starts_with($payload, self::PREFIX)) {
            return null;
        }
        $raw = self::b64urlDecode(substr($payload, strlen(self::PREFIX)));
        if ($raw === null || strlen($raw) !== self::MESSAGE_BYTES + SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }
        $message = substr($raw, 0, self::MESSAGE_BYTES);
        $head = unpack('Cver/Ckid/Cflags', substr($message, 0, 3));
        if ($head['ver'] !== self::VERSION) {
            return null;
        }
        $tail = unpack('ncred/Nexp', substr($message, 51, 6));

        return [
            'kid' => $head['kid'],
            'flags' => $head['flags'],
            'ticket_id' => self::binaryToUlid(substr($message, 3, 16)),
            'event_id' => self::binaryToUlid(substr($message, 19, 16)),
            'seat_group_id' => self::binaryToUlid(substr($message, 35, 16)),
            'credential_version' => $tail['cred'],
            'expires_at' => $tail['exp'],
            'message' => $message,
            'signature' => substr($raw, self::MESSAGE_BYTES),
        ];
    }

    public static function ulidToBinary(string $ulid): string
    {
        return Ulid::fromString(strtoupper($ulid))->toBinary();
    }

    public static function binaryToUlid(string $bin): string
    {
        return strtolower(Ulid::fromBinary($bin)->toBase32());
    }

    public static function b64urlEncode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function b64urlDecode(string $s): ?string
    {
        $out = base64_decode(strtr($s, '-_', '+/'), true);

        return $out === false ? null : $out;
    }
}
