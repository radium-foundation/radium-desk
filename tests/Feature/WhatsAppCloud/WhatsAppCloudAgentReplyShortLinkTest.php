<?php

namespace Tests\Feature\WhatsAppCloud;

use App\Models\ShortLink;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Services\ShortLinks\ShortLinkService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppCloudAgentReplyShortLinkTest extends TestCase
{
    use RefreshDatabase;

    private const WA_ID = '919876543210';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.inbox_not_before' => null,
            'whatsapp_cloud.phone_number_id' => '555666777',
            'whatsapp_cloud.graph_version' => 'v25.0',
            'whatsapp_cloud.access_token' => 'graph-token',
            'short_links.enabled' => true,
        ]);
    }

    public function test_reply_shortens_urls_in_outbound_agent_text(): void
    {
        $downloadUrl = 'https://radiumbox.com/download';
        $service = app(ShortLinkService::class);
        $service->upsert([
            'slug' => 'F3em',
            'target_url' => $downloadUrl,
            'source' => 'manual',
            'is_static' => true,
            'is_active' => true,
        ]);

        Http::fake([
            'graph.facebook.com/v25.0/555666777/messages' => Http::response([
                'messages' => [['id' => 'wamid.SHORTEN']],
            ], 200),
        ]);

        $user = User::factory()->create();
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.IN.SHORT',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'contact_name' => 'Customer',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Need link',
            'is_auto_reply' => false,
            'media_status' => 'none',
            'delivery_status' => 'delivered',
            'created_at' => now()->subHour(),
        ]);

        $body = "Your request is complete.\n\nInstall from:\n{$downloadUrl}";

        $this->actingAs($user)
            ->postJson(route('whatsapp-cloud.threads.reply', self::WA_ID), ['body' => $body])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseHas('whatsapp_cloud_messages', [
            'wamid' => 'wamid.SHORTEN',
            'body' => 'Your request is complete.'."\n\n".'Install from:'."\n".'https://ra8.in/F3em',
        ]);

        Http::assertSent(function ($request): bool {
            $payload = $request->data();
            $textBody = (string) data_get($payload, 'text.body', '');

            return str_contains($request->url(), '/messages')
                && str_contains($textBody, 'https://ra8.in/F3em')
                && str_contains($textBody, "complete.\n\nInstall");
        });

        $this->assertSame(1, ShortLink::query()->count());
    }
}