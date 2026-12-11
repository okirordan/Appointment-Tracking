<?php

namespace Database\Seeders;

use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoCategory;
use App\Models\EMemo\MemoGateway;
use App\Models\EMemo\MemoLetterhead;
use App\Models\EMemo\MemoMinutePhrase;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\PublicHoliday;
use App\Models\RetentionClass;
use App\Models\SubjectFile;
use App\Models\User;
use App\Models\UserPosition;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoDispatchService;
use App\Services\EMemo\MemoDraftService;
use App\Services\EMemo\MemoSpecimenService;
use App\Services\EMemo\Signing\MemoSigningCodes;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * e-Memo demo data, mirroring the prototype. Runs only when
 * EMEMO_DEMO_SEED=true and never in production:
 *
 *     php artisan db:seed --class=EMemoDemoSeeder
 *
 * It adds settings data (holidays, minute phrases, categories, the PS
 * gateway, letterheads, retention classes and subject files) and, where the
 * offices have a holder who can sign, a few sample memos sent through the
 * normal draft, sign and dispatch services. Notifications and email are
 * switched off while it runs. Running it again adds nothing twice.
 */
class EMemoDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! config('ememo.demo_seed') || app()->environment('production')) {
            $this->command?->warn('e-Memo demo data skipped: set EMEMO_DEMO_SEED=true outside production to seed it.');

