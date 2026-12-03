<?php

namespace Tests\Unit\Operations;

use App\Services\Operations\TeamBroadcast\BirthdayMatcher;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

class BirthdayMatcherTest extends TestCase
{
    public function test_leap_day_matches_29_february_in_a_leap_year_and_28_february_otherwise(): void
    {
        $matcher = new BirthdayMatcher;
        $birthday = Carbon::parse('2000-02-29');

        $this->assertTrue($matcher->matches($birthday, Carbon::parse('2024-02-29', 'Asia/Kolkata')));
        $this->assertFalse($matcher->matches($birthday, Carbon::parse('2024-02-28', 'Asia/Kolkata')));
        $this->assertTrue($matcher->matches($birthday, Carbon::parse('2026-02-28', 'Asia/Kolkata')));
        $this->assertFalse($matcher->matches($birthday, Carbon::parse('2026-03-01', 'Asia/Kolkata')));
    }

    public function test_regular_birthdays_match_only_their_month_and_day(): void
    {
        $matcher = new BirthdayMatcher;
        $birthday = Carbon::parse('1991-02-28');

        $this->assertTrue($matcher->matches($birthday, Carbon::parse('2026-02-28', 'Asia/Kolkata')));
        $this->assertTrue($matcher->matches($birthday, Carbon::parse('2024-02-28', 'Asia/Kolkata')));
        $this->assertFalse($matcher->matches($birthday, Carbon::parse('2024-02-29', 'Asia/Kolkata')));
    }
}
