<?php

namespace App\Services\Sync;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** HTTP client for the cloud sync API (used by on-site servers). Bundles are streamed to/from files. */
class SyncClient
{
    /** Downloads the event bundle from the cloud into $dest. */
    public function download(string $path, string $dest): void
    {
        [$base, $prefix] = $this->base();
        $ts = (string) time();
        $response = Http::withHeaders([
            'X-Sync-Timestamp' => $ts,
            'X-Sync-Signature' => SyncBundle::signHash('GET', $prefix.$path, $ts, hash('sha256', '')),
        ])->timeout(1800)->sink($dest)->get($base.$path);

        if ($response->failed()) {
            @unlink($dest);
            throw new RuntimeException("Cloud sync GET {$path} failed: HTTP {$response->status()}");
        }
    }

    /** Uploads a bundle file to the cloud. */
    public function upload(string $path, string $file): array
    {
        [$base, $prefix] = $this->base();
        $ts = (string) time();
        $response = Http::withHeaders([
            'X-Sync-Timestamp' => $ts,
            'X-Sync-Signature' => SyncBundle::signHash('POST', $prefix.$path, $ts, hash_file('sha256', $file)),
            'Accept' => 'application/json',
        ])->timeout(1800)->withBody(Utils::streamFor(fopen($file, 'rb')), 'application/octet-stream')->post($base.$path);

        if ($response->failed()) {
            throw new RuntimeException("Cloud sync POST {$path} failed: HTTP {$response->status()} ".$response->body());
        }

        return $response->json();
    }

    private function base(): array
    {
        $base = rtrim((string) config('ems.sync.cloud_url'), '/');
        if ($base === '') {
            throw new RuntimeException('EMS_CLOUD_URL is not configured.');
        }

        return [$base, (string) (parse_url($base, PHP_URL_PATH) ?? '')];
    }
}
