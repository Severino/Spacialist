<?php

namespace App\Import;

use App\Entity;
use App\EntityType;
use App\EntityTypeRelation;
use App\Exceptions\AmbiguousValueException;
use App\ThConcept;
use Illuminate\Support\Facades\DB;

/**
 * Finds the entity a CSV row refers to (by name and parent path) and
 * checks whether it may be created there.
 *
 * Used by both the validation and the import, so both come to the same
 * result for every row. Entities that an earlier row of the file creates
 * are remembered, so later rows can use them as parent or update them.
 *
 * Lookups are cached for one validation or import run: the children of a
 * parent are loaded with one query instead of one recursive query per row.
 */
class ImportRowResolver {

    const PARENT_DELIMITER = "\\\\";

    /** @var array<string, ?int> entity path => id */
    private array $pathCache = [];
    /** @var array<string, true> paths that match more than one entity */
    private array $ambiguousPaths = [];
    /** @var array<int|string, true> parents whose children are in the path cache */
    private array $loadedChildPaths = [];
    /** @var array<int, int> entity id => entity type id */
    private array $entityTypeIds = [];
    /** @var array<int|string, bool> parent type id (or 'root') => allowed */
    private array $allowedAsChild = [];
    /** Ids for entities the validation would create, counting down from -1 */
    private int $plannedId = 0;

    public function __construct(private int $entityTypeId) {
    }

    /**
     * @throws ImportRowException When the row can't be imported.
     */
    public function resolve(?string $name, ?string $parentPath): ImportRowTarget {
        $name = trim($name ?? '');
        if($name === '') {
            throw new ImportRowException(__('entity-importer.name-column-empty'), ImportRowException::NAME);
        }

        $parentPath = trim($parentPath ?? '');
        $parentPath = $parentPath === '' ? null : $parentPath;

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
        $this->pathCache[$target->path] = $entityId;
        $this->entityTypeIds[$entityId] = $this->entityTypeId;
        // A new entity has no children in the database
        $this->loadedChildPaths[$entityId] = true;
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
        if(isset($this->ambiguousPaths[$path])) {
            throw new AmbiguousValueException("Path '$path' is ambiguous");
        }
        if(array_key_exists($path, $this->pathCache)) {
            return $this->pathCache[$path];
        }

        // Load all children of the parent at once instead of one recursive
        // query per row. Most rows of an import share a few parents.
        $pos = strrpos($path, self::PARENT_DELIMITER);
        $parentPath = $pos === false ? null : substr($path, 0, $pos);
        try {
            $parentId = isset($parentPath) ? $this->findId($parentPath) : null;
        } catch(AmbiguousValueException $e) {
            return $this->pathCache[$path] = Entity::getFromPath($path);
        }
        if(isset($parentPath) && $parentId === null) {
            // Without the parent, the entity can't exist either
            return $this->pathCache[$path] = null;
        }

        $this->loadChildPaths($parentPath, $parentId);
        if(isset($this->ambiguousPaths[$path])) {
            throw new AmbiguousValueException("Path '$path' is ambiguous");
        }
        return $this->pathCache[$path] ??= null;
    }

    /**
     * Caches the paths of all children of an entity (or of all top-level
     * entities).
     */
    private function loadChildPaths(?string $parentPath, ?int $parentId): void {
        $key = $parentId ?? 'root';
        if(isset($this->loadedChildPaths[$key])) {
            return;
        }
        $this->loadedChildPaths[$key] = true;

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
                $this->ambiguousPaths[$childPath] = true;
            } else if(!array_key_exists($childPath, $this->pathCache)) {
                $this->pathCache[$childPath] = $ids[0];
            }
        }
    }

    private function assertAllowedAsChild(?int $parentId): void {
        $parentTypeId = isset($parentId)
            ? $this->entityTypeIds[$parentId] ??= DB::table('entities')->where('id', $parentId)->value('entity_type_id')
            : null;

        $allowed = $this->allowedAsChild[$parentTypeId ?? 'root'] ??= EntityTypeRelation::isAllowed($parentTypeId, $this->entityTypeId);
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
