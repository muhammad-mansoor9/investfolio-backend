<?php

namespace App\Authentication\Sms;

// Sends one text message. Implement it for any SMS provider and name the class in config
// authentication.sms.drivers.<name>.class (with authentication.sms.driver = <name>), or bind SmsSender in a service
// provider. Throw SmsException (or anything) when the provider refuses; the module logs it and never shows it.
interface SmsSender
{
    // $to is E.164 (+923001234567).
    public function send(string $to, string $message): void;
}
