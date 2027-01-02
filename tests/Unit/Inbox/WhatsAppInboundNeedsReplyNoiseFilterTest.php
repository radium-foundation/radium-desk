<?php

namespace Tests\Unit\Inbox;

use App\Models\WhatsAppCloudMessage;
use App\Services\Inbox\InboxAcknowledgmentDetector;
use App\Services\Inbox\WhatsAppInboundNeedsReplyNoiseFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WhatsAppInboundNeedsReplyNoiseFilterTest extends TestCase
{
    use RefreshDatabase;

    private WhatsAppInboundNeedsReplyNoiseFilter $filter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->filter = new WhatsAppInboundNeedsReplyNoiseFilter(app(InboxAcknowledgmentDetector::class));
    }

    #[DataProvider('businessAwayProvider')]
    public function test_business_auto_away_greetings_are_noise(string $body): void
    {
        $message = $this->inboundText($body);
        $this->assertFalse($this->filter->isNeedsReplyActionable($message));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function businessAwayProvider(): array
    {
        return [
            'tarunnkumaar' => ['Thank you for contacting www.tarunnkumaar.com'],
            'away combo' => ["Thank you for your message. We're unavailable right now, but will respond as soon as possible."],
            'ocean wonder style' => ['Thank you for contacting OCEAN WONDER'],
            'contact without ing' => ['Thank you for contact Shankar Kumar. Business hours 9-6.'],
            'hindi auto away' => ['Thank you for contact Shankar Kumar. मुझे आपका मैसेज प्राप्त हुआ है... मैं जल्द ही आपके का मैसेज का रिप्लाई करूंगा'],
            'hindi welcome thanks' => ['हमारे साथ जुड़ने के लिए आपका बहुत-बहुत धन्यवाद'],
            'devotional shyam' => ['🙏❤️जय श्री श्याम जी❤️🙏'],
        ];
    }

    public function test_order_id_in_devotional_noise_stays_actionable(): void
    {
        $message = $this->inboundText('जय श्री श्याम RDS22198');
        $this->assertTrue($this->filter->isNeedsReplyActionable($message));
    }

    public function test_inbound_within_sixty_seconds_of_template_greeting_bounce_is_noise(): void
    {
        $waId = '919876543210';
        Carbon::setTestNow('2027-01-02 12:00:00');
        WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.TPL',
            'phone_number_id' => '1',
            'wa_id' => $waId,
            'customer_phone' => '9876543210',
            'direction' => 'outbound',
            'message_type' => 'template',
            'body' => 'driver_installation_guide',
            'is_auto_reply' => false,
            'media_status' => 'none',
            'delivery_status' => 'delivered',
            'created_at' => Carbon::parse('2027-01-02 12:00:10'),
        ]);

        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.BOUNCE',
            'phone_number_id' => '1',
            'wa_id' => $waId,
            'customer_phone' => '9876543210',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Thank you for contacting us',
            'media_status' => 'none',
            'created_at' => Carbon::parse('2027-01-02 12:00:40'),
        ]);

        $this->assertFalse($this->filter->isNeedsReplyActionable($message));
    }

    #[DataProvider('safetyGuardProvider')]
    public function test_business_greeting_safety_guard_keeps_actionable(string $body): void
    {
        $message = $this->inboundText($body);
        $this->assertTrue($this->filter->isNeedsReplyActionable($message));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function safetyGuardProvider(): array
    {
        return [
            'order id' => ['Thank you for contacting us about RDS15439'],
            'error' => ['Thank you for your message. I have an error on screen'],
            'refund' => ['Thanks for contacting Radium, I need a refund'],
            'hindi error' => ['मुझे आपका मैसेज प्राप्त हुआ error दिख रहा है'],
        ];
    }

    #[DataProvider('punctuationProvider')]
    public function test_punctuation_only_pings_are_noise(string $body, bool $actionable): void
    {
        $message = $this->inboundText($body);
        $this->assertSame($actionable, $this->filter->isNeedsReplyActionable($message));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function punctuationProvider(): array
    {
        return [
            'dot' => ['.', false],
            'ellipsis' => ['...', false],
            'digit' => ['1', true],
            'hi' => ['hi', true],
        ];
    }

    public function test_inbound_image_with_empty_body_stays_actionable(): void
    {
        $message = WhatsAppCloudMessage::query()->make([
            'direction' => 'inbound',
            'message_type' => 'image',
            'body' => null,
            'media_status' => 'synced',
        ]);

        $this->assertTrue($this->filter->isNeedsReplyActionable($message));
    }

    public function test_sticker_is_not_actionable(): void
    {
        $message = $this->inboundText(null, 'sticker');
        $this->assertFalse($this->filter->isNeedsReplyActionable($message));
    }

    private function inboundText(?string $body, string $type = 'text'): WhatsAppCloudMessage
    {
        return WhatsAppCloudMessage::query()->make([
            'direction' => 'inbound',
            'message_type' => $type,
            'body' => $body,
            'media_status' => 'none',
            'wa_id' => '919999999999',
        ]);
    }
}