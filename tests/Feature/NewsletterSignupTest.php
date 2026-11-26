<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NewsletterSignupTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_response_does_not_reveal_whether_an_email_is_subscribed(): void
    {
        // schema.sql does not include newsletter_subscribers yet; a temp table inside the test transaction stands in.
        DB::statement('CREATE TEMP TABLE IF NOT EXISTS newsletter_subscribers (id bigserial PRIMARY KEY, email varchar(255) UNIQUE NOT NULL, is_active boolean NOT NULL DEFAULT true, subscribed_at timestamp NULL, unsubscribed_at timestamp NULL, created_at timestamp NULL, updated_at timestamp NULL)');

        $first = $this->postJson('/api/landing/newsletter-signup', ['email' => 'reader@example.test'])->assertOk();
        $second = $this->postJson('/api/landing/newsletter-signup', ['email' => 'Reader@example.test'])->assertOk();

        $this->assertSame($first->json(), $second->json());
        $this->assertSame(1, DB::table('newsletter_subscribers')->where('email', 'reader@example.test')->count());
    }
}