            return;
        }

        // Nobody is emailed or notified about demo memos.
        Mail::fake();
        Notification::fake();

        $this->holidays();
        $this->phrases();
        $this->categories();
        $this->gateway();
        $this->letterheads();
        $this->records();
        if (config('ememo.enabled')) {
            $this->memos();
        } else {
            $this->command?->warn('Sample memos skipped: switch e-Memo on (EMEMO_ENABLED=true) to seed them.');
        }
    }

    /** Uganda public holidays. Verify each year against the gazetted list; Eid dates follow the moon and are not seeded. */
    private function holidays(): void
    {
        foreach ([
            '2026-12-25' => 'Christmas Day',
            '2026-12-26' => 'Boxing Day',
            '2027-01-01' => 'New Year’s Day',
            '2027-01-26' => 'Liberation Day',
            '2027-02-16' => 'Archbishop Janani Luwum Day',
            '2027-03-08' => 'International Women’s Day',
            '2027-03-26' => 'Good Friday',
            '2027-03-29' => 'Easter Monday',
            '2027-05-01' => 'Labour Day',
            '2027-06-03' => 'Martyrs’ Day',
            '2027-06-09' => 'National Heroes’ Day',
            '2027-10-09' => 'Independence Day',
        ] as $date => $name) {
            if (! PublicHoliday::query()->whereDate('date', $date)->exists()) {
                PublicHoliday::query()->create(['date' => $date, 'name' => $name]);
            }
        }
    }

    private function phrases(): void
    {
        foreach ([
            'Please handle this matter conclusively.',
            'For your information and necessary action.',
            'Please advise.',
            'Please discuss with me.',
            'Noted, thank you.',
        ] as $order => $text) {
            MemoMinutePhrase::query()->firstOrCreate(['text' => $text], ['sort_order' => $order + 1, 'active' => true]);
        }
    }

    private function categories(): void
    {
        $accounts = $this->position(['PA/ACCOUNTS'], ['Principal Accountant']);
        $usfa = $this->position(['US/FA'], ['Under Secretary%Finance%', 'Under Secretary']);
        $hrm = $this->position(['C/HRM'], ['Commissioner%Human Resource%']);

        foreach ([
            ['Procurement requisition', [], $accounts],
            ['Request for funds', array_filter([$usfa?->id]), $accounts],
            ['Travel clearance', [], null],
            ['Staff matter', array_filter([$hrm?->id]), null],
        ] as $order => [$name, $thru, $funds]) {
            MemoCategory::query()->firstOrCreate(['name' => $name], [
                'extra_thru_position_ids' => array_values($thru) ?: null,
                'funds_check' => $funds !== null,
                'funds_check_position_id' => $funds?->id,
                'active' => true,
                'sort_order' => $order + 1,
            ]);
        }
    }

    /** Memos to the PS wait in the Office of the PS first (FR-4.1). */
    private function gateway(): void
    {
        $ps = $this->position(['PS', 'PS/ES'], ['Permanent Secretary%']);
        $office = OrganizationalUnit::query()->where('active', true)->where('name', 'like', 'Office of the Permanent Secretary%')->first();
        if ($ps === null || $office === null) {
            $this->command?->warn('Gateway skipped: no PS position or Office of the Permanent Secretary unit found.');

            return;
        }
        MemoGateway::query()->firstOrCreate(['principal_position_id' => $ps->id], ['gateway_unit_id' => $office->id, 'active' => true]);
    }

    private function letterheads(): void
    {
        foreach ([
            ['Office of the Permanent Secretary%', 'Office of the Permanent Secretary'],
            ['%Library, E-Learning%', 'Department of Library, E-Learning and Information Technology'],
            ['Department of Human Resource Management%', 'Department of Human Resource Management'],
        ] as [$pattern, $line]) {
            $unit = OrganizationalUnit::query()->where('active', true)->where('name', 'like', $pattern)->orderBy('id')->first();
            MemoLetterhead::query()->firstOrCreate(['line_1' => 'MINISTRY OF EDUCATION AND SPORTS', 'line_2' => $line], [
                'organizational_unit_id' => $unit?->id,
                'address' => config('ememo.letterhead_address'),
                'active' => true,
            ]);
        }
    }

    /** A starter file plan for the registry desk. The Ministry's real file plan replaces it. */
    private function records(): void
    {
        $administrative = RetentionClass::query()->firstOrCreate(['name' => 'Administrative correspondence'], [
            'retention_years' => 7, 'disposal_action' => 'review', 'description' => 'Demo class: routine administrative memos.', 'active' => true,
        ]);
        $policy = RetentionClass::query()->firstOrCreate(['name' => 'Policy and decisions'], [
            'retention_years' => null, 'disposal_action' => 'transfer_to_archives', 'description' => 'Demo class: kept permanently.', 'active' => true,
        ]);
        $leit = OrganizationalUnit::query()->where('name', 'like', '%Library, E-Learning%')->orderBy('id')->first();
        $hrm = OrganizationalUnit::query()->where('name', 'like', 'Department of Human Resource Management%')->first();

        foreach ([
            ['DEMO/LEIT/ICT/1', 'ICT equipment and procurement', $leit, $administrative, false],
            ['DEMO/LEIT/ICT/2', 'ICT monitoring in schools', $leit, $administrative, false],
            ['DEMO/PS/POL/1', 'e-Memo adoption policy', null, $policy, false],
            ['DEMO/HRM/C/1', 'Staff discipline (confidential)', $hrm, $administrative, true],
        ] as [$code, $title, $unit, $class, $confidential]) {
            SubjectFile::query()->firstOrCreate(['code' => $code], [
                'title' => $title,
                'organizational_unit_id' => $unit?->id,
                'retention_class_id' => $class->id,
                'confidential' => $confidential,
                'status' => 'open',
            ]);
        }
    }

    /** Sample memos from the prototype, sent as their offices' holders. */
    private function memos(): void
    {
        $leit = $this->position(['C/LEIT'], ['Commissioner%Library%']);
        $hrm = $this->position(['C/HRM'], ['Commissioner%Human Resource%']);
        $accounts = $this->position(['PA/ACCOUNTS'], ['Principal Accountant']);

        $samples = [
            [$leit, [$hrm], 'internal_memo', 'for_approval', 'normal', 'Requisition for procurement of two face recognition biometric attendance systems',
                '<p>The Department of Library, E-Learning and Information Technology requests two face recognition biometric attendance systems for the headquarters entrances.</p><p>Quotations from three suppliers are attached for your consideration.</p>'],
            [$leit, [$accounts], 'internal_memo', 'for_action', 'urgent', 'Request for funds: TMIS mobile responsiveness upgrade',
                '<p>Funds are requested for the TMIS mobile responsiveness upgrade planned for this quarter.</p>'],
            [$hrm, [$leit], 'loose_minute', 'for_comment', 'normal', 'ICT support for the HR records digitisation exercise',
                '<p>Please comment on the ICT support the department can provide for the HR records digitisation exercise.</p>'],
        ];

        foreach ($samples as [$from, $to, $type, $action, $priority, $subject, $body]) {
            $to = array_values(array_filter($to));
            if ($from === null || $to === []) {
                $this->command?->warn("Skipped \"{$subject}\": its offices are not in this database.");

                continue;
            }
            if (Memo::query()->where('subject', $subject)->exists()) {
                continue;
            }
            $holder = $this->holder($from);
            if ($holder === null) {
                $this->command?->warn("Skipped \"{$subject}\": nobody who can sign holds {$from->title}.");

                continue;
            }
            try {
                $this->send($holder, $from, $to, compact('type', 'action', 'priority', 'subject', 'body'));
                $this->command?->info("Sent \"{$subject}\" as {$holder->full_name}.");
            } catch (Throwable $exception) {
                $this->command?->warn("Skipped \"{$subject}\": {$exception->getMessage()}");
            }
        }
    }

    /**
     * @param  list<Position>  $to
     * @param  array{type: string, action: string, priority: string, subject: string, body: string}  $memo
     */
    private function send(User $holder, Position $from, array $to, array $memo): void
    {
        $actor = app(MemoActorResolver::class)->for($holder);
        $draft = app(MemoDraftService::class)->save($actor, null, [
            'type' => $memo['type'],
            'priority' => $memo['priority'],
            'action_required' => $memo['action'],
            'from_position_id' => $from->id,
            'subject' => $memo['subject'],
            'body_html' => $memo['body'],
            'to' => array_map(fn (Position $position) => $position->id, $to),
            'thru' => [],
            'cc' => [],
            'thru_skips' => [],
        ]);
        $code = app(MemoSigningCodes::class)->issue($holder, $draft);
        app(MemoDispatchService::class)->dispatch($draft, $actor, $code);
    }

    /** A current holder who may sign: active, password set, and with a specimen on file when one is required. */
    private function holder(Position $position): ?User
    {
        $specimens = app(MemoSpecimenService::class);

        return UserPosition::query()->current()->where('position_id', $position->id)->with('user')->get()
            ->map->user->filter()
            ->first(function (User $user) use ($specimens) {
                if (! $user->active || $user->locked || $specimens->blockedReason($user) !== null) {
                    return false;
                }
                try {
                    $specimens->require($user);

                    return true;
                } catch (Throwable) {
                    return false;
                }
            });
    }

    /**
     * @param  list<string>  $abbreviations
     * @param  list<string>  $titles  LIKE patterns
     */
    private function position(array $abbreviations, array $titles): ?Position
    {
        return Position::query()->where('active', true)->whereIn('abbreviation', $abbreviations)->orderBy('hierarchy_level')->first()
            ?? Position::query()->where('active', true)->where(function ($query) use ($titles) {
                foreach ($titles as $title) {
                    $query->orWhere('title', 'like', $title);
                }
            })->orderBy('hierarchy_level')->first();
    }
}
