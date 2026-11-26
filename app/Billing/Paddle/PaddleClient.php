<?php

namespace App\Billing\Paddle;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

// Paddle Billing API (https://developer.paddle.com/api-reference). Returns the "data" object of each response.
class PaddleClient
{
    public function getSubscription(string $subscriptionId): array
    {
        return $this->send('GET', "/subscriptions/{$subscriptionId}");
    }

    /** @return list<array> the customer's subscriptions in one of $statuses */
    public function listSubscriptions(string $customerId, array $statuses): array
    {
        return $this->send('GET', '/subscriptions', query: ['customer_id' => $customerId, 'status' => implode(',', $statuses), 'per_page' => 50]);
    }

    public function getTransaction(string $transactionId): array
    {
        return $this->send('GET', "/transactions/{$transactionId}");
    }

    public function cancelAtPeriodEnd(string $subscriptionId): array
    {
        return $this->send('POST', "/subscriptions/{$subscriptionId}/cancel", ['effective_from' => 'next_billing_period']);
    }

    public function cancelImmediately(string $subscriptionId): array
    {
        return $this->send('POST', "/subscriptions/{$subscriptionId}/cancel", ['effective_from' => 'immediately']);
    }

    public function resumeImmediately(string $subscriptionId): array
    {
        return $this->send('POST', "/subscriptions/{$subscriptionId}/resume", ['effective_from' => 'immediately']);
    }

    // Drops a scheduled cancel or pause.
    public function removeScheduledChange(string $subscriptionId): array
    {
        return $this->send('PATCH', "/subscriptions/{$subscriptionId}", ['scheduled_change' => null]);
    }

    public function changePrice(string $subscriptionId, string $priceId): array
    {
        return $this->send('PATCH', "/subscriptions/{$subscriptionId}", [
            'items' => [['price_id' => $priceId, 'quantity' => 1]],
            'proration_billing_mode' => 'prorated_immediately',
        ]);
    }

    public function applyDiscount(string $subscriptionId, string $discountId): array
    {
        return $this->send('PATCH', "/subscriptions/{$subscriptionId}", [
            'discount' => ['id' => $discountId, 'effective_from' => 'next_billing_period'],
        ]);
    }

    public function portalUrl(string $customerId, array $subscriptionIds): string
    {
        $data = $this->send('POST', "/customers/{$customerId}/portal-sessions", ['subscription_ids' => array_values($subscriptionIds)]);

        return $data['urls']['general']['overview'] ?? throw new PaddleException('The billing portal is unavailable. Please try again later.');
    }

    public function invoiceUrl(string $transactionId): string
    {
        return $this->send('GET', "/transactions/{$transactionId}/invoice")['url']
            ?? throw new PaddleException('The invoice is not available yet.');
    }

    private function send(string $method, string $path, ?array $body = null, array $query = []): array
    {
        $apiKey = (string) config('paddle.api_key');

        if ($apiKey === '') {
            throw new PaddleException('Online payments are not configured.');
        }

        $baseUrl = config('paddle.environment') === 'production' ? 'https://api.paddle.com' : 'https://sandbox-api.paddle.com';

        try {
            $response = Http::baseUrl($baseUrl)
                ->withToken($apiKey)
                ->acceptJson()
                ->timeout(10)
                ->send($method, $path.($query ? '?'.http_build_query($query) : ''), $body === null ? [] : ['json' => $body]);
        } catch (ConnectionException $e) {
            Log::warning('Paddle unreachable', ['path' => $path, 'message' => $e->getMessage()]);

            throw new PaddleException('The payment provider could not be reached. Please try again.');
        }

        if ($response->failed()) {
            Log::warning('Paddle request failed', [
                'method' => $method,
                'path' => $path,
                'status' => $response->status(),
                'code' => $response->json('error.code'),
                'detail' => $response->json('error.detail'),
            ]);

            throw new PaddleException('The payment provider refused the request. Please try again later.', $response->status());
        }

        return $response->json('data') ?? [];
    }
}
