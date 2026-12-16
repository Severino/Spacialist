<?php

namespace Tests\Feature;

use App\AttributeValue;
use App\Entity;
use App\Events\AttributeValueCreated;
use App\Events\AttributeValueUpdated;
use App\Events\EntityDataUpdated;
use App\Events\EntitiesImported;
use App\Events\EntityCreated;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Spatie\Activitylog\Models\Activity;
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
                $escapeAllRows = array_map(fn ($cell) => "\"$cell\"", $row);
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
        ]);

        if($response->status() !== 201) {
            $response->assertJson([
                'error' => 'any'
            ]);
        }
        $response->assertStatus(201);

        $entityId = null;
        try {
            $entityId = Entity::getFromPath('Site A\\\\imported');
        } catch(\Exception $e) {
            $this->fail('Entity not found');
        }

        $this->assertNotNull($entityId);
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

    private function postNestedImport(array $rows) {
        return $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createCSVFile(array_merge([['name', 'parent', 'Notizen']], $rows)),
            'data' => $this->getData(
                parentColumn: 'parent',
                entityTypeId: 3,
                attributes: [13 => 'Notizen'],
            ),
            'metadata' => $this->getMetaData(),
        ]);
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
        $valueIds = AttributeValue::whereIn('entity_id', $entityIds)->pluck('id')->all();
        $activities = Activity::where('id', '>', $activityBefore)->get();

        // One "created" entry per entity and per attribute value, as LogsActivity writes them
        foreach($entityIds as $id) {
            $this->assertEquals(1, $activities->where('subject_type', (new Entity)->getMorphClass())->where('subject_id', $id)->where('event', 'created')->count());
        }
        foreach($valueIds as $id) {
            $this->assertEquals(1, $activities->where('subject_type', (new AttributeValue)->getMorphClass())->where('subject_id', $id)->where('event', 'created')->count());
        }

        $batchUuids = $activities->pluck('batch_uuid')->unique();
        $this->assertCount(1, $batchUuids);
        $this->assertNotNull($batchUuids->first());
        $this->assertEquals($this->user->id, $activities->first()->causer_id);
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
            ->assertJson(['error' => 'This type is not an allowed root-type.']);
        $this->assertNull(Entity::getFromPath('Not a root'));
    }

    public function testDataImportActivityMatchesRegularSave() {
        $response = $this->postNestedImport([
            ['Import Root', '', 'root note'],
        ])->assertStatus(201);
        $entityId = $response->json('entities')[0];
        $imported = AttributeValue::where('entity_id', $entityId)->where('attribute_id', 13)->firstOrFail();
        $importedActivity = Activity::where('subject_type', $imported->getMorphClass())->where('subject_id', $imported->id)->sole();

        // The same value saved the regular way, so LogsActivity writes the entry
        $this->actingAs($this->user);
        $regular = new AttributeValue([
            'entity_id' => Entity::getFromPath('Site A'),
            'attribute_id' => 13,
            'str_val' => 'root note',
        ]);
        $regular->user_id = $this->user->id;
        $regular->save();
        $regularActivity = Activity::where('subject_type', $regular->getMorphClass())->where('subject_id', $regular->id)->sole();

        foreach(['log_name', 'description', 'event', 'subject_type', 'causer_type', 'causer_id'] as $column) {
            $this->assertEquals($regularActivity->{$column}, $importedActivity->{$column}, $column);
        }
        $expected = $regularActivity->properties->toArray();
        $actual = $importedActivity->properties->toArray();
        $this->assertEquals(array_keys($expected['attributes']), array_keys($actual['attributes']));
        $expected['attributes'] = array_merge($expected['attributes'], ['id' => $imported->id, 'entity_id' => $entityId]);
        $this->assertEquals($expected, $actual);
    }

    public function testDataImportUpdatesExistingValues() {
        $this->postNestedImport([
            ['Import Root', '', 'first note'],
        ])->assertStatus(201);
        $entityId = Entity::getFromPath('Import Root');
        $value = AttributeValue::where('entity_id', $entityId)->where('attribute_id', 13)->sole();

        $dispatched = [];
        Event::listen(EntityDataUpdated::class, function(EntityDataUpdated $e) use (&$dispatched) {
            $dispatched[] = $e;
        });
        $this->postNestedImport([
            ['Import Root', '', 'second note'],
        ])->assertStatus(201);

        $this->assertEquals(1, AttributeValue::where('entity_id', $entityId)->where('attribute_id', 13)->count());
        $this->assertEquals('second note', $value->fresh()->str_val);

        $updated = Activity::where('subject_type', $value->getMorphClass())->where('subject_id', $value->id)->where('event', 'updated')->sole();
        $this->assertEquals('first note', $updated->properties['old']['str_val']);
        $this->assertEquals('second note', $updated->properties['attributes']['str_val']);

        $this->assertCount(1, $dispatched);
        $this->assertEquals($entityId, $dispatched[0]->entity->id);
        $this->assertEquals('second note', $dispatched[0]->attributeValues[0]['value']);
        $this->assertEquals(13, $dispatched[0]->attributeValues[0]['attributeValue']['attribute_id']);
    }

    public function testDataImportReportsProgress() {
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

        $this->userRequest()->get("/api/v1/entity/import/progress/$progressId")
            ->assertStatus(200)
            ->assertJson([
                'phase' => 'done',
                'rows' => 2,
                'percent' => 100,
                'error' => null,
            ]);
    }

    public function testDataImportReportsFailedProgress() {
        $progressId = 'test-progress-failed';
        $this->userRequest()->post('/api/v1/entity/import', [
            'file' => $this->createCSVFile([
                ['name', 'parent', 'Abmessungen'],
                ['imported', 'Site A', 'not a dimension'],
            ]),
            'data' => $this->getDimensionsData(),
            'metadata' => $this->getMetaData(),
            'progress_id' => $progressId,
        ])->assertStatus(400);

        $this->userRequest()->get("/api/v1/entity/import/progress/$progressId")
            ->assertStatus(200)
            ->assertJson(['phase' => 'failed']);
    }

    public function testImportProgressUnknownOrInvalidId() {
        $this->userRequest()->get('/api/v1/entity/import/progress/does-not-exist-1')
            ->assertStatus(404);
        $this->userRequest()->get('/api/v1/entity/import/progress/bad!')
            ->assertStatus(400);
    }
}
