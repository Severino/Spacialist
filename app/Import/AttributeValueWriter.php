<?php

namespace App\Import;

use App\Attribute;
use App\AttributeValue;
use App\Entity;
use App\Events\EntityDataUpdated;
use App\Observers\EntityAttributeObserver;
use App\User;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\ActivityLogStatus;
use Spatie\Activitylog\ActivitylogServiceProvider;
use Spatie\Activitylog\CauserResolver;
use Spatie\Activitylog\Facades\LogBatch;

/**
 * Writes the attribute values of an import in chunks.
 *
 * - New values are inserted with one fillAndInsert() per chunk. Their
 *   activity log entries are built with the LogsActivity helpers of the
 *   AttributeValue model and inserted in bulk, so they match what a
 *   regular save() would log.
 * - Existing values are updated with a regular save(), so LogsActivity
 *   logs the old and new values as usual.
 * - Instead of one broadcast per value, one EntityDataUpdated event per
 *   entity is sent after the import transaction is committed.
 */
class AttributeValueWriter {

    public const CHUNK_SIZE = 2000;

    /** @var array<int, Attribute> */
    private array $attributes;
    private User $user;

    /** Values waiting to be written: [entity_id, attribute_id, field, value] */
    private array $pending = [];

    /** @var array<int, Entity> Entity models we already have, by id */
    private array $entities = [];

    /** @var array<int, array<int, AttributeValue>> entity_id => attribute_id => written value */
    private array $written = [];

    public function __construct(User $user, array $attributes) {
        $this->user = $user;
        $this->attributes = $attributes;
    }

    public function add(int $entityId, int $attributeId, string $field, mixed $value, ?Entity $entity = null): void {
        $this->pending[] = [$entityId, $attributeId, $field, $value];
        if(isset($entity)) {
            $this->entities[$entityId] = $entity;
        }
    }

    public function isFull(): bool {
        return count($this->pending) >= self::CHUNK_SIZE;
    }

    public function flush(): void {
        if(count($this->pending) === 0) {
            return;
        }

        $pending = $this->pending;
        $this->pending = [];

        $entityIds = array_values(array_unique(array_column($pending, 0)));
        $attributeIds = array_values(array_unique(array_column($pending, 1)));

        // Same lookup as firstOrNew() did per value, but once per chunk
        $existing = [];
        AttributeValue::whereIn('entity_id', $entityIds)
            ->whereIn('attribute_id', $attributeIds)
            ->orderBy('id')
            ->get()
            ->each(function(AttributeValue $value) use (&$existing) {
                $existing[$value->entity_id][$value->attribute_id] ??= $value;
            });

        $inserts = [];
        $now = Carbon::now();
        EntityAttributeObserver::withoutBroadcasting(function() use ($pending, $existing, &$inserts, $now) {
            foreach($pending as [$entityId, $attributeId, $field, $value]) {
                $attributeValue = $existing[$entityId][$attributeId] ?? null;
                if(isset($attributeValue)) {
                    $attributeValue->{$field} = $value;
                    if($attributeValue->isDirty()) {
                        $this->setRelations($attributeValue);
                        $attributeValue->save();
                        $this->written[$entityId][$attributeId] = $attributeValue;
                    }
                    continue;
                }

                // A later row may set the same value again; the last one wins,
                // like it did with firstOrNew() + save().
                $inserts["$entityId:$attributeId"] = [
                    'entity_id' => $entityId,
                    'attribute_id' => $attributeId,
                    'user_id' => $this->user->id,
                    $field => $value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        });

        if(count($inserts) === 0) {
            return;
        }

        // fillAndInsert() needs the same columns in every row
        $columns = array_unique(array_merge(...array_values(array_map('array_keys', $inserts))));
        $rows = array_map(fn($row) => array_merge(array_fill_keys($columns, null), $row), array_values($inserts));
        AttributeValue::query()->fillAndInsert($rows);

        // Load the inserted values once, which is what LogsActivity's fresh() does per value
        $existingIds = [];
        foreach($existing as $byAttribute) {
            foreach($byAttribute as $value) {
                $existingIds[] = $value->id;
            }
        }
        $inserted = AttributeValue::whereIn('entity_id', array_unique(array_column($rows, 'entity_id')))
            ->whereIn('attribute_id', array_unique(array_column($rows, 'attribute_id')))
            ->whereNotIn('id', $existingIds)
            ->get()
            ->filter(fn(AttributeValue $value) => isset($inserts["{$value->entity_id}:{$value->attribute_id}"]));

        $this->logCreated($inserted);

        foreach($inserted as $value) {
            $this->setRelations($value);
            $this->written[$value->entity_id][$value->attribute_id] = $value;
        }
    }

    /**
     * Writes the 'created' activity entries for bulk inserted values the way
     * LogsActivity would, using the model's own logging options.
     */
    private function logCreated($values): void {
        if(app(ActivityLogStatus::class)->disabled()) {
            return;
        }

        $causer = app(CauserResolver::class)->resolve();
        $batchUuid = LogBatch::getUuid();
        $now = Carbon::now();
        $activities = [];

        foreach($values as $value) {
            $value->activitylogOptions = $value->getActivitylogOptions();
            // LogsActivity::shouldLogEvent('created'): on create, all attributes are dirty
            if(count(Arr::except($value->getAttributes(), $value->activitylogOptions->dontLogIfAttributesChangedOnly)) === 0) {
                continue;
            }

            $description = $value->getDescriptionForEvent('created');
            $changes = ['attributes' => AttributeValue::logChanges($value)];
            if($description == '' || ($value->isLogEmpty($changes) && !$value->activitylogOptions->submitEmptyLogs)) {
                continue;
            }

            $activities[] = [
                'log_name' => $value->getLogNameToUse(),
                'description' => $description,
                'event' => 'created',
                'subject_type' => $value->getMorphClass(),
                'subject_id' => $value->getKey(),
                'causer_type' => $causer?->getMorphClass(),
                'causer_id' => $causer?->getKey(),
                'properties' => collect($changes),
                'batch_uuid' => $batchUuid,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $value->activitylogOptions = null;
        }

        foreach(array_chunk($activities, 1000) as $chunk) {
            ActivitylogServiceProvider::getActivityModelInstance()->newQuery()->fillAndInsert($chunk);
        }
    }

    private function setRelations(AttributeValue $value): void {
        if(isset($this->attributes[$value->attribute_id])) {
            $value->setRelation('attribute', $this->attributes[$value->attribute_id]);
        }
        if(isset($this->entities[$value->entity_id])) {
            $value->setRelation('entity', $this->entities[$value->entity_id]);
        }
    }

    /**
     * Sends one EntityDataUpdated event per changed entity, once the
     * import transaction is committed. Nothing is sent on rollback.
     */
    public function broadcastAfterCommit(): void {
        $written = $this->written;
        $entities = $this->entities;
        $user = $this->user;

        DB::afterCommit(function() use ($written, $entities, $user) {
            $missing = array_diff(array_keys($written), array_keys($entities));
            if(count($missing) > 0) {
                Entity::whereIn('id', $missing)->get()->each(function(Entity $entity) use (&$entities) {
                    $entities[$entity->id] = $entity;
                });
            }

            foreach($written as $entityId => $values) {
                if(!isset($entities[$entityId])) {
                    continue;
                }
                try {
                    broadcast(new EntityDataUpdated($entities[$entityId], $user, array_values($values)))->toOthers();
                } catch(BroadcastException $e) {
                    if(env('APP_DEBUG')) {
                        info("BroadcastException while broadcasting imported data of entity $entityId");
                    }
                }
            }
        });
    }
}
