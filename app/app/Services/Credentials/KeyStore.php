<?php

namespace App\Services\Credentials;

use App\Models\SigningKey;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Ed25519 keys. Public halves live in `signing_keys`; private halves live in
 * files under config('ems.keys_path') and never touch the database.
 */
class KeyStore
{
    /** @return array{0: SigningKey, 1: string} key record + 64-byte secret key */
    public function signer(string $purpose): array
    {
        $keys = SigningKey::where('purpose', $purpose)->where('status', 'active')->orderByDesc('kid')->get();
        foreach ($keys as $key) {
            $path = $this->path($purpose, $key->kid);
            if (is_file($path)) {
                return [$key, base64_decode(trim(file_get_contents($path)))];
            }
        }

        throw new RuntimeException("No private '{$purpose}' signing key is available on this server.");
    }

    public function canSign(string $purpose): bool
    {
        try {
            $this->signer($purpose);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    public function publicKey(int $kid): ?string
    {
        $key = SigningKey::where('kid', $kid)->first();

        return $key ? base64_decode($key->public_key) : null;
    }

    public function generate(string $purpose): SigningKey
    {
        if (! in_array($purpose, SigningKey::PURPOSES, true)) {
            throw new RuntimeException("Unknown key purpose {$purpose}.");
        }
        // Key ids are embedded in QR codes and must be unique across ALL servers:
        // cloud uses 1-127, on-site servers 128-255 (main and backup share keys).
        [$min, $max] = str_starts_with((string) config('ems.origin'), 'onsite') ? [128, 255] : [1, 127];
        $kid = max($min, ((int) SigningKey::whereBetween('kid', [$min, $max])->max('kid')) + 1);
        if ($kid > $max) {
            throw new RuntimeException('Key id space exhausted for this server.');
        }
        $pair = sodium_crypto_sign_keypair();
        File::ensureDirectoryExists(config('ems.keys_path'), 0700);
        $path = $this->path($purpose, $kid);
        file_put_contents($path, base64_encode(sodium_crypto_sign_secretkey($pair)));
        chmod($path, 0600);

        return SigningKey::create([
            'kid' => $kid,
            'purpose' => $purpose,
            'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
            'status' => 'active',
            'activated_at' => now(),
        ]);
    }

    public function sign(string $purpose, string $message): array
    {
        [$key, $secret] = $this->signer($purpose);

        return [$key->kid, sodium_crypto_sign_detached($message, $secret)];
    }

    public function verify(int $kid, string $message, string $signature): bool
    {
        $public = $this->publicKey($kid);

        return $public !== null && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
            && sodium_crypto_sign_verify_detached($signature, $message, $public);
    }

    private function path(string $purpose, int $kid): string
    {
        return rtrim(config('ems.keys_path'), '/')."/{$purpose}-{$kid}.key";
    }
}
