<?php

namespace Tests\Unit\HardwareFulfilment;

use App\Services\HardwareFulfilment\HardwareDashboardPageSizer;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HardwareDashboardPageSizerTest extends TestCase
{
    public function test_default_per_page_is_twenty_five(): void
    {
        $sizer = HardwareDashboardPageSizer::fromConfig();
        $request = Request::create('/', 'GET');

        $slice = $sizer->sliceFor($request, 1);

        $this->assertSame(25, HardwareDashboardPageSizer::DEFAULT_PER_PAGE);
        $this->assertSame(25, $slice['per_page']);
        $this->assertSame(25, $slice['limit']);
        $this->assertSame(0, $slice['offset']);
    }

    public function test_fifty_and_one_hundred_are_respected(): void
    {
        $sizer = new HardwareDashboardPageSizer(10, 40, 10);

        $fifty = $sizer->sliceFor(Request::create('/', 'GET', ['hw_per_page' => '50']), 2);
        $hundred = $sizer->sliceFor(Request::create('/', 'GET', ['hw_per_page' => 100]), 3);

        $this->assertSame(50, $fifty['per_page']);
        $this->assertSame(50, $fifty['offset']);
        $this->assertSame(50, $fifty['limit']);
        $this->assertSame(100, $hundred['per_page']);
        $this->assertSame(200, $hundred['offset']);
        $this->assertSame(100, $hundred['limit']);
        $this->assertSame(2, $sizer->lastPage(51, Request::create('/', 'GET', ['hw_per_page' => '50'])));
        $this->assertSame(1, $sizer->lastPage(100, Request::create('/', 'GET', ['hw_per_page' => '100'])));
    }

    #[DataProvider('invalidPerPageProvider')]
    public function test_invalid_per_page_falls_back_to_twenty_five(mixed $value): void
    {
        $sizer = new HardwareDashboardPageSizer(10, 40, 10);
        $request = Request::create('/', 'GET', ['hw_per_page' => $value]);

        $slice = $sizer->sliceFor($request, 2);

        $this->assertSame(25, HardwareDashboardPageSizer::resolvePerPage($value));
        $this->assertSame(25, $slice['per_page']);
        $this->assertSame(25, $slice['limit']);
        $this->assertSame(25, $slice['offset']);
        $this->assertSame(3, $sizer->lastPage(63, $request));
    }

    public function test_progressive_flag_does_not_shrink_the_page(): void
    {
        $sizer = new HardwareDashboardPageSizer(10, 40, 10);
        $request = Request::create('/', 'GET', [
            'hw_progressive' => '1',
            'hw_per_page' => '50',
        ]);

        $slice = $sizer->sliceFor($request, 1);

        $this->assertSame(50, $slice['per_page']);
        $this->assertSame(50, $slice['limit']);
        $this->assertSame(0, $slice['offset']);
        $this->assertSame(2, $sizer->lastPage(63, $request));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidPerPageProvider(): array
    {
        return [
            'too large' => [500],
            'zero' => [0],
            'text' => ['abc'],
            'blank' => [''],
            'ten' => ['10'],
            'forty' => ['40'],
        ];
    }
}
