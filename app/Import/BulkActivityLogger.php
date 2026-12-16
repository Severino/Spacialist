<?php

namespace App\Import;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\ActivityLogStatus;
use Spatie\Activitylog\ActivitylogServiceProvider;
use Spatie\Activitylog\CauserResolver;
use Spatie\Activitylog\Facades\LogBatch;

/**
 * Writes the 'created' activity entries for models that were inserted in
 * bulk (and therefore fired no model events), the way LogsActivity would:
 * with each model's own logging options, logChanges(), log name,
 * description, the current causer and the current log batch.
 *
 * The models must be loaded from the database after the insert, like
 * LogsActivity does with fresh(), so default values are included.
 */
class BulkActivityLogger {

    public static function logCreated(iterable $models): void {
        if(app(ActivityLogStatus::class)->disabled()) {
            return;
        }

        $causer = app(CauserResolver::class)->resolve();
        $batchUuid = LogBatch::getUuid();
        $now = Carbon::now();
        $activities = [];

        // The options only depend on the model class, so build them once per class
        $optionsByClass = [];
        foreach($models as $model) {
            $options = $optionsByClass[$model::class] ??= $model->getActivitylogOptions();
            $model->activitylogOptions = $options;

            // LogsActivity::shouldLogEvent('created'): on create, all attributes are dirty
            if(count(Arr::except($model->getAttributes(), $options->dontLogIfAttributesChangedOnly)) === 0) {
                $model->activitylogOptions = null;
                continue;
            }

            $description = $model->getDescriptionForEvent('created');
            $changes = ['attributes' => $model::logChanges($model)];
            if($description == '' || ($model->isLogEmpty($changes) && !$options->submitEmptyLogs)) {
                $model->activitylogOptions = null;
                continue;
            }

            $activities[] = [
                'log_name' => $model->getLogNameToUse(),
                'description' => $description,
                'event' => 'created',
                'subject_type' => $model->getMorphClass(),
                'subject_id' => $model->getKey(),
                'causer_type' => $causer?->getMorphClass(),
                'causer_id' => $causer?->getKey(),
                // Stored the way the Activity model's 'collection' cast stores it
                'properties' => json_encode($changes),
                'batch_uuid' => $batchUuid,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            // Reset log options so the model can be serialized, as LogsActivity does
            $model->activitylogOptions = null;
        }

        // Plain insert: the rows are complete already, and building an Activity
        // model per row (fillAndInsert) costs more than the insert itself.
        $query = ActivitylogServiceProvider::getActivityModelInstance()->newQuery()->toBase();
        foreach(array_chunk($activities, 1000) as $chunk) {
            $query->clone()->insert($chunk);
        }
    }
}
