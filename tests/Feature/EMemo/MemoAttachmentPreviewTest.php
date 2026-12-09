<?php

namespace Tests\Feature\EMemo;

use App\Enums\EMemo\MemoStatus;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoAttachment;
use App\Models\EMemo\MemoClock;
use App\Models\EMemo\MemoSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;
use ZipArchive;

/**
 * Reading attachments in the app, clear dates in the memo lists, adding a
 * specimen signature from the sign dialog, and the drafts left behind by the
 * old send-for-review flow.
 */
class MemoAttachmentPreviewTest extends TestCase
{
    use RefreshDatabase;
    use UsesEMemoOffices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->offices();
        Storage::fake(config('ememo.disk'));
    }

    private function attach(Memo $memo, UploadedFile $file): MemoAttachment
    {
        $this->actingAs($this->pitoUser)->post(route('ememo.drafts.attachments.store', $memo), ['file' => $file])->assertSessionHasNoErrors();

        return $memo->attachments()->latest('id')->firstOrFail();
    }

    private function docx(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'docx');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zip->addFromString('word/styles.xml', '<?xml version="1.0"?><w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            .'<w:style w:styleId="Heading1"><w:name w:val="heading 1"/></w:style></w:styles>');
        $zip->addFromString('word/numbering.xml', '<?xml version="1.0"?><w:numbering xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            .'<w:abstractNum w:abstractNumId="0"><w:lvl w:ilvl="0"><w:numFmt w:val="decimal"/></w:lvl></w:abstractNum><w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num></w:numbering>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            .'<w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Laptop procurement</w:t></w:r></w:p>'
            .'<w:p><w:pPr><w:jc w:val="center"/></w:pPr><w:r><w:rPr><w:b/></w:rPr><w:t>Approved budget</w:t></w:r><w:r><w:t xml:space="preserve"> line &lt;script&gt;alert(1)&lt;/script&gt;</w:t></w:r></w:p>'
            .'<w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr><w:r><w:t>First quotation</w:t></w:r></w:p>'
            .'<w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr><w:r><w:t>Second quotation</w:t></w:r></w:p>'
            .'<w:tbl><w:tr><w:tc><w:tcPr><w:gridSpan w:val="2"/></w:tcPr><w:p><w:r><w:t>Supplier</w:t></w:r></w:p></w:tc></w:tr>'
            .'<w:tr><w:tc><w:p><w:r><w:t>Acme</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>UGX 4,200,000</w:t></w:r></w:p></w:tc></w:tr></w:tbl>'
            .'</w:body></w:document>');
        $zip->close();

        return new UploadedFile($path, 'Quotations.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true);
    }

    private function xlsx(): UploadedFile
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Budget');
        $sheet->fromArray([['Item', 'Cost'], ['Laptops', 4200000], ['Total', '=B2']]);
        $sheet->getStyle('A1:B1')->getFont()->setBold(true);
        $sheet->mergeCells('A5:B5');
        $sheet->setCellValue('A5', 'Prepared by ICT');
        $book->createSheet()->setTitle('Suppliers')->setCellValue('A1', 'Acme Ltd');
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        (new Xlsx($book))->save($path);

        return new UploadedFile($path, 'Budget.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    public function test_a_pdf_and_an_image_open_inline_for_people_on_the_memo_only(): void
    {
        $memo = $this->draftAs($this->pitoUser, $this->pito, [$this->cHrm]);
        $pdf = $this->attach($memo, UploadedFile::fake()->create('quotation.pdf', 40, 'application/pdf'));
        $image = $this->attach($memo, UploadedFile::fake()->image('site-photo.jpg', 640, 480));
        $this->signAs($this->pitoUser, $memo)->assertSessionHasNoErrors();

        $response = $this->actingAs($this->hrmHead)->get(route('ememo.attachments.preview', [$memo, $pdf]))->assertOk();
        $this->assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('SAMEORIGIN', $response->headers->get('X-Frame-Options'));
        $this->actingAs($this->hrmHead)->get(route('ememo.attachments.preview', [$memo, $image]))->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        $outsider = $this->holder($this->position($this->leit, 'Records Officer', 70));
        $this->actingAs($outsider)->get(route('ememo.attachments.preview', [$memo, $pdf]))->assertForbidden();

        $files = $this->actingAs($this->hrmHead)->get(route('ememo.show', $memo))->viewData('page')['props']['memo']['attachments'];
        $this->assertSame(['pdf', 'image'], array_column(array_column($files, 'preview'), 'kind'));
        $this->assertSame(route('ememo.attachments.preview', [$memo, $pdf]), $files[0]['preview']['url']);
        $this->assertSame('pdf', $files[0]['extension']);
    }

    public function test_a_word_document_is_shown_as_a_formatted_page_with_no_scripts(): void
    {
        $memo = $this->draftAs($this->pitoUser, $this->pito, [$this->cHrm]);
        $file = $this->attach($memo, $this->docx());

        $html = $this->actingAs($this->pitoUser)->get(route('ememo.attachments.preview', [$memo, $file]))
            ->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->getContent();

        $this->assertStringContainsString('<h1>Laptop procurement</h1>', $html);
        $this->assertStringContainsString('<p style="text-align:center"><strong>Approved budget</strong>', $html);
        $this->assertStringContainsString('<ol class="decimal"><li>First quotation</li><li>Second quotation</li></ol>', $html);
        $this->assertStringContainsString('<td colspan="2"><p>Supplier</p></td>', $html);
        $this->assertStringContainsString('UGX 4,200,000', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script', $html);
    }

    public function test_a_spreadsheet_is_shown_with_its_sheets_formatting_and_merged_cells(): void
    {
        $memo = $this->draftAs($this->pitoUser, $this->pito, [$this->cHrm]);
        $file = $this->attach($memo, $this->xlsx());

        $html = $this->actingAs($this->pitoUser)->get(route('ememo.attachments.preview', [$memo, $file]))->assertOk()->getContent();

        // The page body must not share the hidden-tab class, or the whole sheet disappears.
        $this->assertStringContainsString('<body class="kind-sheet">', $html);
        $this->assertStringContainsString('<label for="sheet-0">Budget</label>', $html);
        $this->assertStringContainsString('<label for="sheet-1">Suppliers</label>', $html);
        $this->assertStringContainsString('<td style="font-weight:700">Item</td>', $html);
        $this->assertStringContainsString('4200000', $html);
        $this->assertStringContainsString('<td colspan="2">Prepared by ICT</td>', $html);
        $this->assertStringContainsString('Acme Ltd', $html);
        $this->assertStringNotContainsString('<script', $html);
    }

    public function test_an_old_word_file_has_no_preview_and_is_downloaded_instead(): void
    {
        $memo = $this->draftAs($this->pitoUser, $this->pito, [$this->cHrm]);
        $file = $this->attach($memo, UploadedFile::fake()->create('minutes.doc', 20, 'application/msword'));

        $this->actingAs($this->pitoUser)->get(route('ememo.attachments.preview', [$memo, $file]))->assertStatus(415);
        $attachments = $this->actingAs($this->pitoUser)->get(route('ememo.drafts.edit', $memo))->viewData('page')['props']['detail']['attachments'];
        $this->assertSame(['kind' => 'none', 'url' => null], $attachments[0]['preview']);
    }

    public function test_memo_lists_say_when_each_memo_was_received_sent_or_saved_with_the_time(): void
    {
        $this->travelTo(now()->setTime(9, 5));
        $memo = $this->sendAs($this->pitoUser, $this->pito, [$this->cHrm]);
        $this->travelTo(now()->setTime(14, 30));
        $draft = $this->draftAs($this->pitoUser, $this->pito, [$this->cHrm], ['subject' => 'Still being written']);

        $inbox = $this->actingAs($this->hrmHead)->get(route('ememo.folders.show', 'inbox'))->viewData('page')['props']['rows'];
        $this->assertSame(['label' => 'Received', 'day' => 'Today', 'date' => 'Wed 9 Dec 2026', 'time' => '09:05'], array_intersect_key($inbox[0]['when'], array_flip(['label', 'day', 'date', 'time'])));

        $sent = $this->actingAs($this->pitoUser)->get(route('ememo.folders.show', 'sent'))->viewData('page')['props']['rows'];
        $this->assertSame(['Sent', '09:05'], [$sent[0]['when']['label'], $sent[0]['when']['time']]);
        $this->assertSame('5 hours ago', $sent[0]['when']['ago']);

        $drafts = $this->actingAs($this->pitoUser)->get(route('ememo.folders.show', 'drafts'))->viewData('page')['props']['rows'];
        $this->assertSame([$draft->uuid], array_column($drafts, 'uuid'));
        $this->assertSame(['Saved', '14:30'], [$drafts[0]['when']['label'], $drafts[0]['when']['time']]);

        $this->travelTo(now()->addDays(3));
        $later = $this->actingAs($this->hrmHead)->get(route('ememo.folders.show', 'inbox'))->viewData('page')['props']['rows'];
        $this->assertSame(['Wed 9 Dec 2026', '09:05'], [$later[0]['when']['day'], $later[0]['when']['time']]);
        $this->assertSame($memo->uuid, $later[0]['uuid']);
    }

    public function test_an_officer_adds_their_specimen_from_the_sign_dialog_and_stays_on_the_memo(): void
    {
        $memo = $this->draftAs($this->pitoUser, $this->pito, [$this->cHrm]);
        MemoSignature::query()->where('user_id', $this->pitoUser->id)->update(['active' => false]);

        $props = $this->actingAs($this->pitoUser)->get(route('ememo.drafts.edit', $memo))->viewData('page')['props'];
        $this->assertSame(['on_file' => false, 'required' => true], array_intersect_key($props['specimen'], array_flip(['on_file', 'required'])));

        // Submitting without one says why instead of leaving the page as it was.
        $this->signAs($this->pitoUser, $memo)->assertSessionHasErrors('signature');
        $this->assertSame(MemoStatus::Draft, $memo->refresh()->status);

        $back = parse_url(route('ememo.drafts.edit', $memo), PHP_URL_PATH);
        $this->actingAs($this->pitoUser)->post(route('ememo.my-signature.store'), ['file' => UploadedFile::fake()->image('signature.png', 400, 120), 'back' => $back])
            ->assertRedirect($back);
        $this->assertTrue($this->actingAs($this->pitoUser)->get(route('ememo.drafts.edit', $memo))->viewData('page')['props']['specimen']['on_file']);

        $this->signAs($this->pitoUser, $memo)->assertSessionHasNoErrors();
        $this->assertNotNull($memo->refresh()->dispatched_at);
        $drafts = $this->actingAs($this->pitoUser)->get(route('ememo.folders.show', 'drafts'))->viewData('page')['props']['rows'];
        $this->assertSame([], $drafts, 'A submitted memo leaves Drafts.');
    }

    public function test_memos_left_under_review_by_the_old_flow_go_back_to_their_writers_drafts(): void
    {
        $memo = $this->draftAs($this->pitoUser, $this->pito, [$this->cHrm]);
        $memo->forceFill(['status' => MemoStatus::UnderReview])->save();
        $clock = MemoClock::query()->create([
            'memo_id' => $memo->id, 'kind' => 'review', 'position_id' => $this->acIct->id,
            'started_at' => now(), 'budget_minutes' => 60, 'due_at' => now()->addHour(),
        ]);
        $version = $memo->lock_version;

        (require database_path('migrations/2026_12_10_000001_return_legacy_review_memos_to_drafts.php'))->up();

        $memo->refresh();
        $this->assertSame(MemoStatus::Draft, $memo->status);
        $this->assertSame($version + 1, $memo->lock_version);
        $this->assertNotNull($clock->refresh()->completed_at);
        $this->actingAs($this->pitoUser)->get(route('ememo.drafts.edit', $memo))->assertOk();
    }
}
