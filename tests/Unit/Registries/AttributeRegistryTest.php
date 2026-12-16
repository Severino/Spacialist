<?php

namespace Tests\Unit\Registries;

use App\AttributeTypes\StringAttribute;
use App\Registries\AttributeRegistry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AttributeRegistryTest extends TestCase {

    private function countPluginAttributeQueries(callable $callback): int {
        $count = 0;
        DB::listen(function($query) use (&$count) {
            if(str_contains($query->sql, 'plugin_service_attributes')) {
                $count++;
            }
        });
        $callback();
        return $count;
    }

    public function testTypesAreLoadedOnlyOnce() {
        $count = $this->countPluginAttributeQueries(function() {
            for($i = 0; $i < 10; $i++) {
                AttributeRegistry::getTypes();
                AttributeRegistry::getMatchingClass('string');
            }
        });

        $this->assertLessThanOrEqual(1, $count);
        $this->assertInstanceOf(StringAttribute::class, AttributeRegistry::getMatchingClass('string'));
    }

    public function testFlushReloadsTypes() {
        $before = AttributeRegistry::getTypes();
        AttributeRegistry::flush();
        $after = AttributeRegistry::getTypes();

        $this->assertEquals(array_keys($before), array_keys($after));
    }

    public function testUnknownTypeReturnsFalse() {
        $this->assertFalse(AttributeRegistry::getMatchingClass('does-not-exist'));
    }
}
