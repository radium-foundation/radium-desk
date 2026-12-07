<?php

namespace Tests\Feature\Integrations;

use App\Models\ExternalCustomerCommunication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExternalCustomerCommunicationIngestTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-spoke-integration-token';

    protected function setUp(): void
    {
        parent::setUp();

        config(['spoke_integration.tokens' => [self::TOKEN]]);
    }

    public function test_authenticated_post_creates_a_row_and_duplicate_key_is_idempotent(): void
    {
        $payload = $this->payload();

        $created = $this->postJson(
            '/api/integrations/v1/customer-communications',
            $payload,
            ['Authorization' => 'Bearer '.self::TOKEN],
        );

        $created->assertCreated();
        $created->assertJsonPath('idempotent', false);
        $created->assertJsonPath('data.idempotency_key', $payload['idempotency_key']);
        $created->assertJsonPath('data.source_site', 'radiumbox.com');
        $created->assertJsonPath('data.status', 'sent');
        $this->assertSame(1, ExternalCustomerCommunication::query()->count());

        $id = $created->json('data.id');

        $duplicate = $this->postJson(
            '/api/integrations/v1/customer-communications',
            $payload,
            ['Authorization' => 'Bearer '.self::TOKEN],
        );

        $duplicate->assertOk();
        $duplicate->assertJsonPath('idempotent', true);
        $duplicate->assertJsonPath('data.id', $id);
        $this->assertSame(1, ExternalCustomerCommunication::query()->count());
        $this->assertDatabaseHas('external_customer_communications', [
            'id' => $id,
            'idempotency_key' => $payload['idempotency_key'],
            'order_reference' => 'RB1001',
            'channel' => 'email',
            'event_type' => 'order_confirmation',
        ]);
    }

    public function test_unauthenticated_post_is_rejected(): void
    {
        $this->postJson('/api/integrations/v1/customer-communications', $this->payload())
            ->assertUnauthorized();

        $this->postJson(
            '/api/integrations/v1/customer-communications',
            $this->payload(),
            ['Authorization' => 'Bearer wrong-token'],
        )->assertUnauthorized();

        config(['spoke_integration.tokens' => []]);

        $this->postJson(
            '/api/integrations/v1/customer-communications',
            $this->payload(),
            ['Authorization' => 'Bearer '.self::TOKEN],
        )->assertUnauthorized();

        $this->assertSame(0, ExternalCustomerCommunication::query()->count());
    }

    public function test_invalid_payload_is_rejected_without_inserting(): void
    {
        $payload = $this->payload([
            'source_site' => 'example.com',
            'status' => 'failed',
            'failure_reason' => null,
        ]);

        $this->postJson(
            '/api/integrations/v1/customer-communications',
            $payload,
            ['Authorization' => 'Bearer '.self::TOKEN],
        )->assertUnprocessable();

        $this->assertSame(0, ExternalCustomerCommunication::query()->count());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'idempotency_key' => 'rb-email-order-confirmation-1',
            'source_site' => 'radiumbox.com',
            'order_reference' => 'RB1001',
            'customer_phone' => '9876543210',
            'customer_email' => 'buyer@example.com',
            'channel' => 'email',
            'event_type' => 'order_confirmation',
            'subject_or_template' => 'Order confirmation',
            'recipient' => 'buyer@example.com',
            'status' => 'sent',
            'failure_reason' => null,
            'preview' => 'Your RadiumBox order is confirmed.',
            'sent_at' => '2026-12-07T11:00:00+05:30',
            'metadata' => ['template_id' => 'order_confirmation_v1'],
        ], $overrides);
    }
}
