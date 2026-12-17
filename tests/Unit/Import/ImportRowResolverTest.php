<?php

namespace Tests\Unit\Import;

use App\Entity;
use App\Exceptions\AmbiguousValueException;
use App\Import\ImportRowException;
use App\Import\ImportRowResolver;
use App\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Seed: 'Site A' (1, type 3) > 'Befund 1' (2, type 4) > 'Inv. 1234' (3, type 5),
 * 'Site B' (7, type 3) > 'Fund 12' (8, type 5). Type 3 is allowed at the top
 * level and below type 3, type 4 is not allowed at the top level.
 */
class ImportRowResolverTest extends TestCase {

    private function resolver(int $entityTypeId = 3): ImportRowResolver {
        return new ImportRowResolver($entityTypeId);
    }

    private function createEntity(string $name, int $type, ?int $parent): int {
        $user = User::find(1);
        $this->actingAs($user);
        return Entity::create(['name' => $name], $type, $user, $parent)['entity']->id;
    }

    private function assertRowFails(callable $fn, string $message, string $column): void {
        try {
            $fn();
            $this->fail('ImportRowException expected');
        } catch(ImportRowException $e) {
            $this->assertEquals($message, $e->getMessage());
            $this->assertEquals($column, $e->column);
        }
    }

    public function testResolvesExistingEntitiesByFullPath() {
        $resolver = $this->resolver(5);

        $target = $resolver->resolve('Inv. 1234', 'Site A\\\\Befund 1');
        $this->assertEquals(3, $target->entityId);
        $this->assertEquals(2, $target->parentId);
        $this->assertEquals('Site A\\\\Befund 1\\\\Inv. 1234', $target->path);
        $this->assertFalse($target->isNew());
    }

    public function testNameWithoutParentOnlyMatchesTopLevel() {
        $resolver = $this->resolver(3);

        $this->assertEquals(1, $resolver->resolve('Site A', null)->entityId);
        // 'Befund 1' exists, but only below 'Site A'
        $target = $resolver->resolve('Befund 1', '');
        $this->assertTrue($target->isNew());
        $this->assertNull($target->parentId);
    }

    public function testPartialPathIsNotFound() {
        $this->assertRowFails(
            fn () => $this->resolver(5)->resolve('Inv. 1234', 'Befund 1'),
            'The parent entity does not exist: Befund 1',
            ImportRowException::PARENT
        );
        $this->assertNull($this->resolver()->findId('Befund 1\\\\Inv. 1234'));
    }

    public function testNameAndPathPartsAreTrimmed() {
        $target = $this->resolver(5)->resolve('  Inv. 1234 ', ' Site A \\\\ Befund 1 ');

        $this->assertEquals(3, $target->entityId);
        $this->assertEquals('Inv. 1234', $target->name);
        $this->assertEquals('Site A\\\\Befund 1', $target->parentPath);
    }

    public function testEmptyNameAndNameWithDelimiterFail() {
        $this->assertRowFails(fn () => $this->resolver()->resolve('  ', null), 'Name is missing', ImportRowException::NAME);
        $this->assertRowFails(
            fn () => $this->resolver()->resolve('A\\\\B', null),
            'The name must not contain the path delimiter \\\\: A\\\\B',
            ImportRowException::NAME
        );
    }

    public function testRelationOfNewEntityIsChecked() {
        // Type 4 (Feature) is not allowed at the top level
        $this->assertRowFails(
            fn () => $this->resolver(4)->resolve('New Feature', null),
            'The relationship between entity types is not allowed: TOP -> Feature',
            ImportRowException::PARENT
        );
        // Existing entities are only updated, the relation is not checked again
        $this->assertEquals(2, $this->resolver(4)->resolve('Befund 1', 'Site A')->entityId);
    }

    public function testAmbiguousParentAndEntity() {
        $this->createEntity('Twin', 3, 1);
        $this->createEntity('Twin', 3, 1);
        $resolver = $this->resolver(3);

        $this->assertRowFails(
            fn () => $resolver->resolve('Child', 'Site A\\\\Twin'),
            'The path matches more than one entity: Site A\\\\Twin',
            ImportRowException::PARENT
        );
        $this->assertRowFails(
            fn () => $resolver->resolve('Twin', 'Site A'),
            'The path matches more than one entity: Site A\\\\Twin',
            ImportRowException::NAME
        );
    }

    public function testBelowAmbiguousParentTheFullPathMayStillBeUnique() {
        $first = $this->createEntity('Twin', 3, 1);
        $this->createEntity('Twin', 3, 1);
        $only = $this->createEntity('Only Child', 3, $first);
        $resolver = $this->resolver(3);

        $this->assertEquals($only, $resolver->findId('Site A\\\\Twin\\\\Only Child'));
        $this->assertNull($resolver->findId('Site A\\\\Twin\\\\Nobody'));
    }

    public function testRememberedEntitiesAreFoundByLaterRows() {
        $resolver = $this->resolver(3);

        $root = $resolver->resolve('New Root', null);
        $this->assertTrue($root->isNew());
        $rootId = $resolver->rememberPlanned($root);
        $this->assertLessThan(0, $rootId);

        // As parent, and as the same entity again
        $child = $resolver->resolve('New Child', 'New Root');
        $this->assertEquals($rootId, $child->parentId);
        $this->assertTrue($child->isNew());
        $this->assertEquals($rootId, $resolver->resolve('New Root', null)->entityId);

        // A created entity wins over the children loaded later
        $resolver->remember($child, 4242);
        $this->assertEquals(4242, $resolver->findId('New Root\\\\New Child'));
    }

    public function testChildrenOfAParentAreLoadedOnce() {
        $resolver = $this->resolver(5);
        $resolver->resolve('Inv. 1234', 'Site A\\\\Befund 1');

        DB::enableQueryLog();
        $resolver->resolve('Inv. 124', 'Site A\\\\Befund 1');
        $this->assertNull($resolver->findId('Site A\\\\Befund 1\\\\Inv. 9999'));
        $resolver->resolve('Inv. 1234', 'Site A\\\\Befund 1');
        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function testNormalizePath() {
        $this->assertNull(ImportRowResolver::normalizePath(null));
        $this->assertNull(ImportRowResolver::normalizePath('   '));
        $this->assertEquals('A\\\\B\\\\C', ImportRowResolver::normalizePath(' A \\\\B\\\\ C '));
    }

    public function testFindIdThrowsForAmbiguousPath() {
        $this->createEntity('Twin', 3, 7);
        $this->createEntity('Twin', 3, 7);

        $this->expectException(AmbiguousValueException::class);
        $this->resolver()->findId('Site B\\\\Twin');
    }
}
