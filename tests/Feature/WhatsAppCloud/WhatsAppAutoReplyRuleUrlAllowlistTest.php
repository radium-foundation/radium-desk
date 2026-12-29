<?php

namespace Tests\Feature\WhatsAppCloud;

use App\Models\AuditLog;
use App\Models\ShortLink;
use App\Models\User;
use App\Models\WhatsAppAutoReplyRule;
use App\Services\ShortLinks\ShortLinkService;
use App\Services\WhatsAppCloud\WhatsAppAutoReplyUrlAllowlist;
use App\Services\WhatsAppCloud\WhatsAppCloudQaAutoReplyService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatsAppAutoReplyRuleUrlAllowlistTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_store_rejects_typo_rdserice_host(): void
    {
        $superadmin = $this->superadmin();

        $this->actingAs($superadmin)
            ->post(route('whatsapp-cloud.auto-replies.store'), $this->rulePayload([
                'code' => 'QA-001',
                'reply_en' => 'Apply at https://rdserice.in/rd-service',
            ]))
            ->assertSessionHasErrors('reply_en');

        $this->assertSame(0, WhatsAppAutoReplyRule::query()->count());
    }

    public function test_store_accepts_rdservice_and_radiumbox_urls(): void
    {
        $superadmin = $this->superadmin();

        $this->actingAs($superadmin)
            ->post(route('whatsapp-cloud.auto-replies.store'), $this->rulePayload([
                'reply_en' => 'RD: https://rdservice.in/rd-service and shop https://www.radiumbox.com/download.',
            ]))
            ->assertRedirect(route('whatsapp-cloud.auto-replies.index'));

        $this->assertNotNull(WhatsAppAutoReplyRule::query()->where('code', 'QA-ALLOW')->first());
    }

    public function test_crud_writes_audit_logs_with_actor_and_snapshots(): void
    {
        $superadmin = $this->superadmin();

        $this->actingAs($superadmin)
            ->post(route('whatsapp-cloud.auto-replies.store'), $this->rulePayload())
            ->assertRedirect();

        $rule = WhatsAppAutoReplyRule::query()->where('code', 'QA-ALLOW')->firstOrFail();

        $this->assertTrue(
            AuditLog::query()
                ->where('event', 'whatsapp_auto_reply_rule.created')
                ->where('user_id', $superadmin->id)
                ->where('auditable_id', $rule->id)
                ->exists()
        );

        $this->actingAs($superadmin)
            ->put(route('whatsapp-cloud.auto-replies.update', $rule), $this->rulePayload([
                'reply_en' => 'Updated https://rdservice.in/rd-service',
            ]))
            ->assertRedirect();

        $updated = AuditLog::query()
            ->where('event', 'whatsapp_auto_reply_rule.updated')
            ->where('user_id', $superadmin->id)
            ->where('auditable_id', $rule->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($updated);
        $this->assertSame('English reply', $updated->old_values['reply_en'] ?? null);
        $this->assertSame('Updated https://rdservice.in/rd-service', $updated->new_values['reply_en'] ?? null);

        $this->actingAs($superadmin)
            ->post(route('whatsapp-cloud.auto-replies.toggle-approval', $rule))
            ->assertRedirect();

        $this->assertTrue(
            AuditLog::query()
                ->where('event', 'whatsapp_auto_reply_rule.approval_toggled')
                ->where('user_id', $superadmin->id)
                ->where('auditable_id', $rule->id)
                ->exists()
        );

        $this->actingAs($superadmin)
            ->delete(route('whatsapp-cloud.auto-replies.destroy', $rule))
            ->assertRedirect();

        $this->assertTrue(
            AuditLog::query()
                ->where('event', 'whatsapp_auto_reply_rule.deleted')
                ->where('user_id', $superadmin->id)
                ->where('auditable_id', $rule->id)
                ->exists()
        );
    }

    public function test_auto_reply_shortening_skips_unapproved_typo_host(): void
    {
        config(['short_links.enabled' => true]);

        $typo = 'https://rdserice.in/rd-service';
        $text = 'Please use '.$typo;

        $out = app(ShortLinkService::class)->shortenUrlsInText(
            $text,
            source: 'whatsapp_qa_auto_reply',
            shouldShortenUrl: fn (string $url): bool => app(WhatsAppAutoReplyUrlAllowlist::class)->isUrlApproved($url),
        );

        $this->assertSame($text, $out);
        $this->assertSame(0, ShortLink::query()->count());

        WhatsAppAutoReplyRule::query()->create([
            'code' => 'QA-DRIVER',
            'phase' => 'phase_1',
            'segment' => 'non_customer',
            'category' => 'Driver',
            'trigger_phrases' => ['driver link'],
            'reply_en' => $text,
            'is_approved' => true,
            'approved_at' => now(),
            'after_reply_action' => 'wait_for_customer',
        ]);

        $result = app(WhatsAppCloudQaAutoReplyService::class)->evaluate(
            'need driver link',
            'text',
            'non_customer',
            true,
        );

        $this->assertSame('reply', $result['action']);
        $this->assertStringContainsString($typo, (string) ($result['reply'] ?? ''));
        $this->assertSame(0, ShortLink::query()->count());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function rulePayload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'QA-ALLOW',
            'phase' => 'phase_1',
            'segment' => 'non_customer',
            'category' => 'Test',
            'trigger_phrases' => 'driver',
            'reply_en' => 'English reply',
            'reply_hi' => '',
            'after_reply_action' => 'wait_for_customer',
        ], $overrides);
    }

    private function superadmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        return $user;
    }
}
