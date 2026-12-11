<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoPriority;
use App\Enums\EMemo\MemoType;
use App\Models\Setting;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Typed e-Memo business settings (FR-12.2), stored in the shared settings
 * table under "ememo.*" keys. Open decisions D1–D3 are settings here rather
 * than hard-coded values. Every change is written to the audit log.
 */
class EMemoSettings
{
    public const REFERENCE_TOKENS = ['{OFFICE}', '{YYYY}', '{YY}', '{TYPE}'];

    /** @var array<string, string> Values being saved together, so paired checks (office hours) see the new pair. */
    private array $pending = [];

    public function __construct(private AuditLogger $audit) {}

    /**
     * key => [type, default, label]. Types: int, bool, time, string, days, pattern.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public function definitions(): array
    {
        $definitions = [
            // D3: turnaround time per priority, in working days.
            'ememo.tat.normal_days' => ['int', (string) MemoPriority::Normal->defaultTatDays(), 'Normal turnaround (working days)'],
            'ememo.tat.urgent_days' => ['int', (string) MemoPriority::Urgent->defaultTatDays(), 'Urgent turnaround (working days)'],
            'ememo.tat.very_urgent_days' => ['int', (string) MemoPriority::VeryUrgent->defaultTatDays(), 'Very urgent turnaround (working days)'],
            'ememo.tat.gateway_days' => ['int', '1', 'Gateway turnaround (working days)'],
            'ememo.orange_threshold_percent' => ['int', '75', 'Due-soon threshold (% of turnaround used)'],
            'ememo.office_hours.start' => ['time', '08:00', 'Office day starts'],
            'ememo.office_hours.end' => ['time', '17:00', 'Office day ends'],
            'ememo.working_days' => ['days', '1,2,3,4,5', 'Working days (ISO 1 = Monday)'],
            // Reminder cadence once a clock is red, in working minutes.
            'ememo.reminders.normal_red_minutes' => ['int', '540', 'Normal: remind every (working minutes) once overdue'],
            'ememo.reminders.urgent_red_minutes' => ['int', '270', 'Urgent: remind every (working minutes) once overdue'],
            'ememo.reminders.very_urgent_red_minutes' => ['int', '120', 'Very urgent: remind every (working minutes) once overdue'],
            'ememo.clarification.reminder_hours' => ['int', '48', 'Remind an officer asked for clarification every (hours) until they reply'],
            'ememo.escalation.second_level' => ['bool', '0', 'Second-level escalation'],
            'ememo.reopen_window_days' => ['int', '90', 'Closing office may reopen within (days)'],
            'ememo.routing.resume_at_returner' => ['bool', '1', 'A resubmitted memo resumes at the officer who returned it (off: from the start of the chain)'],
            // D1: legal opinion pending on signature image plus a one-time code.
            'ememo.signing.method' => ['string', 'image_otp', 'Signing method'],
            'ememo.signing.allow_totp' => ['bool', '1', 'Accept a code from an authenticator app when signing, as well as an emailed code'],
            'ememo.signing.require_specimen' => ['bool', '1', 'Officers need a specimen signature on file before they submit or act on a memo'],
            'ememo.signing.minimum_hierarchy_level' => ['int', '40', 'Positions at this level or more senior may sign'],
            // D2: registry reference format.
            'ememo.reference.office_code_source' => ['string', 'department', 'Office code in references (department or unit)'],
            // BR-17: warn in phase 1, block in phase 2.
            'ememo.filing.block_close_unfiled' => ['bool', '0', 'Block closing memos that are not filed'],
            'ememo.attachments.max_kb' => ['int', '20480', 'Largest attachment (KB)'],
            'ememo.digest.time' => ['time', '07:00', 'Daily digest time'],
        ];

        foreach (MemoType::cases() as $type) {
            $definitions["ememo.reference.pattern.{$type->value}"] = ['pattern', $type->defaultReferencePattern(), "{$type->label()} reference pattern"];
        }
        // Paper memos scanned in by Records are numbered apart, so they never take a number an office will issue.
        $definitions['ememo.reference.pattern.paper'] = ['pattern', 'MoES/PAPER/{YYYY}/{NNNN}', 'Scanned paper memo reference pattern'];

        return $definitions;
    }

    public function raw(string $key): string
    {
        $definition = $this->definition($key);

        return Setting::value($key, $definition[1]) ?? $definition[1];
    }

    public function int(string $key): int
    {
        return (int) $this->raw($key);
    }

    public function bool(string $key): bool
    {
        return $this->raw($key) === '1';
    }

    /**
     * Validate and store one setting, auditing the before and after values.
     */
    public function set(string $key, string|int|bool $value, ?User $actor = null): void
    {
        [$type] = $this->definition($key);
        $normalized = $this->normalize($key, $type, $value);
        $before = $this->raw($key);
        if ($before === $normalized) {
            return;
        }

        Setting::put($key, $normalized);
        $this->audit->log('settings', "Changed e-Memo setting {$key}", $actor, 'Setting', null, [
            'key' => $key,
            'before' => $before,
            'after' => $normalized,
        ]);
    }

