<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\RecipientAlias;
use App\Models\Role;
use App\Models\User;
use App\Models\UserPosition;
use App\Services\PositionAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/** The position audit finds each kind of problem, recommends a fix and changes nothing. */
class PositionAuditTest extends TestCase
{
    use RefreshDatabase;

    private Department $department;

    private OrganizationalUnit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->department = Department::factory()->create(['name' => 'Department of Libraries and Information Technology', 'code' => 'LIT']);
        $this->unit = OrganizationalUnit::query()->create(['name' => 'Division of IT', 'code' => 'LIT-IT', 'type' => 'division', 'department_id' => $this->department->id, 'active' => true]);
    }

    private function position(string $title, int $level = 60, ?OrganizationalUnit $unit = null): Position
    {
        return Position::query()->create(['title' => $title, 'role_id' => Role::findOrCreate('user', 'web')->id, 'organizational_unit_id' => ($unit ?? $this->unit)->id, 'hierarchy_level' => $level, 'active' => true]);
    }

    private function officer(string $title, ?Position $post = null, array $attributes = []): User
    {
        $user = User::factory()->create(['title' => $title, 'department_id' => $this->department->id, ...$attributes]);
        if ($post !== null) {
            UserPosition::query()->create(['user_id' => $user->id, 'position_id' => $post->id, 'is_primary' => true, 'is_acting' => false, 'active' => true, 'starts_at' => now()->subDay()]);
        }

        return $user;
    }

    /** @return list<array<string, string|int>> the rows about one record */
    private function about(array $section, Position|User $record): array
    {
        return array_values(array_filter($section['rows'], fn (array $row) => $row['id'] === $record->id));
    }

    public function test_titles_are_compared_by_meaning_and_spelling(): void
    {
        $this->assertSame(PositionAudit::normalize('Senior ICT Officer'), PositionAudit::normalize('Senior Information Technology Officer'));
        $this->assertSame(PositionAudit::normalize('Senior IT Officer'), PositionAudit::normalize('Snr. Information and Communications Technology Officer'));
        $this->assertTrue(PositionAudit::isMisspelling('Senioer ICT Officer', 'Senior IT Officer'));
        $this->assertFalse(PositionAudit::isMisspelling('Senior IT Officer', 'Principal IT Officer'));
        $this->assertFalse(PositionAudit::isMisspelling('Senior IT Officer', 'Senior IT Officer'));
    }

    public function test_it_finds_each_kind_of_problem(): void
    {
        $senior = $this->position('Senior Information Technology Officer');
        $same = $this->position('Senior ICT Officer');
        $typo = $this->position('Senioer ICT Officer');
        $this->officer('Senior ICT Officer', $senior);
        $records = $this->position('Records Assistant');
        $this->position('Assistant Records Officer');
        $commissioner = $this->position('Commissioner – Library and Information Technology', 20);
        $this->officer('Commissioner', $commissioner);
        $this->officer('Commissioner', $commissioner);
        $driver = $this->position('Driver', 90);
        $this->officer('Driver', $driver);
        $this->officer('Driver', $driver);
        $left = $this->position('Librarian');
        $gone = $this->officer('Librarian', $left, ['active' => false]);
        $itOfficer = $this->position('IT Officer – Systems');
        $waiting = $this->officer('Information Technology Officer');
        $unmatched = $this->officer('Assistant Commissioner - Statistics');
        $elsewhere = $this->officer('Driver', $driver, ['department_id' => Department::factory()->create()->id]);
        RecipientAlias::query()->create(['alias' => 'ITO', 'normalized_alias' => 'ito', 'target_type' => Position::class, 'target_id' => $senior->id, 'active' => true]);

        $report = app(PositionAudit::class)->run();

        foreach ([$same, $typo] as $duplicate) {
            $row = collect($this->about($report['duplicates'], $duplicate))->first(fn (array $row) => str_contains($row['advice'], "into #{$senior->id} "));
            $this->assertSame('Merge', $row['fix'] ?? null);
            $this->assertSame('Merge', $this->about($report['unassigned'], $duplicate)[0]['fix']);
        }
        $this->assertSame([], $this->about($report['duplicates'], $records), 'A Records Assistant is not an Assistant Records Officer.');

        $this->assertStringContainsString('to SITO.', $this->about($report['short_names'], $senior)[0]['advice']);

        $this->assertSame('Reassign', $this->about($report['unassigned'], $itOfficer)[0]['fix']);
        $this->assertStringContainsString($waiting->full_name, $this->about($report['unassigned'], $itOfficer)[0]['advice']);
        $this->assertSame('Deactivate', $this->about($report['unassigned'], $records)[0]['fix']);
        $this->assertStringContainsString("#{$itOfficer->id} ", $this->about($report['no_position'], $waiting)[0]['advice']);
        $this->assertStringContainsString('No post called', $this->about($report['no_position'], $unmatched)[0]['advice']);
        $this->assertStringContainsString('different departments', $this->about($report['no_position'], $elsewhere)[0]['advice']);

        $this->assertStringContainsString($gone->full_name, $this->about($report['inactive'], $left)[0]['finding']);
        $this->assertStringContainsString('deactivated', $this->about($report['inactive'], $left)[0]['finding']);
        $this->assertStringContainsString('Libraries', $this->about($report['departments'], $commissioner)[0]['finding']);
        $this->assertSame('Reassign', $this->about($report['several'], $commissioner)[0]['fix']);
        $this->assertSame('Keep', $this->about($report['several'], $driver)[0]['fix']);
    }

    public function test_the_command_writes_the_report_and_changes_nothing(): void
    {
        $this->officer('=1+1', $this->position('=HYPERLINK("x")'));
        $path = tempnam(sys_get_temp_dir(), 'audit').'.xlsx';
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*select\b/i', $query->sql) !== 1) {
                $writes[] = $query->sql;
            }
        });

        try {
            $this->artisan('ats:audit-positions', ['--output' => $path])->assertSuccessful();
            $this->assertSame([], $writes);
            $book = IOFactory::load($path);
            $this->assertSame(['Summary', 'Wrong short names', 'Duplicates', 'Unassigned positions', 'Users without a position', 'Department mismatches', 'Inactive holders', 'Several holders'], $book->getSheetNames());
            $this->assertSame('Nothing found.', $book->getSheetByName('Inactive holders')->getCell('B2')->getValue());
        } finally {
            @unlink($path);
        }
    }
}
