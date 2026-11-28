<?php

namespace App\Authentication\Sms;

use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

// Picks the SmsSender: config authentication.sms.driver names an entry of authentication.sms.drivers. Built in:
// twilio, log, array; any other entry needs 'class' (an SmsSender, built by the container with ['config' => entry]).
// An app may also bind SmsSender itself; that binding wins.
class SmsManager
{
    private const BUILT_IN = ['twilio' => TwilioSms::class, 'log' => LogSms::class, 'array' => ArraySms::class];

    public function __construct(private Container $container) {}

    public function sender(?string $driver = null): SmsSender
    {
        $driver ??= (string) config('authentication.sms.driver', 'log');
        $config = (array) config("authentication.sms.drivers.{$driver}", []);
        $class = $config['class'] ?? self::BUILT_IN[$driver] ?? null;

        if (! $class || ! is_subclass_of($class, SmsSender::class)) {
            throw new InvalidArgumentException("SMS driver [{$driver}] is not defined or does not implement ".SmsSender::class.'.');
        }

        return $this->container->make($class, ['config' => $config]);
    }
}
