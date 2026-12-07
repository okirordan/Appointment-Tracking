<?php

namespace App\Models\Concerns;

use App\Services\DelegatedRecordingService;

/**
 * Stamps the delegate who actually keyed in an action while acting for a
 * principal. The principal stays the actor through the model's own
 * performed_by / captured_by columns; this adds who recorded it.
 */
trait RecordsDelegate
{
    public static function bootRecordsDelegate(): void
    {
        static::creating(function ($model): void {
            if ($model->getAttribute('recorded_by_user_id') !== null || ! app()->bound('request')) {
                return;
            }
            $delegate = app(DelegatedRecordingService::class)->delegate();
            if ($delegate !== null) {
                $model->setAttribute('recorded_by_user_id', $delegate->id);
                $model->setAttribute('recorded_by_name_snapshot', mb_substr($delegate->full_name, 0, 255));
            }
        });
    }
}
