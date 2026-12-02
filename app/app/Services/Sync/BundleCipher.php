<?php

namespace App\Services\Sync;

use RuntimeException;

/**
 * Encrypts sync bundle files at rest. A bundle carries attendee data and staff accounts (password hashes, scanner
 * PIN verifiers), so a downloaded file or a lost USB stick must be unreadable without the servers' shared
 * EMS_SYNC_SECRET. Streams in 64 KiB chunks (libsodium secretstream, XChaCha20-Poly1305): memory stays flat,
 * and any truncation or tampering fails to decrypt.
 *
 * File layout: MAGIC (8 bytes) | secretstream header | chunks, each [uint32 BE length | ciphertext].
 */
final class BundleCipher
{
    public const MAGIC = 'KEMSENC1';

    private const CHUNK = 65536;

    public static function isEncrypted(string $path): bool
    {
        $f = @fopen($path, 'rb');
        if ($f === false) {
            return false;
        }
        $head = fread($f, strlen(self::MAGIC));
        fclose($f);

        return $head === self::MAGIC;
    }

    public static function encryptFile(string $in, string $out, string $secret): void
    {
        $src = fopen($in, 'rb');
        $dst = fopen($out, 'wb');
        if ($src === false || $dst === false) {
            throw new RuntimeException('Cannot open sync bundle for encryption.');
        }
        try {
            [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push(self::key($secret));
            fwrite($dst, self::MAGIC.$header);
            $chunk = fread($src, self::CHUNK);
            do {
                $next = feof($src) ? '' : fread($src, self::CHUNK);
                $last = $next === '' || $next === false;
                $c = sodium_crypto_secretstream_xchacha20poly1305_push($state, (string) $chunk, '',
                    $last ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
                fwrite($dst, pack('N', strlen($c)).$c);
                $chunk = $next;
            } while (! $last);
        } finally {
            fclose($src);
            fclose($dst);
        }
    }

    public static function decryptFile(string $in, string $out, string $secret): void
    {
        $src = fopen($in, 'rb');
        $dst = fopen($out, 'wb');
        if ($src === false || $dst === false) {
            throw new RuntimeException('Cannot open sync bundle for decryption.');
        }
        $fail = 'Cannot decrypt the sync bundle (damaged, incomplete, or from a server with a different EMS_SYNC_SECRET). Refusing to import.';
        try {
            if (fread($src, strlen(self::MAGIC)) !== self::MAGIC) {
                throw new RuntimeException('Not an encrypted KOJC EMS sync bundle.');
            }
            $header = fread($src, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            if (strlen((string) $header) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
                throw new RuntimeException($fail);
            }
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, self::key($secret));
            $final = false;
            while (! $final) {
                $len = fread($src, 4);
                if (strlen((string) $len) !== 4) {
                    throw new RuntimeException($fail); // ended before the final chunk: truncated
                }
                $size = unpack('N', $len)[1];
                $c = $size > 0 && $size <= self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES ? fread($src, $size) : '';
                $r = strlen((string) $c) === $size ? sodium_crypto_secretstream_xchacha20poly1305_pull($state, $c) : false;
                if ($r === false) {
                    throw new RuntimeException($fail);
                }
                [$plain, $tag] = $r;
                fwrite($dst, $plain);
                $final = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
            }
            if (fread($src, 1) !== '') {
                throw new RuntimeException($fail); // data after the final chunk
            }
        } finally {
            fclose($src);
            fclose($dst);
        }
    }

    private static function key(string $secret): string
    {
        return hash_hkdf('sha256', $secret, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, 'kojc-ems sync bundle encryption v1');
    }
}
