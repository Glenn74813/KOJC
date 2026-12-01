<?php

namespace App\Console\Commands;

use App\Services\Credentials\QrCodec;
use Illuminate\Console\Command;

/**
 * Writes deterministic QR test vectors shared by Pest and the scanner's
 * Vitest suite, so PHP signing and TypeScript verification can never drift.
 */
class QrTestVectors extends Command
{
    protected $signature = 'ems:qr:vectors {--path= : default ../scanner/src/core/__fixtures__/qr-vectors.json}';

    protected $description = 'Regenerate the shared QR credential test vectors.';

    public function handle(): int
    {
        $path = $this->option('path') ?: base_path('../scanner/src/core/__fixtures__/qr-vectors.json');
        @mkdir(dirname($path), 0755, true);
        file_put_contents($path, json_encode(self::vectors(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        $this->info("Wrote {$path}");

        return self::SUCCESS;
    }

    public static function vectors(): array
    {
        $pair = sodium_crypto_sign_seed_keypair(str_repeat("\x07", 32));
        $secret = sodium_crypto_sign_secretkey($pair);
        $make = function (int $kid, int $flags, string $ticket, int $cred, int $exp) use ($secret) {
            $msg = QrCodec::message($kid, $flags, $ticket, '01jemv0000000000000000ev01', '01jemv0000000000000000sg01', $cred, $exp);

            return QrCodec::encode($msg, sodium_crypto_sign_detached($msg, $secret));
        };
        $valid = $make(1, 0, '01jemv00000000000000000t01', 1, 1893456000);
        $walkin = $make(2, QrCodec::FLAG_WALKIN, '01jemv00000000000000000t02', 3, 1893456000);
        // Flip one byte of the message part to simulate tampering.
        $raw = QrCodec::b64urlDecode(substr($valid, 3));
        $raw[10] = chr(ord($raw[10]) ^ 0xFF);
        $tampered = QrCodec::encode(substr($raw, 0, QrCodec::MESSAGE_BYTES), substr($raw, QrCodec::MESSAGE_BYTES));

        return [
            'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
            'vectors' => [
                ['name' => 'valid', 'payload' => $valid, 'valid' => true, 'kid' => 1, 'flags' => 0, 'ticket_id' => '01jemv00000000000000000t01',
                    'event_id' => '01jemv0000000000000000ev01', 'seat_group_id' => '01jemv0000000000000000sg01', 'credential_version' => 1, 'expires_at' => 1893456000],
                ['name' => 'walkin', 'payload' => $walkin, 'valid' => true, 'kid' => 2, 'flags' => 1, 'ticket_id' => '01jemv00000000000000000t02',
                    'event_id' => '01jemv0000000000000000ev01', 'seat_group_id' => '01jemv0000000000000000sg01', 'credential_version' => 3, 'expires_at' => 1893456000],
                ['name' => 'tampered', 'payload' => $tampered, 'valid' => false],
            ],
        ];
    }
}
