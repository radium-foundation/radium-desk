<?php

namespace Tests\Unit\Todos;

use App\Services\Todos\TodoAutoReminderService;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TodoAutoReminderNextWeekTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'Asia/Kolkata']);
    }

    public function test_next_week_preset_on_monday_resolves_to_following_monday_eleven_am(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-10 09:30:00', 'Asia/Kolkata'));

        $due = app(TodoAutoReminderService::class)->resolveDueFromPreset('next_week');

        $this->assertNotNull($due);
        $this->assertSame('2026-08-17 11:00:00', $due->timezone('Asia/Kolkata')->toDateTimeString());
    }

    public function test_next_week_preset_on_tuesday_resolves_to_upcoming_monday_eleven_am(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-11 15:00:00', 'Asia/Kolkata'));

        $due = app(TodoAutoReminderService::class)->resolveDueFromPreset('next_week');

        $this->assertNotNull($due);
        $this->assertSame('2026-08-17 11:00:00', $due->timezone('Asia/Kolkata')->toDateTimeString());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }
}