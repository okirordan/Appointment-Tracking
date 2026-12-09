<?php

namespace App\Services\EMemo;

use App\Models\PublicHoliday;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * Working-time arithmetic for e-Memo clocks (FR-9.1, FR-9.2).
 *
 * Only office hours on working days count: 08:00–17:00, Monday to Friday by
 * default, in Kampala time, excluding public holidays in the admin-managed
 * table. Results are returned in the application timezone so they can be
 * stored directly in timestamp columns.
 */
class WorkingCalendar
{
    /** Ten years of days: far beyond any turnaround time, a guard against bad settings. */
    private const MAX_DAYS = 3660;

    /** @var array<string, true>|null */
    private ?array $holidays = null;

    private ?array $hours = null;

    /** @var list<int>|null */
    private ?array $workingDays = null;

    public function __construct(private EMemoSettings $settings) {}

    /** Length of one working day in minutes (540 for 08:00–17:00). */
    public function minutesPerDay(): int
    {
        [$start, $end] = $this->hours();

        return $end - $start;
    }

    public function isWorkingDay(CarbonInterface $date): bool
    {
        $local = $this->local($date);

        return in_array($local->isoWeekday(), $this->workingDays(), true)
            && ! isset($this->holidays()[$local->toDateString()]);
    }

    /** Add working days, where one day is one office day of minutes. */
    public function addWorkingDays(CarbonInterface $start, int $days): CarbonImmutable
    {
        return $this->addWorkingMinutes($start, $days * $this->minutesPerDay());
    }

    /**
     * The moment reached after spending $minutes of working time from $start.
     * A start outside office hours begins at the next working moment. Using up
     * a day exactly ends at close of business, not the next morning.
     */
    public function addWorkingMinutes(CarbonInterface $start, int $minutes): CarbonImmutable
    {
        if ($minutes < 0) {
            throw new \InvalidArgumentException('Working minutes cannot be negative.');
        }

        [$open, $close] = $this->hours();
        $cursor = $this->nextWorkingMoment($this->local($start));
        $remaining = $minutes * 60;

        for ($guard = 0; $guard < self::MAX_DAYS; $guard++) {
            $closing = $cursor->startOfDay()->addMinutes($close);
            $available = $closing->getTimestamp() - $cursor->getTimestamp();
            if ($remaining <= $available) {
                return $this->toAppTimezone($cursor->addSeconds($remaining));
            }
            $remaining -= $available;
            $cursor = $this->nextWorkingMoment($cursor->startOfDay()->addDay()->addMinutes($open));
        }

        throw new RuntimeException('Working calendar has no working days in range. Check the office hours, working days and holidays.');
    }

    /** Working minutes elapsed between two moments (0 if $to is not after $from). */
    public function workingMinutesBetween(CarbonInterface $from, CarbonInterface $to): int
    {
        $from = $this->local($from);
        $to = $this->local($to);
        if ($to->lessThanOrEqualTo($from)) {
            return 0;
        }

        [$open, $close] = $this->hours();
        $seconds = 0;
        $day = $from->startOfDay();
        $last = $to->startOfDay();

        for ($guard = 0; $day->lessThanOrEqualTo($last); $guard++) {
            if ($guard > self::MAX_DAYS * 3) {
                throw new RuntimeException('Range too long for working-time arithmetic.');
            }
            if ($this->isWorkingDay($day)) {
                $windowStart = max($day->addMinutes($open)->getTimestamp(), $from->getTimestamp());
                $windowEnd = min($day->addMinutes($close)->getTimestamp(), $to->getTimestamp());
                if ($windowEnd > $windowStart) {
                    $seconds += $windowEnd - $windowStart;
                }
            }
            $day = $day->addDay();
        }

        return intdiv($seconds, 60);
    }

    /** Forget cached holidays and settings, e.g. after an administrator edits them. */
    public function refresh(): void
    {
        $this->holidays = null;
        $this->hours = null;
        $this->workingDays = null;
    }

    private function nextWorkingMoment(CarbonImmutable $moment): CarbonImmutable
    {
        [$open, $close] = $this->hours();

        for ($guard = 0; $guard < self::MAX_DAYS; $guard++) {
            $minuteOfDay = $moment->hour * 60 + $moment->minute;
            if ($this->isWorkingDay($moment) && $minuteOfDay < $close) {
                return $minuteOfDay < $open ? $moment->startOfDay()->addMinutes($open) : $moment;
            }
            $moment = $moment->startOfDay()->addDay()->addMinutes($open);
        }

        throw new RuntimeException('Working calendar has no working days in range. Check the office hours, working days and holidays.');
    }

    private function local(CarbonInterface $moment): CarbonImmutable
    {
        return CarbonImmutable::instance($moment)->setTimezone(config('ememo.timezone', 'Africa/Kampala'));
    }

    private function toAppTimezone(CarbonImmutable $moment): CarbonImmutable
    {
        return $moment->setTimezone(config('app.timezone'));
    }

    /** @return array{0: int, 1: int} */
    private function hours(): array
    {
        return $this->hours ??= $this->settings->officeHours();
    }

    /** @return list<int> */
    private function workingDays(): array
    {
        return $this->workingDays ??= $this->settings->workingDays();
    }

    /** @return array<string, true> */
    private function holidays(): array
    {
        return $this->holidays ??= PublicHoliday::query()
            ->pluck('date')
            ->mapWithKeys(fn ($date) => [CarbonImmutable::parse($date)->toDateString() => true])
            ->all();
    }
}
