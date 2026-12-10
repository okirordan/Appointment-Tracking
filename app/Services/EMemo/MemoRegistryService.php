<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoAction;
use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Enums\EMemo\MemoType;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoParty;
use App\Models\EMemo\MemoReferenceSeries;
use App\Models\Position;
use App\Models\SubjectFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The registry desk (E8): the unfiled queue, the reference series and
 * scanning in paper memos. Records never sees confidential memos here; they
 * are reported as counts only (BR-15).
 */
class MemoRegistryService
{
    public function __construct(
        private MemoReferenceService $references,
        private MemoOfficeDirectory $offices,
        private MemoDispatchService $dispatch,
        private MemoDraftService $files,
        private MemoHistory $history,
    ) {}

    /**
     * Issued memos with no folio yet (FR-8.3).
     *
     * @return Builder<Memo>
     */
    public function unfiled(bool $confidential = false): Builder
    {
        return Memo::query()->whereNotNull('dispatched_at')->whereNull('folio_number')
            ->where('status', '!=', MemoStatus::Recalled->value)->where('confidential', $confidential);
    }

    /** @return array{unfiled: int, unfiled_confidential: int, issued: int, paper: int, gaps: int, year: int} */
    public function counts(): array
    {
        $year = $this->year();
        $held = Memo::withTrashed()->whereNotNull('reference_series_id')->selectRaw('reference_series_id, count(*) as held')
            ->groupBy('reference_series_id')->pluck('held', 'reference_series_id');
        $series = MemoReferenceSeries::query()->get();

        return [
            'unfiled' => $this->unfiled()->count(),
            'unfiled_confidential' => $this->unfiled(true)->count(),
            'issued' => (int) $series->where('year', $year)->where('memo_type', '!=', MemoReferenceService::PAPER)->sum('last_number'),
            'paper' => Memo::query()->where('paper_origin', true)->count(),
            // Numbers issued that no memo carries. Always 0 unless data was changed outside the system.
            'gaps' => (int) $series->sum(fn (MemoReferenceSeries $row) => max(0, $row->last_number - (int) $held->get($row->id, 0))),
            'year' => $year,
        ];
    }

    /** @return list<array{id: int, office: string, type: string, issued: int, next: string}> */
    public function series(): array
    {
        return MemoReferenceSeries::query()->where('year', $this->year())->orderBy('office_code')->orderBy('memo_type')->get()
            ->map(fn (MemoReferenceSeries $row) => [
                'id' => $row->id,
                'office' => $row->office_code === '*' ? 'All offices' : $row->office_code,
                'type' => MemoType::tryFrom($row->memo_type)?->label() ?? 'Paper memo',
                'issued' => (int) $row->last_number,
                'next' => $this->references->nextIn($row),
            ])->all();
    }

    /**
     * The file each memo probably belongs on: the one its unit last filed
     * on, or else an open file its unit owns.
     *
     * @param  Collection<int, Memo>  $memos
     * @return array<int, int> memo id => subject file id
     */
    public function suggestions(Collection $memos): array
    {
        $units = $memos->pluck('origin_unit_id')->filter()->unique()->values();
        if ($units->isEmpty()) {
            return [];
        }
        $open = SubjectFile::query()->where('status', 'open')->where('confidential', false);
        $owned = (clone $open)->whereIn('organizational_unit_id', $units)->orderByDesc('code')->pluck('id', 'organizational_unit_id');
        $latest = Memo::query()->whereIn('origin_unit_id', $units)->whereNotNull('filed_at')->where('confidential', false)
            ->whereIn('subject_file_id', (clone $open)->select('id'))->selectRaw('max(id) as id')->groupBy('origin_unit_id')->pluck('id');
        $used = Memo::query()->whereKey($latest)->pluck('subject_file_id', 'origin_unit_id');

        return $memos->mapWithKeys(fn (Memo $memo) => [$memo->id => $used->get($memo->origin_unit_id) ?? $owned->get($memo->origin_unit_id)])
            ->filter()->map(fn ($id) => (int) $id)->all();
    }

    /**
     * FR-8.5: register a paper memo. It is from the office that wrote it, not
     * from Records, keeps its own date and reference, gets a number in the
     * paper series and goes on to the addressee (through a gateway, if the
     * office has one) like any other memo.
     *
     * @param  array{original_reference?: ?string, original_date: string, subject: string}  $data
     */
    public function scanIn(MemoActor $actor, Position $from, Position $to, array $data, UploadedFile $scan): Memo
    {
        return DB::transaction(function () use ($actor, $from, $to, $data, $scan) {
            $original = trim((string) ($data['original_reference'] ?? ''));
            // The office row lock makes two officers scanning the same memo queue up here.
            Position::query()->whereKey($from->id)->lockForUpdate()->first();
            $twin = $original === '' ? null : Memo::query()->where('paper_origin', true)->where('origin_position_id', $from->id)
                ->whereRaw('lower(original_reference) = ?', [mb_strtolower($original)])->first();
            if ($twin !== null) {
                throw ValidationException::withMessages(['original_reference' => "This paper memo is already registered as {$twin->reference}."]);
            }

            $unit = $from->organizationalUnit;
            $label = $this->offices->label($from);
            $note = 'Paper memo, scanned in by Records. The signed original is in the attached scan.';
            $memo = Memo::query()->create([
                'type' => MemoType::InternalMemo,
                'action_required' => MemoAction::ForAction,
                'subject' => trim($data['subject']),
                'body_html' => "<p>{$note}</p>",
                'body_text' => $note.($original === '' ? '' : " Original reference: {$original}."),
                'origin_position_id' => $from->id,
                'signatory_position_id' => $from->id,
                'origin_unit_id' => $unit?->id,
                'origin_department_id' => $unit?->department_id,
                'origin_label' => $label,
                'original_from_label' => $label,
                'paper_origin' => true,
                'original_reference' => $original === '' ? null : $original,
                'original_date' => $data['original_date'],
            ]);
            foreach ([[MemoPartyRole::From, $from, MemoPartyState::Done], [MemoPartyRole::To, $to, MemoPartyState::Pending]] as [$role, $office, $state]) {
                MemoParty::query()->create([
                    'memo_id' => $memo->id, 'role' => $role, 'sequence' => 1, 'position_id' => $office->id, 'state' => $state,
                    'label_snapshot' => $this->offices->label($office), 'unit_snapshot' => $office->organizationalUnit?->name,
                ]);
            }
            $memo->refresh(); // Priority, status and the rest take their database defaults.
            $reference = $this->references->issue($memo);
            $this->history->record($memo, MemoEventType::ScannedIn, $actor->user, array_filter(['reference' => $reference, 'original_reference' => $original]));
            $this->files->storeFile($memo, $actor, $scan, null, 'scan');
            $this->dispatch->receivePaper($memo, $actor);

            return $memo->refresh();
        });
    }

    private function year(): int
    {
        return (int) now()->setTimezone(config('ememo.timezone'))->format('Y');
    }
}
