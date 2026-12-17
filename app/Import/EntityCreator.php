<?php

namespace App\Import;

use App\AttributeTypes\AttributeBase;
use App\Entity;
use App\EntityType;
use App\EntityTypeRelation;
use App\Events\EntitiesImported;
use App\User;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Creates the new entities of an import in chunks.
 *
 * It applies the same rules as Entity::create() (allowed parent/child
 * types, allowed root types, rank at the end of the siblings), with the
 * lookups cached for the whole import. Ids are taken from the entities
 * sequence up front, so later rows can use a new entity as their parent
 * before it is written. The entities are then inserted with one
 * fillAndInsert() per chunk, their 'created' activity entries are written
 * through ImportActivityLog, and one EntitiesImported event is broadcast
 * after commit.
 *
 * Entity types with attributes that need handleOnCreate() (e.g. serial
 * numbers) are not supported here, use Entity::create() for those.
 */
class EntityCreator {

    public const CHUNK_SIZE = 1000;

    private User $user;

    /** @var array<int, int> reserved ids, not used yet */
    private array $reservedIds = [];
    /** How many ids to reserve next, grows up to CHUNK_SIZE */
    private int $reserveCount = 10;
    /** Rows waiting to be inserted */
    private array $pending = [];
    /** @var array<string, array{parent_id: ?int, count: int}> created entities per parent */
    private array $createdPerParent = [];
    private int $createdCount = 0;

    /** @var array<int, int> entity id => entity type id */
    private array $entityTypes = [];
    /** @var array<string, bool> "parentType:childType" => allowed */
    private array $allowedRelations = [];
    /** @var array<int, bool> entity type id => is root type */
    private array $rootTypes = [];
    /** @var array<string, int> parent id (or 'root') => last used rank */
    private array $lastRanks = [];

    public function __construct(User $user, private ImportActivityLog $activityLog) {
        $this->user = $user;
    }

    /**
     * Whether entities of this type can be created in bulk.
     */
    public static function supports(int $entityTypeId): bool {
        $entityType = EntityType::find($entityTypeId);
        if(!isset($entityType)) {
            return false;
        }
        foreach($entityType->attributes()->get() as $attribute) {
            $class = AttributeBase::getMatchingClass($attribute->datatype);
            if($class && method_exists($class, 'handleOnCreate')) {
                return false;
            }
        }
        return true;
    }

    /**
     * Same result shape as Entity::create(). The returned entity has its id,
     * but is only written to the database on the next flush().
     */
    public function create(string $name, int $entityTypeId, ?int $rootEntityId): array {
        if(isset($rootEntityId)) {
            $parentTypeId = $this->getEntityTypeId($rootEntityId);
            $key = "$parentTypeId:$entityTypeId";
            $this->allowedRelations[$key] ??= EntityTypeRelation::where('parent_id', $parentTypeId)
                ->where('child_id', $entityTypeId)->exists();
            if(!$this->allowedRelations[$key]) {
                return [
                    'type' => 'error',
                    'msg' => __('This type is not an allowed sub-type.'),
                    'code' => 400
                ];
            }
        } else {
            $this->rootTypes[$entityTypeId] ??= (bool) EntityType::find($entityTypeId)->is_root;
            if(!$this->rootTypes[$entityTypeId]) {
                return [
                    'type' => 'error',
                    'msg' => __('This type is not an allowed root-type.'),
                    'code' => 400
                ];
            }
        }

        $now = Carbon::now();
        $attributes = [
            'id' => $this->nextId(),
            'name' => $name,
            'entity_type_id' => $entityTypeId,
            'root_entity_id' => $rootEntityId,
            'rank' => $this->nextRank($rootEntityId),
            'user_id' => $this->user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $this->pending[] = $attributes;
        $this->entityTypes[$attributes['id']] = $entityTypeId;

        $entity = (new Entity)->newFromBuilder($attributes);
        $entity->setRelation('user', $this->user);
        $entity->children_count = 0;

        $parentKey = $rootEntityId ?? 'root';
        $this->createdPerParent[$parentKey] ??= ['parent_id' => $rootEntityId, 'count' => 0];
        $this->createdPerParent[$parentKey]['count']++;
        $this->createdCount++;

        return [
            'type' => 'entity',
            'entity' => $entity,
        ];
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

        Entity::query()->fillAndInsert($pending);

        $ids = array_column($pending, 'id');
        // Loaded again like LogsActivity's fresh() does, for the 'created' entries
        Entity::withoutGlobalScopes()->whereIn('id', $ids)->get()
            ->each(fn(Entity $entity) => $this->activityLog->entityCreated($entity));
    }

    /**
     * Broadcasts one EntitiesImported event once the import transaction is
     * committed, instead of one EntityCreated per entity (which would mean
     * thousands of messages and toasts for a large import). Nothing is sent
     * on rollback.
     */
    public function broadcastAfterCommit(int $entityTypeId): void {
        if($this->createdCount === 0) {
            return;
        }

        $parents = $this->createdPerParent;
        $count = $this->createdCount;
        $user = $this->user;

        DB::afterCommit(function() use ($user, $entityTypeId, $count, $parents) {
            try {
                broadcast(new EntitiesImported($user, $entityTypeId, $count, array_values($parents)))->toOthers();
            } catch(BroadcastException $e) {
                if(config('app.debug')) {
                    info("BroadcastException while broadcasting EntitiesImported");
                }
            }
        });
    }

    private function getEntityTypeId(int $entityId): int {
        return $this->entityTypes[$entityId] ??= Entity::findOrFail($entityId)->entity_type_id;
    }

    private function nextRank(?int $rootEntityId): int {
        $key = $rootEntityId ?? 'root';
        if(!isset($this->lastRanks[$key])) {
            $query = isset($rootEntityId)
                ? Entity::where('root_entity_id', $rootEntityId)
                : Entity::whereNull('root_entity_id');
            $this->lastRanks[$key] = (int) $query->max('rank');
        }
        return ++$this->lastRanks[$key];
    }

    /**
     * Takes ids from the entities sequence in batches. Small imports only
     * take a few, so they don't leave large gaps in the ids.
     */
    private function nextId(): int {
        if(count($this->reservedIds) === 0) {
            $table = (new Entity)->getTable();
            $this->reservedIds = array_map(
                fn($row) => (int) $row->id,
                DB::select("SELECT nextval(pg_get_serial_sequence(?, 'id')) AS id FROM generate_series(1, ?)", [$table, $this->reserveCount])
            );
            $this->reserveCount = min(self::CHUNK_SIZE, $this->reserveCount * 10);
        }
        return array_shift($this->reservedIds);
    }
}
