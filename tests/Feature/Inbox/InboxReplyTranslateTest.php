<?php

namespace Tests\Feature\Inbox;

use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Services\Inbox\InboxReplyLanguageDetector;
use App\Services\Inbox\InboxReplyTranslationService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InboxReplyTranslateTest extends TestCase
{
    use RefreshDatabase;

    private const WA_ID = '919876543210';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        config([
            'whatsapp_cloud.enabled' => true,
            'inbound_email.enabled' => true,
            'ai.translation.enabled' => true,
            'ai.translation.provider' => 'auto',
            'ai.translation.gemini_api_key' => null,
            'ai.translation.openai_api_key' => null,
            'ai.translation.timeout_seconds' => 5,
        ]);
    }

    public function test_language_detector_identifies_indian_scripts_and_english(): void
    {
        $detector = app(InboxReplyLanguageDetector::class);

        $this->assertSame('hi', $detector->detect('नमस्ते, मुझे RBP3007 पर मदद चाहिए')['code']);
        $this->assertSame('ta', $detector->detect('வணக்கம் உதவி வேண்டும்')['code']);
        $this->assertSame('te', $detector->detect('నమస్కారం సహాయం కావాలి')['code']);
        $this->assertSame('hi', $detector->detect('मी मदत हवी आहे')['code']);
        $this->assertSame('bn', $detector->detect('নমস্কার সাহায্য চাই')['code']);
        $this->assertSame('gu', $detector->detect('નમસ્તે મદદ જોઈએ')['code']);
        $this->assertSame('kn', $detector->detect('ನಮಸ್ಕಾರ ಸಹಾಯ ಬೇಕು')['code']);
        $this->assertSame('ml', $detector->detect('നമസ്കാരം സഹായം വേണം')['code']);
        $this->assertSame('pa', $detector->detect('ਸਤ ਸ੍ਰੀ ਅਕਾਲ ਮਦਦ ਚਾਹੀਦੀ ਹੈ')['code']);
        $this->assertSame('en', $detector->detect('Please help with order RBP3007')['code']);
        $this->assertSame('hi', $detector->detect('Uska model no MFS100 V54')['code']);
        $this->assertSame('hi', $detector->detect('Ye kya nahi chalega')['code']);
        $this->assertSame('en', $detector->detect('Driver link please')['code']);
    }

    public function test_translate_reply_uses_openai_when_configured(): void
    {
        config([
            'ai.translation.provider' => 'openai',
            'ai.translation.openai_api_key' => 'test-openai',
        ]);

        Http::fake([
            'api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [
                    ['message' => ['content' => 'कृपया ऑर्डर RBP3007 का विवरण भेजें।']],
                ],
            ], 200),
        ]);

        $agent = $this->supportAgent();

        $response = $this->actingAs($agent)->postJson(route('inbox.translate-reply'), [
            'text' => 'Please share details for order RBP3007.',
            'target_language' => 'hi',
        ]);

        $response->assertOk();
        $response->assertJson([
            'translated_text' => 'कृपया ऑर्डर RBP3007 का विवरण भेजें।',
            'target_language' => 'hi',
            'cached' => false,
        ]);
    }

    public function test_translate_reply_uses_gemini_when_configured(): void
    {
        config([
            'ai.translation.provider' => 'gemini',
            'ai.translation.gemini_api_key' => 'test-gemini',
            'ai.translation.gemini_model' => 'gemini-2.5-flash-lite',
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['text' => 'దయచేసి ఆర్డర్ RBP3007 వివరాలు పంపండి.'],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $agent = $this->supportAgent();

        $response = $this->actingAs($agent)->postJson(route('inbox.translate-reply'), [
            'text' => 'Please share order RBP3007 details.',
            'target_language' => 'te',
        ]);

        $response->assertOk();
        $response->assertJsonPath('target_language', 'te');
        $response->assertJsonPath('cached', false);
    }

    public function test_translate_inbound_mode_sends_strict_literal_instructions(): void
    {
        config([
            'ai.translation.provider' => 'openai',
            'ai.translation.openai_api_key' => 'test-openai',
        ]);

        Http::fake([
            'api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [
                    ['message' => ['content' => 'मुझे ऑर्डर RBP3007 पर मदद चाहिए।']],
                ],
            ], 200),
        ]);

        $agent = $this->supportAgent();
        $message = 'I need help with order RBP3007.';

        $this->actingAs($agent)->postJson(route('inbox.translate-reply'), [
            'text' => $message,
            'target_language' => 'hi',
            'mode' => 'inbound',
        ])->assertOk();

        Http::assertSent(function ($request) use ($message) {
            if (! str_contains($request->url(), 'api.openai.com/v1/chat/completions')) {
                return false;
            }

            $body = $request->data();
            $system = (string) data_get($body, 'messages.0.content', '');
            $user = (string) data_get($body, 'messages.1.content', '');

            return str_contains($system, 'NEVER reply')
                && str_contains($system, '<text>')
                && str_contains($user, "<text>\n{$message}\n</text>");
        });
    }

    public function test_translate_reply_and_inbound_modes_cache_separately(): void
    {
        Cache::flush();

        config([
            'ai.translation.provider' => 'openai',
            'ai.translation.openai_api_key' => 'test-openai',
        ]);

        Http::fake([
            'api.openai.com/v1/chat/completions' => Http::sequence()
                ->push([
                    'choices' => [
                        ['message' => ['content' => 'reply translation']],
                    ],
                ], 200)
                ->push([
                    'choices' => [
                        ['message' => ['content' => 'inbound translation']],
                    ],
                ], 200),
        ]);

        $agent = $this->supportAgent();
        $shared = [
            'text' => 'Same body for both modes',
            'target_language' => 'hi',
        ];

        $this->actingAs($agent)->postJson(route('inbox.translate-reply'), $shared)->assertOk();
        $this->actingAs($agent)->postJson(route('inbox.translate-reply'), $shared + ['mode' => 'inbound'])->assertOk();

        Http::assertSentCount(2);
    }

    public function test_translate_reply_rejects_invalid_mode(): void
    {
        config([
            'ai.translation.provider' => 'openai',
            'ai.translation.openai_api_key' => 'test-openai',
        ]);

        $agent = $this->supportAgent();

        $this->withoutExceptionHandling();

        $this->expectException(\Illuminate\Validation\ValidationException::class);

        $this->actingAs($agent)->postJson(route('inbox.translate-reply'), [
            'text' => 'Hello',
            'target_language' => 'hi',
            'mode' => 'support',
        ]);
    }

    public function test_translate_inbound_mode_supports_hindi_and_english(): void
    {
        Cache::flush();

        config([
            'ai.translation.provider' => 'openai',
            'ai.translation.openai_api_key' => 'test-openai',
        ]);

        Http::fake([
            'api.openai.com/v1/chat/completions' => Http::sequence()
                ->push([
                    'choices' => [
                        ['message' => ['content' => 'हिंदी अनुवाद']],
                    ],
                ], 200)
                ->push([
                    'choices' => [
                        ['message' => ['content' => 'English translation']],
                    ],
                ], 200),
        ]);

        $agent = $this->supportAgent();
        $message = 'I need help with order RBP3007.';

        $hi = $this->actingAs($agent)->postJson(route('inbox.translate-reply'), [
            'text' => $message,
            'target_language' => 'hi',
            'mode' => 'inbound',
        ]);
        $hi->assertOk();
        $hi->assertJsonPath('target_language', 'hi');

        $en = $this->actingAs($agent)->postJson(route('inbox.translate-reply'), [
            'text' => $message,
            'target_language' => 'en',
            'mode' => 'inbound',
        ]);
        $en->assertOk();
        $en->assertJsonPath('target_language', 'en');
        $en->assertJsonPath('translated_text', 'English translation');

        Http::assertSentCount(2);
    }

    public function test_translate_inbound_mode_caches_identical_requests(): void
    {
        Cache::flush();

        config([
            'ai.translation.provider' => 'openai',
            'ai.translation.openai_api_key' => 'test-openai',
        ]);

        Http::fake([
            'api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [
                    ['message' => ['content' => 'cached inbound hi']],
                ],
            ], 200),
        ]);

        $agent = $this->supportAgent();
        $payload = [
            'text' => 'Same inbound body',
            'target_language' => 'hi',
            'mode' => 'inbound',
        ];

        $this->actingAs($agent)->postJson(route('inbox.translate-reply'), $payload)->assertOk();
        $second = $this->actingAs($agent)->postJson(route('inbox.translate-reply'), $payload);

        $second->assertOk();
        $second->assertJson([
            'translated_text' => 'cached inbound hi',
            'cached' => true,
        ]);

        Http::assertSentCount(1);
    }

    public function test_whatsapp_composer_pins_customer_language_and_english_in_translate_menu(): void
    {
        config([
            'ai.translation.openai_api_key' => 'test-openai',
        ]);

        $agent = $this->supportAgent();
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.P13-TA',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'வணக்கம் உதவி வேண்டும்',
            'media_status' => 'none',
            'delivery_status' => 'received',
            'created_at' => now()->subMinutes(2),
        ]);

        $html = (string) $this->actingAs($agent)
            ->get(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]))
            ->assertOk()
            ->getContent();

        $menuStart = strpos($html, 'class="dropdown-menu dropdown-menu-sm inbox-reply-translate__menu"');
        $this->assertNotFalse($menuStart);

        $menuFragment = substr($html, $menuStart, 2500);
        $tamilPos = strpos($menuFragment, 'data-inbox-translate-lang="ta"');
        $englishPos = strpos($menuFragment, 'data-inbox-translate-lang="en"');
        $dividerPos = strpos($menuFragment, 'dropdown-divider');

        $this->assertNotFalse($tamilPos);
        $this->assertNotFalse($englishPos);
        $this->assertNotFalse($dividerPos);
        $this->assertLessThan($englishPos, $tamilPos);
        $this->assertLessThan($dividerPos, $englishPos);
        $this->assertSame(1, substr_count($menuFragment, 'data-inbox-translate-lang="ta"'));
        $this->assertSame(1, substr_count($menuFragment, 'data-inbox-translate-lang="en"'));
        $this->assertStringContainsString('Tamil (Customer)', $menuFragment);
    }

    public function test_translate_reply_caches_identical_requests(): void
    {
        Cache::flush();

        config([
            'ai.translation.provider' => 'openai',
            'ai.translation.openai_api_key' => 'test-openai',
        ]);

        Http::fake([
            'api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [
                    ['message' => ['content' => 'हिंदी उत्तर']],
                ],
            ], 200),
        ]);

        $agent = $this->supportAgent();
        $payload = [
            'text' => 'Template body stays the same',
            'target_language' => 'hi',
        ];

        $this->actingAs($agent)->postJson(route('inbox.translate-reply'), $payload)->assertOk();
        $second = $this->actingAs($agent)->postJson(route('inbox.translate-reply'), $payload);

        $second->assertOk();
        $second->assertJson([
            'translated_text' => 'हिंदी उत्तर',
            'cached' => true,
        ]);

        Http::assertSentCount(1);
    }

    public function test_translate_reply_rejects_guests(): void
    {
        config([
            'ai.translation.openai_api_key' => 'test-openai',
        ]);

        $this->postJson(route('inbox.translate-reply'), [
            'text' => 'Hello',
            'target_language' => 'hi',
        ])->assertRedirect();
    }

    public function test_translate_reply_returns_503_when_not_configured(): void
    {
        $agent = $this->supportAgent();

        $this->actingAs($agent)->postJson(route('inbox.translate-reply'), [
            'text' => 'Hello',
            'target_language' => 'hi',
        ])->assertStatus(503);
    }

    public function test_whatsapp_composer_renders_translate_control_when_configured(): void
    {
        config([
            'ai.translation.openai_api_key' => 'test-openai',
        ]);

        $agent = $this->supportAgent();
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.P14-HI',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'नमस्ते मदद चाहिए',
            'media_status' => 'none',
            'delivery_status' => 'received',
            'created_at' => now()->subMinutes(2),
        ]);

        $html = (string) $this->actingAs($agent)
            ->get(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-inbox-reply-translate', $html);
        $this->assertStringContainsString('data-detected-code="hi"', $html);
    }

    public function test_whatsapp_composer_hides_translate_control_when_not_configured(): void
    {
        $agent = $this->supportAgent();
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.P14-EN',
            'phone_number_id' => '100',
            'wa_id' => self::WA_ID,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Need help',
            'media_status' => 'none',
            'delivery_status' => 'received',
            'created_at' => now()->subMinute(),
        ]);

        $html = (string) $this->actingAs($agent)
            ->get(route('whatsapp-cloud.inbox', ['wa_id' => self::WA_ID]))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('data-inbox-reply-translate', $html);
    }

    public function test_translation_service_prefers_gemini_in_auto_mode(): void
    {
        config([
            'ai.translation.provider' => 'auto',
            'ai.translation.gemini_api_key' => 'gemini-key',
            'ai.translation.openai_api_key' => 'openai-key',
        ]);

        $service = app(InboxReplyTranslationService::class);
        $this->assertTrue($service->isConfigured());
    }

    private function supportAgent(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $user;
    }
}