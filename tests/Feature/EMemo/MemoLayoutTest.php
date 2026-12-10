<?php

namespace Tests\Feature\EMemo;

use App\Models\EMemo\Memo;
use App\Models\User;
use App\Services\EMemo\MemoShortTitle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;

/** The memo's header, custom types and the From line. */
class MemoLayoutTest extends TestCase
{
    use RefreshDatabase;
    use UsesEMemoOffices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->offices();
    }

    /** @return array<string, mixed> */
    private function page(User $user, Memo $memo): array
    {
        return $this->actingAs($user)->get(route('ememo.show', $memo))->assertOk()->viewData('page')['props']['memo'];
    }

    public function test_the_department_is_in_the_header_of_internal_memos_only(): void
    {
        $department = $this->leit->department?->name ?? $this->draftAs($this->itoUser, $this->ito, [$this->cLeit])->originDepartment->name;
        foreach (['internal_memo' => true, 'loose_minute' => false, 'circular' => false, 'submission' => false, 'custom' => false] as $type => $shown) {
            $memo = $this->draftAs($this->itoUser, $this->ito, [$this->cLeit], ['type' => $type, 'custom_type' => 'Travel request']);
            $head = $this->page($this->itoUser, $memo)['letterhead'];
            $this->assertSame($shown ? $department : null, $head['department'], $type);
            $this->assertStringContainsString('P.O. Box 7063, Kampala', $head['address']);

            $html = $this->get(route('ememo.print', $memo))->assertOk()->getContent();
            $header = substr($html, strpos($html, '<table class="masthead"'), strpos($html, '<hr class="headrule">') - strpos($html, '<table class="masthead"'));
            $this->assertStringContainsString(e($head['address']), $header);
            $this->assertSame($shown, str_contains($header, e($department)), $type);
        }
    }

    public function test_a_custom_type_is_named_by_the_writer_and_used_everywhere(): void
    {
        $blank = $this->draftAs($this->itoUser, $this->ito, [$this->cLeit], ['type' => 'custom', 'custom_type' => '  ']);
        $this->signAs($this->itoUser, $blank)->assertSessionHasErrors(['custom_type' => 'Enter the memo type.']);

        $memo = $this->draftAs($this->itoUser, $this->ito, [$this->cLeit], ['type' => 'custom', 'custom_type' => ' Travel   request <b>']);
        $this->signAs($this->itoUser, $memo)->assertSessionHasNoErrors()->assertRedirect();
        $memo->refresh();
        $this->assertSame('Travel request <b>', $memo->custom_type);
        $this->assertStringContainsString('/GEN/', $memo->reference);
        $this->assertSame(['value' => 'custom', 'label' => 'Travel request <b>', 'heading' => 'TRAVEL REQUEST <B>'], $this->page($this->itoUser, $memo)['type']);
        $this->get(route('ememo.print', $memo))->assertOk()->assertSee('TRAVEL REQUEST <B>')->assertDontSee('TRAVEL REQUEST <B>', false);
        $rows = $this->get(route('ememo.folders.show', ['sent', 'type' => 'custom']))->viewData('page')['props']['rows'];
        $this->assertSame(['Travel request <b>'], array_column($rows, 'type'));

        // Any other type forgets the custom name.
        $other = $this->draftAs($this->itoUser, $this->ito, [$this->cLeit], ['type' => 'loose_minute', 'custom_type' => 'Travel request']);
        $this->assertNull($other->custom_type);
        $this->assertSame('LOOSE MINUTE', $this->page($this->itoUser, $other)['type']['heading']);
    }

    /** @return list<array{0: ?string, 1: ?string, 2: ?string}> */
    public static function titles(): array
    {
        return [
            ['IT Officer – Computer Programming', null, 'ITO'],
            ['Information Technology Officer', null, 'ITO'],
            ['Senior ICT Officer', null, 'SITO'],
            // A wrong short name in the directory never changes the grade.
            ['Senior IT Officer', 'ITO', 'SITO'],
            ['Principal IT Officer – IT Services', 'PITO', 'PITO'],
            ['Senior TVET Officer – Health', null, 'STVETO'],
            ['Senior Assistant Secretary', null, 'SAS'],
            ['Ag. Senior Education Officer', null, 'Ag. SEO'],
            ['Commissioner – Library, E-Learning and Information Technology', 'C/LEIT', 'C/LEIT'],
            ['Commissioner – Basic Education', 'Commissioner – Basic Education', 'Commissioner – Basic Education'],
            ['Principal Economist – Budgeting, Planning and Projects', null, 'Principal Economist'],
            ['Records Officer/Senior Assistant Records Officer', null, 'Records Officer/Senior Assistant Records Officer'],
            ['Driver', null, 'Driver'],
            ['C/HRM', null, 'C/HRM'],
            ['', 'PS/ES', 'PS/ES'],
            [null, null, null],
        ];
    }

    #[DataProvider('titles')]
    public function test_short_role_titles(?string $title, ?string $label, ?string $short): void
    {
        $this->assertSame($short, MemoShortTitle::for($title, $label));
    }
}
