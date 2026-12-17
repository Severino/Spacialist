<?php
namespace Tests\Unit\Attributes;

use App\AttributeTypes\AttributeBase;
use App\AttributeTypes\EntityAttribute;
use App\AttributeValue;
use App\Entity;
use App\User;
use App\Exceptions\InvalidDataException;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

// !!!! Currently this test is only testing the fromImport function!!!
class EntityAttributeTest extends TestCase {
    #[DataProvider('truthyProvider')]
    public function testFromImportTruthy($input) {
        $this->expectNotToPerformAssertions(EntityAttribute::class);
        EntityAttribute::fromImport($input);
    }

    #[DataProvider('truthyProvider')]
    public function testFromImportReturnValues($input, $expected) {
        $this->assertEquals($expected, EntityAttribute::fromImport($input));
    }

    #[DataProvider('falsyProvider')]
    public function testFromImportFalsy($input) {
        $this->expectException(InvalidDataException::class);
        EntityAttribute::fromImport($input);
    }

    /**
     * Creates 'Twin' below 'Site A' (id 1) and below 'Site B' (id 7), so the
     * name alone matches two entities.
     *
     * @return array{int, int} The ids below 'Site A' and 'Site B'
     */
    private function createTwins(): array {
        $user = User::find(1);
        $this->actingAs($user);
        return [
            Entity::create(['name' => 'Twin'], 3, $user, 1)['entity']->id,
            Entity::create(['name' => 'Twin'], 3, $user, 7)['entity']->id,
        ];
    }

    public function testFromImportAcceptsPathOfNestedEntity() {
        [$twinA, $twinB] = $this->createTwins();

        $this->assertEquals($twinA, EntityAttribute::fromImport('Site A\\\\Twin'));
        $this->assertEquals($twinB, EntityAttribute::fromImport(' Site B\\\\Twin '));
        $this->assertEquals(3, EntityAttribute::fromImport('Site A\\\\Befund 1\\\\Inv. 1234'));
    }

    public function testFromImportRejectsAmbiguousName() {
        $this->createTwins();

        $this->expectException(InvalidDataException::class);
        $this->expectExceptionMessage('Entity is ambiguous, use the full path: Twin');
        EntityAttribute::fromImport('Twin');
    }

    public function testFromImportRejectsUnknownPath() {
        $this->expectException(InvalidDataException::class);
        // 'Inv. 1234' exists, but not below 'Site B'
        EntityAttribute::fromImport('Site B\\\\Inv. 1234');
    }

    /**
     * Test export of attribute (attribute value id = 35)
     *
     * @return void
     */
    public function testParseExport() {
        $testValue = AttributeValue::find(35);
        $parseResult = AttributeBase::serializeExportData($testValue);

        $this->assertEquals('Aufschluss', $parseResult);
    }

    public static function truthyProvider() {
        return [
            "no value" => ["", null],
            "value" => ["Inv. 1234", 3],
            "value with whitespace" => [" Inv. 1234 ", 3],

        ];
    }

    public static function falsyProvider() {
        return [
            "fail when input is not a string (int)" => [1],
            "fail when input is not a string (bool)" => [true],
            "fail when input is not a valid concept/label in the vocabulary" => ["Fund"],
            "fail when case is not correct" => ["inv. 1234"],
        ];
    }
}