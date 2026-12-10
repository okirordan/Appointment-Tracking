<?php

namespace App\Services\Mail;

use App\Models\CorrespondenceForward;
use App\Models\CorrespondenceRecipient;
use App\Models\CorrespondenceUpdate;
use App\Models\MailRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The titles and abbreviations a letter is shown with. They are worked out
 * once, when the record is written, and stored on it in `display_labels`.
 * Renaming a title or changing who holds a post then never changes how an
 * old letter reads.
 *
 * A record with no stored labels (written by a raw import) is worked out live
 * until `ats:store-mail-labels` fills it.
 */
class MailRecordLabels
{
    /** @var list<class-string<Model>> */
    public const MODELS = [MailRecord::class, CorrespondenceForward::class, CorrespondenceRecipient::class, CorrespondenceUpdate::class];

    private const SENDER = ['direction', 'source_type', 'sender_name', 'source_department_id', 'annotation_title_id', 'source_staff_user_id', 'prepared_on_behalf_of_user_id'];

    private const ADDRESSEE = ['destination_type', 'recipient_name', 'recipient_department_id', 'recipient_annotation_title_id', 'recipient_staff_user_id'];

    private const OFFICE = ['organizational_unit_id', 'department_id'];

    private const RECIPIENT = ['target_type', 'user_id', 'organizational_unit_id', 'department_id', 'recipient_name_snapshot', 'correspondence_forward_id'];

    /**
     * Each label, and the columns it is worked out from. A label is worked out
     * again only when one of its own columns is edited.
     */
    private const LABELS = [
        MailRecord::class => [
            'sender' => self::SENDER,
            'sender_short' => self::SENDER,
            'addressee' => self::ADDRESSEE,
            'addressee_short' => self::ADDRESSEE,
            'received_short' => self::OFFICE,
            'office_short' => self::OFFICE,
            'source_title_short' => ['annotation_title_id'],
            'source_title' => ['annotation_title_id'],
        ],
        CorrespondenceForward::class => [
            'from' => ['origin_annotation_title_id'],
            'from_short' => ['from_organizational_unit_id', 'from_office_snapshot', 'origin_title_snapshot'],
            'to' => ['recipient_annotation_title_id'],
        ],
        CorrespondenceRecipient::class => [
            'to' => self::RECIPIENT,
            'to_short' => self::RECIPIENT,
            'name_short' => ['recipient_name_snapshot'],
        ],
        CorrespondenceUpdate::class => [
            'from' => ['correspondence_forward_id', 'entry_method', 'source_name_snapshot', 'performed_by_office_snapshot'],
            'to' => ['entry_method', 'recipient_summary', 'destination_office_snapshot', 'destination_annotation_title_id', 'destination_user_id', 'destination_department_id', 'destination_office_alias_id'],
        ],
    ];

    /** What the labels read, loaded in bulk when many records are filled. */
    private const RELATIONS = [
        MailRecord::class => [
            'sourceDepartment', 'annotationTitle', 'sourceStaffUser', 'preparedOnBehalfOf', 'recipientDepartment', 'recipientAnnotationTitle',
            'recipientStaffUser', 'department', 'organizationalUnit.department', 'organizationalUnit.parent.department',
        ],
        CorrespondenceForward::class => ['originAnnotationTitle', 'recipientAnnotationTitle', 'fromOrganizationalUnit.department', 'fromOrganizationalUnit.parent.department'],
        CorrespondenceRecipient::class => ['forward.recipientAnnotationTitle', 'user', 'department', 'organizationalUnit.department'],
        CorrespondenceUpdate::class => [
            'forward.originAnnotationTitle', 'forward.fromOrganizationalUnit.department', 'destinationTitle', 'destinationUser', 'destinationDepartment', 'destinationAlias',
        ],
    ];

    public function __construct(
        private MailPartyDisplay $parties,
        private MinistryShorthand $shorthand,
        private BasicMailDirectory $directory,
        private OrganizationalRoutingLabel $routing,
    ) {}

    public function get(Model $record, string $label): ?string
    {
        $stored = $record->getAttribute('display_labels');

        return is_array($stored) && array_key_exists($label, $stored) ? $stored[$label] : $this->current($record, $label);
    }

    /** Called as a record is created or edited. */
    public function store(Model $record): void
    {
        // A copy with no loaded relations, so nothing stale is read and none are left on the record.
        $copy = $record->newInstance()->setRawAttributes($record->getAttributes());
        $stored = $record->getAttribute('display_labels');
        $labels = $stored ?? [];
        foreach (self::LABELS[$record::class] as $label => $columns) {
            if (! $record->exists || ($stored !== null && $record->isDirty($columns))) {
                $labels[$label] = $this->current($copy, $label);
            }
        }
        if ($labels !== ($stored ?? [])) {
            $record->setAttribute('display_labels', $labels);
        }
    }

