<?php

namespace Tests\Feature\EMemo;

use App\Models\PublicHoliday;
use App\Services\EMemo\EMemoSettings;
use App\Services\EMemo\WorkingCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** FR-9.1, FR-9.2: clocks count office hours on working days only. */
class WorkingCalendarTest extends TestCase
{
    use RefreshDatabase;

    private function calendar(): WorkingCalendar
    {
        return app(WorkingCalendar::class);
    }

    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, 'Africa/Kampala');
    }

    private function assertMoment(string $expected, CarbonImmutable $actual, string $message = ''): void
    {
        $this->assertSame($expected, $actual->setTimezone('Africa/Kampala')->format('D Y-m-d H:i'), $message);
    }

    public function test_an_office_day_is_nine_hours_by_default(): void
    {
        $this->assertSame(540, $this->calendar()->minutesPerDay());
    }

    public function test_time_carries_over_the_weekend(): void
    {
        // Friday 16:00 + 2 working hours: one hour on Friday, one on Monday.
        $this->assertMoment('Mon 2026-12-07 09:00', $this->calendar()->addWorkingMinutes($this->at('2026-12-04 16:00'), 120));
    }

    public function test_five_working_days_from_monday_ends_the_next_monday(): void
    {
        $this->assertMoment('Mon 2026-12-14 10:00', $this->calendar()->addWorkingDays($this->at('2026-12-07 10:00'), 5));
    }

    public function test_using_up_a_day_exactly_ends_at_close_of_business(): void
    {
        $this->assertMoment('Tue 2026-12-08 17:00', $this->calendar()->addWorkingMinutes($this->at('2026-12-08 08:00'), 540));
    }

    public function test_starts_outside_office_hours_begin_at_the_next_working_moment(): void
    {
        $this->assertMoment('Mon 2026-12-07 09:00', $this->calendar()->addWorkingMinutes($this->at('2026-12-05 11:00'), 60), 'Saturday start');
        $this->assertMoment('Tue 2026-12-08 08:30', $this->calendar()->addWorkingMinutes($this->at('2026-12-08 06:00'), 30), 'before opening');
        $this->assertMoment('Wed 2026-12-09 08:30', $this->calendar()->addWorkingMinutes($this->at('2026-12-08 18:45'), 30), 'after closing');
    }

    public function test_public_holidays_are_skipped(): void
    {
        PublicHoliday::query()->create(['date' => '2026-12-25', 'name' => 'Christmas Day']);
        PublicHoliday::query()->create(['date' => '2026-12-26', 'name' => 'Boxing Day']);

        // Thursday 24 Dec 16:00 + 2 hours: Friday 25 is Christmas, then the weekend.
        $this->assertMoment('Mon 2026-12-28 09:00', $this->calendar()->addWorkingMinutes($this->at('2026-12-24 16:00'), 120));
        $this->assertSame(120, $this->calendar()->workingMinutesBetween($this->at('2026-12-24 16:00'), $this->at('2026-12-28 09:00')));
        $this->assertFalse($this->calendar()->isWorkingDay($this->at('2026-12-25 10:00')));
    }

    public function test_elapsed_working_minutes_ignore_nights_and_weekends(): void
    {
        $calendar = $this->calendar();
        $this->assertSame(120, $calendar->workingMinutesBetween($this->at('2026-12-04 16:00'), $this->at('2026-12-07 09:00')));
        $this->assertSame(540 * 5, $calendar->workingMinutesBetween($this->at('2026-12-07 08:00'), $this->at('2026-12-11 17:00')));
        $this->assertSame(0, $calendar->workingMinutesBetween($this->at('2026-12-05 09:00'), $this->at('2026-12-06 16:00')), 'weekend only');
        $this->assertSame(0, $calendar->workingMinutesBetween($this->at('2026-12-07 10:00'), $this->at('2026-12-07 09:00')), 'reversed range');
    }

    public function test_adding_then_measuring_round_trips(): void
    {
        $calendar = $this->calendar();
        $start = $this->at('2026-12-03 13:17');
        foreach ([1, 59, 540, 1000, 2700] as $minutes) {
            $this->assertSame($minutes, $calendar->workingMinutesBetween($start, $calendar->addWorkingMinutes($start, $minutes)));
        }
    }

    public function test_inputs_in_other_timezones_are_read_as_kampala_time(): void
    {
        // 05:00 UTC is 08:00 in Kampala (UTC+3).
        $result = $this->calendar()->addWorkingMinutes(CarbonImmutable::parse('2026-12-07 05:00', 'UTC'), 60);
        $this->assertMoment('Mon 2026-12-07 09:00', $result);
        $this->assertSame(config('app.timezone'), $result->getTimezone()->getName());
    }

    public function test_office_hours_and_working_days_are_settings(): void
    {
        $settings = app(EMemoSettings::class);
        $settings->set('ememo.office_hours.start', '09:00');
        $settings->set('ememo.office_hours.end', '13:00');
        $settings->set('ememo.working_days', '1,2,3,4,5,6');

        $calendar = $this->calendar();
        $this->assertSame(240, $calendar->minutesPerDay());
        // Friday 12:00 + 2 hours: one hour Friday, one hour on (now working) Saturday.
        $this->assertMoment('Sat 2026-12-05 10:00', $calendar->addWorkingMinutes($this->at('2026-12-04 12:00'), 120));
    }

    public function test_the_office_day_must_end_after_it_starts(): void
    {
        $this->expectException(ValidationException::class);
        app(EMemoSettings::class)->set('ememo.office_hours.end', '07:00');
    }
}
