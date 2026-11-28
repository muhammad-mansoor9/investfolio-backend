<?php

namespace App\Authentication\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

// Twilio Programmable Messaging (REST API, no SDK). Config authentication.sms.drivers.twilio: sid, token, and either
// from (a Twilio number in E.164) or messaging_service_sid (MG…, recommended: sender pools, alphanumeric IDs).
class TwilioSms implements SmsSender
{
    public function __construct(private array $config) {}

    public function send(string $to, string $message): void
    {
        $sid = (string) ($this->config['sid'] ?? '');
        $token = (string) ($this->config['token'] ?? '');
        $service = (string) ($this->config['messaging_service_sid'] ?? '');
        $from = (string) ($this->config['from'] ?? '');

        if ($sid === '' || $token === '' || ($service === '' && $from === '')) {
            throw new SmsException('Twilio is not configured: set sid, token and from or messaging_service_sid.');
        }

        try {
            $response = Http::asForm()
                ->withBasicAuth($sid, $token)
                ->timeout((int) ($this->config['timeout'] ?? 10))
                ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json", array_filter([
                    'To' => $to,
                    'Body' => $message,
                    'MessagingServiceSid' => $service ?: null,
                    'From' => $service === '' ? $from : null,
                ]));
        } catch (ConnectionException $e) {
            throw new SmsException('Twilio unreachable: '.$e->getMessage(), 0, $e);
        }

        if ($response->failed()) {
            throw new SmsException('Twilio refused the message: '.$response->status().' '.$response->json('code').' '.$response->json('message'));
        }
    }
}
