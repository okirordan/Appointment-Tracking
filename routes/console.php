<?php

use App\Models\ImpersonationSession;
use App\Services\ImpersonationService;
use Illuminate\Support\Facades\Schedule;

// Overdue detection runs early each morning, Kampala time (PRD §22.3).
Schedule::command('ats:notify-overdue')->dailyAt('06:00')->timezone('Africa/Kampala')->name('ats:notify-overdue');

Schedule::call(function () {
    ImpersonationSession::whereNull('ended_at')->where('expires_at', '<=', now())->each(
        fn ($support) => app(ImpersonationService::class)->close($support, 'Session timed out'),
    );
})->everyMinute()->name('Close expired support sessions');

// e-Memo clocks: colours, BR-14 escalation, reminders and bring-ups (plan §4).
Schedule::command('ememo:tick')->everyFifteenMinutes()->withoutOverlapping()->name('ememo:tick');

// e-Memo morning run: coverage gaps, acknowledgement reminders, daily digest.
Schedule::command('ememo:daily')->dailyAt('06:30')->timezone('Africa/Kampala')->withoutOverlapping()->name('ememo:daily');

// Changes of position planned for a later date take effect at the start of that day.
Schedule::command('ats:apply-appointments')->everyFiveMinutes()->withoutOverlapping()->name('ats:apply-appointments');
