<?php

namespace App\Import;

use App\Exceptions\AttributeImportException;
use App\Exceptions\CsvColumnMismatchException;
use App\Exceptions\ImportException;
use App\Exceptions\InvalidDataException;
use App\Exceptions\Structs\AttributeImportExceptionStruct;
use App\Exceptions\Structs\ImportExceptionStruct;
use App\File\Csv;
use App\Entity;
use App\EntityType;
use App\EntityTypeRelation;
use App\Exceptions\AmbiguousValueException;
use App\Import\ImportResolution;
use App\Attribute;
use App\AttributeValue;
use App\AttributeTypes\AttributeBase;
use App\ThConcept;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Facades\LogBatch;
use Throwable;

enum Action {
    case CREATE;
    case UPDATE;
    case DELETE;
};

class EntityImporter {

    const PARENT_DELIMITER = "\\\\";

    private $metadata;
    private array $attributesMap;
    private array $attributeIdToAttributeValue = [];
    private int $entityTypeId;
    private string $nameColumn;
    private ?string $parentColumn = null;
    private ImportResolution $resolver;
    /** @var array<string, ?int> Entity path => id, only valid during import() */
    private array $pathCache = [];
    /** @var array<string, AttributeBase|false> datatype => attribute class */
    private array $attributeClasses = [];


    public function __construct($metadata, $data) {
        $this->resolver = new ImportResolution();
        $this->metadata = $metadata;

        $this->nameColumn = $data['name_column'] ?? '';
        $this->entityTypeId = $data['entity_type_id'];
        $this->attributesMap = $data['attributes'];

        // The parent column is optional, therefore we only set it
        // to another value than null, if there is valid data set.
        if(array_key_exists('parent_column', $data)) {
            $parentColumn = trim($data['parent_column']);
            if(!empty($parentColumn)) {
                $this->parentColumn = trim($data['parent_column']);
            }
        }
    }

    private function validateStringData(string $varName, string $dataName) {
        if(gettype($this->{$varName}) == "string") {
            $this->{$varName} = trim($this->{$varName});
        }

        if(empty($this->{$varName})) {
            $this->resolver->conflict(__("entity-importer.missing-data", ["column" => $dataName]));
        }
    }

    private function validateAttributeData() {
        if(!is_array($this->attributesMap)) {
            $this->resolver->conflict(__("entity-importer.invalid-data", ["column" => "attributes", "value" => json_encode($this->attributesMap)]));
            return;
        }

        $this->attributesMap = array_map(function ($value) {
            return trim($value);
        }, $this->attributesMap);
    }

