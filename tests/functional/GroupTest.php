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

namespace tests\units;

use Glpi\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/* Test for inc/group.class.php */

class GroupTest extends DbTestCase
{
    public function testGetGroupsAncestorsIdsCacheIsInvalidatedOnParentChange(): void
    {
        $this->login();

        $group_a = $this->createItem("Group", ['name' => 'Ancestors cache group A']);
        $group_b = $this->createItem("Group", ['name' => 'Ancestors cache group B']);
        $child = $this->createItem("Group", [
            'name'      => 'Ancestors cache child',
            'groups_id' => $group_a->getID(),
        ]);

        $ancestors = \Group::getGroupsAncestorsIds([$child->getID()]);
        $this->assertContains($group_a->getID(), $ancestors);
        $this->assertNotContains($group_b->getID(), $ancestors);

        // Move the child under group B: a stale cache would keep returning group A
        $this->updateItem("Group", $child->getID(), ['groups_id' => $group_b->getID()]);

        $ancestors = \Group::getGroupsAncestorsIds([$child->getID()]);
        $this->assertContains($group_b->getID(), $ancestors);
        $this->assertNotContains($group_a->getID(), $ancestors);
    }

    /**
     * Create a group with a child group and a member, each managing one computer.
     *
     * @return \Group The parent group
     */
    private function createManagedItemsFixture(): \Group
    {
        $entities_id = $this->getTestRootEntity(true);

        $group = $this->createItem(\Group::class, [
            'name'         => 'Managed items group',
            'is_assign'    => 1,
            'is_usergroup' => 1,
        ]);
        $child = $this->createItem(\Group::class, [
            'name'      => 'Managed items child group',
            'groups_id' => $group->getID(),
            'is_assign' => 1,
        ]);
        $user = $this->createItem(\User::class, ['name' => 'managed_items_member']);
        $this->createItem(\Group_User::class, [
            'groups_id' => $group->getID(),
            'users_id'  => $user->getID(),
        ]);

        $this->createItem(\Computer::class, [
            'name'           => 'Computer managed by group',
            'entities_id'    => $entities_id,
            'groups_id_tech' => [$group->getID()],
        ]);
        $this->createItem(\Computer::class, [
            'name'           => 'Computer managed by child group',
            'entities_id'    => $entities_id,
            'groups_id_tech' => [$child->getID()],
        ]);
        $this->createItem(\Computer::class, [
            'name'          => 'Computer managed by member',
            'entities_id'   => $entities_id,
            'users_id_tech' => $user->getID(),
        ]);

        return $group;
    }

    public static function getDataItemsProvider(): iterable
    {
        yield 'direct items only' => [false, false, ['Computer managed by group']];
        yield 'with child groups' => [true, false, ['Computer managed by group', 'Computer managed by child group']];
        yield 'with members' => [false, true, ['Computer managed by group', 'Computer managed by member']];
        yield 'with child groups and members' => [true, true, ['Computer managed by group', 'Computer managed by child group', 'Computer managed by member']];
    }

    #[DataProvider('getDataItemsProvider')]
    public function testGetDataItems(bool $tree, bool $user, array $expected_names): void
    {
        $this->login();
        $group = $this->createManagedItemsFixture();

        $data = [];
        $total = $group->getDataItems(true, $tree, $user, 0, $data);

        $names = array_map(
            static fn(array $row) => \Computer::getById($row['items_id'])->fields['name'],
            $data
        );
        $this->assertSame(count($expected_names), $total);
        $this->assertEqualsCanonicalizing($expected_names, $names);
    }

    public function testShowItemsMatchesTabCounterByDefault(): void
    {
        $this->login();
        $group = $this->createManagedItemsFixture();

        unset($_REQUEST['tree'], $_REQUEST['user'], $_SESSION['glpi_saved'][\Group::class]);

        ob_start();
        $group->showItems(true);
        $output = ob_get_clean();

        $this->assertStringContainsString('Computer managed by group', $output);
        $this->assertStringNotContainsString('Computer managed by child group', $output);
        $this->assertStringNotContainsString('Computer managed by member', $output);
        $this->assertStringContainsString('start=0&amp;tree=%value%', $output);
        $this->assertStringContainsString('start=0&amp;user=%value%', $output);

        $_REQUEST['user'] = 1;
        ob_start();
        $group->showItems(true);
        $output = ob_get_clean();
        unset($_REQUEST['user'], $_SESSION['glpi_saved'][\Group::class]);

        $this->assertStringContainsString('Computer managed by group', $output);
        $this->assertStringNotContainsString('Computer managed by child group', $output);
        $this->assertStringContainsString('Computer managed by member', $output);
    }
}
