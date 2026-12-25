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

    private function writeCsv(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'short-io-');
        $this->assertNotFalse($path);
        file_put_contents($path, $contents);

        return $path;
    }
}
