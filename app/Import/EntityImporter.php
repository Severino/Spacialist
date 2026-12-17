<?php

namespace App\Import;

use App\Attribute;
use App\AttributeTypes\AttributeBase;
use App\Entity;
use App\EntityType;
use App\Exceptions\AttributeImportException;
use App\Exceptions\CsvColumnMismatchException;
use App\Exceptions\ImportException;
use App\Exceptions\InvalidDataException;
use App\Exceptions\Structs\AttributeImportExceptionStruct;
use App\Exceptions\Structs\ImportExceptionStruct;
use App\File\Csv;
use Exception;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Facades\LogBatch;
use Throwable;

class EntityImporter {

    const PARENT_DELIMITER = ImportRowResolver::PARENT_DELIMITER;

    private array $metadata;
    /** @var mixed attribute id => column name, checked by validateRequestData() */
    private mixed $attributesMap;
    /** @var array<int, Attribute> mapped attributes by id */
    private array $attributeIdToAttributeValue = [];
    /** @var mixed checked by validateRequestData() */
    private mixed $entityTypeId;
    private string $nameColumn;
    private ?string $parentColumn = null;
    private ImportResolution $resolver;
    /** Finds the entity of each row, shared by validation and import */
    private ImportRowResolver $rows;
    /** @var string[] column names of the file ('#1', '#2', ... without header row) */
    private array $headers = [];

    /** @var array<string, AttributeBase|false> datatype => attribute class */
    private array $attributeClasses = [];
    private ?ImportProgress $progress = null;
    /** @var array<string, array{parent_id: ?int, count: int}> */
    private array $createdPerParent = [];
    /** Bulk entity creation, when the entity type allows it */
    private ?EntityCreator $entityCreator = null;


    /**
     * @param mixed $metadata decoded 'metadata' of the request: delimiter, has_header_row, encoding
     * @param mixed $data decoded 'data' of the request: name_column, parent_column, entity_type_id, attributes
     */
    public function __construct($metadata, $data) {
        $this->resolver = new ImportResolution();
        // Wrong or missing request data is reported by openCsv(), not as a 500
        $this->metadata = is_array($metadata) ? $metadata : [];
        $data = is_array($data) ? $data : [];

        $this->nameColumn = is_string($data['name_column'] ?? null) ? trim($data['name_column']) : '';
        $this->entityTypeId = $data['entity_type_id'] ?? null;
        $this->attributesMap = $data['attributes'] ?? [];

        // The parent column is optional
        $parentColumn = is_string($data['parent_column'] ?? null) ? trim($data['parent_column']) : '';
        $this->parentColumn = $parentColumn === '' ? null : $parentColumn;
    }

    private function validateRequestData(): void {
        if($this->nameColumn === '') {
            $this->resolver->conflict(__("entity-importer.missing-data", ["column" => 'name_column']));
        }

        if(!is_int($this->entityTypeId) && !(is_string($this->entityTypeId) && ctype_digit($this->entityTypeId))) {
            $this->resolver->conflict(__("entity-importer.missing-data", ["column" => 'entity_type_id']));
        } else {
            $this->entityTypeId = (int) $this->entityTypeId;
        }

        if(!is_array($this->attributesMap) || count(array_filter($this->attributesMap, fn ($column) => !is_string($column) && $column !== null)) > 0) {
            $this->resolver->conflict(__("entity-importer.invalid-data", ["column" => "attributes", "value" => json_encode($this->attributesMap)]));
            $this->attributesMap = [];
            return;
        }
        $this->attributesMap = array_map(fn ($column) => trim($column ?? ''), $this->attributesMap);

        foreach(['delimiter', 'has_header_row'] as $key) {
            if(!array_key_exists($key, $this->metadata)) {
                $this->resolver->conflict(__("entity-importer.missing-data", ["column" => $key]));
            }
        }
    }

    public function validateImportData($filepath) {
        $handle = fopen($filepath, 'r');
        if(!$handle) {
            return $this->resolver->conflict(__("entity-importer.file-not-found", ["file" => $filepath]));
        }

        try {
            $csvTable = $this->openCsv($handle);
            if($csvTable === null) {
                return $this->resolver;
            }

            $csvTable->parse($handle, function ($row, $index) {
                $this->validateRow($row, $index);
            });

            if($csvTable->getDataRows() == 0) {
                $this->resolver->conflict(__("entity-importer.empty"));
            }
        } catch(CsvColumnMismatchException $csvMismatchException) {
            $this->resolver->conflict($this->columnMismatchMessage($csvMismatchException));
        } finally {
            fclose($handle);
        }

        return $this->resolver;
    }

