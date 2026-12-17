<?php

namespace App\Import;

use App\Entity;
use App\EntityType;
use App\EntityTypeRelation;
use App\Exceptions\AmbiguousValueException;
use App\ThConcept;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\DB;

/**
 * Finds the entity a CSV row refers to (by name and parent path) and
 * checks whether it may be created there.
 *
 * Used by both the validation and the import, so both come to the same
 * result for every row. Entities that an earlier row of the file creates
 * are remembered, so later rows can use them as parent or update them.
 *
 * Lookups are cached for one validation or import run, in a Laravel cache
 * repository of its own (array store), so nothing is shared between runs or
 * requests: the children of a parent are loaded with one query instead of
 * one recursive query per row.
 */
class ImportRowResolver {

    const PARENT_DELIMITER = "\\\\";

    /** Cached for a path that matches more than one entity */
    private const AMBIGUOUS = 'ambiguous';
    /** Cached for a path that matches no entity (null means "not cached") */
    private const MISSING = false;

    /**
     * Keys:
     * - path:{path}      entity id, MISSING or AMBIGUOUS
     * - children:{id}    true once the children of the parent are cached
     * - type:{id}        entity type id of an entity
     * - allowed:{typeId} whether the imported type is allowed below it
     */
    private Repository $cache;
    /** Ids for entities the validation would create, counting down from -1 */
    private int $plannedId = 0;

    public function __construct(private int $entityTypeId) {
        $this->cache = new Repository(new ArrayStore());
    }

    /**
     * @throws ImportRowException When the row can't be imported.
     */
    public function resolve(?string $name, ?string $parentPath): ImportRowTarget {
        $name = trim($name ?? '');
        if($name === '') {
            throw new ImportRowException(__('entity-importer.name-column-empty'), ImportRowException::NAME);
        }
        // The entity could never be found by its path, so every import of
        // the row would create it again
        if(str_contains($name, self::PARENT_DELIMITER)) {
            throw new ImportRowException(
                __('entity-importer.name-contains-delimiter', ['name' => $name, 'delimiter' => self::PARENT_DELIMITER]),
                ImportRowException::NAME
            );
        }

        $parentPath = self::normalizePath($parentPath);

        $parentId = null;
        if(isset($parentPath)) {
            $parentId = $this->findIdOrFail($parentPath, ImportRowException::PARENT);
            if($parentId === null) {
                throw new ImportRowException(
                    __('entity-importer.parent-entity-does-not-exist', ['entity' => $parentPath]),
                    ImportRowException::PARENT
                );
            }
        }

        $path = isset($parentPath) ? $parentPath . self::PARENT_DELIMITER . $name : $name;
        $entityId = $this->findIdOrFail($path, ImportRowException::NAME);
        if($entityId === null) {
            $this->assertAllowedAsChild($parentId);
        }

        return new ImportRowTarget($name, $parentPath, $path, $parentId, $entityId);
    }

    /**
     * Remembers an entity created by the import, so later rows find it.
     */
    public function remember(ImportRowTarget $target, int $entityId): void {
        $this->cache->forever("path:{$target->path}", $entityId);
        $this->cache->forever("type:$entityId", $this->entityTypeId);
        // A new entity has no children in the database
        $this->cache->forever("children:$entityId", true);
    }

    /**
     * Remembers an entity the validation would create, with a placeholder
     * id, so later rows behave as they would in the import.
     */
    public function rememberPlanned(ImportRowTarget $target): int {
        $id = --$this->plannedId;
        $this->remember($target, $id);
        return $id;
    }

    /**
     * Trims the path and each of its parts ('Site A \\\\ Befund 1' is
     * 'Site A\\\\Befund 1'). Empty paths are null.
     */
    public static function normalizePath(?string $path): ?string {
        $path = trim($path ?? '');
        if($path === '') {
            return null;
        }
        return implode(self::PARENT_DELIMITER, array_map('trim', explode(self::PARENT_DELIMITER, $path)));
    }

    private function findIdOrFail(string $path, string $column): ?int {
        try {
            return $this->findId($path);
        } catch(AmbiguousValueException $e) {
            throw new ImportRowException(__('entity-importer.path-ambiguous', ['path' => $path]), $column);
        }
    }

