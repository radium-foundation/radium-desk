<?php

namespace Tests\Feature\EmailInbox;

use App\Enums\IntakeChannel;
use App\Enums\IncomingEmailMessageStatus;
use App\Models\IncomingEmailMessage;
use App\Models\User;
use App\Services\IncomingEmail\EmailInboxService;
use App\Services\IncomingEmail\Gmail\GmailAccessTokenService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class EmailInboxP12LoadFixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'inbound_email.enabled' => true,
            'inbound_email.inbox.not_before' => '2026-12-11 00:00:00',
        ]);

        $this->seed(RolePermissionSeeder::class);
        $this->seed(SettingsSeeder::class);
        Cache::flush();

        $this->mock(GmailAccessTokenService::class, function ($mock): void {
            $mock->shouldReceive('tokenForMailbox')->andReturn('test-access-token');
        });
    }

    public function test_needs_reply_index_renders_threads_on_first_paint_without_defer(): void
    {
        $agent = $this->supportAgent();
        $this->seedThread('thr-paint', 'Paint subject', 'Paint Sender Unique');

        $response = $this->actingAs($agent)->get(route('email-inbox.index', ['needs_reply' => 1]));

        $response->assertOk();
        $response->assertSee('Paint Sender Unique', false);
        $response->assertDontSee('email-inbox-thread-list-skeleton', false);
        $response->assertDontSee('data-defer-hydration="1"', false);

        $cacheControl = (string) $response->headers->get('Cache-Control');
        foreach (['private', 'no-store', 'no-cache', 'must-revalidate'] as $directive) {
            $this->assertStringContainsString($directive, $cacheControl);
        }
        $this->assertStringContainsString(
            'X-Inbox-List-Partial',
            (string) $response->headers->get('Vary'),
        );
    }

    public function test_list_partial_query_returns_json_without_custom_header(): void
    {
        $agent = $this->supportAgent();
        $this->seedThread('thr-partial-query', 'Query subject', 'Query Sender');

        $response = $this->actingAs($agent)->get(route('email-inbox.index', [
            'needs_reply' => 1,
            'list_partial' => 1,
        ]));

        $response->assertOk();
        $response->assertJsonStructure(['list_html', 'needs_reply_count']);
        $this->assertStringContainsString('Query Sender', (string) $response->json('list_html'));
        $cacheControl = (string) $response->headers->get('Cache-Control');
        foreach (['private', 'no-store', 'no-cache', 'must-revalidate'] as $directive) {
            $this->assertStringContainsString($directive, $cacheControl);
        }
    }

    public function test_rendered_thread_links_omit_list_partial_query_param(): void
    {
        $agent = $this->supportAgent();
        $this->seedThread('thr-link', 'Link subject', 'Link Sender');

        $html = (string) $this->actingAs($agent)
            ->get(route('email-inbox.index', ['needs_reply' => 1]))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('list_partial=1', $html);
    }

    public function test_cached_thread_index_timestamps_survive_round_trip_for_sla_rows(): void
    {
        $agent = $this->supportAgent();
        $this->seedThread('thr-cache-ts', 'Cache ts', 'Cache Sender');

        $service = app(EmailInboxService::class);
        $service->threads(tab: 'others', needsReplyOnly: true, viewer: $agent);

        $version = (int) Cache::get('email_inbox:index_version', 1);
        $cached = Cache::get('email_inbox:thread_index:v'.$version);
        $this->assertIsArray($cached);
        $this->assertNotEmpty($cached);

        foreach (['sort_at', 'last_inbound_at'] as $key) {
            if (array_key_exists($key, $cached[0])) {
                $this->assertTrue(
                    is_string($cached[0][$key]) || $cached[0][$key] === null,
                    "Expected cached {$key} to be ISO string",
                );
            }
        }

        $payload = $service->threads(tab: 'others', needsReplyOnly: true, viewer: $agent);
        $this->assertNotEmpty($payload['threads']);
        $row = $payload['threads'][0];
        $this->assertArrayHasKey('sla_dot_class', $row);
    }

    public function test_optional_defer_shell_still_supported(): void
    {
        $agent = $this->supportAgent();
        $this->seedThread('thr-defer', 'Defer subject', 'Defer Sender');

        $shell = (string) $this->actingAs($agent)
            ->get(route('email-inbox.index', ['defer' => 1]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('email-inbox-thread-list-skeleton', $shell);
        $this->assertStringContainsString('data-defer-hydration="1"', $shell);
        $this->assertStringNotContainsString('Defer subject', $shell);
    }

    private function supportAgent(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST);

        return $user;
    }

    private function seedThread(string $threadId, string $subject, ?string $fromName = null): void
    {
        IncomingEmailMessage::query()->create([
            'intake_channel' => IntakeChannel::Email,
            'mailbox' => 'support@radiumbox.com',
            'provider' => 'fixture',
            'provider_message_id' => $threadId.'-msg',
            'thread_id' => $threadId,
            'from_email' => 'human@unknown.example',
            'from_name' => $fromName,
            'subject' => $subject,
            'preview' => 'Preview',
            'received_at' => Carbon::parse('2026-12-11 10:00:00'),
            'status' => IncomingEmailMessageStatus::NeedsReview,
            'labels' => [],
            'headers' => [],
        ]);
    }
}