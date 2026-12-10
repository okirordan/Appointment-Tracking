<?php

namespace Tests\Feature\EMemo;

use App\Models\Position;
use App\Services\EMemo\MemoReportingLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\EMemo\Concerns\BuildsEMemoFixtures;
use Tests\TestCase;

/** FR-3.2 Thru suggestion and the BR-14 escalation target come from the reporting line. */
class MemoReportingLineTest extends TestCase
{
    use BuildsEMemoFixtures, RefreshDatabase;

    private function line(): MemoReportingLine
    {
        return app(MemoReportingLine::class);
    }

    public function test_an_explicit_supervisor_position_wins(): void
    {
        $unit = $this->unit('LEIT', 'LEIT');
        $director = $this->position($unit, 'Director', 20);
        $commissioner = $this->position($unit, 'Commissioner – LEIT', 20, $director);

        $this->assertSame($director->id, $this->line()->supervisorOf($commissioner)?->id);
        $this->assertFalse($this->line()->usesFallback($commissioner));
    }

    public function test_without_one_the_next_more_senior_position_in_the_unit_is_used(): void
    {
        $unit = $this->unit('LEIT', 'LEIT');
        $commissioner = $this->position($unit, 'Commissioner – LEIT', 20);
        $assistant = $this->position($unit, 'Assistant Commissioner – ICT', 30);
        $principal = $this->position($unit, 'Principal IT Officer', 40);
        $this->position($unit, 'Senior IT Officer', 50);

        $this->assertSame($assistant->id, $this->line()->supervisorOf($principal)?->id);
        $this->assertSame($commissioner->id, $this->line()->supervisorOf($assistant)?->id);
        $this->assertTrue($this->line()->usesFallback($principal));
    }

    public function test_then_the_head_of_the_nearest_parent_unit(): void
    {
        $department = $this->unit('LEIT', 'LEIT');
        $commissioner = $this->position($department, 'Commissioner – LEIT', 20);
        $this->position($department, 'Principal Librarian', 40);
        $division = $this->unit('ICT Division', 'LEIT-ICT', $department, type: 'division');
        $pito = $this->position($division, 'Principal IT Officer', 40);

        $this->assertSame($commissioner->id, $this->line()->supervisorOf($pito)?->id);
    }

    public function test_the_most_senior_office_has_no_supervisor(): void
    {
        $ops = $this->unit('Office of the Permanent Secretary', 'OPS', type: 'office');
        $ps = $this->position($ops, 'Permanent Secretary', 10);

        $this->assertNull($this->line()->supervisorOf($ps));
    }

    public function test_the_thru_chain_runs_up_to_but_not_including_a_senior_addressee(): void
    {
        $ops = $this->unit('Office of the Permanent Secretary', 'OPS', type: 'office');
        $ps = $this->position($ops, 'Permanent Secretary', 10);
        $finance = $this->unit('Finance and Administration', 'FA');
        $usFa = $this->position($finance, 'Under Secretary – Finance and Administration', 15, $ps);
        $directorate = $this->unit('Directorate of Basic and Secondary Education', 'DBSE');
        $director = $this->position($directorate, 'Director – BSE', 18, $usFa);
        $leit = $this->unit('LEIT', 'LEIT', $directorate);
        $commissioner = $this->position($leit, 'Commissioner – LEIT', 20, $director);
        $assistant = $this->position($leit, 'Assistant Commissioner – ICT', 30);
        array_map(fn (Position $post) => $this->holder($post), [$usFa, $director, $commissioner, $assistant]);

        $chain = $this->line()->thruChain($assistant, $ps)->map(fn (Position $position) => $position->title)->all();

        // The prototype's compose route: AC/ICT → … → Director → US/FA → Office of the PS.
        $this->assertSame(['Commissioner – LEIT', 'Director – BSE', 'Under Secretary – Finance and Administration'], $chain);
        $this->assertSame(['Director – BSE', 'Under Secretary – Finance and Administration'], $this->line()->thruChain($commissioner, $ps)->pluck('title')->all());
    }

    public function test_no_thru_chain_when_the_addressee_is_not_senior(): void
    {
        $hrm = $this->unit('HRM', 'HRM');
        $leit = $this->unit('LEIT', 'LEIT');
        $cHrm = $this->position($hrm, 'Commissioner – HRM', 20);
        $cLeit = $this->position($leit, 'Commissioner – LEIT', 20);
        $pito = $this->position($leit, 'Principal IT Officer', 40);

        $this->assertTrue($this->line()->thruChain($cLeit, $cHrm)->isEmpty(), 'peer office');
        $this->assertTrue($this->line()->thruChain($cLeit, $pito)->isEmpty(), 'junior office');
    }

    public function test_a_supervisor_loop_cannot_hang_the_suggestion(): void
    {
        $unit = $this->unit('LEIT', 'LEIT');
        $top = $this->position($unit, 'Permanent Secretary', 5);
        $a = $this->position($unit, 'Office A', 30);
        $b = $this->position($unit, 'Office B', 30, $a);
        $a->update(['supervisor_position_id' => $b->id]);
        $this->holder($a);
        $this->holder($b);

        $this->assertSame(['Office A'], $this->line()->thruChain($b, $top)->pluck('title')->all());
    }

    public function test_a_memo_climbs_rank_by_rank_even_when_everyone_reports_to_the_head(): void
    {
        $leit = $this->unit('LEIT', 'LEIT');
        $commissioner = $this->position($leit, 'Commissioner – LEIT', 20);
        $assistant = $this->position($leit, 'Assistant Commissioner – ICT', 30, $commissioner);
        $pito = $this->position($leit, 'Principal Information Technology Officer', 40, $commissioner);
        $sito = $this->position($leit, 'Senior IT Officer', 50, $commissioner);
        $librarian = $this->position($leit, 'Senior Librarian', 50, $commissioner);
        $ito = $this->position($leit, 'IT Officer – Networks', 60, $commissioner);
        $driver = $this->position($leit, 'Driver', 80, $commissioner);
        array_map(fn (Position $post) => $this->holder($post), [$commissioner, $pito, $sito, $librarian, $ito, $driver]);

        $up = fn (Position $post) => $this->line()->immediateSenior($post)?->title;
        $this->assertSame($sito->title, $up($ito));
        $this->assertSame($pito->title, $up($sito));
        $this->assertSame($commissioner->title, $up($pito), 'The vacant Assistant Commissioner is passed over.');
        $this->assertSame($commissioner->title, $up($librarian), 'An IT officer is not a librarian’s senior.');
        $this->assertSame($commissioner->title, $up($driver));
        $this->assertNull($up($commissioner));

        $this->holder($assistant);
        $this->assertSame($assistant->title, $up($pito));
        // Escalation still goes to the post they report to.
        $this->assertSame($commissioner->id, $this->line()->supervisorOf($ito)?->id);
    }
}