    /**
     * Validate every value first and save them together: one bad value saves
     * nothing. Each change is audited on its own. Returns the changed keys.
     *
     * @param  array<string, string|int|bool>  $values
     * @return list<string>
     */
    public function setMany(array $values, ?User $actor = null): array
    {
        $definitions = $this->definitions();
        $errors = [];
        $normalized = [];
        $this->pending = array_map(fn ($value) => is_bool($value) ? ($value ? '1' : '0') : trim((string) $value), $values);
        try {
            foreach ($values as $key => $value) {
                if (! array_key_exists($key, $definitions)) {
                    $errors[$key] = ['This setting does not exist.'];

                    continue;
                }
                try {
                    $normalized[$key] = $this->normalize($key, $definitions[$key][0], $value);
                } catch (ValidationException $exception) {
                    $errors = [...$errors, ...$exception->errors()];
                }
            }
        } finally {
            $this->pending = [];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $changed = [];
        DB::transaction(function () use ($normalized, $actor, &$changed) {
            foreach ($normalized as $key => $value) {
                $before = $this->raw($key);
                if ($before === $value) {
                    continue;
                }
                Setting::put($key, $value);
                $this->audit->log('settings', "Changed e-Memo setting {$key}", $actor, 'Setting', null, ['key' => $key, 'before' => $before, 'after' => $value]);
                $changed[] = $key;
            }
        });

        return $changed;
    }

    public function tatDays(MemoPriority $priority): int
    {
        return $this->int(match ($priority) {
            MemoPriority::Normal => 'ememo.tat.normal_days',
            MemoPriority::Urgent => 'ememo.tat.urgent_days',
            MemoPriority::VeryUrgent => 'ememo.tat.very_urgent_days',
        });
    }

    public function gatewayTatDays(): int
    {
        return $this->int('ememo.tat.gateway_days');
    }

    public function orangeThresholdPercent(): int
    {
        return $this->int('ememo.orange_threshold_percent');
    }

    /** @return array{0: int, 1: int} Office start and end, in minutes after midnight. */
    public function officeHours(): array
    {
        return [$this->minutes($this->raw('ememo.office_hours.start')), $this->minutes($this->raw('ememo.office_hours.end'))];
    }

    /** @return list<int> ISO weekday numbers (1 = Monday … 7 = Sunday). */
    public function workingDays(): array
    {
        return array_map('intval', explode(',', $this->raw('ememo.working_days')));
    }

    public function reopenWindowDays(): int
    {
        return $this->int('ememo.reopen_window_days');
    }

    public function blockCloseUnfiled(): bool
    {
        return $this->bool('ememo.filing.block_close_unfiled');
    }

    /** @param MemoType|string $type a memo type, its value, or "paper" */
    public function referencePattern(MemoType|string $type): string
    {
        return $this->raw('ememo.reference.pattern.'.($type instanceof MemoType ? $type->value : $type));
    }

    public function officeCodeSource(): string
    {
        return $this->raw('ememo.reference.office_code_source');
    }

    public function signingMinimumHierarchyLevel(): int
    {
        return $this->int('ememo.signing.minimum_hierarchy_level');
    }

    public function resumeAtReturner(): bool
    {
        return $this->bool('ememo.routing.resume_at_returner');
    }

    /** Officers must have a specimen signature on file before they submit or act on a memo. */
    public function requireSpecimen(): bool
    {
        return $this->bool('ememo.signing.require_specimen');
    }

    public function clarificationReminderHours(): int
    {
        return max(1, $this->int('ememo.clarification.reminder_hours'));
    }

    public function secondLevelEscalation(): bool
    {
        return $this->bool('ememo.escalation.second_level');
    }

    public function redReminderMinutes(MemoPriority $priority): int
    {
        return $this->int("ememo.reminders.{$priority->value}_red_minutes");
    }

    public function attachmentMaxKb(): int
    {
        return $this->int('ememo.attachments.max_kb');
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function definition(string $key): array
    {
        $definitions = $this->definitions();
        if (! array_key_exists($key, $definitions)) {
            throw new \InvalidArgumentException("Unknown e-Memo setting [{$key}].");
        }

        return $definitions[$key];
    }

    private function normalize(string $key, string $type, string|int|bool $value): string
    {
        $fail = fn (string $message) => throw ValidationException::withMessages([$key => $message]);
        $text = is_bool($value) ? ($value ? '1' : '0') : trim((string) $value);

        switch ($type) {
            case 'int':
                if (! preg_match('/^\d{1,6}$/', $text)) {
                    $fail('Enter a whole number.');
                }
                $number = (int) $text;
                if ($number < 1 && ! str_contains($key, 'threshold')) {
                    $fail('Enter a number greater than zero.');
                }
                if ($key === 'ememo.orange_threshold_percent' && ($number < 1 || $number > 99)) {
                    $fail('Enter a percentage between 1 and 99.');
                }

                return (string) $number;
            case 'bool':
                if (! in_array($text, ['0', '1'], true)) {
                    $fail('Choose on or off.');
                }

                return $text;
            case 'time':
                if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $text)) {
                    $fail('Enter a time as HH:MM.');
                }
                $this->assertOfficeHours($key, $text, $fail);

                return $text;
            case 'days':
                $days = array_values(array_unique(array_map('intval', array_filter(explode(',', $text), fn ($day) => trim($day) !== ''))));
                sort($days);
                if ($days === [] || array_diff($days, range(1, 7)) !== []) {
                    $fail('Choose at least one working day.');
                }

                return implode(',', $days);
            case 'pattern':
                $this->assertPattern($text, $fail);

                return $text;
            default:
                if ($key === 'ememo.reference.office_code_source' && ! in_array($text, ['department', 'unit'], true)) {
                    $fail('Choose department or unit.');
                }
                if ($key === 'ememo.signing.method' && ! in_array($text, ['image_otp'], true)) {
                    $fail('Only signature image with re-authentication is available until PKI signing (phase 3).');
                }

                return mb_substr($text, 0, 255);
        }
    }

