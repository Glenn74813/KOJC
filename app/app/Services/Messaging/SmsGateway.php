<?php

namespace App\Services\Messaging;

/** Swappable SMS provider. Numbers are E.164 (+639XXXXXXXXX). */
interface SmsGateway
{
    /** @return string provider message id */
    public function send(string $to, string $message): string;

    public function name(): string;
}
