<?php

namespace App\Authentication\Sms;

use Illuminate\Support\Facades\Log;

// Development: writes each message to the log instead of sending it. Never use it in production (codes are logged).
class LogSms implements SmsSender
{
    public function __construct(private array $config = []) {}

    public function send(string $to, string $message): void
    {
        Log::channel($this->config['channel'] ?? null)->info('SMS (log driver, not sent)', ['to' => $to, 'message' => $message]);
    }
}