    private function assertOfficeHours(string $key, string $time, callable $fail): void
    {
        if (! in_array($key, ['ememo.office_hours.start', 'ememo.office_hours.end'], true)) {
            return;
        }
        $start = $key === 'ememo.office_hours.start' ? $time : ($this->pending['ememo.office_hours.start'] ?? $this->raw('ememo.office_hours.start'));
        $end = $key === 'ememo.office_hours.end' ? $time : ($this->pending['ememo.office_hours.end'] ?? $this->raw('ememo.office_hours.end'));
        if ($this->minutes($end) <= $this->minutes($start)) {
            $fail('The office day must end after it starts.');
        }
    }

    /**
     * A pattern needs a sequence token ({NNN…}) and a year token: series
     * restart each year, so a pattern without the year would repeat numbers.
     */
    private function assertPattern(string $pattern, callable $fail): void
    {
        if (mb_strlen($pattern) > 120) {
            $fail('Keep the pattern under 120 characters.');
        }
        if (! preg_match('/\{N{3,8}\}/', $pattern)) {
            $fail('Include a sequence token such as {NNNN}.');
        }
        if (! str_contains($pattern, '{YYYY}') && ! str_contains($pattern, '{YY}')) {
            $fail('Include the year as {YYYY} or {YY}.');
        }
        $stripped = preg_replace('/\{N{3,8}\}/', '', str_replace(self::REFERENCE_TOKENS, '', $pattern));
        if (str_contains((string) $stripped, '{') || str_contains((string) $stripped, '}')) {
            $fail('Use only the tokens {OFFICE}, {YYYY}, {YY}, {TYPE} and {NNNN}.');
        }
        if (! preg_match('#^[A-Za-z0-9/{}\-_.]+$#', $pattern)) {
            $fail('Use letters, numbers, / - _ . and tokens only.');
        }
    }

    private function minutes(string $time): int
    {
        [$hours, $minutes] = array_map('intval', explode(':', $time));

        return $hours * 60 + $minutes;
    }
}
