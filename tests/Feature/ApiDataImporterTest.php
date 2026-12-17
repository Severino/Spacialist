<?php

namespace Tests\Feature;

use App\AttributeValue;
use App\Entity;
use App\Geodata;
use App\User;
use App\Events\AttributeValueCreated;
use App\Events\AttributeValueUpdated;
use App\Events\EntityDataUpdated;
use App\Events\EntitiesImported;
use App\Events\EntityCreated;
use App\Events\EntityImportProgress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Spatie\Activitylog\Models\Activity;
use Tests\Permission;
use Tests\ResponseTester;
use Tests\TestCase;
use Illuminate\Http\UploadedFile;

class ApiDataImporterTest extends TestCase {
    /**
     *
     * Utilities
     *
     */
    private function createDefaultCSVFile($delimiter = ",", $hasHeaderRow = true) {
        $columns = [
            ['Yamato', 'Site A\\\\Befund 1\\\\Inv. 1234', 'yellow', 'lee;steve;dave'],
            ['大和', '', '黃色的', '王;伟祺;平安'],
            ['やまと', 'Site A', 'きいろい', "ひまり;まゆみ;ユイ"],
            ['ياماتو', 'Site B', 'أصفر', "عَلِي;يُوْسِف;حَسَن"],
            ['Site A', '', 'Updated', 'Alternative Site']
        ];

        if($hasHeaderRow) {
            array_unshift($columns, ['name', 'parent', 'Notizen', 'Alternativer Name']);
        }

        return $this->createCSVFile($columns, $delimiter);
    }

    private function createDimensionsCSVFile($delimiter = ",", $hasHeaderRow = true) {
        $columns = [
            ['imported', 'Site A', '1;2;3;cm'],
        ];

        if($hasHeaderRow) {
            array_unshift($columns, ['name', 'parent', 'Abmessungen']);
        }

        return $this->createCSVFile($columns, $delimiter);
    }

    private function createCSVFile(array $tableData, $delimiter = ",") {
        $content = '';
        if(!empty($tableData)) {
            foreach($tableData as $row) {
                // Cells need to be escaped, as some cells may contain elements that collide with the delimiter
                // e.g. lists are separated by semicolons
                // Quotes inside a cell are doubled (RFC 4180)
                $escapeAllRows = array_map(fn ($cell) => '"' . str_replace('"', '""', $cell) . '"', $row);
                $content .= implode($delimiter, $escapeAllRows) . "\n";
            }
        }

        return UploadedFile::fake()->createWithContent('data.csv', $content);
    }

    private function getData(?string $name = 'name', int $entityTypeId = 3, array $attributes = [], ?string $parentColumn = null) {
        return json_encode([
            "name_column" => $name,
            "parent_column" => $parentColumn,
            "entity_type_id" => $entityTypeId,
            "attributes" => $attributes,
        ]);
    }

    private function getDimensionsData() {
        return $this->getData(
            parentColumn: 'parent',
            entityTypeId: 6,
            attributes: [
                9 => "Abmessungen",
            ]
        );
    }

    private function getMetaData(string $delimiter = ",", bool $hasHeaderRow = true) {
        return json_encode([
            'delimiter' => $delimiter,
            'has_header_row' => $hasHeaderRow,
            'encoding' => 'UTF-8'
        ]);
    }

    /**
     * We run the tests two times. Once with a header row and once without.
     */

    /**
     *
     * TESTS WITH NAMED HEADERS
     *
     */

