<?php

namespace Tests\Unit\ShortLinks;

use App\Models\ShortLink;
use App\Services\ShortLinks\ShortLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShortLinkServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_fail_open_returns_original_url_when_disabled(): void
    {
        config(['short_links.enabled' => false]);

        $url = 'https://radiumbox.com/review/order/abc123';
        $short = app(ShortLinkService::class)->shorten($url, source: 'customer360_review');

        $this->assertSame($url, $short);
        $this->assertSame(0, ShortLink::query()->count());
    }

    public function test_deduplicates_by_target_url_hash_when_enabled(): void
    {
        config(['short_links.enabled' => true]);
        $service = app(ShortLinkService::class);
        $url = 'https://radiumbox.com/review/order/abc123?expires=1&signature=xyz';

        $first = $service->shorten($url, source: 'customer360_review');
        $second = $service->shorten($url, source: 'customer360_review');

        $this->assertSame($first, $second);
        $this->assertSame(1, ShortLink::query()->count());
        $this->assertStringStartsWith('https://ra8.in/', $first);
        $this->assertSame(6, strlen((string) parse_url($first, PHP_URL_PATH)) - 1);
    }

    public function test_custom_slug_is_preserved(): void
    {
        config(['short_links.enabled' => true]);

        $short = app(ShortLinkService::class)->shorten(
            'https://radiumbox.com/mumbai-store',
            customSlug: 'mumbai',
            source: 'manual',
            isStatic: true,
        );

        $this->assertSame('https://ra8.in/mumbai', $short);
        $this->assertDatabaseHas('short_links', [
            'slug' => 'mumbai',
            'is_static' => 1,
        ]);
    }

    public function test_unsafe_urls_are_rejected_and_returned_untouched_by_shorten(): void
    {
        config(['short_links.enabled' => true]);
        $service = app(ShortLinkService::class);

        $this->assertSame('javascript:alert(1)', $service->shorten('javascript:alert(1)'));
        $this->assertSame(0, ShortLink::query()->count());

        $this->expectException(\InvalidArgumentException::class);
        $service->assertSafeHttpUrl('javascript:alert(1)');
    }
}
