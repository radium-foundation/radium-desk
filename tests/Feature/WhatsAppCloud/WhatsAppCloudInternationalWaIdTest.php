<?php

namespace Tests\Feature\WhatsAppCloud;

use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Services\WhatsAppCloud\WhatsAppCloudClient;
use App\Services\WhatsAppCloud\WhatsAppCloudCustomerPhoneMatcher;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use App\Services\WhatsAppCloud\WhatsAppCloudPhoneNormalizer;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppCloudInternationalWaIdTest extends TestCase
{
    use RefreshDatabase;

    private const SINGAPORE_WA_ID = '6592973016';

    private const INDIAN_WA_ID = '918099744244';

    private const INDIAN_LOCAL = '8099744244';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.inbox_not_before' => null,
            'whatsapp_cloud.phone_number_id' => '555666777',
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'graph-token',
            'whatsapp_cloud.waba_id' => '',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_reply_to_ten_digit_international_thread_keeps_wa_id_and_clears_needs_reply(): void
    {
        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'messages' => [['id' => 'wamid.SG.OUT']],
            ], 200),
        ]);

        $agent = $this->agent();
        $this->seedInbound(
            self::SINGAPORE_WA_ID,
            'wamid.SG.IN',
            'Need a charger',
            now()->subHour(),
            'Singapore Buyer',
            self::SINGAPORE_WA_ID,
        );

        $inbox = app(WhatsAppCloudInboxService::class);
        $normalizer = app(WhatsAppCloudPhoneNormalizer::class);

        $this->assertSame(self::SINGAPORE_WA_ID, $normalizer->customerPhoneFromWaId(self::SINGAPORE_WA_ID));
        $this->assertTrue($inbox->within24HourReplyWindow(self::SINGAPORE_WA_ID));
        $this->assertSame(
            '+6592973016',
            $inbox->formatDisplayPhone(self::SINGAPORE_WA_ID, self::SINGAPORE_WA_ID),
        );

        $this->actingAs($agent)
            ->post(route('whatsapp-cloud.threads.reply', self::SINGAPORE_WA_ID), [
                'body' => 'Replying from Desk',
            ])
            ->assertRedirect();

        Http::assertSent(function ($request): bool {
            $json = $request->data();

            return str_contains($request->url(), '/messages')
                && ($json['to'] ?? null) === self::SINGAPORE_WA_ID
                && ($json['to'] ?? null) !== '916592973016';
        });

        $this->assertDatabaseHas('whatsapp_cloud_messages', [
            'wamid' => 'wamid.SG.OUT',
            'wa_id' => self::SINGAPORE_WA_ID,
            'customer_phone' => self::SINGAPORE_WA_ID,
            'direction' => 'outbound',
            'body' => 'Replying from Desk',
        ]);
        $this->assertSame(0, WhatsAppCloudMessage::query()->where('wa_id', '916592973016')->count());

        $thread = $inbox->threadMessages(self::SINGAPORE_WA_ID);
        $this->assertCount(2, $thread['messages']);
        $this->assertEqualsCanonicalizing(
            ['Need a charger', 'Replying from Desk'],
            array_column($thread['messages'], 'body'),
        );

        $this->assertSame(
            self::SINGAPORE_WA_ID,
            app(WhatsAppCloudCustomerPhoneMatcher::class)->resolveWaId(self::SINGAPORE_WA_ID),
        );

        $needsReply = $inbox->threads(
            tab: 'unknown',
            needsReplyOnly: true,
            preferredWaId: self::SINGAPORE_WA_ID,
            inferTabFromPreferredWaId: true,
        );
        $this->assertSame(0, $needsReply['needs_reply_count']);
        $this->assertFalse(collect($needsReply['threads'])->contains(
            fn (array $row): bool => $row['wa_id'] === self::SINGAPORE_WA_ID && $row['needs_reply'] === true,
        ));

        $html = (string) $this->actingAs($agent)
            ->get(route('whatsapp-cloud.inbox', ['wa_id' => self::SINGAPORE_WA_ID]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Need a charger', $html);
        $this->assertStringContainsString('Replying from Desk', $html);
        $this->assertStringContainsString('+6592973016', $html);
        $this->assertStringNotContainsString('+91 65929 73016', $html);
        $this->assertStringContainsString('No conversations in this tab.', $html);
        $this->assertStringNotContainsString('wa-inbox-unread-dot', $html);
        $this->assertStringNotContainsString('wa-inbox-needs-reply-count', $html);
    }

    public function test_twelve_digit_indian_thread_still_sends_and_displays_with_country_grouping(): void
    {
        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'messages' => [['id' => 'wamid.IN.OUT']],
            ], 200),
        ]);

        $agent = $this->agent();
        $this->seedInbound(
            self::INDIAN_WA_ID,
            'wamid.IN.IN',
            'Indian hello',
            now()->subMinutes(30),
            'Indian Buyer',
            self::INDIAN_LOCAL,
        );

        $this->actingAs($agent)
            ->post(route('whatsapp-cloud.threads.reply', self::INDIAN_WA_ID), [
                'body' => 'Indian reply',
            ])
            ->assertRedirect();

        Http::assertSent(function ($request): bool {
            $json = $request->data();

            return str_contains($request->url(), '/messages')
                && ($json['to'] ?? null) === self::INDIAN_WA_ID;
        });

        $this->assertDatabaseHas('whatsapp_cloud_messages', [
            'wamid' => 'wamid.IN.OUT',
            'wa_id' => self::INDIAN_WA_ID,
            'customer_phone' => self::INDIAN_LOCAL,
            'direction' => 'outbound',
            'body' => 'Indian reply',
        ]);

        $this->assertSame(
            '+91 80997 44244',
            app(WhatsAppCloudInboxService::class)->formatDisplayPhone(self::INDIAN_WA_ID, self::INDIAN_LOCAL),
        );

        $html = (string) $this->actingAs($agent)
            ->get(route('whatsapp-cloud.inbox', ['wa_id' => self::INDIAN_WA_ID, 'needs_reply' => '0']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('+91 80997 44244', $html);
        $this->assertStringContainsString('Indian hello', $html);
        $this->assertStringContainsString('Indian reply', $html);
    }

    public function test_raw_ten_digit_indian_local_without_existing_wa_id_row_still_prefixes_91(): void
    {
        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'messages' => [['id' => 'wamid.LOCAL.OUT']],
            ], 200),
        ]);

        $this->assertSame(0, WhatsAppCloudMessage::query()->where('wa_id', self::INDIAN_LOCAL)->count());

        $record = app(WhatsAppCloudClient::class)->sendText(self::INDIAN_LOCAL, 'Order follow up');

        $this->assertSame(self::INDIAN_WA_ID, $record->wa_id);
        $this->assertSame(self::INDIAN_LOCAL, $record->customer_phone);

        Http::assertSent(function ($request): bool {
            $json = $request->data();

            return str_contains($request->url(), '/messages')
                && ($json['to'] ?? null) === self::INDIAN_WA_ID;
        });
    }

    public function test_existing_ten_digit_wa_id_is_preserved_without_the_thread_flag(): void
    {
        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'messages' => [['id' => 'wamid.SG.SAFETY']],
            ], 200),
        ]);

        $this->seedInbound(
            self::SINGAPORE_WA_ID,
            'wamid.SG.SAFETY.IN',
            'Already on file',
            now()->subMinutes(5),
            'Singapore Buyer',
            self::SINGAPORE_WA_ID,
        );

        $record = app(WhatsAppCloudClient::class)->sendText(self::SINGAPORE_WA_ID, 'Safety net reply');

        $this->assertSame(self::SINGAPORE_WA_ID, $record->wa_id);

        Http::assertSent(function ($request): bool {
            $json = $request->data();

            return str_contains($request->url(), '/messages')
                && ($json['to'] ?? null) === self::SINGAPORE_WA_ID;
        });
    }

    private function agent(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $user;
    }

    private function seedInbound(
        string $waId,
        string $wamid,
        string $body,
        Carbon $at,
        string $contactName,
        string $customerPhone,
    ): void {
        Carbon::setTestNow($at);

        WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '100',
            'wa_id' => $waId,
            'customer_phone' => $customerPhone,
            'contact_name' => $contactName,
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => $body,
            'media_status' => 'none',
            'delivery_status' => 'received',
            'created_at' => $at,
            'updated_at' => $at,
        ]);

        Carbon::setTestNow();
    }
}
