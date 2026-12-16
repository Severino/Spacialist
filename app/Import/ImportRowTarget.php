<?php

namespace App\Import;

/**
 * The entity a CSV row refers to. $entityId is null when the row
 * creates a new entity.
 */
class ImportRowTarget {
    public function __construct(
        public readonly string $name,
        public readonly ?string $parentPath,
        public readonly string $path,
        public readonly ?int $parentId,
        public readonly ?int $entityId,
    ) {
    }

    public function isNew(): bool {
        return $this->entityId === null;
    }
}