    /**
     * Same result as Entity::getFromPath(), but cached and aware of the
     * entities created earlier in the same file.
     *
     * @throws AmbiguousValueException
     */
    public function findId(?string $path): ?int {
        if(!isset($path)) {
            return null;
        }
        $cached = $this->cachedPath($path);
        if($cached !== null) {
            return $cached ?: null;
        }

        // Load all children of the parent at once instead of one recursive
        // query per row. Most rows of an import share a few parents.
        $pos = strrpos($path, self::PARENT_DELIMITER);
        $parentPath = $pos === false ? null : substr($path, 0, $pos);
        try {
            $parentId = isset($parentPath) ? $this->findId($parentPath) : null;
        } catch(AmbiguousValueException $e) {
            // An ancestor is ambiguous, the full path may still be unique
            try {
                return $this->rememberPath($path, Entity::getFromPath($path));
            } catch(AmbiguousValueException $e) {
                $this->cache->forever("path:$path", self::AMBIGUOUS);
                throw $e;
            }
        }
        if(isset($parentPath) && $parentId === null) {
            // Without the parent, the entity can't exist either
            return $this->rememberPath($path, null);
        }

        $this->loadChildPaths($parentPath, $parentId);
        $cached = $this->cachedPath($path);
        return $cached === null ? $this->rememberPath($path, null) : ($cached ?: null);
    }

    /**
     * @return int|false|null The id, false if there is no such entity,
     *                        null if the path isn't cached
     * @throws AmbiguousValueException
     */
    private function cachedPath(string $path): int|false|null {
        $cached = $this->cache->get("path:$path");
        if($cached === self::AMBIGUOUS) {
            throw new AmbiguousValueException("Path '$path' is ambiguous");
        }
        return $cached;
    }

    private function rememberPath(string $path, ?int $id): ?int {
        $this->cache->forever("path:$path", $id ?? self::MISSING);
        return $id;
    }

    /**
     * Caches the paths of all children of an entity (or of all top-level
     * entities).
     */
    private function loadChildPaths(?string $parentPath, ?int $parentId): void {
        $key = 'children:' . ($parentId ?? 'root');
        if($this->cache->has($key)) {
            return;
        }
        $this->cache->forever($key, true);

        $query = DB::table('entities')->select('id', 'name');
        $children = isset($parentId)
            ? $query->where('root_entity_id', $parentId)->get()
            : $query->whereNull('root_entity_id')->get();

        $idsByPath = [];
        foreach($children as $child) {
            $childPath = isset($parentPath) ? $parentPath . self::PARENT_DELIMITER . $child->name : $child->name;
            $idsByPath[$childPath][] = $child->id;
        }
        foreach($idsByPath as $childPath => $ids) {
            if(count($ids) > 1) {
                $this->cache->forever("path:$childPath", self::AMBIGUOUS);
            } else {
                // Entities remembered by this run already are kept
                $this->cache->add("path:$childPath", $ids[0]);
            }
        }
    }

    private function assertAllowedAsChild(?int $parentId): void {
        $parentTypeId = null;
        if(isset($parentId)) {
            $parentTypeId = $this->cache->rememberForever("type:$parentId", fn () => DB::table('entities')->where('id', $parentId)->value('entity_type_id'));
            if($parentTypeId === null) {
                // Deleted since it was looked up, don't check it as top level
                throw new ImportRowException(
                    __('entity-importer.parent-entity-does-not-exist', ['entity' => $parentId]),
                    ImportRowException::PARENT
                );
            }
            $parentTypeId = (int) $parentTypeId;
        }

        $allowed = $this->cache->rememberForever(
            'allowed:' . ($parentTypeId ?? 'root'),
            fn () => EntityTypeRelation::isAllowed($parentTypeId, $this->entityTypeId)
        );
        if($allowed) {
            return;
        }

        $childName = ThConcept::getLabel(EntityType::find($this->entityTypeId)->thesaurus_url);
        $parentName = isset($parentTypeId)
            ? ThConcept::getLabel(EntityType::find($parentTypeId)->thesaurus_url)
            : 'TOP';
        throw new ImportRowException(
            __('entity-importer.entity-type-relation-not-allowed', ['child' => $childName, 'parent' => $parentName]),
            ImportRowException::PARENT
        );
    }
}
