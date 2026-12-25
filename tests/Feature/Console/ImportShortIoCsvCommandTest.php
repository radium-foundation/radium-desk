<?php

namespace Tests\Feature\Console;

use App\Models\ShortLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ImportShortIoCsvCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_does_not_write_and_import_is_idempotent(): void
    {
        $path = $this->writeCsv(<<<'CSV'
path,originalURL,title,clicks
/mumbai,https://radiumbox.com/mumbai,Mumbai,12
delhi,https://radiumbox.com/delhi,Delhi,3
CSV);

        $this->artisan('desk:import-short-io-csv', ['file' => $path, '--dry-run' => true])
            ->assertSuccessful();
        $this->assertSame(0, ShortLink::query()->count());

        $this->artisan('desk:import-short-io-csv', ['file' => $path])
            ->assertSuccessful();

        $this->assertDatabaseHas('short_links', [
            'slug' => 'mumbai',
            'target_url' => 'https://radiumbox.com/mumbai',
            'source' => 'short_io_import',
            'is_static' => 1,
            'click_count' => 12,
        ]);
        $this->assertSame(2, ShortLink::query()->count());

        ShortLink::query()->where('slug', 'mumbai')->update(['click_count' => 20]);

        $this->artisan('desk:import-short-io-csv', ['file' => $path])
            ->assertSuccessful();

        $this->assertSame(2, ShortLink::query()->count());
        $this->assertSame(20, ShortLink::query()->where('slug', 'mumbai')->value('click_count'));
    }

    public function test_alternate_headers_are_detected(): void
    {
        $path = $this->writeCsv(<<<'CSV'
Path,Original URL,Title,Clicks
driver-fm220,https://radiumbox.com/drivers/fm220,FM220 driver,1
CSV);

        $this->artisan('desk:import-short-io-csv', ['file' => $path])
            ->assertSuccessful();

        $this->assertDatabaseHas('short_links', [
            'slug' => 'driver-fm220',
            'source' => 'short_io_import',
        ]);
    }

    public function test_short_io_export_format_with_short_url_column(): void
    {
        $path = $this->writeCsv(<<<'CSV'
Short URL,Title,Original URL,Clicks,Conversions,Tags
https://ra8.in/mumbai,Google Search,https://www.google.com/search?q=radium+box+mumbai+review,2031,,
https://ra8.in/K,,https://www.radiumbox.com/product,276,,
https://ra8.in/buy-mfs110,Title,https://www.radiumbox.com/product/mantra-mfs-100-usb-finger-print-scanner,,,
https://ra8.in/,,shortio-bundle://01KG02Y6KFEFF1246F21DSSDE7,8744,,
CSV);

        $this->artisan('desk:import-short-io-csv', ['file' => $path, '--dry-run' => true])
            ->expectsOutputToContain('skipped (empty slug or non-http Original URL)')
            ->assertSuccessful();

        $this->assertSame(0, ShortLink::query()->count());

        $this->artisan('desk:import-short-io-csv', ['file' => $path])
            ->assertSuccessful();

        $this->assertSame(3, ShortLink::query()->count());
        $this->assertDatabaseHas('short_links', [
            'slug' => 'K',
            'click_count' => 276,
        ]);
        $this->assertDatabaseHas('short_links', [
            'slug' => 'mumbai',
            'click_count' => 2031,
        ]);
        $this->assertDatabaseHas('short_links', [
            'slug' => 'buy-mfs110',
            'click_count' => 0,
        ]);
    }

    private function writeCsv(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'short-io-');
        $this->assertNotFalse($path);
        file_put_contents($path, $contents);

        return $path;
    }
}
