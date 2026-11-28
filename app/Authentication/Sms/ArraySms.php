<?php

namespace App\Authentication\Sms;

// Tests: keeps the messages in memory. ArraySms::$messages is a list of ['to' => …, 'message' => …];
// ArraySms::lastCode($to) pulls the newest 4–8 digit code sent to a number.
class ArraySms implements SmsSender
{
    public static array $messages = [];

    public function __construct(private array $config = []) {}

    public function send(string $to, string $message): void
    {
        self::$messages[] = ['to' => $to, 'message' => $message];
    }

    public static function lastCode(string $to): ?string
    {
        foreach (array_reverse(self::$messages) as $sent) {
            if ($sent['to'] === $to && preg_match('/\b(\d{4,8})\b/', $sent['message'], $match)) {
                return $match[1];
            }
        }

        return null;
    }

    public static function flush(): void
    {
        self::$messages = [];
    }
}