    /**
     * Checks the request data and the header row of the file. Used by
     * validation and import alike, errors are added to the resolver.
     *
     * @return ?Csv The parser, positioned before the first row, or null if
     *              the file can't be imported.
     */
    private function openCsv($handle): ?Csv {
        $this->resolver->clear();
        $this->attributeIdToAttributeValue = [];
        $this->validateRequestData();
        if($this->resolver->hasErrors()) {
            return null;
        }

        $csvTable = new Csv((bool) $this->metadata['has_header_row'], (string) $this->metadata['delimiter'], $this->metadata['encoding'] ?? 'UTF-8');
        try {
            $this->headers = $csvTable->parseHeaders($handle);
        } catch(Exception $e) {
            $this->resolver->conflict(__("entity-importer.empty"));
            return null;
        }

        $this->verifyUniqueHeaders($this->headers);
        $this->verifyNameColumn($this->headers);
        $this->verifyParentColumn($this->headers);
        if($this->verifyEntityType($this->entityTypeId)) {
            $this->rows = new ImportRowResolver($this->entityTypeId);
        }
        $this->verifyAttributeMapping($this->headers);

        return $this->resolver->hasErrors() ? null : $csvTable;
    }

    private function validateRow(array $row, int $index): void {
        try {
            $target = $this->rows->resolve($row[$this->nameColumn], $this->getParentPath($row));
            if($target->isNew()) {
                // Later rows can use it as parent, or update it
                $this->rows->rememberPlanned($target);
                $this->resolver->create();
            } else {
                $this->resolver->update();
            }
        } catch(ImportRowException $e) {
            $this->rowConflict($index, $e->getMessage());
        }

        $errors = [];
        foreach($this->attributeIdToAttributeValue as $attributeId => $attribute) {
            $column = $this->attributesMap[$attributeId];
            try {
                $this->convertValue($attribute->datatype, $row[$column]);
            } catch(Exception $e) {
                $errors[] = "{{" . $column . "}} => {{" . $row[$column] . "}}";
            }
        }
        if(count($errors) > 0) {
            $this->rowConflict($index, __("entity-importer.attribute-could-not-be-imported", ["attributeErrors" => implode(", ", $errors)]));
        }
    }

    /**
     * Imports the entities of the CSV file at $filepath inside a single
     * database transaction. Entities that do not exist yet are created,
     * existing ones get their mapped attribute values set or updated.
     *
     * All activity log entries of one import share one batch uuid.
     * Broadcasts are deferred by the model observers until the transaction
     * is committed, so nothing is sent for an import that is rolled back.
     *
     * @return array The ids of all created or updated entities.
     * @throws EntityImportException When the import has to be aborted.
     *         The transaction is rolled back in that case, as it is for any
     *         other exception.
     */
    public function import(string $filepath, $user, ?ImportProgress $progress = null): array {
        $handle = @fopen($filepath, 'r');
        if(!$handle) {
            $progress?->phase('failed');
            $this->abortImport([
                'error' => __("entity-importer.file-not-found", ["file" => basename($filepath)]),
            ]);
        }
        $this->progress = $progress;
        $this->createdPerParent = [];

        LogBatch::startBatch();
        DB::beginTransaction();
        try {
            $changedEntities = $this->importRows($handle, $user);
            DB::commit();
            $this->progress?->phase('done');
            return $changedEntities;
        } catch(Throwable $e) {
            DB::rollBack();
            $this->progress?->phase('failed', $e->getMessage());
            throw $e;
        } finally {
            fclose($handle);
            LogBatch::endBatch();
        }
    }

