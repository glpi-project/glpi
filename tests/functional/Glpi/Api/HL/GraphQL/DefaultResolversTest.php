<?php

/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @licence   https://www.gnu.org/licenses/gpl-3.0.html
 *
 * ---------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of GLPI.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * ---------------------------------------------------------------------
 */

namespace tests\units\Glpi\Api\HL\GraphQL;

use Glpi\Api\HL\GraphQL\DefaultResolvers;
use Glpi\Tests\DbTestCase;
use GraphQL\GraphQL;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use ReflectionMethod;

class DefaultResolversTest extends DbTestCase
{
    /**
     * Executes the query against a minimal schema and returns the result of `getSchemaBackedSelection()`
     * for the root field `item` (or `items` when `$as_list` is true).
     *
     * @return string[]
     */
    private function getSchemaBackedSelection(string $selection, bool $as_list = false): array
    {
        $item_type = new ObjectType([
            'name' => 'TestItem',
            'fields' => [
                'name' => ['type' => Type::string()],
                'status' => ['type' => Type::string()],
                '_synthetic' => ['type' => Type::string(), 'x-synthetic' => true],
                '_not_synthetic' => ['type' => Type::string(), 'x-synthetic' => false],
            ],
        ]);
        $captured = null;
        $resolve = static function ($source, $args, $context, ResolveInfo $info) use (&$captured, $as_list) {
            $captured = $info;
            return $as_list ? [[]] : [];
        };
        $root_field = $as_list
            ? ['items' => ['type' => Type::listOf($item_type), 'resolve' => $resolve]]
            : ['item' => ['type' => $item_type, 'resolve' => $resolve]];
        $schema = new Schema(['query' => new ObjectType(['name' => 'Query', 'fields' => $root_field])]);

        $root_name = $as_list ? 'items' : 'item';
        $result = GraphQL::executeQuery($schema, "query { {$root_name} { {$selection} } }")->toArray();
        $this->assertArrayNotHasKey('errors', $result);
        $this->assertInstanceOf(ResolveInfo::class, $captured);

        $method = new ReflectionMethod(DefaultResolvers::class, 'getSchemaBackedSelection');
        return $method->invoke(new DefaultResolvers('2'), $captured);
    }

    public function testSyntheticFieldsAreExcludedFromSelection(): void
    {
        $this->assertSame(
            ['name', 'status'],
            $this->getSchemaBackedSelection('name _synthetic status')
        );
    }

    public function testSyntheticFieldsAreExcludedForListFields(): void
    {
        $this->assertSame(
            ['name'],
            $this->getSchemaBackedSelection('name _synthetic', true)
        );
    }

    public function testNonSyntheticFieldsAreKept(): void
    {
        // A field explicitly marked `x-synthetic => false` is a normal field.
        $this->assertSame(
            ['name', '_not_synthetic'],
            $this->getSchemaBackedSelection('name _not_synthetic')
        );
    }

    public function testOnlySyntheticFieldsSelected(): void
    {
        $this->assertSame([], $this->getSchemaBackedSelection('_synthetic'));
    }

    public function testTypenameIsKept(): void
    {
        $this->assertSame(
            ['__typename', 'name'],
            $this->getSchemaBackedSelection('__typename name _synthetic')
        );
    }
}
