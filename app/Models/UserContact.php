<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Somewhere an officer's one-time codes may be sent, once they have confirmed it is theirs. */
class UserContact extends Model
{
    public const EMAIL = 'email';

    public const PHONE = 'phone';

    protected $guarded = ['id'];

    protected $hidden = ['code_hash'];

    protected $casts = [
        'preferred' => 'boolean',
        'confirmed_at' => 'datetime',
        'code_sent_at' => 'datetime',
        'code_expires_at' => 'datetime',
        'code_attempts' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** d•••••@education.go.ug, +256•••••123: enough for its owner to recognise. */
    public static function mask(string $channel, string $value): string
    {
        if ($channel === self::PHONE) {
            return mb_substr($value, 0, 4).'•••••'.mb_substr($value, -3);
        }
        [$name, $domain] = [...explode('@', $value, 2), ''];

        return mb_substr($name, 0, 1).'•••••@'.$domain;
    }

    /** +256772123456, from the ways a Ugandan or international number is usually written. Null when it is not one. */
    public static function phone(string $number): ?string
    {
        $number = preg_replace('/[\s().-]+/', '', $number);
        $number = preg_replace(['/^00/', '/^0(?=\d{9}$)/', '/^(?=256\d{9}$)/'], ['+', '+256', '+'], $number);

        return preg_match('/^\+[1-9]\d{8,14}$/', $number) === 1 ? $number : null;
    }
}
