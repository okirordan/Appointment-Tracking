<?php

namespace App\Services\EMemo;

use App\Models\EMemo\Memo;
use App\Models\User;

/**
 * Staff whose account holds no office (no current appointment to an active
 * position) still write memos. Such a memo is from them personally: their
 * name, job title and the unit or department on their account. It carries no
 * office, so only they (or their delegate) sign it, follow it and receive it.
 */
class MemoPersonalOrigin
{
    /** @return array{title: string, office: ?string, unit_id: ?int, department_id: ?int} */
    public function for(User $user): array
    {
        // A secretary belongs to the office they are attached to.
        $unit = $user->currentSecretaryAttachment()->with('organizationalUnit')->first()?->organizationalUnit ?? $user->organizationalUnit;
        $department = $unit?->department ?? $user->department;

        return [
            'title' => $user->officialTitle(),
            'office' => $unit?->name ?? $user->division?->name ?? $department?->name ?? $user->officialOfficeName(),
            'unit_id' => $unit?->id,
            'department_id' => $department?->id,
        ];
    }

    /** @return array<string, int|string|null> */
    public function attributes(User $user): array
    {
        $origin = $this->for($user);

        return [
            'origin_position_id' => null,
            'signatory_position_id' => null,
            'origin_unit_id' => $origin['unit_id'],
            'origin_department_id' => $origin['department_id'],
            'origin_label' => mb_substr($origin['title'], 0, 255),
        ];
    }

    /**
     * Rank and office on the FROM line, from the office or from the person.
     *
     * @return array{rank: ?string, office: ?string}
     */
    public function line(Memo $memo, ?User $author): array
    {
        $post = $memo->originPosition;
        if ($post !== null || $author === null) {
            return ['rank' => $post?->title, 'office' => $post?->organizationalUnit?->name];
        }
        $origin = $this->for($author);

        return ['rank' => $origin['title'], 'office' => $origin['office']];
    }
}
