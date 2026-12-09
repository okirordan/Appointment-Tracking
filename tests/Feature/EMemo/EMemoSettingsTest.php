<?php

namespace Tests\Feature\EMemo;

use App\Enums\EMemo\MemoPriority;
use App\Enums\EMemo\MemoType;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\EMemo\EMemoSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** FR-12.2 and open decisions D1–D3 are settings, not hard-coded values. */
class EMemoSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_defaults_match_the_prototype(): void
    {
        $settings = app(EMemoSettings::class);

        // D3: 5 / 2 / 1 working days.
        $this->assertSame(5, $settings->tatDays(MemoPriority::Normal));
        $this->assertSame(2, $settings->tatDays(MemoPriority::Urgent));
        $this->assertSame(1, $settings->tatDays(MemoPriority::VeryUrgent));
        $this->assertSame(1, $settings->gatewayTatDays());
        $this->assertSame(75, $settings->orangeThresholdPercent());
        $this->assertSame(90, $settings->reopenWindowDays());
        $this->assertSame([480, 1020], $settings->officeHours());
        $this->assertSame([1, 2, 3, 4, 5], $settings->workingDays());
        $this->assertFalse($settings->blockCloseUnfiled());
        $this->assertSame('image_reauth', $settings->raw('ememo.signing.method'));
        // D2: reference patterns.
        $this->assertSame('MoES/{OFFICE}/MEMO/{YYYY}/{NNNN}', $settings->referencePattern(MemoType::InternalMemo));
        $this->assertSame('MoES/{OFFICE}/LM/{YYYY}/{NNNN}', $settings->referencePattern(MemoType::LooseMinute));
        $this->assertSame('MoES/PS/CIRC/{YYYY}/{NNNN}', $settings->referencePattern(MemoType::Circular));
        $this->assertSame('MoES/SUB/{YYYY}/{NNNN}', $settings->referencePattern(MemoType::Submission));
    }

    public function test_changes_are_stored_and_audited(): void
    {
        $admin = User::factory()->create();
        $settings = app(EMemoSettings::class);

        $settings->set('ememo.tat.normal_days', 4, $admin);

        $this->assertSame(4, $settings->tatDays(MemoPriority::Normal));
        $log = AuditLog::query()->where('action', 'Changed e-Memo setting ememo.tat.normal_days')->firstOrFail();
        $this->assertSame($admin->id, $log->actor_user_id);
        $this->assertSame(['key' => 'ememo.tat.normal_days', 'before' => '5', 'after' => '4'], $log->metadata_json);
    }

    public function test_an_unchanged_value_writes_no_audit_entry(): void
    {
        app(EMemoSettings::class)->set('ememo.tat.normal_days', 5);

        $this->assertSame(0, AuditLog::query()->where('category', 'settings')->count());
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function invalidValues(): array
    {
        return [
            'pattern without a sequence' => ['ememo.reference.pattern.internal_memo', 'MoES/{OFFICE}/{YYYY}'],
            'pattern without the year' => ['ememo.reference.pattern.internal_memo', 'MoES/{OFFICE}/{NNNN}'],
            'pattern with an unknown token' => ['ememo.reference.pattern.internal_memo', 'MoES/{DEPT}/{YYYY}/{NNNN}'],
            'pattern with spaces' => ['ememo.reference.pattern.internal_memo', 'MoES {OFFICE}/{YYYY}/{NNNN}'],
            'zero turnaround' => ['ememo.tat.urgent_days', '0'],
            'text turnaround' => ['ememo.tat.urgent_days', 'two'],
            'threshold of 100' => ['ememo.orange_threshold_percent', '100'],
            'bad time' => ['ememo.office_hours.start', '8am'],
            'no working days' => ['ememo.working_days', ''],
            'unknown office code source' => ['ememo.reference.office_code_source', 'division'],
            'PKI before phase 3' => ['ememo.signing.method', 'pki'],
        ];
    }

    #[DataProvider('invalidValues')]
    public function test_invalid_values_are_rejected(string $key, string $value): void
    {
        $this->expectException(ValidationException::class);
        app(EMemoSettings::class)->set($key, $value);
    }

    public function test_unknown_keys_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        app(EMemoSettings::class)->raw('ememo.nope');
    }
}
