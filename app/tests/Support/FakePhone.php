<?php

namespace Tests\Support;

use App\Services\Devices\DeviceManager;
use App\Services\Devices\RequestSignature;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Simulates a scanner phone: P-256 key pair, enrollment and signed API calls. */
class FakePhone
{
    public string $uuid;

    public ?string $token = null;

    public ?string $deviceId = null;

    private \OpenSSLAsymmetricKey $key;

    public string $spki;

    public function __construct(private $test)
    {
        $this->uuid = (string) Str::uuid();
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $pem = openssl_pkey_get_details($this->key)['key'];
        $this->spki = trim(preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem));
    }

    public static function enrolled($test, Scenario $s, $gate = null): self
    {
        $phone = new self($test);
        [, $code] = app(DeviceManager::class)->createInvitation($s->event, $gate ?? $s->g1, null);
        $phone->enroll($code)->assertCreated();

        return $phone;
    }

    public function enroll(string $code): TestResponse
    {
        $r = $this->test->postJson('/api/device/v1/enroll', [
            'code' => $code, 'device_uuid' => $this->uuid, 'name' => 'Test phone', 'platform' => 'Android', 'app_version' => '1.0.0',
            'public_key' => $this->spki,
        ]);
        if ($r->status() === 201) {
            $this->token = $r->json('token');
            $this->deviceId = $r->json('device_id');
        }

        return $r;
    }

    public function call(string $method, string $uri, array $body = [], ?int $tsMs = null, bool $sign = true): TestResponse
    {
        $json = $method === 'GET' ? '' : json_encode($body);
        $ts = (string) ($tsMs ?? (int) floor(microtime(true) * 1000));
        $headers = ['Authorization' => 'Bearer '.$this->token, 'X-Device-Timestamp' => $ts, 'Accept' => 'application/json'];
        if ($sign) {
            openssl_sign(RequestSignature::canonical($method, $uri, $ts, $json), $der, $this->key, OPENSSL_ALGO_SHA256);
            $headers['X-Device-Signature'] = base64_encode(self::derToRaw($der));
        }

        return $method === 'GET'
            ? $this->test->withHeaders($headers)->getJson($uri)
            : $this->test->withHeaders($headers)->call($method, $uri, [], [], [], $this->server($headers), $json);
    }

    private function server(array $headers): array
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $server;
    }

    public static function derToRaw(string $der): string
    {
        $offset = 2;
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$offset + 1]);
            $int = substr($der, $offset + 2, $len);
            $out .= str_pad(ltrim($int, "\x00"), 32, "\x00", STR_PAD_LEFT);
            $offset += 2 + $len;
        }

        return $out;
    }

    public function scan(array $o): array
    {
        return $o + [
            'id' => strtolower((string) Str::ulid()),
            'input_method' => 'camera_qr',
            'direction' => 'in',
            'device_scanned_at' => (int) floor(microtime(true) * 1000),
        ];
    }
}
