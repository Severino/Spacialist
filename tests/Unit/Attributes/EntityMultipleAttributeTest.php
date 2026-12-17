<?php
namespace Tests\Unit\Attributes;

use App\AttributeTypes\AttributeBase;
use App\AttributeTypes\EntityMultipleAttribute;
use App\AttributeValue;
use App\Entity;
use App\User;
use App\Exceptions\InvalidDataException;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

// !!!! Currently this test is only testing the fromImport function!!!
class EntityMultipleAttributeTest extends TestCase {
    #[DataProvider('truthyProvider')]
    public function testFromImportTruthy($input) {
        $this->expectNotToPerformAssertions(EntityMultipleAttribute::class);
        EntityMultipleAttribute::fromImport($input);
    }

    #[DataProvider('truthyProvider')]
    public function testFromImportReturnValues($input, $expected) {
        $this->assertEquals($expected, EntityMultipleAttribute::fromImport($input));
    }

    #[DataProvider('falsyProvider')]
    public function testFromImportFalsy($input) {
        $this->expectException(InvalidDataException::class);
        EntityMultipleAttribute::fromImport($input);
    }

    public function testFromImportAmbiguousName() {
        $user = User::find(1);
        $this->actingAs($user);
        // 'Twin' below 'Site A' and below 'Site B'
        $twinA = Entity::create(['name' => 'Twin'], 3, $user, 1)['entity']->id;
        Entity::create(['name' => 'Twin'], 3, $user, 7);

        $this->assertEquals(json_encode([3, $twinA]), EntityMultipleAttribute::fromImport('Inv. 1234; Site A\\\\Twin'));
        $this->expectException(InvalidDataException::class);
        $this->expectExceptionMessage('Entity is ambiguous, use the full path: Twin');
        EntityMultipleAttribute::fromImport('Inv. 1234;Twin');
    }

    /**
     * Test export of attribute (attribute value id = 75)
     *
     * @return void
     */
    public function testParseExport() {
        $testValue = AttributeValue::find(75);
        $parseResult = AttributeBase::serializeExportData($testValue);

        $this->assertEquals('Inv. 31;Befund 1', $parseResult);
    }

    public static function truthyProvider() {
        $dataJson = json_encode([3, 4]);

        return [
            "no value" => ["", null],
            "value in english" => ["Inv. 1234;Inv. 124", $dataJson],
            "value with whitespace" => [" Inv. 1234 ; Inv. 124 ", $dataJson],
        ];
    }

    public static function falsyProvider() {
        return [
            "fail when input is not a string (int)" => [1],
            "fail when input is not a string (bool)" => [true],
            "fail when one input is not a valid entity name" => ["Inv. 1234;invalid entity"],
            "fail when case sensitivity is not considered" => ["Inv. 1234;inv. 124"],
        ];
    }
}