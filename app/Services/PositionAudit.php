<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\RecipientAlias;
use App\Models\User;
use App\Models\UserPosition;
use App\Services\EMemo\MemoShortTitle;
use Illuminate\Support\Collection;

/**
 * Checks positions against officers, departments and appointments, and
 * recommends a fix for each problem. It only reads: nothing is changed.
 *
 * Each section is a list of rows with the same keys: what was found, the
 * records concerned, and a recommended fix (Merge, Rename, Reassign,
 * Deactivate or Keep) with the reason.
 */
class PositionAudit
{
    /** Posts at this level or above (Commissioner, Assistant Commissioner) have one substantive holder. */
    private const SINGLE_HOLDER_LEVEL = 30;

    private const RANKS = ['commissioner', 'deputy', 'principal', 'senior', 'assistant', 'chief', 'under', 'undersecretary'];

    /** @var Collection<int, Position> */
    private Collection $positions;

    /** @var Collection<int, Collection<int, UserPosition>> every open appointment, by position */
    private Collection $appointments;

    /** @var Collection<int, User> */
    private Collection $users;

    /** @var Collection<int, Collection<int, RecipientAlias>> */
    private Collection $aliases;

    /** @var array<int, int> posts recommended for merging, and the post each goes into */
    private array $merging = [];

    /** @return array<string, array{title: string, note: string, rows: list<array<string, string|int>>}> */
    public function run(): array
    {
        $this->positions = Position::query()->where('active', true)->with(['organizationalUnit.department', 'supervisorPosition.organizationalUnit.department'])
            ->orderBy('hierarchy_level')->orderBy('title')->get()->keyBy('id');
        $this->appointments = UserPosition::query()->current()->with(['user' => fn ($user) => $user->withTrashed()->with('department')])
            ->orderBy('is_acting')->orderBy('id')->get()->groupBy('position_id');
        $this->users = User::query()->where('active', true)->with('department')->orderBy('full_name')->get()->keyBy('id');
        $this->aliases = RecipientAlias::query()->available()->where('target_type', Position::class)->orderBy('id')->get()->groupBy('target_id');

        return [
            'short_names' => ['title' => 'Wrong short names', 'note' => 'Memo lists show a post by its short name, so a wrong or shared one sends memos to the wrong post.', 'rows' => $this->shortNames()],
            'duplicates' => ['title' => 'Duplicates', 'note' => 'The same role recorded twice, under different names, or under a name too general to tell apart.', 'rows' => $this->duplicates()],
            'unassigned' => ['title' => 'Unassigned positions', 'note' => 'Active posts that no active officer holds. A memo sent to one reaches nobody.', 'rows' => $this->unassigned()],
            'no_position' => ['title' => 'Users without a position', 'note' => 'Active officers who cannot be reached through To or Thru, or whose post is in another department.', 'rows' => $this->usersWithoutPosition()],
            'departments' => ['title' => 'Department mismatches', 'note' => 'Posts in no department or the wrong one, and offices that have no posts at all.', 'rows' => $this->departments()],
            'inactive' => ['title' => 'Inactive holders', 'note' => 'Deactivated, locked or removed accounts that still hold a post.', 'rows' => $this->inactiveHolders()],
            'several' => ['title' => 'Several holders', 'note' => 'Posts with more than one officer. A memo to the post goes to all of them.', 'rows' => $this->severalHolders()],
        ];
    }

