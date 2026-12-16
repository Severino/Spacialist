<?php

namespace App\Import;

use Exception;

/**
 * A row that can't be imported. $column says which column is at fault.
 */
class ImportRowException extends Exception {
    const NAME = 'name';
    const PARENT = 'parent';

    public function __construct(string $message, public readonly string $column) {
        parent::__construct($message);
    }
}
