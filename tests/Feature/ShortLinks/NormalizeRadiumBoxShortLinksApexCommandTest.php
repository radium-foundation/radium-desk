<?php

namespace Tests\Feature\ShortLinks;

use App\Models\ShortLink;
use App\Services\ShortLinks\ShortLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class NormalizeRadiumBoxShortLinksApexCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_rewrites_www_targets_and_is_idempotent(): void
    {
        $service = app(ShortLinkService::class);
        $apex = 'https://radiumbox.com/download';
        $www = 'https://www.radiumbox.com/download';

        $link = ShortLink::query()->create([
            'slug' => 'F3em',
            'target_url' => $www,
            'target_url_hash' => $service->hashTargetUrl($www),
            'source' => 'manual',
            'is_static' => true,
            'is_active' => true,
        ]);

        ShortLink::query()->create([
            'slug' => 'apex1',
            'target_url' => $apex,
            'target_url_hash' => $service->hashTargetUrl($apex),
            'source' => 'manual',
            'is_static' => true,
            'is_active' => true,
        ]);

        Artisan::call('short-links:normalize-radiumbox-apex', ['--dry-run' => true]);
        $this->assertSame($www, $link->fresh()->target_url);

        Artisan::call('short-links:normalize-radiumbox-apex');
        $link->refresh();

        $this->assertSame($apex, $link->target_url);
        $this->assertSame($service->hashTargetUrl($apex), $link->target_url_hash);

        Artisan::call('short-links:normalize-radiumbox-apex');
        $this->assertSame($apex, $link->fresh()->target_url);
    }
}