    /** "Senior ICT Officer" and "Senior Information Technology Officer" both give "senior it officer". */
    public static function normalize(string $title): string
    {
        $text = ' '.mb_strtolower(str_replace('&', ' and ', $title)).' ';
        foreach ([
            '/\binformation\s+(and\s+)?(communications?\s+)?technology\b|\bict\b|\bi\.t\.?(?=\s)/u' => 'it',
            '/\b(snr|sr)\b\.?/u' => 'senior',
            '/\b(asst|ass)\b\.?/u' => 'assistant',
            '/\bprogram\b/u' => 'programme',
            '/\blibraries\b/u' => 'library',
            '/\bmgt\b|\bmgmt\b/u' => 'management',
            '/\b(and|of|the|for)\b/u' => ' ',
            '/[^\p{L}\p{N}]+/u' => ' ',
        ] as $pattern => $replacement) {
            $text = (string) preg_replace($pattern, $replacement, $text);
        }

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /** The same words but for a slip of a letter or two in one of them ("Senioer"). */
    public static function isMisspelling(string $a, string $b): bool
    {
        $left = explode(' ', self::normalize($a));
        $right = explode(' ', self::normalize($b));
        if (count($left) !== count($right)) {
            return false;
        }
        $differences = 0;
        foreach ($left as $index => $word) {
            if ($word === $right[$index]) {
                continue;
            }
            $close = min(strlen($word), strlen($right[$index])) >= 5 && $word[0] === $right[$index][0] && levenshtein($word, $right[$index]) <= 2;
            if (! $close || ++$differences > 1) {
                return false;
            }
        }

        return $differences === 1;
    }

    /**
     * The rank a title stands for, whatever its specialism: every “Senior IT
     * Officer – …” is one grade. Each Commissioner’s post is its own.
     */
    public static function grade(string $title): string
    {
        $rank = self::normalize(preg_split('/\s+[–—-]\s+|,|\(/u', $title, 2)[0]);

        return preg_match('/(commissioner|director|secretary)$/', $rank) === 1 ? self::normalize($title) : $rank;
    }

    /** @return list<array<string, string|int>> */
    private function shortNames(): array
    {
        $rows = [];
        $wrong = [];
        foreach ($this->positions as $position) {
            $short = MemoShortTitle::for($position->title);
            $code = $position->organizationalUnit?->department?->code;
            foreach ($this->aliases->get($position->id, collect()) as $alias) {
                // Officer grades have one right abbreviation: SITO for a Senior IT Officer.
                if (preg_match('/^\p{Lu}{2,8}$/u', (string) $short) === 1 && preg_match('/^\p{Lu}{2,8}$/u', $alias->alias) === 1 && $alias->alias !== $short) {
                    $taken = $this->aliases->flatten()->contains(fn (RecipientAlias $other) => $other->alias === $short && $other->target_id !== $position->id);
                    $rows[] = $this->row("“{$position->title}” is shown as {$alias->alias}", $position, 'Rename', "Change the short name from {$alias->alias}, which is a different grade, to ".($taken && $code ? "{$short}/{$code} ({$short} alone is already used by another post)." : "{$short}."));
                    $wrong[$alias->id] = true;
                }
            }
        }
        $shared = $this->aliases->flatten()->filter(fn (RecipientAlias $alias) => $this->positions->has($alias->target_id) && ! isset($wrong[$alias->id]))->groupBy('normalized_alias')
            ->filter(fn (Collection $group) => $group->pluck('target_id')->unique()->count() > 1);
        foreach ($shared as $group) {
            foreach ($group->unique('target_id') as $alias) {
                $position = $this->positions[$alias->target_id];
                $code = $position->organizationalUnit?->department?->code;
                $short = MemoShortTitle::for($position->title, $alias->alias);
                $rows[] = $this->row("{$alias->alias} is used for {$group->pluck('target_id')->unique()->count()} different posts", $position, 'Rename', 'Make the short name unique by adding the department'.($code ? ", e.g. {$short}/{$code}" : '').'.');
            }
        }

        return $rows;
    }

    /** @return list<array<string, string|int>> */
    private function duplicates(): array
    {
        $rows = [];
        $all = $this->positions->values();
        foreach ($all as $index => $first) {
            foreach ($all->slice($index + 1) as $second) {
                $kind = $this->duplicateKind($first, $second);
                if ($kind === null) {
                    continue;
                }
                // Keep the post somebody holds; otherwise the one others report to, then the older one.
                [$keep, $drop] = collect([$first, $second])->sortBy([
                    fn (Position $a, Position $b) => count($this->holders($b)) <=> count($this->holders($a)),
                    fn (Position $a, Position $b) => $this->reports($b) <=> $this->reports($a),
                    fn (Position $a, Position $b) => $a->id <=> $b->id,
                ])->values()->all();
                $moves = array_filter([
                    ($held = count($this->holders($drop))) > 0 ? "move its {$held} holder(s)" : null,
                    ($reports = $this->reports($drop)) > 0 ? "move the {$reports} post(s) that report to it" : null,
                ]);
                $merge = "Merge #{$drop->id} into #{$keep->id} “{$keep->title}”".($moves === [] ? '; nobody holds it or reports to it.' : ': '.implode(' and ', $moves).'.');
                [$fix, $advice] = match ($kind) {
                    'same' => ['Merge', $merge],
                    'spelling' => ['Merge', $merge.' The names differ only in wording or spelling.'],
                    'standard' => ['Rename', "These are separate posts in different departments. Use one spelling for both: rename #{$drop->id} to “{$keep->title}”."],
                    'overlap' => ['Merge', $merge.' The names overlap, so first check the approved structure: if they are two real posts, keep both.'],
                };
                if ($fix === 'Merge') {
                    $this->merging[$drop->id] = $keep->id;
                }
                $rows[] = $this->row("Looks the same as #{$keep->id} “{$keep->title}” ({$this->place($keep)}; {$this->holderNames($keep)})", $drop, $fix, $advice);
            }
        }
        foreach ($this->positions as $position) {
            if (preg_match('/^(assistant |deputy )?commissioner$/i', trim($position->title)) === 1) {
                $area = preg_replace('/^(Department|Division|Office|Section|Unit) of (the )?| (Division|Section|Unit)$/iu', '', (string) $position->organizationalUnit?->name);
                $rows[] = $this->row('The title does not say which office it is', $position, 'Rename', "Rename to “{$position->title} – {$area}”.");
            } elseif (str_contains($position->title, '/') && ! str_contains($position->title, 'Commissioner/')) {
                $rows[] = $this->row('Two roles in one title', $position, 'Rename', 'Split into one post per role, or keep only the title its holders use.');
            }
        }

        return $rows;
    }

    private function duplicateKind(Position $a, Position $b): ?string
    {
        $sameUnit = $a->organizational_unit_id === $b->organizational_unit_id;
        $department = $a->organizationalUnit?->department_id;
        $sameDepartment = $department !== null && $department === $b->organizationalUnit?->department_id;
        [$left, $right] = [self::normalize($a->title), self::normalize($b->title)];

        if ($left === $right) {
            $sameWords = mb_strtolower(trim($a->title)) === mb_strtolower(trim($b->title));
            // A named Commissioner appears once in a department; a Driver in every division is a post of its own.
            $oneOfAKind = $sameDepartment && $a->hierarchy_level <= self::SINGLE_HOLDER_LEVEL && str_word_count($left) > 2;

            return match (true) {
                $sameUnit || $oneOfAKind => $sameWords ? 'same' : 'spelling',
                $sameWords => null,
                $sameDepartment => 'spelling',
                default => 'standard',
            };
        }
        if (self::isMisspelling($a->title, $b->title)) {
            return $sameDepartment || $sameUnit ? 'spelling' : 'standard';
        }
        if (! $sameUnit || $a->hierarchy_level !== $b->hierarchy_level) {
            return null;
        }
        // One title is the other plus a word or two, at the same grade.
        [$words, $others] = [explode(' ', $left), explode(' ', $right)];
        $sameRank = array_values(array_intersect($words, self::RANKS)) === array_values(array_intersect($others, self::RANKS));

        return $sameRank && min(count($words), count($others)) >= 2 && (self::within($words, $others) || self::within($others, $words)) ? 'overlap' : null;
    }

    /**
     * Every word appears in the other title in the same order, so "Records
     * Assistant" is not taken for "Assistant Records Officer".
     *
     * @param  list<string>  $words
     * @param  list<string>  $others
     */
    private static function within(array $words, array $others): bool
    {
        foreach ($others as $other) {
            if ($words !== [] && $words[0] === $other) {
                array_shift($words);
            }
        }

        return $words === [];
    }

    /** @return list<array<string, string|int>> */
    private function unassigned(): array
    {
        $waiting = $this->withoutPosition();
        $rows = [];
        foreach ($this->positions as $position) {
            if ($this->holders($position) !== []) {
                continue;
            }
            $department = $position->organizationalUnit?->department_id;
            $candidates = $waiting->filter(fn (User $user) => $department !== null && $user->department_id === $department && self::fits($user, $position));
            $reports = $this->reports($position);
            [$fix, $advice] = match (true) {
                isset($this->merging[$position->id]) => ['Merge', "Merge into #{$this->merging[$position->id]}; see the Duplicates sheet."],
                $candidates->isNotEmpty() => ['Reassign', 'Possible holder(s) in this department with no post: '.$candidates->take(6)->map(fn (User $user) => "{$user->full_name} ({$user->title})")->implode(', ').($candidates->count() > 6 ? ' and '.($candidates->count() - 6).' more' : '').'.'],
                $reports > 0 => ['Reassign', "{$reports} post(s) report to it. Appoint a holder or an acting officer. Until then keep it out of the To and Thru lists."],
                default => ['Deactivate', 'Nobody holds it, matches it or reports to it. Deactivate until it is filled; it can be switched on again.'],
            };
            $rows[] = $this->row('No active officer', $position, $fix, $advice);
        }

        return $rows;
    }

    /** @return list<array<string, string|int>> */
    private function usersWithoutPosition(): array
    {
        $rows = [];
        foreach ($this->withoutPosition() as $user) {
            if ($user->role === Role::Sysadmin) {
                $rows[] = $this->userRow('Administration account with no post', $user, 'Keep', 'An administration account does not need a post. Assign one only if this person also receives memos as an officer.');

                continue;
            }
            $matches = $this->positions->filter(fn (Position $position) => $user->department_id !== null
                && $position->organizationalUnit?->department_id === $user->department_id && self::fits($user, $position))
                ->sortBy(fn (Position $position) => count($this->holders($position)));
            $rows[] = $this->userRow('No post', $user, 'Reassign', match (true) {
                $matches->isNotEmpty() => 'Assign to '.$matches->take(4)->map(fn (Position $position) => "#{$position->id} “{$position->title}” ({$this->place($position)}; ".(($held = count($this->holders($position))) === 0 ? 'vacant' : "{$held} holder(s)").')')->implode(' or ').'.',
                $user->department_id === null => 'The account has no department either. Confirm the office, then create or choose the post.',
                default => "No post called “{$user->title}” exists in this department. Create it, or choose the post the officer really holds.",
            });
        }
        foreach ($this->appointments->flatten() as $appointment) {
            $position = $this->positions->get($appointment->position_id);
            $user = $this->users->get($appointment->user_id);
            if ($position !== null && $user !== null && ! $appointment->is_acting && $user->department_id !== $position->organizationalUnit?->department_id) {
                $rows[] = $this->userRow("Holds #{$position->id} “{$position->title}” in {$this->place($position)}", $user, 'Reassign', 'The account and the post are in different departments. Correct whichever is wrong.');
            }
        }

        return $rows;
    }

    /** @return list<array<string, string|int>> */
    private function departments(): array
    {
        $rows = [];
        foreach ($this->positions as $position) {
            $unit = $position->organizationalUnit;
            if ($unit === null) {
                $rows[] = $this->row('The post is in no office', $position, 'Reassign', 'Link it to its office and department.');
            } elseif ($unit->department_id === null) {
                $rows[] = $this->row('The office belongs to no department', $position, 'Reassign', 'Link the office to its department, unless it is meant to stand alone.');
            } elseif (! $unit->active) {
                $rows[] = $this->row('The office is inactive', $position, 'Reassign', 'Move the post to the office that replaced it, or deactivate it.');
            }
            $above = $position->supervisorPosition;
            $departmentAbove = $above?->organizationalUnit?->department_id;
            if ($departmentAbove !== null && $unit?->department_id !== null && $departmentAbove !== $unit->department_id) {
                $rows[] = $this->row("Reports to #{$above->id} “{$above->title}” in another department", $position, 'Reassign', 'Correct the reporting line, or the department.');
            }
        }
        // The department's name and its Commissioner's title should agree: "Libraries" or "Library".
        foreach ($this->positions as $position) {
            $name = preg_replace('/^Department of (the )?/iu', '', (string) $position->organizationalUnit?->department?->name);
            if (preg_match('/^Commissioner\s+[–—-]\s+(.+)$/u', $position->title, $area) === 1 && self::normalize($area[1]) === self::normalize($name) && strcasecmp($area[1], $name) !== 0) {
                $rows[] = $this->row("The department is called “{$name}” but its Commissioner’s title says “{$area[1]}”", $position, 'Rename', 'Use one name for both. The department’s name is printed at the top of internal memos.');
            }
        }
        $staffed = $this->positions->pluck('organizational_unit_id')->filter()->unique();
        $parents = OrganizationalUnit::query()->where('active', true)->whereNotNull('parent_id')->pluck('parent_id')->unique();
        foreach (OrganizationalUnit::query()->where('active', true)->with('department')->orderBy('name')->get() as $unit) {
            if ($staffed->contains($unit->id) || $parents->contains($unit->id)) {
                continue;
            }
            $rows[] = [
                'finding' => 'An office with no posts: memos cannot be addressed to it', 'id' => '', 'record' => '—',
                'office' => $unit->name, 'department' => $unit->department?->name ?? 'None', 'holders' => '—', 'fix' => 'Reassign',
                'advice' => 'Create the post of its head and appoint the officer, if the office should receive memos.',
            ];
        }

        return $rows;
    }

    /** @return list<array<string, string|int>> */
    private function inactiveHolders(): array
    {
        $rows = [];
        foreach ($this->appointments->flatten() as $appointment) {
            $user = $appointment->user;
            $position = $this->positions->get($appointment->position_id);
            if ($position === null || ($user !== null && $user->active && ! $user->locked && ! $user->trashed())) {
                continue;
            }
            $state = match (true) {
                $user === null || $user->trashed() => 'removed',
                ! $user->active => 'deactivated',
                default => 'locked',
            };
            $rows[] = $this->row(($user?->full_name ?? 'A deleted account')." still holds this post but the account is {$state}", $position, 'Reassign', $state === 'locked'
                ? 'Unlock the account if the officer is still in post; otherwise end the appointment.'
                : 'End the appointment and appoint the new holder.');
        }

        return $rows;
    }

    /** @return list<array<string, string|int>> */
    private function severalHolders(): array
    {
        $rows = [];
        foreach ($this->positions as $position) {
            $substantive = $this->appointments->get($position->id, collect())->where('is_acting', false)
                ->filter(fn (UserPosition $appointment) => $this->users->has($appointment->user_id))->unique('user_id')->count();
            if ($substantive < 2) {
                continue;
            }
            $rows[] = $position->hierarchy_level <= self::SINGLE_HOLDER_LEVEL
                ? $this->row("{$substantive} officers hold a post meant for one", $position, 'Reassign', 'Confirm who holds it. Move the others to their own posts, or record them as acting.')
                : $this->row("{$substantive} officers share this post", $position, 'Keep', 'Normal for this grade, but a memo to the post goes to all of them. Create one post per officer if memos must reach one person.');
        }

        // The posts meant for one officer first.
        return collect($rows)->sortBy(fn (array $row) => $row['fix'] === 'Keep' ? 1 : 0)->values()->all();
    }

    /** @return Collection<int, User> */
    private function withoutPosition(): Collection
    {
        $placed = $this->appointments->flatten()->filter(fn (UserPosition $appointment) => $this->positions->has($appointment->position_id))->pluck('user_id')->flip();

        return $this->users->reject(fn (User $user) => $placed->has($user->id));
    }

    /** The officer's job title is this post's, or one of the two leaves out the specialism. */
    public static function fits(User $user, Position $position): bool
    {
        $base = fn (string $title) => self::normalize(preg_split('/\s+[–—-]\s+|,|\(/u', $title, 2)[0]);
        [$title, $post] = [self::normalize((string) $user->title), self::normalize($position->title)];

        return $title !== '' && ($title === $post || $title === $base($position->title) || $base((string) $user->title) === $post);
    }

    /** @return list<string> active officers who hold the post now */
    private function holders(Position $position): array
    {
        return $this->appointments->get($position->id, collect())
            ->filter(fn (UserPosition $appointment) => $this->users->has($appointment->user_id))->unique('user_id')
            ->map(fn (UserPosition $appointment) => $this->users[$appointment->user_id]->full_name.($appointment->is_acting ? ' (acting)' : ''))->values()->all();
    }

    private function holderNames(Position $position): string
    {
        return implode(', ', $this->holders($position)) ?: 'vacant';
    }

    private function reports(Position $position): int
    {
        return $this->positions->where('supervisor_position_id', $position->id)->count();
    }

    private function place(Position $position): string
    {
        return $position->organizationalUnit?->name ?? 'no office';
    }

    /** @return array<string, string|int> */
    private function row(string $finding, Position $position, string $fix, string $advice): array
    {
        return [
            'finding' => $finding, 'id' => $position->id, 'record' => $position->title, 'office' => $this->place($position),
            'department' => $position->organizationalUnit?->department?->name ?? 'None', 'holders' => $this->holderNames($position),
            'fix' => $fix, 'advice' => $advice,
        ];
    }

    /** @return array<string, string|int> */
    private function userRow(string $finding, User $user, string $fix, string $advice): array
    {
        return [
            'finding' => $finding, 'id' => $user->id, 'record' => $user->full_name, 'office' => (string) ($user->title ?: 'No job title'),
            'department' => $user->department?->name ?? 'None', 'holders' => '—', 'fix' => $fix, 'advice' => $advice,
        ];
    }
}
