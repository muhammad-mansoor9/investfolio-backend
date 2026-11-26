<?php

namespace App\Billing\Paddle;

use RuntimeException;

// A billing action the user cannot take right now. $reason is a stable code the app maps to its own API error.
class BillingException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function subscriptionExists(): self
    {
        return new self('subscription_exists', 'You already have a subscription. Change your plan from the billing page instead.');
    }

    public static function noSubscription(): self
    {
        return new self('no_subscription', 'You have no paid subscription.');
    }

    public static function paused(): self
    {
        return new self('subscription_paused', 'Your subscription is paused. Resume it before changing plans.');
    }

    public static function unknownPrice(): self
    {
        return new self('unknown_price', 'This plan cannot be bought online.');
    }

    public static function notYours(): self
    {
        return new self('not_yours', 'This payment belongs to another account.');
    }

    public static function noCustomer(): self
    {
        return new self('no_customer', 'You have no billing account yet.');
    }
}
