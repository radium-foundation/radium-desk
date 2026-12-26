<?php

namespace Tests\Feature\WhatsAppCloud;

use App\Models\User;
use App\Models\WhatsAppAutoReplyRule;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class WhatsAppAutoRepliesAccessCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_grant_allows_full_auto_reply_admin_while_agent_stays_forbidden(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole(RolePermissionSeeder::ROLE_AGENT);

        $delegate = User::factory()->create();

        Artisan::call('whatsapp:auto-replies-access', ['--grant' => [(string) $delegate->id]]);

        $this->assertTrue($delegate->fresh()->can(RolePermissionSeeder::PERMISSION_WHATSAPP_AUTO_REPLIES_MANAGE));

        $this->actingAs($delegate)
            ->get(route('whatsapp-cloud.auto-replies.index'))
            ->assertOk();

        $this->actingAs($delegate)
            ->post(route('whatsapp-cloud.auto-replies.store'), [
                'code' => 'QA-GRANT',
                'phase' => 'phase_1',
                'segment' => 'non_customer',
                'category' => 'Test',
                'trigger_phrases' => "driver\n",
                'reply_en' => 'English reply',
                'reply_hi' => '',
                'after_reply_action' => 'wait_for_customer',
            ])
            ->assertRedirect(route('whatsapp-cloud.auto-replies.index'));

        $rule = WhatsAppAutoReplyRule::query()->where('code', 'QA-GRANT')->first();
        $this->assertNotNull($rule);

        $this->actingAs($delegate)
            ->post(route('whatsapp-cloud.auto-replies.toggle-approval', $rule))
            ->assertRedirect();

        $this->actingAs($delegate)
            ->postJson(route('whatsapp-cloud.auto-replies.test'), [
                'body' => 'need driver',
                'segment' => 'non_customer',
                'message_type' => 'text',
                'only_approved' => false,
            ])
            ->assertOk();

        $this->actingAs($delegate)
            ->put(route('whatsapp-cloud.auto-replies.update', $rule), [
                'code' => 'QA-GRANT',
                'phase' => 'phase_1',
                'segment' => 'non_customer',
                'category' => 'Test updated',
                'trigger_phrases' => "driver\n",
                'reply_en' => 'Updated english',
                'reply_hi' => '',
                'after_reply_action' => 'wait_for_customer',
            ])
            ->assertRedirect();

        $this->actingAs($delegate)
            ->delete(route('whatsapp-cloud.auto-replies.destroy', $rule))
            ->assertRedirect();

        $this->actingAs($agent)
            ->get(route('whatsapp-cloud.auto-replies.index'))
            ->assertForbidden();
    }

    public function test_revoke_restores_403_for_delegate(): void
    {
        $delegate = User::factory()->create();

        Artisan::call('whatsapp:auto-replies-access', ['--grant' => [(string) $delegate->id]]);
        $this->assertTrue($delegate->fresh()->can(RolePermissionSeeder::PERMISSION_WHATSAPP_AUTO_REPLIES_MANAGE));

        Artisan::call('whatsapp:auto-replies-access', ['--revoke' => [(string) $delegate->id]]);
        $this->assertFalse($delegate->fresh()->can(RolePermissionSeeder::PERMISSION_WHATSAPP_AUTO_REPLIES_MANAGE));

        $this->actingAs($delegate)
            ->get(route('whatsapp-cloud.auto-replies.index'))
            ->assertForbidden();
    }

    public function test_superadmin_retains_access_via_role_permission(): void
    {
        $superadmin = User::factory()->create();
        $superadmin->assignRole(RolePermissionSeeder::ROLE_SUPERADMIN);

        Artisan::call('whatsapp:auto-replies-access');

        $this->actingAs($superadmin)
            ->get(route('whatsapp-cloud.auto-replies.index'))
            ->assertOk();
    }
}