    public function validateImportData($filepath) {
        $this->validateStringData('nameColumn', 'name_column');
        $this->validateStringData('entityTypeId', 'entity_type_id');
        $this->validateAttributeData();

        if($this->resolver->hasErrors()) {
            return $this->resolver;
        }

        $handle = fopen($filepath, 'r');

        if(!$handle) {
            return $this->resolver->conflict(__("entity-importer.file-not-found", ["file" => $filepath]));
        }

        $csvTable = new Csv($this->metadata['has_header_row'], $this->metadata['delimiter'], $this->metadata['encoding']);

        try {
            $headers = $csvTable->parseHeaders($handle);
        } catch(\Exception $e) {
            return $this->resolver->conflict(__("entity-importer.empty"));
        }

        $this->verifyNameColumn($headers);
        $this->verifyParentColumn($headers);
        $this->verifyEntityType($this->entityTypeId);
        $this->verifyAttributeMapping($headers);

        if($this->resolver->hasErrors()) {
            return $this->resolver;
        }

        try {
            $csvTable->parse($handle, function ($row, $index) {
                $namesValid = $this->validateName($row, $index);
                if($namesValid) {
                    // The location depends on the name column. If the name is not correct, we can't check the location.
                    $this->validateLocation($row, $index);
                }
                $this->validateAttributesInRow($row, $index);
            });
        } catch(CsvColumnMismatchException $csvMismatchException) {
            return $this->resolver->conflict(__("entity-importer.csv-column-mismatch", [
                "data" => $csvMismatchException->dataLine,
                "data_count" => $csvMismatchException->dataColumns,
                "header_data" => $csvMismatchException->headerLine,
                "header_count" => $csvMismatchException->headerColumns,
            ]));
        }

        if($csvTable->getDataRows() == 0) {
            $this->resolver->conflict(__("entity-importer.empty"));
        }

        fclose($handle);
        return $this->resolver;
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
    public function import(string $filepath, $user): array {
        $handle = fopen($filepath, 'r');
        $this->pathCache = [];

        LogBatch::startBatch();
        DB::beginTransaction();
        try {
            $changedEntities = $this->importRows($handle, $user);
            DB::commit();
            return $changedEntities;
        } catch(Throwable $e) {
            DB::rollBack();
            throw $e;
        } finally {
            fclose($handle);
            LogBatch::endBatch();
        }
    }

    private function importRows($handle, $user): array {
        $hasHeaderRow = $this->metadata['has_header_row'];
        $delimiter = $this->metadata['delimiter'];

        $nameColumn = trim($this->nameColumn);
        $parentColumn = $this->parentColumn;
        $entityTypeId = $this->entityTypeId;
        $attributesMapping = array_map(fn ($col) => trim($col), $this->attributesMap);

        $headerRow = null;
        $hasParent = false;
        $attributeIdToColumnIdxMapping = [];
        $attributeTypes = [];
        $attributeModels = [];
        $changedEntities = [];

        $affectedRows = 0;
        $parentIdx = null;
        $nameIdx = null;

        // Getting headers
        if(($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            $row = sp_trim_array($row);
            try {
                $headerRow = $row;
                for($i = 0; $i < count($row); $i++) {
                    // Use the provided column name or the column number
                    $columnName = $hasHeaderRow ? $row[$i] : "#" . ($i + 1);

                    if($columnName == $nameColumn) {
                        $nameIdx = $i;
                    } else if(isset($parentColumn) && $columnName == $parentColumn) {
                        $parentIdx = $i;
                        $hasParent = true;
                    }

                    foreach($attributesMapping as $id => $a) {
                        if($a == $columnName) {
                            $attributeIdToColumnIdxMapping[$id] = $i;
                            $attributeModels[$id] = Attribute::findOrFail($id);
                            $attributeTypes[$id] = $attributeModels[$id]->datatype;
                            break;
                        }
                    }
                }
            } catch(ModelNotFoundException $e) {
                $this->abortImport([
                    'error' => __('entity-importer.attribute-id-does-not-exist', ['attributes' => join(', ', $e->getIds())]),
                    'data' => new ImportExceptionStruct(),
                ]);
            }
        }

        $writer = new AttributeValueWriter($user, $attributeModels);

        // When we have no header row, we need to rewind the file handle
        if(!$hasHeaderRow) {
            rewind($handle);
        }

        // Processing rows
        while(($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            $row = sp_trim_array($row);
            $affectedRows++;

            if(!isset($nameIdx)) {
                throw new ImportException(
                    "Name column '" . $nameColumn . "' could not be found in CSV file",
                    400,
                    new ImportExceptionStruct(on: $nameColumn)
                );
            }

            $rootEntityPath = $hasParent ? $row[$parentIdx] : null;
            $entityName = $row[$nameIdx];
            $entityPath = $entityName;
            $entityId = null;

            $errorResponseData = new ImportExceptionStruct(
                count: count($changedEntities) + 1,
                entry: $entityName,
            );

            if($hasParent && !empty($rootEntityPath)) {
                $entityPath = implode(self::PARENT_DELIMITER, [$rootEntityPath, $entityName]);

                $errorResponseData->on = $headerRow[$parentIdx];
                $errorResponseData->on_index = $parentIdx + 1;
                $errorResponseData->on_value = $row[$parentIdx];

                try {
                    $parentEntity = $this->getEntityIdFromPath($rootEntityPath);
                    if(!isset($parentEntity)) {
                        $this->abortImport([
                            'error' => __('Parent entity does not exist'),
                            'data' => $errorResponseData,
                        ]);
                    }
                } catch(AmbiguousValueException $ave) {
                    $this->abortImport([
                        'error' => __($ave->getMessage()),
                        'data' => $errorResponseData,
                    ]);
                }
            }

            try {
                $entityId = $this->getEntityIdFromPath($entityPath);
            } catch(AmbiguousValueException $ave) {
                $this->abortImport([
                    'error' => __($ave->getMessage()),
                    'data' => $errorResponseData,
                ]);
            }

            $entityModel = null;
            try {
                if($entityId == null) {
                    $entity = $this->createImportedEntity($entityName, $rootEntityPath, $entityTypeId, $user);

                    // If create entity fails, return error
                    if($entity["type"] !== "entity") {
                        $this->abortImport([
                            'error' => $entity['msg'],
                            'data' => [
                                'count' => count($changedEntities) + 1,
                                'entry' => $entityName,
                                'on' => __('Create Entity from given data'),
                            ],
                        ], $entity['code']);
                    }

                    $entityModel = $entity['entity'];
                    $entityId = $entityModel->id;
                    $this->rememberPath($entityPath, $entityId);
                }

                $this->addImportedAttributes($writer, $entityId, $row, $headerRow, $attributeIdToColumnIdxMapping, $attributeTypes, $entityModel);
                $changedEntities[] = $entityId;
                if($writer->isFull()) {
                    $writer->flush();
                }
            } catch(EntityImportException $e) {
                throw $e;
            } catch(AttributeImportException $e) {
                $this->abortImport($e->toImportExceptionObject(count($changedEntities) + 1, $entityName));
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

        if($affectedRows === 0) {
            $this->abortImport([
                'error' => __('entity-importer.empty'),
            ]);
        }

        try {
            $writer->flush();
        } catch(Exception $e) {
            $this->abortImport([
                'error' => $e->getMessage(),
            ]);
        }
        $writer->broadcastAfterCommit();

        return $changedEntities;
    }

    /**
     * Aborts the import. import() rolls the transaction back.
     */
    private function abortImport(array $payload, int $status = 400): never {
        throw new EntityImportException($payload, $status);
    }

    /**
     * Entity::getFromPath() with a cache for the duration of one import.
     * Entities created by the import are added by rememberPath(), so later
     * rows can refer to them without another lookup.
     */
    private function getEntityIdFromPath(?string $path): ?int {
        if(!isset($path)) {
            return null;
        }
        if(!array_key_exists($path, $this->pathCache)) {
            $this->pathCache[$path] = Entity::getFromPath($path);
        }
        return $this->pathCache[$path];
    }

    private function rememberPath(string $path, int $entityId): void {
        $this->pathCache[$path] = $entityId;
    }

    private function createImportedEntity($entityName, ?string $rootEntityPath, $entityTypeId, $user) {
        $rootEntityId = null;
        if(isset($rootEntityPath)) {
            try {
                $rootEntityId = $this->getEntityIdFromPath($rootEntityPath);
            } catch(AmbiguousValueException $ave) {
                throw new Exception($ave->getMessage());
            }
        }

        return Entity::create([
            'name' => $entityName,
        ], $entityTypeId, $user, $rootEntityId);
    }

    /**
     * Converts the mapped columns of a row with the attribute classes and
     * hands the values to the writer. Throws AttributeImportException for
     * the first value that can't be converted, like before.
     */
    private function addImportedAttributes(AttributeValueWriter $writer, int $entityId, $row, $headerRow, $attributeIdToColumnIdxMapping, $attributeTypes, ?Entity $entity = null): void {
        foreach($attributeIdToColumnIdxMapping as $key => $colIdx) {
            $aid = intval($key);
            $type = $attributeTypes[$aid];

            // Same as AttributeValue::setValueFromRaw(), with the class resolved once per import
            $this->attributeClasses[$type] ??= AttributeBase::getMatchingClass($type);
            $attributeClass = $this->attributeClasses[$type];
            $field = $attributeClass !== false ? $attributeClass::getField() : null;
            if(!isset($field)) {
                continue;
            }

            try {
                $value = trim($row[$colIdx]) === '' ? null : $attributeClass::fromImport(trim($row[$colIdx]));
            } catch(InvalidDataException $e) {
                throw new AttributeImportException(
                    $e->getMessage(),
                    new AttributeImportExceptionStruct(
                        type: $type,
                        columnIndex: $colIdx + 1,
                        columnValue: $row[$colIdx],
                        columnName: $headerRow[$colIdx]
                    )
                );
            }

            if($value === null) {
                continue;
            }
            $writer->add($entityId, $aid, $field, $value, $entity);
        }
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

    private function verifyAttributeMapping($headers): bool {
        $nameErrors = [];
        $indexErrors = [];
        foreach($this->attributesMap as $attributeId => $column) {
            $column = trim($column);
            if($column == "") {
                continue;
            }

            if(!in_array($column, $headers)) {
                array_push($nameErrors, $column);
            }

            $attr = Attribute::find($attributeId);
            if(!$attr) {
                array_push($indexErrors, $attributeId);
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

    private function validateName($row, $rowIndex): bool {
        $entityName = $row[$this->nameColumn];

        if(gettype($entityName) == "string")
            $entityName = trim($entityName);

        if(empty($entityName)) {
            $this->rowConflict($rowIndex, "entity-importer.missing-name-in-row");
            return false;
        }

        return true;
    }

    private function validateLocation($row, $rowIndex): bool {

        $parentTypeId = null;
        $parentPath = $this->getParentColumn($row);
        if(!empty($parentPath)) {
            $parentId = Entity::getFromPath($parentPath);
            if($parentId == null) {
                $this->rowConflict($rowIndex, "entity-importer.parent-entity-does-not-exist", ["entity" => $parentPath]);
                return false;
            }

            $parent = Entity::find($parentId);
            $parentTypeId = $parent->entity_type_id;
        }

        $isAllowedAsChild = EntityTypeRelation::isAllowed($parentTypeId, $this->entityTypeId);
        if(!$isAllowedAsChild) {
            $childTh = EntityType::find($this->entityTypeId)->thesaurus_url;
            $childName = ThConcept::getLabel($childTh);

            $parentName = "TOP";
            if($parentTypeId){
                $parentTh = EntityType::find($parentTypeId)->thesaurus_url;
                $parentName = ThConcept::getLabel($parentTh);
            }

            $this->rowConflict($rowIndex, "entity-importer.entity-type-relation-not-allowed", ["child" => $childName, "parent" => $parentName]);
            return false;
        }

        $filepath = implode(self::PARENT_DELIMITER, array_filter([$parentPath, $row[$this->nameColumn]], fn ($part) => !empty($part)));
        if($this->checkIfEntityExists($filepath)) {
            $this->resolver->update();
        } else {
            $this->resolver->create();
        }

        return true;
    }

    private function validateAttributesInRow($row, $index): bool {
        $errors = [];
        foreach($this->attributeIdToAttributeValue as $attributeId => $attribute) {
            try {
                $column = $this->attributesMap[$attributeId];
                $datatype = $attribute->datatype;
                $attrClass = AttributeBase::getMatchingClass($datatype);
                $attrClass::fromImport($row[$column]);
            } catch(Exception $e) {
                array_push($errors, ["column" => $column, "value" => $row[$column]]);
            }
        }

        if(count($errors) > 0) {
            $errorStrings = array_map(function ($error) {
                return "{{" . $error['column'] . "}}" . " => " . "{{" . $error['value'] . "}}";
            }, $errors);
            $this->rowConflict($index, "entity-importer.attribute-could-not-be-imported", ["attributeErrors" => implode(", ", $errorStrings)]);
        }
        return count($errors) == 0;
    }

    private function rowConflict($rowIndex, $msg, $args = []) {
        $tmsg = __($msg, $args);
        $this->resolver->conflict("[" . ($rowIndex + 1) . "] " . $tmsg);
    }

    private function getParentColumn($row) {
        if(!isset($this->parentColumn)) {
            return null;
        }

        return trim($row[$this->parentColumn]);
    }


    private function checkIfParentDoesExist($row) {
        $parent = $this->getParentColumn($row);
        // When parent column is not set, or it is empty, it's a top level entity
        if($parent == null || $parent == "") {
            return true;
        }

        return $this->checkIfEntityExists($parent);
    }

    // private function resolveRootPath($row, $rowIndex) {
    //     $rootPath = "";
    //     $entityName = $row[$this->nameColumn];
    //     if(isset($this->parentColumn)) {
    //         $parent =  $row[$this->parentColumn];
    //         $parentEntity = Entity::getFromPath($parent);
    //         if(!isset($parentEntity)) {
    //             $exceptionData = new ImportExceptionStruct(
    //                 count: $rowIndex,
    //                 entry: $entityName,
    //                 on: $parent,
    //                 on_index: $this->parentColumn,
    //                 on_value: $parent
    //             );
    //             throw new ImportException("Parent entity does not exist at: '$parent'", 422, $exceptionData);
    //         }
    //         $rootPath = $parent . self::PARENT_DELIMITER . $entityName;
    //     }
    //     return $rootPath;
    // }

    private function checkIfEntityExists($path) {
        return $this->checkEntityResolution($path) != ImportResolutionType::CREATE;
    }

    private function checkEntityResolution($path): ImportResolutionType {
        try {
            $id = Entity::getFromPath($path);
            return $id == null ? ImportResolutionType::CREATE : ImportResolutionType::UPDATE;
        } catch(AmbiguousValueException $e) {
            return ImportResolutionType::CONFLICT;
        }
    }
}
