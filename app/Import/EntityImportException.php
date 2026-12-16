<?php

namespace App\Import;

use Exception;

/**
 * Thrown by EntityImporter::import() when the import has to be aborted.
 * Carries the response payload and HTTP status, so the controller can
 * return it unchanged.
 */
class EntityImportException extends Exception {

    private array $payload;

    public function __construct(array $payload, int $status = 400) {
        parent::__construct($payload['error'] ?? '', $status);
        $this->payload = $payload;
    }

    public function getPayload(): array {
        return $this->payload;
    }

    public function getStatus(): int {
        return $this->getCode();
    }
}