    /** Records still waiting for their labels. */
    public function pending(): int
    {
        return array_sum(array_map(fn (string $model) => $this->unfilled($model)->count(), self::MODELS));
    }

    public function isComplete(): bool
    {
        foreach (self::MODELS as $model) {
            if ($this->unfilled($model)->exists()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Store what existing records display today. Safe to stop and repeat:
     * only records without labels are read, and nothing else on them changes.
     *
     * @param  (callable(int): void)|null  $progress  given the size of each finished batch
     */
    public function fill(int $batch = 500, ?callable $progress = null): int
    {
        $filled = 0;
        foreach (self::MODELS as $model) {
            $columns = array_values(array_unique(['id', ...array_merge(...array_values(self::LABELS[$model]))]));
            $this->unfilled($model)->select($columns)->with(self::RELATIONS[$model])->chunkById($batch, function ($records) use ($model, $progress, &$filled) {
                $cases = [];
                foreach ($records as $record) {
                    $labels = [];
                    foreach (array_keys(self::LABELS[$model]) as $label) {
                        $labels[$label] = $this->current($record, $label);
                    }
                    array_push($cases, $record->id, json_encode($labels, JSON_THROW_ON_ERROR));
                }
                // Not a model save: the record's own dates and search index must not move.
                $table = DB::getTablePrefix().(new $model)->getTable();
                $ids = $records->modelKeys();
                DB::update(
                    "update {$table} set display_labels = case id ".str_repeat('when ? then ? ', count($ids)).'end where display_labels is null and id in ('.implode(', ', array_fill(0, count($ids), '?')).')',
                    [...$cases, ...$ids],
                );
                $filled += count($ids);
                $progress !== null && $progress($records->count());
            });
        }

        return $filled;
    }

    private function unfilled(string $model): Builder
    {
        return $model::query()->withoutGlobalScopes()->whereNull('display_labels');
    }

    private function current(Model $record, string $label): ?string
    {
        return match ($record::class) {
            MailRecord::class => $this->mail($record, $label),
            CorrespondenceForward::class => match ($label) {
                'from' => $record->originAnnotationTitle?->shorthand,
                'from_short' => $this->shorthand->label($this->routing->headLabel($record->fromOrganizationalUnit, $record->from_office_snapshot) ?? $record->origin_title_snapshot),
                'to' => $record->recipientAnnotationTitle?->shorthand,
            },
            CorrespondenceRecipient::class => match ($label) {
                'to' => $this->parties->recipient($record),
                'to_short' => $this->shorthand->label($this->parties->recipient($record)),
                'name_short' => $this->shorthand->label($record->recipient_name_snapshot) ?? $record->recipient_name_snapshot,
            },
            CorrespondenceUpdate::class => match ($label) {
                'from' => $this->origin($record),
                'to' => $this->directory->correspondenceDisplay($record),
            },
            default => throw new InvalidArgumentException($record::class.' has no stored labels.'),
        };
    }

    private function mail(MailRecord $mail, string $label): ?string
    {
        return match ($label) {
            'sender' => $this->parties->sender($mail),
            'sender_short' => $mail->source_type === 'external' ? $mail->sender_name : $this->shorthand->label($this->parties->sender($mail)),
            'addressee' => $this->parties->addressee($mail),
            'addressee_short' => $mail->destination_type === 'external' ? $mail->recipient_name : $this->shorthand->label($this->parties->addressee($mail)),
            'received_short' => $this->shorthand->label($this->routing->headLabel($mail->organizationalUnit) ?? $mail->department?->name ?? 'Receiving office not recorded'),
            'office_short' => $this->shorthand->unit($mail->organizationalUnit) ?? $this->shorthand->label($mail->department?->name) ?? 'PS/ES',
            'source_title_short' => $mail->annotationTitle?->shorthand,
            'source_title' => $mail->annotationTitle?->full_title,
        };
    }

    private function origin(CorrespondenceUpdate $entry): ?string
    {
        $forward = $entry->forward;
        if ($forward?->originAnnotationTitle !== null) {
            return $this->get($forward, 'from');
        }
        $office = $forward?->from_office_snapshot
            ?: ($entry->entry_method === 'task_annotation' ? $entry->source_name_snapshot : null)
            ?: $entry->performed_by_office_snapshot;

        return $this->shorthand->unit($forward?->fromOrganizationalUnit) ?? $this->shorthand->label($office);
    }
}
