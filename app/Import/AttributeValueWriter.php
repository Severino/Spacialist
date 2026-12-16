<?php

namespace App\Import;

use App\Attribute;
use App\AttributeValue;
use App\Entity;
use App\Events\EntityDataUpdated;
use App\Observers\EntityAttributeObserver;
use App\User;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Writes the attribute values of an import in chunks.
 *
 * - New values are inserted with one insert per chunk.
 * - Existing values are updated with a regular save().
 * - Instead of one activity entry per value, the values are logged once
 *   per entity, see ImportActivityLog.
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

    /** @var array<int, true> Entities created by this import, which have no values yet */
    private array $newEntityIds = [];
    /** @var array<int, true> All entities created by this import */
    private array $createdEntityIds = [];

    /** @var array<int, Entity> Entity models we already have, by id */
    private array $entities = [];

    /** @var array<int, array<int, AttributeValue>> entity_id => attribute_id => written value */
    private array $written = [];

    /** @var array<string, true> "entity:attribute" inserted for entities created by this import */
    private array $insertedForNew = [];

    public function __construct(User $user, array $attributes, private ImportActivityLog $activityLog) {
        $this->user = $user;
        $this->attributes = $attributes;
    }

    public function add(int $entityId, int $attributeId, string $field, mixed $value, ?Entity $entity = null): void {
        $this->pending[] = [$entityId, $attributeId, $field, $value];
        if(isset($entity) && !isset($this->createdEntityIds[$entityId])) {
            $this->entities[$entityId] = $entity;
        }
    }

    /**
     * Marks an entity as created by this import. Nobody can have it open
     * yet, so no EntityDataUpdated is sent for it. With $withoutValues, its
     * values are inserted without looking for existing ones first (entities
     * created by Entity::create() may already have values, e.g. serials).
     */
    public function markAsCreated(int $entityId, bool $withoutValues): void {
        $this->createdEntityIds[$entityId] = true;
        if($withoutValues) {
            $this->newEntityIds[$entityId] = true;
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

        // A row for the same new entity again: from now on its values must be looked up
        foreach($pending as [$entityId, $attributeId]) {
            if(isset($this->insertedForNew["$entityId:$attributeId"])) {
                unset($this->newEntityIds[$entityId]);
            }
        }

        // Same lookup as firstOrNew() did per value, but once per chunk
        $existing = [];
        $entityIds = array_values(array_filter($entityIds, fn($id) => !isset($this->newEntityIds[$id])));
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
                    $old = $attributeValue->getAttribute($field);
                    $attributeValue->{$field} = $value;
                    if($attributeValue->isDirty()) {
                        $this->setRelations($attributeValue);
                        // Logged once per entity by the import instead
                        $attributeValue->disableLogging();
                        $attributeValue->save();
                        $attributeValue->enableLogging();
                        $this->activityLog->valueChanged($entityId, $attributeId, $value, $old);
                        $this->remember($attributeValue);
                    }
                    continue;
                }

                // A later row may set the same value again; the last one wins,
                // like it did with firstOrNew() + save().
                $this->activityLog->valueSet($entityId, $attributeId, $value);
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
        // The values come from the attribute classes in their stored form already.
        // Only cast columns (geography) need the model to prepare them.
        $casts = (new AttributeValue)->getCasts();
        if(count(array_intersect($columns, array_keys($casts))) > 0) {
            AttributeValue::query()->fillAndInsert($rows);
        } else {
            AttributeValue::query()->toBase()->insert($rows);
        }

        // Values of entities that existed before are broadcast after commit,
        // for that we need them as models. New entities are not broadcast.
        $existingEntityIds = [];
        foreach($inserts as $key => $row) {
            if(isset($this->createdEntityIds[$row['entity_id']])) {
                $this->insertedForNew[$key] = true;
            } else {
                $existingEntityIds[$row['entity_id']] = true;
            }
        }
        if(count($existingEntityIds) === 0) {
            return;
        }

        $existingIds = [];
        foreach($existing as $byAttribute) {
            foreach($byAttribute as $value) {
                $existingIds[] = $value->id;
            }
        }
        AttributeValue::withoutGlobalScopes()->whereIn('entity_id', array_keys($existingEntityIds))
            ->whereIn('attribute_id', array_unique(array_column($rows, 'attribute_id')))
            ->whereNotIn('id', $existingIds)
            ->get()
            ->filter(fn(AttributeValue $value) => isset($inserts["{$value->entity_id}:{$value->attribute_id}"]))
            ->each(fn(AttributeValue $value) => $this->remember($value));
    }

    /**
     * Keeps written values for the EntityDataUpdated events. Values of
     * entities created by this import are not kept, they are not broadcast.
     */
    private function remember(AttributeValue $value): void {
        if(isset($this->createdEntityIds[$value->entity_id])) {
            return;
        }
        $this->setRelations($value);
        $this->written[$value->entity_id][$value->attribute_id] = $value;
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
     * Sends one EntityDataUpdated event per changed entity that existed
     * before the import, once the import transaction is committed.
     * Nothing is sent on rollback.
     */
    public function broadcastAfterCommit(): void {
        $written = $this->written;
        if(count($written) === 0) {
            return;
        }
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