    public function testValidationEmptyFile() {
        $file = $this->createCSVFile([]);
        $metadata = $this->getMetaData();

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $file,
            'data' => $this->getData(),
            'metadata' => $this->getMetaData(hasHeaderRow: false),
        ])
            ->assertStatus(200)
            ->assertJson([
                "errors" => [
                    "No rows to import"
                ],
                "summary" => [
                    "create" => 0,
                    "update" => 0,
                    "conflict" => 1
                ]
            ]);
    }

    public function testValidationEmptyWithHeaders() {
        $file = $this->createCSVFile([['name', 'parent', 'type']]);

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $file,
            'data' => $this->getData(),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(200)
            ->assertJson([
                "errors" => [
                    "No rows to import"
                ],
                "summary" => [
                    "create" => 0,
                    "update" => 0,
                    "conflict" => 1
                ]
            ]);
    }

    public function testValidationNamesColumnMissingError() {
        $file = $this->createCSVFile([['other'], [''], ['other 2']]);

        $response = $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $file,
            'data' => $this->getData(name: ''),
            'metadata' => $this->getMetaData(),
        ])->assertStatus(200);

        $response->assertJson([
            "errors" => [
                "Required column is missing: name_column"
            ],
            "summary" => [
                "create" => 0,
                "update" => 0,
                "conflict" => 1
            ]
        ]);
    }

    public function testValidationNamesColumnNullError() {
        $file = $this->createCSVFile([['other'], [''], ['other 2']]);

        $response = $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $file,
            'data' => $this->getData(name: null),
            'metadata' => $this->getMetaData(),
        ])->assertStatus(200);

        $response->assertJson([
            "errors" => [
                "Required column is missing: name_column"
            ],
            "summary" => [
                "create" => 0,
                "update" => 0,
                "conflict" => 1
            ]
        ]);
    }

    public function testValidationWithAllNamesSetCorrectly() {
        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createDefaultCSVFile(),
            'data' => $this->getData(),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(200)
            ->assertJson([
                "errors" => [],
                "summary" => [
                    "create" => 4,
                    "update" => 1,
                    "conflict" => 0
                ]
            ]);
    }

    public function testValidationWithInvalidTypeId() {
        $response = $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createDefaultCSVFile(),
            'data' => $this->getData(entityTypeId: -1),
            'metadata' => $this->getMetaData(),
        ])->assertStatus(200);

        $response->assertJson([
            'errors' => ['The entity type does not exist: -1'],
            "summary" => [
                "create" => 0,
                "update" => 0,
                "conflict" => 1
            ]
        ]);
    }

    public function testValidationInvalidFile() {
        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => null,
            'data' => $this->getData(),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(422)
            ->assertJson([
                "message" => "The file field is required.",
                "errors" => [
                    "file" => [
                        "The file field is required."
                    ]
                ]
            ]);
    }

    public function testValidationIncorrectDelimiter() {
        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createDefaultCSVFile(';'),
            'data' => $this->getData(),
            'metadata' => $this->getMetaData(delimiter: ','),
        ])
            ->assertStatus(200)
            ->assertJson([
                "errors" => ["The column for the name does not exist: name"],
                "summary" => [
                    "create" => 0,
                    "update" => 0,
                    "conflict" => 1
                ]
            ]);
    }

    public function testValidationCorrectDelimiter() {
        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createDefaultCSVFile(';'),
            'data' => $this->getData(),
            'metadata' => $this->getMetaData(delimiter: ';'),
        ])
            ->assertStatus(200)
            ->assertJson([
                "errors" => [],
                "summary" => [
                    "create" => 4,
                    "update" => 1,
                    "conflict" => 0
                ]
            ]);
    }

    public function testValidationWithParentColumn() {
        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createDefaultCSVFile(),
            'data' => $this->getData(parentColumn: 'parent'),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(200)
            ->assertJson([
                "errors" => [],
                "summary" => [
                    "create" => 4,
                    "update" => 1,
                    "conflict" => 0
                ]
            ]);;
    }

    public function testValidationWithParentColumnChildTypeNotAllowed() {
        $file = $this->createCSVFile([
            ['name', 'parent', 'Notizen'],
            ['parent not allowed', 'Site A\\\\Befund 1\\\\Inv. 31', '6 is parent of 3']
        ]);

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $file,
            'data' => $this->getData(parentColumn: 'parent'),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => ['[2] The relationship between entity types is not allowed: Stone -> Site'],
                "summary" => [
                    "create" => 0,
                    "update" => 0,
                    "conflict" => 1
                ]
            ]);
    }
    
    public function testValidationErrorOnNonTopEntityAsTop(){
            $file = $this->createCSVFile([
                ['name', 'parent', 'Notizen'],
                ['Feature #1', '', 'Feature is not a top level entity.']
            ]);
            
            $this->userRequest()->post('/api/v1/entity/import/validate', [
                'file' => $file,
                'data' => $this->getData(parentColumn: 'parent', entityTypeId: 4), 
                'metadata' => $this->getMetaData(),
            ])
                ->assertStatus(200)
                ->assertJson([
                    'errors' => ['[2] The relationship between entity types is not allowed: TOP -> Feature'],
                    "summary" => [
                        "create" => 0,
                        "update" => 0,
                        "conflict" => 1
                    ]
                ]);
    }

    public function testValidationWithParentColumnTopLevelElementAlreadyExists() {
        $file = $this->createCSVFile([
            ['name', 'parent', 'Notizen'],
            ['Site A', '', '']
        ]);

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $file,
            'data' => $this->getData(parentColumn: 'parent'),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => [],
                "summary" => [
                    "create" => 0,
                    "update" => 1,
                    "conflict" => 0
                ]
            ]);
    }

    public function testValidationWithParentColumnSubElementAlreadyExists() {
        $file = $this->createCSVFile([
            ['name', 'parent', 'Notizen'],
            ['Fund 12', 'Site B', 'Fund 12 does already exist at this location.']
        ]);

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $file,
            'data' => $this->getData(parentColumn: 'parent'),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => [],
                "summary" => [
                    "create" => 0,
                    "update" => 1,
                    "conflict" => 0
                ]
            ]);
    }

    public function testValidationOfAttributes() {
        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createDefaultCSVFile(),
            'data' => $this->getData(attributes: [
                8 => "Notizen",
                15 => "Alternativer Name"
            ]),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => [],
                "summary" => [
                    "create" => 4,
                    "update" => 1,
                    "conflict" => 0
                ]
            ]);
    }

    public function testValidationOfAttributesInvalidColumnName() {
        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createDefaultCSVFile(),
            'data' => $this->getData(attributes: [
                8 => "nots",
                15 => "alts"
            ]),
            'metadata' => $this->getMetaData(),
        ])->assertJson([
            'errors' => ["The attribute columns do not exist: nots, alts"],
            "summary" => [
                "create" => 0,
                "update" => 0,
                "conflict" => 1
            ]
        ]);
    }

    public function testValidationOfAttributesInvalidAttributeId() {
        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createDefaultCSVFile(),
            'data' => $this->getData(attributes: [
                -1 => "Notizen",
                -1 => "Alternativer Name"
            ]),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => ['The attribute id does not exist: -1'],
                "summary" => [
                    "create" => 0,
                    "update" => 0,
                    "conflict" => 1
                ]
            ]);
    }

    public function testValidationOfAttributesInvalidAttributeIdAndInvalidColumnName() {
        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createDefaultCSVFile(),
            'data' => $this->getData(attributes: [
                -1 => "nots",
            ]),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => [
                    'The attribute id does not exist: -1',
                    'The attribute columns do not exist: nots',
                ],
                'summary' => [
                    'create' => 0,
                    'update' => 0,
                    'conflict' => 2
                ]
            ]);
    }

    public function testValidationOfAttributeValueSucceeds() {
        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createCSVFile([
                ['name', 'parent', 'Abmessungen'],
                ['good', 'Site A', '1;2;3;cm'],
            ]),
            'data' => $this->getData(
                parentColumn: 'parent',
                entityTypeId: 6,
                attributes: [
                    9 => "Abmessungen",
                ]
            ),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => [],
                'summary' => [
                    'create' => 1,
                    'update' => 0,
                    'conflict' => 0
                ]
            ]);
    }

    public function testValidationOfAttributeValueFails() {
        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createCSVFile([
                ['name', 'parent', 'Abmessungen'],
                ['bad',  'Site A', '1,2,3,cm'],
            ]),
            'data' => $this->getData(
                parentColumn: 'parent',
                entityTypeId: 6,
                attributes: [
                    9 => "Abmessungen",
                ]
            ),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => ['[2] Attribute could not be imported: {{Abmessungen}} => {{1,2,3,cm}}'],
                'summary' => [
                    'create' => 1,
                    'update' => 0,
                    'conflict' => 1,
                ]
            ]);
    }

    public function testValidationFailsWithMismatchingColumns() {
        $headerRow = ["name", "parent", "Notes", "Description"];
        $headerRowString = implode(',', $headerRow);
        $headerCount = count($headerRow);
        $dataRow = ["Site A", "", "updated"];
        $dataRowString = implode(',', $dataRow);
        $dataCount = count($dataRow);
        $response = $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createCSVFile([
                $headerRow,
                $dataRow,
            ]),
            'data' => $this->getData(),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(200);

        $response->assertJson([
            'errors' => [
                "Column count of current row '{$dataRowString}' ({$dataCount} columns) does not match column count in header row '{$headerRowString}' ({$headerCount} columns)."
            ],
        ]);
    }

    public function testValidationWithDuplicateColumnMapping(){
        $response = $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createDefaultCSVFile(),
            'data' => $this->getData(
                attributes: [
                    13 => "Notizen", // Notizen
                    19 => "Notizen", // Aufbewahrung
                ]
            ),
            'metadata' => $this->getMetaData(),
        ]);
        $response->assertStatus(200);

        $response->assertJson([
            'errors' => [],
            'summary' => [
                'create' => 4,
                'update' => 1,
                'conflict' => 0
            ]
        ]);
    }

    public function testDataImportSuccess() {
        $response = $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createDimensionsCSVFile(),
            'data' => $this->getDimensionsData(),
            'metadata' => $this->getMetaData(),
        ])->assertStatus(201);

        $entityId = Entity::getFromPath('Site A\\\\imported');
        $this->assertNotNull($entityId);
        $this->assertEquals([$entityId], $response->json('entities'));
        $entity = Entity::find($entityId);
        $this->assertNotNull($entity);

        $this->assertEquals('imported', $entity->name);
        $entityData = $entity->getData();
        $this->assertEquals(json_decode('{"B":1,"H":2,"T":3,"unit":"cm"}'), $entityData[9]->value);
    }

    public function testDataImportFailsOnEmptyFile() {
        $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createCSVFile([]),
            'data' => $this->getData(),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(400)
            ->assertJson([
                'error' => 'No rows to import'
            ]);
    }

    public function testDataImportCanCreateAttribute() {
        $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createCSVFile([["name", "parent", "Notizen"], ["Site A", "", "updated"]]),
            'data' => $this->getData(
                attributes: [
                    8 => "Notizen",
                ]
            ),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(201);

        $entityId = Entity::getFromPath('Site A');
        $data = Entity::find($entityId)->getData();
        $this->assertEquals('updated', $data[8]->value);
    }

    public function testDataImportCanUpdateAttribute() {
        $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createCSVFile([["name", "parent", "Alternativer Name"], ["Site A", "", "alt name;alias"]]),
            'data' => $this->getData(
                attributes: [
                    15 => "Alternativer Name",
                ]
            ),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(201);

        $entityId = Entity::getFromPath('Site A');
        $data = Entity::find($entityId)->getData();
        $this->assertEquals(["alt name", "alias"], $data[15]->value);
    }

    public function testDataImportFailsWithIncompatibleMapping() {
        $response = $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createCSVFile([["name", "parent", "Notizen"], ["Site A", "", "updated"]]),
            'data' => $this->getData(
                attributes: [
                    99 => "Notizen",
                ]
            ),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(400);

        $response->assertJson([
            'error' => 'The attribute id does not exist: 99',
            'data' => [
                'count' => -1,
                'entry' => null,
                'on' => -1,
                'on_index' => -1,
                'on_value' => null,
                'on_name' => null
            ]
        ]);
    }

    /**
    *
    * TESTS WITH NO HEADERS
    *
    */

    public function testValidationEmptyFileNoHeaders() {
        $file = $this->createCSVFile([]);
        $metadata = $this->getMetaData(hasHeaderRow: false);

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $file,
            'data' => $this->getData(),
            'metadata' => $metadata,
        ])
            ->assertStatus(200)
            ->assertJson([
                "errors" => [
                    "No rows to import"
                ],
                "summary" => [
                    "create" => 0,
                    "update" => 0,
                    "conflict" => 1
                ]
            ]);
    }

    public function testValidationNamesColumnMissingErrorNoHeaders() {
        $file = $this->createCSVFile([['other'], [''], ['other 2']]);
        $metadata = $this->getMetaData(hasHeaderRow: false);

        $response = $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $file,
            'data' => $this->getData(name: '#4'),
            'metadata' => $metadata,
        ])->assertStatus(200);

        $response->assertJson([
            "errors" => [
                "The column for the name does not exist: #4"
            ],
            "summary" => [
                "create" => 0,
                "update" => 0,
                "conflict" => 1
            ]
        ]);
    }

    public function testValidationNamesColumnNullErrorNoHeaders() {
        $file = $this->createCSVFile([['other'], [''], ['other 2']]);
        $metadata = $this->getMetaData(hasHeaderRow: false);

        $response = $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $file,
            'data' => $this->getData(name: null),
            'metadata' => $metadata,
        ])->assertStatus(200);

        $response->assertJson([
            "errors" => [
                "Required column is missing: name_column"
            ],
            "summary" => [
                "create" => 0,
                "update" => 0,
                "conflict" => 1
            ]
        ]);
    }

    public function testValidationWithAllNamesSetCorrectlyNoHeaders() {
        $metadata = $this->getMetaData(hasHeaderRow: false);

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createDefaultCSVFile(hasHeaderRow: false),
            'data' => $this->getData(name: '#1'),
            'metadata' => $metadata,
        ])
            ->assertStatus(200)
            ->assertJson([
                "errors" => [],
                "summary" => [
                    "create" => 4,
                    "update" => 1,
                    "conflict" => 0
                ]
            ]);
    }

    public function testValidationWithInvalidTypeIdNoHeaders() {
        $metadata = $this->getMetaData(hasHeaderRow: false);

        $response = $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createDefaultCSVFile(hasHeaderRow: false),
            'data' => $this->getData(name: "#1", entityTypeId: -1),
            'metadata' => $metadata,
        ])->assertStatus(200);

        $response->assertJson([
            'errors' => ['The entity type does not exist: -1'],
            "summary" => [
                "create" => 0,
                "update" => 0,
                "conflict" => 1
            ]
        ]);
    }

    public function testValidationInvalidFileNoHeaders() {
        $metadata = $this->getMetaData(hasHeaderRow: false);

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => null,
            'data' => $this->getData(name: "#1"),
            'metadata' => $metadata,
        ])
            ->assertStatus(422)
            ->assertJson([
                "message" => "The file field is required.",
                "errors" => [
                    "file" => [
                        "The file field is required."
                    ]
                ]
            ]);
    }

    public function testValidationIncorrectDelimiterNoHeaders() {
        $metadata = $this->getMetaData(delimiter: ',', hasHeaderRow: false);

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createDefaultCSVFile(hasHeaderRow: false, delimiter:';'),
            'data' => $this->getData(),
            'metadata' => $metadata,
        ])
            ->assertStatus(200)
            ->assertJson([
                "errors" => ["The column for the name does not exist: name"],
                "summary" => [
                    "create" => 0,
                    "update" => 0,
                    "conflict" => 1
                ]
            ]);
    }

    public function testValidationCorrectDelimiterNoHeaders() {
        $metadata = $this->getMetaData(delimiter: ';', hasHeaderRow: false);

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createDefaultCSVFile(hasHeaderRow: false, delimiter:';'),
            'data' => $this->getData(name: "#1"),
            'metadata' => $metadata,
        ])
            ->assertStatus(200)
            ->assertJson([
                "errors" => [],
                "summary" => [
                    "create" => 4,
                    "update" => 1,
                    "conflict" => 0
                ]
            ]);
    }

    public function testValidationWithParentColumnNoHeaders() {
        $metadata = $this->getMetaData(hasHeaderRow: false);

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createDefaultCSVFile(hasHeaderRow: false),
            'data' => $this->getData(name: "#1", parentColumn: '#2'),
            'metadata' => $metadata,
        ])
            ->assertStatus(200)
            ->assertJson([
                "errors" => [],
                "summary" => [
                    "create" => 4,
                    "update" => 1,
                    "conflict" => 0
                ]
            ]);
    }

    public function testValidationWithParentColumnChildTypeNotAllowedNoHeaders() {
        $file = $this->createCSVFile([
            ['parent not allowed', 'Site A\\\\Befund 1\\\\Inv. 31', '6 is parent of 3']
        ]);
        $metadata = $this->getMetaData(hasHeaderRow: false);

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $file,
            'data' => $this->getData(name: "#1", parentColumn: '#2'),
            'metadata' => $metadata,
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => ['[1] The relationship between entity types is not allowed: Stone -> Site'],
                "summary" => [
                    "create" => 0,
                    "update" => 0,
                    "conflict" => 1
                ]
            ]);
    }

    public function testValidationWithParentColumnTopLevelElementAlreadyExistsNoHeaders() {
        $file = $this->createCSVFile([
            ['Site A', '', '']
        ]);
        $metadata = $this->getMetaData(hasHeaderRow: false);

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $file,
            'data' => $this->getData(name: "#1", parentColumn: '#2'),
            'metadata' => $metadata,
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => [],
                "summary" => [
                    "create" => 0,
                    "update" => 1,
                    "conflict" => 0
                ]
            ]);
    }

    public function testValidationWithParentColumnSubElementAlreadyExistsNoHeaders() {
        $file = $this->createCSVFile([
            ['Fund 12', 'Site B', 'Fund 12 does already exist at this location.']
        ]);
        $metadata = $this->getMetaData(hasHeaderRow: false);

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $file,
            'data' => $this->getData(name: "#1", parentColumn: '#2'),
            'metadata' => $metadata,
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => [],
                "summary" => [
                    "create" => 0,
                    "update" => 1,
                    "conflict" => 0
                ]
            ]);
    }

    public function testValidationOfAttributesNoHeaders() {
        $metadata = $this->getMetaData(hasHeaderRow: false);

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createDefaultCSVFile(hasHeaderRow: false),
            'data' => $this->getData(
                name: "#1",
                attributes: [
                8 => "#3",
                15 => "#4"
            ]),
            'metadata' => $metadata,
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => [],
                "summary" => [
                    "create" => 4,
                    "update" => 1,
                    "conflict" => 0
                ]
            ]);
    }

    public function testValidationOfAttributesInvalidColumnNameNoHeaders() {
        $metadata = $this->getMetaData(hasHeaderRow: false);

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createDefaultCSVFile(hasHeaderRow: false),
            'data' => $this->getData(
                name: "#1",
                attributes: [
                8 => "#10",
                15 => "#11"
            ]),
            'metadata' => $metadata,
        ])->assertJson([
            'errors' => ["The attribute columns do not exist: #10, #11"],
            "summary" => [
                "create" => 0,
                "update" => 0,
                "conflict" => 1
            ]
        ]);
    }

    public function testValidationOfAttributesInvalidAttributeIdNoHeaders() {
        $metadata = $this->getMetaData(hasHeaderRow: false);

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createDefaultCSVFile(hasHeaderRow: false),
            'data' => $this->getData(
                name: "#1",
                attributes: [
                -1 => "#3",
                -1 => "#4"
            ]),
            'metadata' => $metadata,
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => ['The attribute id does not exist: -1'],
                "summary" => [
                    "create" => 0,
                    "update" => 0,
                    "conflict" => 1
                ]
            ]);
    }

    public function testValidationOfAttributesInvalidAttributeIdAndInvalidColumnNameNoHeaders() {
        $metadata = $this->getMetaData(hasHeaderRow: false);

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createDefaultCSVFile(hasHeaderRow: false),
            'data' => $this->getData(
                name: "#1",
                attributes: [
                -1 => "#11",
            ]),
            'metadata' => $metadata,
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => [
                    'The attribute id does not exist: -1',
                    'The attribute columns do not exist: #11',
                ],
                'summary' => [
                    'create' => 0,
                    'update' => 0,
                    'conflict' => 2
                ]
            ]);
    }

    public function testValidationOfAttributeValueSucceedsNoHeaders() {
        $metadata = $this->getMetaData(hasHeaderRow: false);

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createCSVFile([
                ['good', 'Site A', '1;2;3;cm'],
            ]),
            'data' => $this->getData(
                name: "#1",
                parentColumn: '#2',
                entityTypeId: 6,
                attributes: [
                    9 => "#3",
                ]
            ),
            'metadata' => $metadata,
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => [],
                'summary' => [
                    'create' => 1,
                    'update' => 0,
                    'conflict' => 0
                ]
            ]);
    }

    public function testValidationOfAttributeValueFailsNoHeaders() {
        $metadata = $this->getMetaData(hasHeaderRow: false);

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createCSVFile([
                ['bad',  'Site A', '1,2,3,cm'],
            ]),
            'data' => $this->getData(
                name: "#1",
                parentColumn: '#2',
                entityTypeId: 6,
                attributes: [
                    9 => "#3",
                ]
            ),
            'metadata' => $metadata,
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => ['[1] Attribute could not be imported: {{#3}} => {{1,2,3,cm}}'],
                'summary' => [
                    'create' => 1,
                    'update' => 0,
                    'conflict' => 1,
                ]
            ]);
    }

    public function testDataImportFailsWithDuplicateColumnMapping(){
        $response = $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createDefaultCSVFile(),
            'data' => $this->getData(
                attributes: [
                    13 => "Notizen", // Notizen
                    19 => "Notizen", // Aufbewahrung
                ]
            ),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(201);
    }

    /**
     *
     * Import transaction, activity log and broadcasting
     *
     */

    /**
     * Posts rows (without header) with the columns name, parent and Notizen
     * (attribute 13) for entity type 3 to the import or the validation.
     */
    private function postNested(string $route, array $rows) {
        return $this->userRequest()->post($route, [
            'file' => $this->createCSVFile(array_merge([['name', 'parent', 'Notizen']], $rows)),
            'data' => $this->getData(
                parentColumn: 'parent',
                entityTypeId: 3,
                attributes: [13 => 'Notizen'],
            ),
            'metadata' => $this->getMetaData(),
        ]);
    }

    private function postNestedImport(array $rows) {
        return $this->postNested('/api/v1/entity/import', $rows);
    }

    private function postNestedValidation(array $rows) {
        return $this->postNested('/api/v1/entity/import/validate', $rows);
    }

    public function testDataImportCanUseParentCreatedEarlierInSameFile() {
        $this->postNestedImport([
            ['Import Root', '', 'root note'],
            ['Import Child', 'Import Root', 'child note'],
        ])->assertStatus(201);

        $rootId = Entity::getFromPath('Import Root');
        $childId = Entity::getFromPath('Import Root\\\\Import Child');
        $this->assertNotNull($rootId);
        $this->assertNotNull($childId);
        $this->assertEquals($rootId, Entity::find($childId)->root_entity_id);
    }

    public function testDataImportWritesActivityLogInOneBatch() {
        $activityBefore = Activity::max('id') ?? 0;

        $response = $this->postNestedImport([
            ['Import Root', '', 'root note'],
            ['Import Child', 'Import Root', 'child note'],
        ])->assertStatus(201);

        $entityIds = $response->json('entities');
        $activities = Activity::where('id', '>', $activityBefore)->get();

        // One entry per entity (with its values), none per attribute value
        $this->assertCount(2, $activities);
        $this->assertEquals(0, $activities->where('subject_type', (new AttributeValue)->getMorphClass())->count());
        foreach($entityIds as $id) {
            $this->assertEquals(1, $activities->where('subject_type', (new Entity)->getMorphClass())->where('subject_id', $id)->where('event', 'created')->count());
        }

        $root = $activities->firstWhere('subject_id', $entityIds[0]);
        $this->assertEquals('Import Root', $root->properties['attributes']['name']);
        $this->assertEquals(['13' => 'root note'], $root->properties['values']);

        $batchUuids = $activities->pluck('batch_uuid')->unique();
        $this->assertCount(1, $batchUuids);
        $this->assertNotNull($batchUuids->first());
        $this->assertEquals($this->user->id, $activities->first()->causer_id);
    }
    public function testImportedValuesCanBeFoundInActivityLog() {
        $this->postNestedImport([['Import Root', '', 'needle-in-the-import']])->assertStatus(201);
        $this->postNestedImport([['Import Root', '', 'second-needle']])->assertStatus(201);

        $created = $this->userRequest()->post('/api/v1/activity', ['text' => 'needle-in-the-import'])
            ->assertStatus(200)
            ->json('data');
        // In the 'created' entry and as old value of the 'updated' entry
        $this->assertEqualsCanonicalizing(['created', 'updated'], array_column($created, 'event'));

        $updated = $this->userRequest()->post('/api/v1/activity', ['text' => 'second-needle'])->json('data');
        $this->assertCount(1, $updated);
        $this->assertEquals('updated', $updated[0]['event']);

        // Search terms are bound, not part of the SQL
        $this->userRequest()->post('/api/v1/activity', ['text' => "x' OR '1'='1"])
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    public function testDataImportBroadcastsOnlyAfterCommit() {
        // RefreshDatabase runs each test inside a transaction, so this is the
        // level outside of the import's own transaction.
        $outsideLevel = DB::transactionLevel();
        $dispatchedAtLevel = [];
        $imported = [];
        Event::listen(EntitiesImported::class, function($e) use (&$imported) {
            $imported[] = $e;
        });
        foreach([EntitiesImported::class, EntityCreated::class, EntityDataUpdated::class, AttributeValueCreated::class, AttributeValueUpdated::class] as $event) {
            Event::listen($event, function($e) use (&$dispatchedAtLevel) {
                $dispatchedAtLevel[] = [get_class($e), DB::transactionLevel()];
            });
        }

        $this->postNestedImport([
            ['Import Root', '', 'root note'],
            ['Import Child', 'Import Root', 'child note'],
        ])->assertStatus(201);

        $classes = array_count_values(array_column($dispatchedAtLevel, 0));
        // One event for all new entities instead of one per entity or value.
        // New entities can't be open anywhere, so no EntityDataUpdated for them.
        $this->assertEquals(1, $classes[EntitiesImported::class] ?? 0);
        $this->assertArrayNotHasKey(EntityCreated::class, $classes);
        $this->assertArrayNotHasKey(EntityDataUpdated::class, $classes);
        $this->assertArrayNotHasKey(AttributeValueCreated::class, $classes);

        $rootId = Entity::getFromPath('Import Root');
        $this->assertEquals(2, $imported[0]->count);
        $this->assertEquals(3, $imported[0]->entity_type_id);
        $this->assertEqualsCanonicalizing([
            ['parent_id' => null, 'count' => 1],
            ['parent_id' => $rootId, 'count' => 1],
        ], $imported[0]->parents);
        foreach($dispatchedAtLevel as [$class, $level]) {
            $this->assertEquals($outsideLevel, $level, "$class was broadcast inside the import transaction.");
        }
    }

    public function testDataImportRollsBackEverythingOnFailure() {
        Event::fake([EntitiesImported::class, EntityCreated::class, EntityDataUpdated::class, AttributeValueCreated::class, AttributeValueUpdated::class]);

        $levelBefore = DB::transactionLevel();
        $entitiesBefore = Entity::count();
        $valuesBefore = AttributeValue::count();
        $activitiesBefore = Activity::count();

        $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createCSVFile([
                ['name', 'parent', 'Abmessungen'],
                ['imported', 'Site A', '1;2;3;cm'],
                ['imported 2', 'Site A', 'not a dimension'],
            ]),
            'data' => $this->getDimensionsData(),
            'metadata' => $this->getMetaData(),
        ])->assertStatus(400);

        $this->assertEquals($levelBefore, DB::transactionLevel(), 'The import transaction was not closed.');
        $this->assertEquals($entitiesBefore, Entity::count());
        $this->assertEquals($valuesBefore, AttributeValue::count());
        $this->assertEquals($activitiesBefore, Activity::count());
        $this->assertNull(Entity::getFromPath('Site A\\\\imported'));

        Event::assertNotDispatched(EntityCreated::class);
        Event::assertNotDispatched(AttributeValueCreated::class);
        Event::assertNotDispatched(AttributeValueUpdated::class);
        Event::assertNotDispatched(EntityDataUpdated::class);
        Event::assertNotDispatched(EntitiesImported::class);
    }

    public function testDataImportCreatesEntitiesLikeEntityCreate() {
        $topRankBefore = Entity::whereNull('root_entity_id')->max('rank');

        $response = $this->postNestedImport([
            ['Import Root', '', 'root note'],
            ['Import Child 1', 'Import Root', ''],
            ['Import Child 2', 'Import Root', ''],
        ])->assertStatus(201);
        [$rootId, $child1Id, $child2Id] = $response->json('entities');
        $this->assertEqualsCanonicalizing([
            ['parent_id' => null, 'count' => 1],
            ['parent_id' => $rootId, 'count' => 2],
        ], $response->json('created'));

        $root = Entity::find($rootId);
        $this->assertEquals($topRankBefore + 1, $root->rank);
        $this->assertNull($root->root_entity_id);
        $this->assertEquals(3, $root->entity_type_id);
        $this->assertEquals($this->user->id, $root->user_id);
        $this->assertEquals([], $root->metadata);
        $this->assertEquals(1, Entity::find($child1Id)->rank);
        $this->assertEquals(2, Entity::find($child2Id)->rank);
        $this->assertEquals($rootId, Entity::find($child2Id)->root_entity_id);

        // Same activity entry as Entity::create() writes
        $this->actingAs($this->user);
        $regular = Entity::create(['name' => 'Regular'], 3, $this->user)['entity'];
        $importedActivity = Activity::where('subject_type', (new Entity)->getMorphClass())->where('subject_id', $rootId)->sole();
        $regularActivity = Activity::where('subject_type', (new Entity)->getMorphClass())->where('subject_id', $regular->id)->sole();
        foreach(['log_name', 'description', 'event', 'subject_type', 'causer_type', 'causer_id'] as $column) {
            $this->assertEquals($regularActivity->{$column}, $importedActivity->{$column}, $column);
        }
        $this->assertEquals(array_keys($regularActivity->properties['attributes']), array_keys($importedActivity->properties['attributes']));
        $this->assertEquals('Import Root', $importedActivity->properties['attributes']['name']);
    }

    public function testDataImportRejectsTypeThatIsNotAllowedAsRoot() {
        // Type 4 is not a root type
        $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createCSVFile([['name'], ['Not a root']]),
            'data' => $this->getData(entityTypeId: 4),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(400)
            ->assertJson(['error' => 'The relationship between entity types is not allowed: TOP -> Feature']);
        $this->assertNull(Entity::getFromPath('Not a root'));
    }

    public function testDataImportActivityOfExistingEntityWithNewValues() {
        // 'Site A' exists without a value for attribute 13 (Notizen)
        $siteId = Entity::getFromPath('Site A');
        AttributeValue::where('entity_id', $siteId)->where('attribute_id', 13)->delete();
        $activityBefore = Activity::max('id') ?? 0;

        $this->postNestedImport([
            ['Site A', '', 'new note'],
        ])->assertStatus(201);

        $entry = Activity::where('id', '>', $activityBefore)->sole();
        $this->assertEquals((new Entity)->getMorphClass(), $entry->subject_type);
        $this->assertEquals($siteId, $entry->subject_id);
        $this->assertEquals('updated', $entry->event);
        $this->assertEquals('updated', $entry->description);
        $this->assertEquals(['13' => 'new note'], $entry->properties['values']);
        $this->assertArrayNotHasKey('old', $entry->properties->toArray());
    }
    public function testDataImportUpdatesExistingValues() {
        $this->postNestedImport([
            ['Import Root', '', 'first note'],
        ])->assertStatus(201);
        $entityId = Entity::getFromPath('Import Root');
        $value = AttributeValue::where('entity_id', $entityId)->where('attribute_id', 13)->sole();
        // Last changed by someone else, long ago
        $otherUser = User::where('id', '!=', $value->user_id)->firstOrFail();
        AttributeValue::whereKey($value->id)->toBase()->update(['user_id' => $otherUser->id, 'updated_at' => '2020-01-01 00:00:00']);
        $importer = $value->user_id;

        $dispatched = [];
        $outsideLevel = DB::transactionLevel();
        Event::listen(EntityDataUpdated::class, function(EntityDataUpdated $e) use (&$dispatched, $outsideLevel) {
            // Only after the import transaction is committed
            $this->assertEquals($outsideLevel, DB::transactionLevel());
            $dispatched[] = $e;
        });
        $this->postNestedImport([
            ['Import Root', '', 'second note'],
        ])->assertStatus(201);

        $this->assertEquals(1, AttributeValue::where('entity_id', $entityId)->where('attribute_id', 13)->count());
        $updatedValue = $value->fresh();
        $this->assertEquals('second note', $updatedValue->str_val);
        // Like a manual edit, the value now belongs to the importing user
        $this->assertEquals($importer, $updatedValue->user_id);
        $this->assertTrue($updatedValue->updated_at->isAfter('2020-01-01 00:00:00'));
        $this->assertEquals($value->created_at, $updatedValue->created_at);

        // One 'updated' entry on the entity with new and old values, none on the value
        $this->assertEquals(0, Activity::where('subject_type', $value->getMorphClass())->where('subject_id', $value->id)->count());
        $updated = Activity::where('subject_type', (new Entity)->getMorphClass())->where('subject_id', $entityId)->where('event', 'updated')->sole();
        $this->assertEquals(['13' => 'second note'], $updated->properties['values']);
        $this->assertEquals(['13' => 'first note'], $updated->properties['old']);

        $this->assertCount(1, $dispatched);
        $this->assertEquals($entityId, $dispatched[0]->entity['id']);
        $this->assertEquals('second note', $dispatched[0]->attributeValues[0]['value']);
        $this->assertEquals(13, $dispatched[0]->attributeValues[0]['attributeValue']['attribute_id']);
        $this->assertEquals($importer, $dispatched[0]->attributeValues[0]['attributeValue']['user_id']);
    }

    public function testDataImportUpdatesExistingGeographyValue() {
        $import = fn(string $wkt) => $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createCSVFile([['name', 'geo'], ['Geo Root', $wkt]]),
            'data' => $this->getData(entityTypeId: 7, attributes: [16 => 'geo']),
            'metadata' => $this->getMetaData(),
        ]);
        $import('POINT(1 2)')->assertStatus(201);
        $entityId = Entity::getFromPath('Geo Root');
        $value = AttributeValue::where('entity_id', $entityId)->where('attribute_id', 16)->sole();
        $this->assertEquals('SRID=4326;POINT(1 2)', Geodata::toWKT($value->geography_val));

        // The cast column goes through the model's cast before the upsert
        $import('POINT(3 4)')->assertStatus(201);
        $this->assertEquals(1, AttributeValue::where('entity_id', $entityId)->where('attribute_id', 16)->count());
        $this->assertEquals('SRID=4326;POINT(3 4)', Geodata::toWKT($value->fresh()->geography_val));
    }

    public function testDataImportOfUnchangedValueLogsAndBroadcastsNothing() {
        $this->postNestedImport([['Import Root', '', 'same note']])->assertStatus(201);
        $entityId = Entity::getFromPath('Import Root');
        $activityBefore = Activity::max('id');

        Event::fake([EntityDataUpdated::class, AttributeValueUpdated::class]);
        $this->postNestedImport([['Import Root', '', 'same note']])
            ->assertStatus(201)
            ->assertJson(['entities' => [$entityId], 'created' => []]);

        $this->assertEquals(0, Activity::where('id', '>', $activityBefore)->count());
        Event::assertNotDispatched(EntityDataUpdated::class);
        Event::assertNotDispatched(AttributeValueUpdated::class);
    }

    public function testDataImportBroadcastsProgress() {
        Event::fake([EntityImportProgress::class]);
        $progressId = 'test-progress-1234';
        $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createCSVFile([
                ['name', 'parent', 'Notizen'],
                ['Import Root', '', 'root note'],
                ['Import Child', 'Import Root', 'child note'],
            ]),
            'data' => $this->getData(parentColumn: 'parent', entityTypeId: 3, attributes: [13 => 'Notizen']),
            'metadata' => $this->getMetaData(),
            'progress_id' => $progressId,
        ])->assertStatus(201);

        $events = Event::dispatched(EntityImportProgress::class)->map(fn ($e) => $e[0]);
        $this->assertEquals('importing', $events->first()->phase);
        $last = $events->last();
        $this->assertEquals($progressId, $last->progress_id);
        $this->assertEquals('done', $last->phase);
        $this->assertEquals(2, $last->rows);
        $this->assertEquals(100, $last->percent);
        $this->assertNull($last->error);
        // Only the importing user gets it
        $this->assertEquals(['private-App.User.' . $this->user->id], array_map(fn ($c) => $c->name, $last->broadcastOn()));
    }

    public function testDataImportBroadcastsFailedProgress() {
        Event::fake([EntityImportProgress::class]);
        $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createCSVFile([
                ['name', 'parent', 'Abmessungen'],
                ['imported', 'Site A', 'not a dimension'],
            ]),
            'data' => $this->getDimensionsData(),
            'metadata' => $this->getMetaData(),
            'progress_id' => 'test-progress-failed',
        ])->assertStatus(400);

        $this->assertEquals('failed', Event::dispatched(EntityImportProgress::class)->last()[0]->phase);
    }

    public function testDataImportWithoutProgressIdBroadcastsNoProgress() {
        Event::fake([EntityImportProgress::class]);
        $this->postNestedImport([['Import Root', '', 'note']])->assertStatus(201);
        Event::assertNotDispatched(EntityImportProgress::class);
    }

    /**
     *
     * Entities with the same name at different levels
     *
     */

    private function importTopLevel(array $rows, bool $withParentColumn) {
        $header = $withParentColumn ? ['name', 'parent', 'Notizen'] : ['name', 'Notizen'];
        return $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createCSVFile(array_merge([$header], $rows)),
            'data' => $this->getData(
                parentColumn: $withParentColumn ? 'parent' : null,
                entityTypeId: 3,
                attributes: [13 => 'Notizen'],
            ),
            'metadata' => $this->getMetaData(),
        ]);
    }

    public function testDataImportWithoutParentColumnDoesNotUpdateNestedEntityWithSameName() {
        // 'Befund 1' only exists below 'Site A'
        $nestedId = Entity::getFromPath('Site A\\\\Befund 1');
        $this->assertNotNull($nestedId);

        $this->importTopLevel([['Befund 1', 'top-level note']], false)->assertStatus(201);

        $topLevel = Entity::whereNull('root_entity_id')->where('name', 'Befund 1')->sole();
        $this->assertNotEquals($nestedId, $topLevel->id);
        $this->assertEquals('top-level note', AttributeValue::where('entity_id', $topLevel->id)->where('attribute_id', 13)->sole()->str_val);
        $this->assertEquals(0, AttributeValue::where('entity_id', $nestedId)->where('attribute_id', 13)->count());
        $this->assertEquals(1, Entity::find($nestedId)->root_entity_id);
    }

    public function testDataImportWithEmptyParentDoesNotUpdateNestedEntityWithSameName() {
        $nestedId = Entity::getFromPath('Site A\\\\Befund 1');

        $this->importTopLevel([['Befund 1', '', 'top-level note']], true)->assertStatus(201);

        $this->assertEquals(1, Entity::whereNull('root_entity_id')->where('name', 'Befund 1')->count());
        $this->assertEquals(0, AttributeValue::where('entity_id', $nestedId)->where('attribute_id', 13)->count());
    }

    public function testDataImportWithoutParentUpdatesTopLevelEntityWithSameName() {
        $siteId = Entity::getFromPath('Site A');
        $entitiesBefore = Entity::count();

        $this->importTopLevel([['Site A', 'site note']], false)->assertStatus(201);

        $this->assertEquals($entitiesBefore, Entity::count());
        $this->assertEquals('site note', AttributeValue::where('entity_id', $siteId)->where('attribute_id', 13)->sole()->str_val);
    }

    public function testDataImportWithPartialPathDoesNotMatchNestedEntity() {
        // 'Befund 1\\Inv. 1234' is the end of 'Site A\\Befund 1\\Inv. 1234', but not a full path
        $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createCSVFile([
                ['name', 'parent', 'Notizen'],
                ['Inv. 1234', 'Befund 1', 'note'],
            ]),
            'data' => $this->getData(parentColumn: 'parent', entityTypeId: 5, attributes: [13 => 'Notizen']),
            'metadata' => $this->getMetaData(),
        ])->assertStatus(400);

        $this->assertEquals(0, AttributeValue::where('entity_id', Entity::getFromPath('Site A\\\\Befund 1\\\\Inv. 1234'))->where('attribute_id', 13)->count());
    }

    public function testValidationWithoutParentCountsNestedEntityWithSameNameAsCreate() {
        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createCSVFile([['name', 'Notizen'], ['Befund 1', 'note'], ['Site A', 'note']]),
            'data' => $this->getData(entityTypeId: 3, attributes: [13 => 'Notizen']),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => [],
                'summary' => ['create' => 1, 'update' => 1, 'conflict' => 0],
            ]);
    }

    /**
     *
     * Import variants and edge cases
     *
     */

    private function importFindsBelowSiteA(array $rows, array $attributes = [12 => 'Gewicht', 18 => 'Lagerstätte']) {
        // Type 6 is allowed below type 3 ('Site A')
        return $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createCSVFile($rows),
            'data' => $this->getData(parentColumn: 'parent', entityTypeId: 6, attributes: $attributes),
            'metadata' => $this->getMetaData(),
        ]);
    }

    public function testDataImportWithoutHeaderRow() {
        $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createCSVFile([
                ['Import Root', '', 'root note'],
                ['Import Child', 'Import Root', 'child note'],
            ]),
            'data' => $this->getData(name: '#1', parentColumn: '#2', entityTypeId: 3, attributes: [13 => '#3']),
            'metadata' => $this->getMetaData(hasHeaderRow: false),
        ])->assertStatus(201);

        $childId = Entity::getFromPath('Import Root\\\\Import Child');
        $this->assertNotNull($childId);
        $this->assertEquals('child note', AttributeValue::where('entity_id', $childId)->where('attribute_id', 13)->sole()->str_val);
    }

    public function testDataImportWithSemicolonDelimiter() {
        $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createCSVFile([
                ['name', 'parent', 'Notizen'],
                ['Import Root', '', 'a, b, c'],
            ], ';'),
            'data' => $this->getData(parentColumn: 'parent', entityTypeId: 3, attributes: [13 => 'Notizen']),
            'metadata' => $this->getMetaData(delimiter: ';'),
        ])->assertStatus(201);

        $this->assertEquals('a, b, c', AttributeValue::where('entity_id', Entity::getFromPath('Import Root'))->where('attribute_id', 13)->sole()->str_val);
    }

    public function testDataImportConvertsValuesWithAttributeClasses() {
        $this->importFindsBelowSiteA([
            ['name', 'parent', 'Gewicht', 'Lagerstätte'],
            ['Find 1', 'Site A', '12.5', 'Site A\\\\Befund 1'],
        ])->assertStatus(201);

        $findId = Entity::getFromPath('Site A\\\\Find 1');
        $this->assertEquals(12.5, AttributeValue::where('entity_id', $findId)->where('attribute_id', 12)->sole()->dbl_val);
        $this->assertEquals(Entity::getFromPath('Site A\\\\Befund 1'), AttributeValue::where('entity_id', $findId)->where('attribute_id', 18)->sole()->entity_val);
    }

    public function testDataImportInvalidValueReportsRowAndColumn() {
        $response = $this->importFindsBelowSiteA([
            ['name', 'parent', 'Gewicht', 'Lagerstätte'],
            ['Find 1', 'Site A', '1.5', ''],
            ['Find 2', 'Site A', 'heavy', ''],
        ])->assertStatus(400);

        $response->assertJson([
            'data' => [
                'count' => 2,
                'entry' => 'Find 2',
                'on_index' => 3,
                'on_value' => 'heavy',
                'on_name' => 'Gewicht',
            ],
        ]);
        $this->assertNull(Entity::getFromPath('Site A\\\\Find 1'));
    }

    public function testDataImportEmptyCellKeepsExistingValue() {
        $this->postNestedImport([['Import Root', '', 'first note']])->assertStatus(201);
        $this->postNestedImport([['Import Root', '', '']])->assertStatus(201);

        $this->assertEquals('first note', AttributeValue::where('entity_id', Entity::getFromPath('Import Root'))->where('attribute_id', 13)->sole()->str_val);
    }

    public function testDataImportSameEntityTwiceInFileKeepsLastValue() {
        $this->postNestedImport([
            ['Import Root', '', 'first note'],
            ['Import Root', '', 'second note'],
        ])->assertStatus(201);

        $rootId = Entity::whereNull('root_entity_id')->where('name', 'Import Root')->sole()->id;
        $this->assertEquals('second note', AttributeValue::where('entity_id', $rootId)->where('attribute_id', 13)->sole()->str_val);
    }

    public function testDataImportFailsForUnknownParent() {
        $rows = [
            ['Import Root', '', 'note'],
            ['Import Child', 'Does not exist', 'note'],
        ];
        $this->postNestedValidation($rows)
            ->assertStatus(200)
            ->assertJson([
                'errors' => ['[3] The parent entity does not exist: Does not exist'],
                'summary' => ['create' => 1, 'update' => 0, 'conflict' => 1],
            ]);
        $this->postNestedImport($rows)
            ->assertStatus(400)
            ->assertJson([
                'error' => 'The parent entity does not exist: Does not exist',
                'data' => ['count' => 2, 'entry' => 'Import Child', 'on' => 'parent', 'on_index' => 2, 'on_value' => 'Does not exist'],
            ]);
        $this->assertNull(Entity::getFromPath('Import Root'));
    }

    public function testDataImportFailsForAmbiguousParent() {
        $this->actingAs($this->user);
        Entity::create(['name' => 'Twin'], 3, $this->user, 1);
        Entity::create(['name' => 'Twin'], 3, $this->user, 1);

        $this->postNestedImport([
            ['Import Child', 'Site A\\\\Twin', 'note'],
        ])
            ->assertStatus(400)
            ->assertJson(['error' => 'The path matches more than one entity: Site A\\\\Twin']);
        $this->assertEquals(0, Entity::where('name', 'Import Child')->count());
    }

    public function testDataImportAcrossSeveralChunks() {
        // More rows and values than fit into one chunk of the entity and value writers
        $rows = [['name', 'parent', 'Notizen', 'Aufbewahrung']];
        for($i = 1; $i <= 1100; $i++) {
            $rows[] = ["Chunk $i", 'Site B', "note $i", "place $i"];
        }

        $response = $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createCSVFile($rows),
            'data' => $this->getData(parentColumn: 'parent', entityTypeId: 3, attributes: [13 => 'Notizen', 19 => 'Aufbewahrung']),
            'metadata' => $this->getMetaData(),
        ])->assertStatus(201);

        $siteB = Entity::getFromPath('Site B');
        $ids = $response->json('entities');
        $this->assertCount(1100, $ids);
        $this->assertEquals([['parent_id' => $siteB, 'count' => 1100]], $response->json('created'));
        $this->assertEquals(2200, AttributeValue::whereIn('entity_id', $ids)->count());
        $this->assertEquals('note 1100', AttributeValue::where('entity_id', Entity::getFromPath('Site B\\\\Chunk 1100'))->where('attribute_id', 13)->sole()->str_val);

        // Ranks continue after the existing child of 'Site B', without gaps
        $ranks = Entity::whereIn('id', $ids)->orderBy('rank')->pluck('rank')->all();
        $this->assertEquals(range(2, 1101), $ranks);
        $this->assertEquals(1100, Activity::where('subject_type', (new Entity)->getMorphClass())->whereIn('subject_id', $ids)->count());
    }

    /**
     *
     * Validation and import agree
     *
     */

    public function testValidationAcceptsParentCreatedEarlierInSameFile() {
        $this->postNestedValidation([
            ['Import Root', '', 'root note'],
            ['Import Child', 'Import Root', 'child note'],
            ['Import Grandchild', 'Import Root\\\\Import Child', 'grandchild note'],
        ])
            ->assertStatus(200)
            ->assertExactJson([
                'errors' => [],
                'summary' => ['create' => 3, 'update' => 0, 'conflict' => 0],
            ]);
    }

    public function testValidationRejectsParentCreatedLaterInFile() {
        // The import handles the rows in order, so the parent has to come first
        $rows = [
            ['Import Child', 'Import Root', 'child note'],
            ['Import Root', '', 'root note'],
        ];
        $this->postNestedValidation($rows)
            ->assertStatus(200)
            ->assertJson([
                'errors' => ['[2] The parent entity does not exist: Import Root'],
                'summary' => ['create' => 1, 'update' => 0, 'conflict' => 1],
            ]);
        $this->postNestedImport($rows)
            ->assertStatus(400)
            ->assertJson(['error' => 'The parent entity does not exist: Import Root']);
        $this->assertNull(Entity::getFromPath('Import Root'));
    }

    public function testValidationCountsSameEntityTwiceInFileAsCreateAndUpdate() {
        $this->postNestedValidation([
            ['Import Root', '', 'first note'],
            ['Import Root', '', 'second note'],
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => [],
                'summary' => ['create' => 1, 'update' => 1, 'conflict' => 0],
            ]);
    }

    public function testValidationAndImportRejectAmbiguousEntity() {
        $this->actingAs($this->user);
        Entity::create(['name' => 'Twin'], 3, $this->user, 1);
        Entity::create(['name' => 'Twin'], 3, $this->user, 1);
        $rows = [['Twin', 'Site A', 'note']];

        $this->postNestedValidation($rows)
            ->assertStatus(200)
            ->assertJson([
                'errors' => ['[2] The path matches more than one entity: Site A\\\\Twin'],
                'summary' => ['create' => 0, 'update' => 0, 'conflict' => 1],
            ]);
        $this->postNestedImport($rows)
            ->assertStatus(400)
            ->assertJson(['error' => 'The path matches more than one entity: Site A\\\\Twin']);
    }

    public function testValidationAcceptsEmptyAttributeCellLikeImport() {
        // Empty cells are skipped by the import, even for types that would reject ''
        $rows = [
            ['name', 'parent', 'Gewicht', 'Lagerstätte'],
            ['Find 1', 'Site A', '', ''],
        ];
        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createCSVFile($rows),
            'data' => $this->getData(parentColumn: 'parent', entityTypeId: 6, attributes: [12 => 'Gewicht', 18 => 'Lagerstätte']),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => [],
                'summary' => ['create' => 1, 'update' => 0, 'conflict' => 0],
            ]);
        $this->importFindsBelowSiteA($rows)->assertStatus(201);
    }

    public function testDataImportFailsWithoutNameColumn() {
        $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createCSVFile([['other', 'Notizen'], ['Import Root', 'note']]),
            'data' => $this->getData(attributes: [13 => 'Notizen']),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(400)
            ->assertJson(['error' => 'The column for the name does not exist: name']);
        $this->assertNull(Entity::getFromPath('Import Root'));
    }

    public function testDataImportFailsWithEmptyName() {
        $this->postNestedImport([
            ['Import Root', '', 'note'],
            ['', '', 'note'],
        ])
            ->assertStatus(400)
            ->assertJson([
                'error' => 'Name is missing',
                'data' => ['count' => 2, 'on' => 'name', 'on_index' => 1],
            ]);
        $this->assertNull(Entity::getFromPath('Import Root'));
    }

    public function testDataImportFailsWithMismatchingColumns() {
        $rows = [
            ['Import Root', '', 'note'],
            ['Import Child', 'Import Root'],
        ];
        $message = 'Column count of current row \'Import Child,Import Root\' (2 columns) does not match column count in header row \'name,parent,Notizen\' (3 columns).';
        $this->postNestedValidation($rows)
            ->assertStatus(200)
            ->assertJson(['errors' => [$message]]);
        $this->postNestedImport($rows)
            ->assertStatus(400)
            ->assertJson(['error' => $message, 'data' => ['count' => 2]]);
        $this->assertNull(Entity::getFromPath('Import Root'));
    }

    public function testDataImportWithByteOrderMarkAndWindowsLineEndings() {
        // Excel's "CSV UTF-8": BOM before the header and \r\n line endings
        $csv = "\xEF\xBB\xBFname,parent,Notizen\r\nImport Root,,note\r\nImport Child,Import Root,child note\r\n";

        $this->userRequest()->post('/api/v1/entity/import', [
            'file' => UploadedFile::fake()->createWithContent('excel.csv', $csv),
            'data' => $this->getData(parentColumn: 'parent', entityTypeId: 3, attributes: [13 => 'Notizen']),
            'metadata' => $this->getMetaData(),
        ])->assertStatus(201);

        $childId = Entity::getFromPath('Import Root\\\\Import Child');
        $this->assertNotNull($childId);
        $this->assertEquals('child note', AttributeValue::where('entity_id', $childId)->where('attribute_id', 13)->sole()->str_val);
    }

    public function testDataImportConvertsEncoding() {
        $csv = mb_convert_encoding("name,parent,Notizen\nFläche,,Größe\n", 'ISO-8859-1', 'UTF-8');

        $this->userRequest()->post('/api/v1/entity/import', [
            'file' => UploadedFile::fake()->createWithContent('latin1.csv', $csv),
            'data' => $this->getData(parentColumn: 'parent', entityTypeId: 3, attributes: [13 => 'Notizen']),
            'metadata' => json_encode(['delimiter' => ',', 'has_header_row' => true, 'encoding' => 'ISO-8859-1']),
        ])->assertStatus(201);

        $this->assertEquals('Größe', AttributeValue::where('entity_id', Entity::getFromPath('Fläche'))->where('attribute_id', 13)->sole()->str_val);
    }

    public function testDataImportKeepsQuotesInValues() {
        $this->postNestedImport([['Import Root', '', 'a "quoted" word, and a comma']])->assertStatus(201);

        $this->assertEquals('a "quoted" word, and a comma', AttributeValue::where('entity_id', Entity::getFromPath('Import Root'))->where('attribute_id', 13)->sole()->str_val);
    }

    public function testDuplicateColumnNamesAreRejected() {
        $rows = [['name', 'Notizen', 'Notizen'], ['Import Root', 'first', 'second']];
        $request = fn () => [
            'file' => $this->createCSVFile($rows),
            'data' => $this->getData(attributes: [13 => 'Notizen']),
            'metadata' => $this->getMetaData(),
        ];

        $this->userRequest()->post('/api/v1/entity/import/validate', $request())
            ->assertStatus(200)
            ->assertJson(['errors' => ['Column names must be unique, found more than once: Notizen']]);
        $this->userRequest()->post('/api/v1/entity/import', $request())
            ->assertStatus(400)
            ->assertJson(['error' => 'Column names must be unique, found more than once: Notizen']);
        $this->assertNull(Entity::getFromPath('Import Root'));
    }

    public static function invalidRequestData() {
        return [
            'entity type missing' => [['name_column' => 'name', 'attributes' => []], 'Required column is missing: entity_type_id'],
            'entity type not a number' => [['name_column' => 'name', 'entity_type_id' => 'abc', 'attributes' => []], 'Required column is missing: entity_type_id'],
            'name column not a string' => [['name_column' => ['name'], 'entity_type_id' => 3, 'attributes' => []], 'Required column is missing: name_column'],
            'attributes not a list' => [['name_column' => 'name', 'entity_type_id' => 3, 'attributes' => 'Notizen'], 'Invalid data: [attributes] => "Notizen"'],
            'attribute column not a string' => [['name_column' => 'name', 'entity_type_id' => 3, 'attributes' => [13 => ['x']]], 'Invalid data: [attributes] => {"13":["x"]}'],
        ];
    }

    #[DataProvider('invalidRequestData')]
    public function testInvalidRequestDataIsAnErrorNotACrash(array $data, string $message) {
        $request = fn () => [
            'file' => $this->createCSVFile([['name'], ['Import Root']]),
            'data' => json_encode($data),
            'metadata' => $this->getMetaData(),
        ];

        $this->userRequest()->post('/api/v1/entity/import/validate', $request())
            ->assertStatus(200)
            ->assertJson(['errors' => [$message]]);
        $this->userRequest()->post('/api/v1/entity/import', $request())
            ->assertStatus(400)
            ->assertJson(['error' => $message]);
    }

    public function testSmallImportDoesNotReserveManyIds() {
        $before = DB::selectOne("SELECT last_value FROM entities_id_seq")->last_value;
        $this->postNestedImport([['Import Root', '', 'note']])->assertStatus(201);
        $after = DB::selectOne("SELECT last_value FROM entities_id_seq")->last_value;

        $this->assertLessThanOrEqual(10, $after - $before);
    }

    public function testMultilineValuesInValidationAndImport() {
        // Quoted value with a vertical tab (FileMaker line break), “curly” and
        // doubled quotes and a real line break
        $text = "very long text\vwith VT and “quotes” and \"\"doubled\"\": the next is a real line break:\n";
        $csv = "name,Notizen,parent\nSAMPLE_ID,\"$text\",Site A\nSAMPLE_2,plain,Site A\n";
        $file = UploadedFile::fake()->createWithContent('multiline.csv', $csv);
        $request = [
            'data' => $this->getData(parentColumn: 'parent', entityTypeId: 6, attributes: [13 => 'Notizen']),
            'metadata' => $this->getMetaData(),
        ];

        $this->userRequest()->post('/api/v1/entity/import/validate', ['file' => $file] + $request)
            ->assertStatus(200)
            ->assertExactJson([
                'errors' => [],
                'summary' => ['create' => 2, 'update' => 0, 'conflict' => 0],
            ]);

        $file = UploadedFile::fake()->createWithContent('multiline.csv', $csv);
        $this->userRequest()->post('/api/v1/entity/import', ['file' => $file] + $request)
            ->assertStatus(201);

        $this->assertEquals(
            "very long text\nwith VT and “quotes” and \"doubled\": the next is a real line break:",
            AttributeValue::where('entity_id', Entity::getFromPath('Site A\\\\SAMPLE_ID'))->where('attribute_id', 13)->sole()->str_val
        );
        $this->assertNotNull(Entity::getFromPath('Site A\\\\SAMPLE_2'));
    }

    /**
     *
     * Entity attribute values
     *
     */

    private function createTwinsBelowSites(): void {
        $this->actingAs($this->user);
        // 'Twin' below 'Site A' and below 'Site B': the name alone is ambiguous
        Entity::create(['name' => 'Twin'], 3, $this->user, 1);
        Entity::create(['name' => 'Twin'], 3, $this->user, 7);
    }

    public function testDataImportEntityAttributeAcceptsUniqueName() {
        $this->importFindsBelowSiteA([
            ['name', 'parent', 'Gewicht', 'Lagerstätte'],
            ['Find 1', 'Site A', '', 'Befund 1'],
        ])->assertStatus(201);

        $this->assertEquals(
            Entity::getFromPath('Site A\\\\Befund 1'),
            AttributeValue::where('entity_id', Entity::getFromPath('Site A\\\\Find 1'))->where('attribute_id', 18)->sole()->entity_val
        );
    }

    public function testDataImportEntityAttributeRejectsAmbiguousName() {
        $this->createTwinsBelowSites();

        $rows = [
            ['name', 'parent', 'Gewicht', 'Lagerstätte'],
            ['Find 1', 'Site A', '', 'Twin'],
        ];
        $this->importFindsBelowSiteA($rows)
            ->assertStatus(400)
            ->assertJson([
                'error' => 'Entity is ambiguous, use the full path: Twin',
                'data' => ['on_name' => 'Lagerstätte', 'on_value' => 'Twin'],
            ]);
        $this->assertNull(Entity::getFromPath('Site A\\\\Find 1'));

        $this->userRequest()->post('/api/v1/entity/import/validate', [
            'file' => $this->createCSVFile($rows),
            'data' => $this->getData(parentColumn: 'parent', entityTypeId: 6, attributes: [12 => 'Gewicht', 18 => 'Lagerstätte']),
            'metadata' => $this->getMetaData(),
        ])
            ->assertStatus(200)
            ->assertJson([
                'errors' => ['[2] Attribute could not be imported: {{Lagerstätte}} => {{Twin}}'],
                'summary' => ['conflict' => 1],
            ]);
    }

    public function testDataImportEntityAttributeAcceptsPathForAmbiguousName() {
        $this->createTwinsBelowSites();

        $this->importFindsBelowSiteA([
            ['name', 'parent', 'Gewicht', 'Lagerstätte'],
            ['Find 1', 'Site A', '', 'Site B\\\\Twin'],
        ])->assertStatus(201);

        $this->assertEquals(
            Entity::getFromPath('Site B\\\\Twin'),
            AttributeValue::where('entity_id', Entity::getFromPath('Site A\\\\Find 1'))->where('attribute_id', 18)->sole()->entity_val
        );
    }

    /**
     *
     * Permissions
     *
     */

    #[DataProvider('permissions')]
    #[TestDox('[[PROVIDER]] Routes Without Permissions')]
    public function testWithoutPermission($permission) {
        (new ResponseTester($this))->testMissingPermission($permission);
    }

    public static function permissions() {
        $message = 'You do not have the permission to import entity data';
        return [
            "POST   /api/v1/entity/import" => Permission::for("post", "/api/v1/entity/import", $message),
            "POST   /api/v1/entity/import/validate" => Permission::for("post", "/api/v1/entity/import/validate", $message),
        ];
    }
}
