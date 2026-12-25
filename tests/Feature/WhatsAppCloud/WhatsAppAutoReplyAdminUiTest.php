<?php

namespace Tests\Feature\WhatsAppCloud;

use App\Models\User;
use App\Models\WhatsAppAutoReplyRule;
use App\Models\WhatsAppCloudMessage;
use App\Services\WhatsAppCloud\WhatsAppAutoReplyUnmatchedQueryService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class WhatsAppAutoReplyAdminUiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Cache::flush();
    }

    public function test_auto_replies_index_renders_compact_table_kpi_strip_and_filters(): void
    {
        config(['short_links.enabled' => true]);

        WhatsAppAutoReplyRule::query()->create([
            'code' => 'QA-ZEBRA',
            'phase' => 'phase_1',
            'segment' => 'non_customer',
            'category' => 'Driver zebra',
            'trigger_phrases' => ['zebra driver'],
            'reply_en' => 'Zebra english reply text',
            'is_approved' => true,
            'approved_at' => now(),
            'hit_count' => 12,
            'last_hit_at' => now()->subHour(),
        ]);

        WhatsAppAutoReplyRule::query()->create([
            'code' => 'QA-OTHER',
            'phase' => 'phase_2',
            'segment' => 'existing_customer',
            'category' => 'Other',
            'trigger_phrases' => ['other'],
            'reply_en' => 'Other reply',
            'is_approved' => false,
            'hit_count' => 0,
        ]);

        $superadmin = User::factory()->create();
        $superadmin->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $this->actingAs($superadmin)
            ->get(route('whatsapp-cloud.auto-replies.index'))
            ->assertOk()
            ->assertSee('Short Links ON')
            ->assertSee('zero-hit', false)
            ->assertSee('QA-ZEBRA')
            ->assertSee('Edit', false)
            ->assertSee('Top Unmatched (7d)', false)
            ->assertSee('Dry-Test', false);

        $this->actingAs($superadmin)
            ->get(route('whatsapp-cloud.auto-replies.index', ['q' => 'zebra']))
            ->assertOk()
            ->assertSee('QA-ZEBRA')
            ->assertDontSee('QA-OTHER');

        $this->actingAs($superadmin)
            ->get(route('whatsapp-cloud.auto-replies.index', [
                'segment' => 'existing_customer',
                'approval' => 'pending',
            ]))
            ->assertOk()
            ->assertSee('QA-OTHER')
            ->assertDontSee('QA-ZEBRA');

        $this->actingAs($superadmin)
            ->get(route('whatsapp-cloud.auto-replies.index', ['sort' => 'zero_hits_first']))
            ->assertOk()
            ->assertSeeInOrder(['QA-OTHER', 'QA-ZEBRA']);
    }

    public function test_dry_test_accepts_wa_id(): void
    {
        WhatsAppAutoReplyRule::query()->create([
            'code' => 'QA-001',
            'phase' => 'phase_1',
            'segment' => 'non_customer',
            'category' => 'Driver',
            'trigger_phrases' => ['driver download'],
            'reply_en' => 'Download driver',
            'is_approved' => true,
            'approved_at' => now(),
        ]);

        $superadmin = User::factory()->create();
        $superadmin->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        $this->actingAs($superadmin)
            ->postJson(route('whatsapp-cloud.auto-replies.test'), [
                'body' => 'need driver download',
                'segment' => 'non_customer',
                'message_type' => 'text',
                'only_approved' => true,
                'wa_id' => '919876543210',
            ])
            ->assertOk()
            ->assertJsonPath('action', 'reply')
            ->assertJsonPath('rule.code', 'QA-001');
    }

    public function test_unmatched_query_service_groups_and_excludes_auto_replied_messages(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00'));

        $waId = '919111222333';

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.UNMATCHED1',
            'phone_number_id' => '100',
            'wa_id' => $waId,
            'customer_phone' => '9111122233',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Where is my RD Service driver?',
            'media_status' => 'none',
            'created_at' => now()->subDays(2),
        ]);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.UNMATCHED2',
            'phone_number_id' => '100',
            'wa_id' => $waId,
            'customer_phone' => '9111122233',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Where is my RD Service driver?',
            'media_status' => 'none',
            'created_at' => now()->subDays(1),
        ]);

        $matchedInbound = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.MATCHED',
            'phone_number_id' => '100',
            'wa_id' => '919999888777',
            'customer_phone' => '9999888777',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'pricing please',
            'media_status' => 'none',
            'created_at' => now()->subDay(),
        ]);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.AUTO',
            'phone_number_id' => '100',
            'wa_id' => '919999888777',
            'customer_phone' => '9999888777',
            'direction' => 'outbound',
            'message_type' => 'text',
            'body' => 'Auto reply body',
            'is_auto_reply' => true,
            'media_status' => 'none',
            'created_at' => $matchedInbound->created_at->copy()->addMinutes(2),
        ]);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.ACK',
            'phone_number_id' => '100',
            'wa_id' => $waId,
            'customer_phone' => '9111122233',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'ok',
            'media_status' => 'none',
            'created_at' => now()->subDay(),
        ]);

        $service = app(WhatsAppAutoReplyUnmatchedQueryService::class);

        $top = $service->topUnmatchedLastDays(7, 20);

        $this->assertNotEmpty($top);
        $driverRow = collect($top)->firstWhere('phrase', 'where is my rd service driver');
        $this->assertNotNull($driverRow);
        $this->assertSame(2, $driverRow['count']);

        $this->assertNull(collect($top)->firstWhere('phrase', 'pricing please'));
        $this->assertNull(collect($top)->firstWhere('phrase', 'ok'));

        $this->assertSame('where is my rd service driver', $service->normalizePhrase('Where is my RD Service driver?'));
        $this->assertNull($service->normalizePhrase('ok'));

        Carbon::setTestNow();
    }
}