    private function importRows($handle, $user): array {
        $csvTable = $this->openCsv($handle);
        if($csvTable === null) {
            $errors = $this->resolver->getErrors();
            $this->abortImport([
                'error' => $errors[0] ?? __('entity-importer.empty'),
                'errors' => $errors,
                'data' => new ImportExceptionStruct(),
            ]);
        }

        $activityLog = new ImportActivityLog();
        $writer = new AttributeValueWriter($user, $this->attributeIdToAttributeValue, $activityLog);
        $this->entityCreator = EntityCreator::supports($this->entityTypeId) ? new EntityCreator($user, $activityLog) : null;

        $changedEntities = [];
        try {
            $csvTable->parse($handle, function ($row) use ($handle, $user, $writer, $activityLog, &$changedEntities) {
                $entityId = $this->importRow($row, count($changedEntities) + 1, $user, $writer);
                $changedEntities[] = $entityId;
                $this->progress?->rows(count($changedEntities), ftell($handle));

                if($writer->isFull() || $this->entityCreator?->isFull()) {
                    // Entities first, the values reference them
                    $this->entityCreator?->flush();
                    $writer->flush();
                    $activityLog->flush();
                }
            });
        } catch(CsvColumnMismatchException $e) {
            $this->abortImport([
                'error' => $this->columnMismatchMessage($e),
                'data' => new ImportExceptionStruct(count: count($changedEntities) + 1),
            ]);
        }

        if(count($changedEntities) === 0) {
            $this->abortImport([
                'error' => __('entity-importer.empty'),
            ]);
        }

        $this->progress?->phase('saving');
        // A failure here is a database error, rolled back and reported by import()
        $this->entityCreator?->flush();
        $writer->flush();
        $activityLog->flush();
        $this->entityCreator?->broadcastAfterCommit($this->entityTypeId);
        $writer->broadcastAfterCommit();

        return $changedEntities;
    }

    /**
     * Creates or updates the entity of one row.
     *
     * @param int $count Number of the row, for error messages
     * @return int The id of the entity
     */
    private function importRow(array $row, int $count, $user, AttributeValueWriter $writer): int {
        $entityName = $row[$this->nameColumn];
        $errorResponseData = new ImportExceptionStruct(
            count: $count,
            entry: $entityName,
        );

        try {
            $target = $this->rows->resolve($entityName, $this->getParentPath($row));
        } catch(ImportRowException $e) {
            $column = $e->column === ImportRowException::PARENT && isset($this->parentColumn)
                ? $this->parentColumn
                : $this->nameColumn;
            $errorResponseData->on = $column;
            $errorResponseData->on_index = $this->columnIndex($column);
            $errorResponseData->on_value = $row[$column];
            $this->abortImport([
                'error' => $e->getMessage(),
                'data' => $errorResponseData,
            ]);
        }

        try {
            $entityModel = null;
            $entityId = $target->entityId;
            if($target->isNew()) {
                $entity = $this->createImportedEntity($target, $user);

                // If create entity fails, return error
                if($entity["type"] !== "entity") {
                    $this->abortImport([
                        'error' => $entity['msg'],
                        'data' => [
                            'count' => $count,
                            'entry' => $entityName,
                            'on' => __('Create Entity from given data'),
                        ],
                    ], $entity['code']);
                }

                $entityModel = $entity['entity'];
                $entityId = $entityModel->id;
                $parentKey = $entityModel->root_entity_id ?? 'root';
                $this->createdPerParent[$parentKey] ??= ['parent_id' => $entityModel->root_entity_id, 'count' => 0];
                $this->createdPerParent[$parentKey]['count']++;
                $writer->markAsCreated($entityId, isset($this->entityCreator));
                $this->rows->remember($target, $entityId);
            }

            $this->addImportedAttributes($writer, $entityId, $row, $entityModel);
            return $entityId;
        } catch(EntityImportException $e) {
            throw $e;
        } catch(AttributeImportException $e) {
            $this->abortImport($e->toImportExceptionObject($count, $entityName));
        } catch(ImportException $e) {
            $this->abortImport([
                'error' => $e->getMessage(),
                'data' => $e->getData(),
            ]);
        } catch(Exception $e) {
            $this->abortImport([
                'error' => $e->getMessage(),
                'data' => $errorResponseData,
            ]);
        }
    }

    /**
     * How many entities the last import() created below which parent
     * (parent_id null for top-level entities).
     *
     * @return array<int, array{parent_id: ?int, count: int}>
     */
    public function getCreatedPerParent(): array {
        return array_values($this->createdPerParent);
    }

    /**
     * Aborts the import. import() rolls the transaction back.
     */
    private function abortImport(array $payload, int $status = 400): never {
        throw new EntityImportException($payload, $status);
    }

    private function createImportedEntity(ImportRowTarget $target, $user) {
        if(isset($this->entityCreator)) {
            return $this->entityCreator->create($target->name, $this->entityTypeId, $target->parentId);
        }

        return Entity::create([
            'name' => $target->name,
        ], $this->entityTypeId, $user, $target->parentId);
    }

