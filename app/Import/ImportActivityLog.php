<?php

namespace App\Import;

use App\Entity;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\ActivityLogStatus;
use Spatie\Activitylog\ActivitylogServiceProvider;
use Spatie\Activitylog\CauserResolver;
use Spatie\Activitylog\Facades\LogBatch;

/**
 * Activity log of an import: one entry per entity instead of one per
 * entity and attribute value.
 *
 * - A created entity gets its usual 'created' entry (attributes as
 *   LogsActivity logs them) with the imported values added under 'values'.
 * - An existing entity whose values changed gets one 'updated' entry with
 *   the new values under 'values' and the previous ones under 'old'.
 *
 * Values are keyed by attribute id, as stored. Entries go to the current
 * log batch, so the whole import can be found by its batch_uuid.
 */
class ImportActivityLog {

    /** @var array<int, array{event: string, attributes: ?array, values: array, old: array}> */
    private array $entries = [];

    public function entityCreated(Entity $entity): void {
        $entity->activitylogOptions = $entity->getActivitylogOptions();
        $attributes = Entity::logChanges($entity);
        // Reset log options so the model can be serialized, as LogsActivity does
        $entity->activitylogOptions = null;

        $this->entries[$entity->id] = [
            'event' => 'created',
            'attributes' => $attributes,
            'values' => [],
            'old' => [],
        ];
    }

    public function valueSet(int $entityId, int $attributeId, mixed $value): void {
        $this->entries[$entityId] ??= ['event' => 'updated', 'attributes' => null, 'values' => [], 'old' => []];
        $this->entries[$entityId]['values'][$attributeId] = self::loggable($value);
    }

    public function valueChanged(int $entityId, int $attributeId, mixed $value, mixed $old): void {
        $this->valueSet($entityId, $attributeId, $value);
        // Keep the value from before the import if it changed twice
        if(!array_key_exists($attributeId, $this->entries[$entityId]['old'])) {
            $this->entries[$entityId]['old'][$attributeId] = self::loggable($old);
        }
    }

    public function flush(): void {
        $entries = $this->entries;
        $this->entries = [];
        if(count($entries) === 0 || app(ActivityLogStatus::class)->disabled()) {
            return;
        }

        $entity = new Entity;
        $entity->activitylogOptions = $entity->getActivitylogOptions();
        $logName = $entity->getLogNameToUse();
        $subjectType = $entity->getMorphClass();
        $entity->activitylogOptions = null;

        $causer = app(CauserResolver::class)->resolve();
        $batchUuid = LogBatch::getUuid();
        $now = Carbon::now();

        $rows = [];
        foreach($entries as $entityId => $entry) {
            $properties = [];
            if(isset($entry['attributes'])) {
                $properties['attributes'] = $entry['attributes'];
            }
            if(count($entry['values']) > 0) {
                $properties['values'] = $entry['values'];
            }
            if(count($entry['old']) > 0) {
                $properties['old'] = $entry['old'];
            }
            if(count($properties) === 0) {
                continue;
            }

            $rows[] = [
                'log_name' => $logName,
                'description' => $entity->getDescriptionForEvent($entry['event']),
                'event' => $entry['event'],
                'subject_type' => $subjectType,
                'subject_id' => $entityId,
                'causer_type' => $causer?->getMorphClass(),
                'causer_id' => $causer?->getKey(),
                // Stored the way the Activity model's 'collection' cast stores it
                'properties' => json_encode($properties),
                'batch_uuid' => $batchUuid,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $query = ActivitylogServiceProvider::getActivityModelInstance()->newQuery()->toBase();
        foreach(array_chunk($rows, 1000) as $chunk) {
            $query->clone()->insert($chunk);
        }
    }

    private static function loggable(mixed $value): mixed {
        if($value instanceof Expression) {
            return null;
        }
        return is_object($value) && method_exists($value, '__toString') ? (string) $value : $value;
    }
}
