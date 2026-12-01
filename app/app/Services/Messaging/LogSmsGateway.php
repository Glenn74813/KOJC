<?php

namespace App\Services\Messaging;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Development driver: writes messages to the log instead of sending. */
class LogSmsGateway implements SmsGateway
{
    public static array $sent = [];

    public function send(string $to, string $message): string
    {
        $id = 'log-'.Str::ulid();
        self::$sent[] = compact('to', 'message', 'id');
        Log::info('SMS (log driver)', ['to' => $to, 'message' => $message]);

        return $id;
    }

    public function name(): string
    {
        return 'log';
    }
}
