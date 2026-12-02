<?php

namespace App\Services\Devices;

/**
 * Verifies WebCrypto ECDSA P-256 / SHA-256 request signatures. The phone signs
 *   METHOD \n PATH?QUERY \n TIMESTAMP_MS \n sha256_hex(BODY)
 * with a non-extractable private key created at enrollment, so a copied
 * bearer token alone cannot be used from another machine.
 */
class RequestSignature
{
    public static function canonical(string $method, string $pathWithQuery, string $timestamp, string $body): string
    {
        return strtoupper($method)."\n".$pathWithQuery."\n".$timestamp."\n".hash('sha256', $body);
    }

    /** True when $spkiBase64 is a base64 SPKI DER ECDSA P-256 public key (what the scanner PWA creates). */
    public static function isValidPublicKey(?string $spkiBase64): bool
    {
        $der = is_string($spkiBase64) ? base64_decode($spkiBase64, true) : false;
        if ($der === false || $der === '') {
            return false;
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        $details = $key === false ? false : openssl_pkey_get_details($key);

        return is_array($details) && ($details['type'] ?? null) === OPENSSL_KEYTYPE_EC
            && ($details['ec']['curve_name'] ?? null) === 'prime256v1';
    }

    /** @param string $spkiBase64 public key (SPKI DER, base64) @param string $signatureBase64 raw r||s (64 bytes) */
    public static function verify(string $spkiBase64, string $data, string $signatureBase64): bool
    {
        $raw = base64_decode($signatureBase64, true);
        $der = base64_decode($spkiBase64, true);
        if ($raw === false || strlen($raw) !== 64 || $der === false) {
            return false;
        }
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            return false;
        }

        return openssl_verify($data, self::rawToDer($raw), $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /** WebCrypto returns IEEE P1363 (r||s); OpenSSL wants an ASN.1 DER SEQUENCE. */
    public static function rawToDer(string $raw): string
    {
        $int = function (string $b): string {
            $b = ltrim($b, "\x00");
            if ($b === '' || ord($b[0]) & 0x80) {
                $b = "\x00".$b;
            }

            return "\x02".chr(strlen($b)).$b;
        };
        $seq = $int(substr($raw, 0, 32)).$int(substr($raw, 32, 32));

        return "\x30".chr(strlen($seq)).$seq;
    }
}