    /**
     * Converts the mapped columns of a row with the attribute classes and
     * hands the values to the writer. Throws AttributeImportException for
     * the first value that can't be converted.
     */
    private function addImportedAttributes(AttributeValueWriter $writer, int $entityId, array $row, ?Entity $entity = null): void {
        foreach($this->attributeIdToAttributeValue as $aid => $attribute) {
            $column = $this->attributesMap[$aid];
            $type = $attribute->datatype;

            try {
                $value = $this->convertValue($type, $row[$column]);
            } catch(InvalidDataException $e) {
                throw new AttributeImportException(
                    $e->getMessage(),
                    new AttributeImportExceptionStruct(
                        type: $type,
                        columnIndex: $this->columnIndex($column),
                        columnValue: $row[$column],
                        columnName: $column
                    )
                );
            }

            if($value === null) {
                continue;
            }
            $writer->add($entityId, $aid, $this->attributeClasses[$type]::getField(), $value, $entity);
        }
    }

    /**
     * Converts a cell with the attribute class of the datatype, the same way
     * for validation and import. Empty cells and types without a value
     * column give null, they are skipped.
     *
     * @throws InvalidDataException
     */
    private function convertValue(string $datatype, ?string $raw): mixed {
        // Same as AttributeValue::setValueFromRaw(), with the class resolved once per run
        $this->attributeClasses[$datatype] ??= AttributeBase::getMatchingClass($datatype);
        $attributeClass = $this->attributeClasses[$datatype];
        if($attributeClass === false || $attributeClass::getField() === null) {
            return null;
        }

        $raw = trim($raw ?? '');
        return $raw === '' ? null : $attributeClass::fromImport($raw);
    }

    private function getParentPath(array $row): ?string {
        return isset($this->parentColumn) ? $row[$this->parentColumn] : null;
    }

    /** 1-based index of a column, for error messages */
    private function columnIndex(string $column): int {
        $idx = array_search($column, $this->headers, true);
        return $idx === false ? -1 : $idx + 1;
    }

    private function columnMismatchMessage(CsvColumnMismatchException $e): string {
        return __("entity-importer.csv-column-mismatch", [
            "data" => $e->dataLine,
            "data_count" => $e->dataColumns,
            "header_data" => $e->headerLine,
            "header_count" => $e->headerColumns,
        ]);
    }

    /**
     * Columns are addressed by name, so with two columns of the same name
     * the values of the first would be silently replaced by the second.
     */
    private function verifyUniqueHeaders(array $headers): bool {
        $duplicates = array_keys(array_filter(array_count_values($headers), fn ($count) => $count > 1));
        if(count($duplicates) > 0) {
            $this->resolver->conflict(__("entity-importer.duplicate-columns", ["columns" => implode(", ", $duplicates)]));
            return false;
        }
        return true;
    }

    private function verifyNameColumn($headers): bool {
        if(empty($this->nameColumn) || !in_array($this->nameColumn, $headers)) {
            $this->resolver->conflict(__("entity-importer.name-column-does-not-exist", ["column" => $this->nameColumn]));
            return false;
        }
        return true;
    }

    private function verifyParentColumn($headers): bool {
        if(isset($this->parentColumn) && !in_array($this->parentColumn, $headers)) {
            $this->resolver->conflict(__("entity-importer.parent-column-does-not-exist", ["column" => $this->parentColumn]));
            return false;
        }
        return true;
    }

    private function verifyEntityType($entityTypeId): bool {
        if(!EntityType::find($entityTypeId)) {
            $this->resolver->conflict(__("entity-importer.entity-type-does-not-exist", ["entity_type_id" => $entityTypeId]));
            return false;
        }
        return true;
    }

    private function verifyAttributeMapping(array $headers): bool {
        $nameErrors = [];
        $indexErrors = [];
        $mapped = array_filter($this->attributesMap, fn ($column) => $column !== '');
        $attributes = Attribute::whereIn('id', array_keys($mapped))->get()->keyBy('id');

        foreach($mapped as $attributeId => $column) {
            if(!in_array($column, $headers)) {
                $nameErrors[] = $column;
            }

            $attr = $attributes[$attributeId] ?? null;
            if(!$attr) {
                $indexErrors[] = $attributeId;
            } else {
                $this->attributeIdToAttributeValue[$attributeId] = $attr;
            }
        }

        $valid = true;
        if(count($indexErrors) > 0) {
            $this->resolver->conflict(__("entity-importer.attribute-id-does-not-exist", ["attributes" => implode(", ", $indexErrors)]));
            $valid = false;
        }


        if(count($nameErrors) > 0) {
            $this->resolver->conflict(__("entity-importer.attribute-column-does-not-exist", ["columns" => implode(", ", $nameErrors)]));
            $valid = false;
        }

        return $valid;
    }

    private function rowConflict(int $rowIndex, string $message): void {
        $this->resolver->conflict("[" . ($rowIndex + 1) . "] " . $message);
    }
}
