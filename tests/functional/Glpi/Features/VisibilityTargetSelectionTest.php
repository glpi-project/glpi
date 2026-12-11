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

namespace tests\units\Glpi\Features;

use Entity;
use Glpi\Features\VisibilityTargetSelection;
use Group;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Profile;
use User;

final class VisibilityTargetSelectionTest extends TestCase
{
    public static function prepareInputProvider(): iterable
    {
        yield 'Entity -1 (int) rejected' => [
            'input' => ['_type' => Entity::class, 'entities_id' => -1],
            'expected' => null,
        ];
        yield 'Entity -1 (string) rejected' => [
            'input' => ['_type' => Entity::class, 'entities_id' => '-1'],
            'expected' => null,
        ];
        yield 'Entity empty string rejected' => [
            'input' => ['_type' => Entity::class, 'entities_id' => ''],
            'expected' => null,
        ];

        yield 'Entity 0 (int) kept' => [
            'input' => ['_type' => Entity::class, 'entities_id' => 0, 'is_recursive' => 1],
            'expected' => ['_type' => Entity::class, 'entities_id' => 0, 'is_recursive' => 1],
        ];
        yield 'Entity 0 (string) kept' => [
            'input' => ['_type' => Entity::class, 'entities_id' => '0', 'is_recursive' => '0'],
            'expected' => ['_type' => Entity::class, 'entities_id' => '0', 'is_recursive' => '0'],
        ];

        yield 'Group with entity -1 (int) turned into no restriction' => [
            'input' => ['_type' => Group::class, 'groups_id' => 3, 'entities_id' => -1],
            'expected' => ['_type' => Group::class, 'groups_id' => 3, 'entities_id' => 'NULL', 'no_entity_restriction' => 1],
        ];
        yield 'Group with entity -1 (string) turned into no restriction' => [
            'input' => ['_type' => Group::class, 'groups_id' => '3', 'entities_id' => '-1'],
            'expected' => ['_type' => Group::class, 'groups_id' => '3', 'entities_id' => 'NULL', 'no_entity_restriction' => 1],
        ];

        yield 'Profile with entity -1 (int) turned into no restriction' => [
            'input' => ['_type' => Profile::class, 'profiles_id' => 4, 'entities_id' => -1],
            'expected' => ['_type' => Profile::class, 'profiles_id' => 4, 'entities_id' => 'NULL', 'no_entity_restriction' => 1],
        ];
        yield 'Profile with entity -1 (string) turned into no restriction' => [
            'input' => ['_type' => Profile::class, 'profiles_id' => '4', 'entities_id' => '-1'],
            'expected' => ['_type' => Profile::class, 'profiles_id' => '4', 'entities_id' => 'NULL', 'no_entity_restriction' => 1],
        ];

        yield 'Group with explicit entity kept without no_entity_restriction' => [
            'input' => ['_type' => Group::class, 'groups_id' => 3, 'entities_id' => 0],
            'expected' => ['_type' => Group::class, 'groups_id' => 3, 'entities_id' => 0],
        ];
        yield 'Profile with explicit entity kept without no_entity_restriction' => [
            'input' => ['_type' => Profile::class, 'profiles_id' => 4, 'entities_id' => 2],
            'expected' => ['_type' => Profile::class, 'profiles_id' => 4, 'entities_id' => 2],
        ];

        yield 'User with empty string users_id rejected' => [
            'input' => ['_type' => User::class, 'users_id' => ''],
            'expected' => null,
        ];
        yield 'User with zero users_id rejected' => [
            'input' => ['_type' => User::class, 'users_id' => 0],
            'expected' => null,
        ];
        yield 'User with missing users_id rejected' => [
            'input' => ['_type' => User::class],
            'expected' => null,
        ];
        yield 'User with valid users_id kept' => [
            'input' => ['_type' => User::class, 'users_id' => 2],
            'expected' => ['_type' => User::class, 'users_id' => 2],
        ];

        yield 'Group with empty/zero groups_id rejected' => [
            'input' => ['_type' => Group::class, 'groups_id' => 0, 'entities_id' => -1],
            'expected' => null,
        ];
        yield 'Profile with empty profiles_id rejected' => [
            'input' => ['_type' => Profile::class, 'profiles_id' => '', 'entities_id' => -1],
            'expected' => null,
        ];
        yield 'Invalid _type rejected' => [
            'input' => ['_type' => 'InvalidType', 'users_id' => 2],
            'expected' => null,
        ];
        yield 'Empty input rejected' => [
            'input' => [],
            'expected' => null,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $expected
     */
    #[DataProvider('prepareInputProvider')]
    public function testPrepareInput(array $input, ?array $expected): void
    {
        $this->assertSame($expected, (new VisibilityTargetSelection())->prepareInput($input));
    }
}
