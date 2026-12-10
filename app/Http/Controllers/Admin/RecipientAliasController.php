<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Position;
use App\Models\RecipientAlias;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Mail\SharedTitleDirectory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Extra words that find a post, department or unit. A post's own abbreviation is edited on the post. */
class RecipientAliasController extends Controller
{
    public function __construct(private AuditLogger $audit, private SharedTitleDirectory $directory) {}

    public function store(Request $request): RedirectResponse
    {
        [$validated, $targetClass] = $this->validated($request);
        $alias = DB::transaction(function () use ($validated, $targetClass, $request) {
            $alias = RecipientAlias::create([
                ...$validated,
                'target_type' => $targetClass,
                'created_by_user_id' => $request->user()->id,
                'updated_by_user_id' => $request->user()->id,
                'active' => true,
            ]);
            $this->directory->link($alias);

            return $alias;
        });
        $this->audit->log('settings', "Created recipient shorthand {$alias->alias}", $request->user(), 'RecipientAlias', $alias->id, [
            'after' => $alias->only('alias', 'normalized_alias', 'target_type', 'target_id', 'active'),
        ]);

        return back()->with('success', 'Search word added.');
    }

    public function update(Request $request, RecipientAlias $recipientAlias): RedirectResponse
    {
        [$validated, $targetClass] = $this->validated($request, $recipientAlias);
        $before = $recipientAlias->only('alias', 'normalized_alias', 'target_type', 'target_id', 'active');
        DB::transaction(function () use ($recipientAlias, $validated, $targetClass, $request): void {
            $recipientAlias->update([
                ...$validated,
                'target_type' => $targetClass,
                'updated_by_user_id' => $request->user()->id,
            ]);
            $recipientAlias->unsetRelation('target');
            $this->directory->link($recipientAlias);
        });
        $this->audit->log('settings', "Updated recipient shorthand {$recipientAlias->alias}", $request->user(), 'RecipientAlias', $recipientAlias->id, [
            'before' => $before,
            'after' => $recipientAlias->only('alias', 'normalized_alias', 'target_type', 'target_id', 'active'),
        ]);

        return back()->with('success', 'Search word updated.');
    }

    public function toggle(Request $request, RecipientAlias $recipientAlias): RedirectResponse
    {
        $this->refuseAbbreviation($recipientAlias);
        $before = $recipientAlias->active;
        DB::transaction(function () use ($recipientAlias, $before, $request): void {
            $recipientAlias->update(['active' => ! $before, 'updated_by_user_id' => $request->user()->id]);
            $this->directory->link($recipientAlias);
        });
        $action = $recipientAlias->active ? 'Activated' : 'Deactivated';
        $this->audit->log('settings', "{$action} recipient shorthand {$recipientAlias->alias}", $request->user(), 'RecipientAlias', $recipientAlias->id, [
            'before' => ['active' => $before],
            'after' => ['active' => $recipientAlias->active],
        ]);

        return back()->with('success', "{$action} search word {$recipientAlias->alias}.");
    }

    /** @return array{0: array<string, mixed>, 1: class-string<Model>} */
    private function validated(Request $request, ?RecipientAlias $existing = null): array
    {
        $validated = $request->validate([
            'alias' => ['required', 'string', 'max:100', 'regex:/[A-Za-z0-9]/'],
            // Shorthand belongs to the post, so it still works when the person moves.
            'target_type' => ['required', Rule::in(array_diff(array_keys(RecipientAlias::TARGET_TYPES), ['officer']))],
            'target_id' => ['required', 'integer', 'min:1'],
        ], [
            'target_type.in' => 'Link the word to a position, department, directorate or unit. A word for a person belongs to the post they hold.',
        ]);
        $this->refuseAbbreviation($existing);
        $targetClass = RecipientAlias::targetClass($validated['target_type']);
        $target = $targetClass::query()->whereKey($validated['target_id'])->first();

        if (! $this->targetIsActive($target)) {
            throw ValidationException::withMessages(['target_id' => 'Select an active recipient, position, department, directorate, unit or office.']);
        }

        $duplicate = RecipientAlias::query()
            ->where('normalized_alias', RecipientAlias::normalize($validated['alias']))
            ->where('target_type', $targetClass)
            ->where('target_id', $validated['target_id'])
            ->when($existing !== null, fn ($query) => $query->whereKeyNot($existing->id))
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['alias' => 'This shorthand already points to the selected target.']);
        }

        if ($target instanceof Position && $target->abbreviation === null) {
            throw ValidationException::withMessages(['target_id' => 'This position has no abbreviation yet. Add that on the position first, then any extra words.']);
        }

        unset($validated['target_type']);

        return [$validated, $targetClass];
    }

    private function refuseAbbreviation(?RecipientAlias $alias): void
    {
        $target = $alias?->target;
        if ($target instanceof Position && $target->abbreviation !== null && RecipientAlias::normalize($target->abbreviation) === $alias->normalized_alias) {
            throw ValidationException::withMessages(['alias' => "{$alias->alias} is the abbreviation of {$target->title}. Change it on that position."]);
        }
    }

    private function targetIsActive(?Model $target): bool
    {
        if ($target === null || ($target->getAttribute('active') !== null && ! $target->getAttribute('active'))) {
            return false;
        }

        return ! $target instanceof User || ! $target->locked;
    }
}
