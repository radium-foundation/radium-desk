<?php

namespace Tests\Feature\Webhooks;

use App\Jobs\SyncWhatsAppCloudMediaJob;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MetaWhatsAppWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const APP_SECRET = 'meta-app-secret-test';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.app_secret' => self::APP_SECRET,
            'whatsapp_cloud.verify_token' => 'verify-token-test',
            'whatsapp_cloud.phone_number_id' => '100200300',
            'whatsapp_cloud.media_queue' => 'maintenance',
        ]);
    }

    public function test_get_challenge_valid_verify_token(): void
    {
        $this->get('/api/webhooks/meta-whatsapp?hub_mode=subscribe&hub_challenge=12345&hub_verify_token=verify-token-test')
            ->assertOk()
            ->assertSee('12345');
    }

    public function test_get_challenge_invalid_verify_token(): void
    {
        $this->get('/api/webhooks/meta-whatsapp?hub_mode=subscribe&hub_challenge=12345&hub_verify_token=wrong')
            ->assertForbidden();
    }

    public function test_post_rejects_missing_signature(): void
    {
        $this->postJson('/api/webhooks/meta-whatsapp', ['object' => 'whatsapp_business_account'])
            ->assertForbidden();
    }

    public function test_post_rejects_invalid_signature(): void
    {
        $body = json_encode(['object' => 'whatsapp_business_account'], JSON_THROW_ON_ERROR);

        $this->call(
            'POST',
            '/api/webhooks/meta-whatsapp',
            [],
            [],
            [],
            [
                'HTTP_X-Hub-Signature-256' => 'sha256=deadbeef',
                'HTTP_CONTENT_TYPE' => 'application/json',
            ],
            $body,
        )->assertForbidden();
    }

    public function test_post_accepts_valid_signature_for_text_and_is_idempotent(): void
    {
        Queue::fake();

        $payload = $this->inboundTextPayload('wamid.TEXT1', '919876543210', 'Hello Desk');
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        $this->signedPost($body)->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame(1, WhatsAppCloudMessage::query()->count());

        $message = WhatsAppCloudMessage::query()->first();
        $this->assertNotNull($message);
        $this->assertSame('wamid.TEXT1', $message->wamid);
        $this->assertSame('inbound', $message->direction);
        $this->assertSame('9876543210', $message->customer_phone);
        $this->assertSame('Hello Desk', $message->body);
        $this->assertSame('received', $message->delivery_status);

        $this->signedPost($body)->assertOk();
        $this->assertSame(1, WhatsAppCloudMessage::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_inbound_image_dispatches_media_sync_job_on_maintenance_queue(): void
    {
        Queue::fake();

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '100200300'],
                        'messages' => [[
                            'from' => '919876543210',
                            'id' => 'wamid.IMG1',
                            'timestamp' => '1700000000',
                            'type' => 'image',
                            'image' => [
                                'id' => 'media-1',
                                'mime_type' => 'image/jpeg',
                                'sha256' => 'abc',
                                'caption' => 'photo',
                            ],
                        ]],
                    ],
                ]],
            ]],
        ];

        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $this->signedPost($body)->assertOk();

        Queue::assertPushed(SyncWhatsAppCloudMediaJob::class, function (SyncWhatsAppCloudMediaJob $job): bool {
            return $job->queue === 'maintenance';
        });

        $message = WhatsAppCloudMessage::query()->where('wamid', 'wamid.IMG1')->first();
        $this->assertNotNull($message);
        $this->assertSame('pending', $message->media_status);
        $this->assertSame('media-1', $message->media_id);
    }

    public function test_inbound_image_from_spam_contact_sets_ignored_media_and_skips_sync_job(): void
    {
        Queue::fake();

        WhatsAppCloudContact::query()->create([
            'wa_id' => '919876543210',
            'customer_phone' => '9876543210',
            'is_spam' => true,
        ]);

        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '100200300'],
                        'messages' => [[
                            'from' => '919876543210',
                            'id' => 'wamid.SPAMIMG',
                            'timestamp' => '1700000000',
                            'type' => 'image',
                            'image' => [
                                'id' => 'media-spam',
                                'mime_type' => 'image/jpeg',
                                'sha256' => 'abc',
                            ],
                        ]],
                    ],
                ]],
            ]],
        ];

        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $this->signedPost($body)->assertOk();

        $message = WhatsAppCloudMessage::query()->where('wamid', 'wamid.SPAMIMG')->first();
        $this->assertNotNull($message);
        $this->assertSame('ignored', $message->media_status);
        $this->assertSame('media-spam', $message->media_id);

        Queue::assertNotPushed(SyncWhatsAppCloudMediaJob::class);
    }

    public function test_status_webhook_updates_delivery_fields(): void
    {
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.OUT1',
            'phone_number_id' => '100200300',
            'wa_id' => '919876543210',
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'hi',
            'media_status' => 'none',
            'delivery_status' => 'sent',
        ]);

        foreach (['delivered' => 'delivered_at', 'read' => 'read_at'] as $status => $column) {
            $payload = $this->statusPayload('wamid.OUT1', $status, 1700000100);
            $this->signedPost(json_encode($payload, JSON_THROW_ON_ERROR))->assertOk();
        }

        $message = WhatsAppCloudMessage::query()->where('wamid', 'wamid.OUT1')->firstOrFail();
        $this->assertSame('read', $message->delivery_status);
        $this->assertNotNull($message->delivered_at);
        $this->assertNotNull($message->read_at);

        $failedPayload = $this->statusPayload('wamid.OUT1', 'failed', 1700000200, [
            ['code' => 131000, 'title' => 'Fail', 'message' => 'Something broke'],
        ]);
        $this->signedPost(json_encode($failedPayload, JSON_THROW_ON_ERROR))->assertOk();

        $message->refresh();
        $this->assertSame('failed', $message->delivery_status);
        $this->assertSame('131000', $message->error_code);
        $this->assertSame('Something broke', $message->error_message);
    }

    public function test_post_returns_disabled_without_processing_when_feature_flag_off(): void
    {
        config(['whatsapp_cloud.enabled' => false]);

        $this->postJson('/api/webhooks/meta-whatsapp', ['object' => 'whatsapp_business_account'])
            ->assertOk()
            ->assertExactJson(['status' => 'disabled']);

        $this->assertSame(0, WhatsAppCloudMessage::query()->count());
    }

    private function signedPost(string $body): \Illuminate\Testing\TestResponse
    {
        return $this->call(
            'POST',
            '/api/webhooks/meta-whatsapp',
            [],
            [],
            [],
            [
                'HTTP_X-Hub-Signature-256' => $this->signatureFor($body),
                'HTTP_CONTENT_TYPE' => 'application/json',
            ],
            $body,
        );
    }

    private function signatureFor(string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $body, self::APP_SECRET);
    }

    /**
     * @return array<string, mixed>
     */
    private function inboundTextPayload(string $wamid, string $from, string $text): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '100200300'],
                        'contacts' => [[
                            'wa_id' => $from,
                            'profile' => ['name' => 'Test User'],
                        ]],
                        'messages' => [[
                            'from' => $from,
                            'id' => $wamid,
                            'timestamp' => '1700000000',
                            'type' => 'text',
                            'text' => ['body' => $text],
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    /**
     * @param  list<array<string, mixed>>|null  $errors
     * @return array<string, mixed>
     */
    private function statusPayload(string $wamid, string $status, int $timestamp, ?array $errors = null): array
    {
        $statusRow = [
            'id' => $wamid,
            'status' => $status,
            'timestamp' => (string) $timestamp,
            'recipient_id' => '919876543210',
        ];
        if ($errors !== null) {
            $statusRow['errors'] = $errors;
        }

        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => '100200300'],
                        'statuses' => [$statusRow],
                    ],
                ]],
            ]],
        ];
    }
}