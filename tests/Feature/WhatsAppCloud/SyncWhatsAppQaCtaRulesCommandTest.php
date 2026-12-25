<?php

namespace Tests\Feature\WhatsAppCloud;

use App\Models\WhatsAppAutoReplyRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SyncWhatsAppQaCtaRulesCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_and_second_run_are_idempotent_without_duplicates(): void
    {
        WhatsAppAutoReplyRule::query()->create([
            'code' => 'QA-208',
            'phase' => 'phase_2',
            'segment' => 'existing_customer',
            'category' => 'Orders',
            'trigger_phrases' => ['where is my order', 'Help With Order'],
            'reply_en' => 'Order help',
            'is_approved' => true,
        ]);

        $this->artisan('whatsapp:sync-qa-cta-rules', ['--dry-run' => true])
            ->assertSuccessful();

        $this->artisan('whatsapp:sync-qa-cta-rules')
            ->assertSuccessful();

        $rule = WhatsAppAutoReplyRule::query()->where('code', 'QA-208')->first();
        $this->assertNotNull($rule);
        $phrases = is_array($rule->trigger_phrases) ? $rule->trigger_phrases : [];
        $this->assertContains('i need help with order', $phrases);
        $this->assertSame(
            count($phrases),
            count(array_unique(array_map(
                static fn (mixed $phrase): string => mb_strtolower((string) $phrase, 'UTF-8'),
                $phrases,
            ))),
        );

        $this->artisan('whatsapp:sync-qa-cta-rules')
            ->assertSuccessful();

        $this->assertSame(count($phrases), count($rule->fresh()->trigger_phrases ?? []));
    }

    public function test_creates_forgot_transaction_id_rules_when_missing(): void
    {
        $this->artisan('whatsapp:sync-qa-cta-rules')
            ->assertSuccessful();

        $phaseOne = WhatsAppAutoReplyRule::query()->where('code', 'QA-020')->first();
        $phaseTwo = WhatsAppAutoReplyRule::query()->where('code', 'QA-211')->first();

        $this->assertNotNull($phaseOne);
        $this->assertNotNull($phaseTwo);
        $this->assertTrue($phaseOne->is_approved);
        $this->assertTrue($phaseTwo->is_approved);
        $this->assertSame('Forgot Transaction ID', $phaseOne->category);
    }
}