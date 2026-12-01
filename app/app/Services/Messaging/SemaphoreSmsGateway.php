<?php

namespace App\Services\Messaging;

use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Semaphore (semaphore.co) — Philippine SMS provider. */
class SemaphoreSmsGateway implements SmsGateway
{
    public function __construct(private string $apiKey, private string $senderName) {}

    public function send(string $to, string $message): string
    {
        $response = Http::asForm()->timeout(15)->post('https://api.semaphore.co/api/v4/messages', [
            'apikey' => $this->apiKey,
            'number' => PhoneNumber::toLocal($to),
            'message' => $message,
            'sendername' => $this->senderName,
        ]);

        if ($response->failed() || ! isset($response->json()[0]['message_id'])) {
            throw new RuntimeException('Semaphore error: '.$response->body());
        }

        return (string) $response->json()[0]['message_id'];
    }

    public function name(): string
    {
        return 'semaphore';
    }
}
