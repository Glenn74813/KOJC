<?php

namespace App\Services\Sync;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/** HTTP client for the cloud sync API (used by on-site servers). */
class SyncClient
{
    public function get(string $path): array
    {
        return $this->send('GET', $path, '');
    }

    public function post(string $path, array $payload): array
    {
        return $this->send('POST', $path, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function send(string $method, string $path, string $body): array
    {
        $base = rtrim((string) config('ems.sync.cloud_url'), '/');
        if ($base === '') {
            throw new RuntimeException('EMS_CLOUD_URL is not configured.');
        }
        $ts = (string) time();
        $uriPath = parse_url($base, PHP_URL_PATH) ?? '';
        $response = Http::withHeaders([
            'X-Sync-Timestamp' => $ts,
            'X-Sync-Signature' => SyncBundle::sign($method, $uriPath.$path, $ts, $body),
            'Accept' => 'application/json',
        ])->timeout(300)->withBody($body, 'application/json')->send($method, $base.$path);

        if ($response->failed()) {
            throw new RuntimeException("Cloud sync {$method} {$path} failed: HTTP {$response->status()} ".$response->body());
        }

        return $response->json();
    }
}
