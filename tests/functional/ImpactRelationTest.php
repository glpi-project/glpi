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

class ImpactRelationTest extends DbTestCase
{
    public function testPrepareInputForAdd_requiredFields()
    {
        $impactRelationManager = new \ImpactRelation();
        $res = $impactRelationManager->add([]);

        $this->assertFalse($res);
    }

    public function testPrepareInputForAdd_differentItems()
    {
        $computer = getItemByTypeName('Computer', '_test_pc02');
        $impactRelationManager = new \ImpactRelation();
        $res = $impactRelationManager->add([
            'itemtype_source'   => "Computer",
            'items_id_source'   => $computer->fields['id'],
            'itemtype_impacted' => "Computer",
            'items_id_impacted' => $computer->fields['id'],
        ]);

        $this->assertFalse($res);
    }

    public function testPrepareInputForAdd_duplicate()
    {
        $computer1 = getItemByTypeName('Computer', '_test_pc01');
        $computer2 = getItemByTypeName('Computer', '_test_pc02');
        $impactRelationManager = new \ImpactRelation();

        $impactRelationManager->add([
            'itemtype_source'   => "Computer",
            'items_id_source'   => $computer1->fields['id'],
            'itemtype_impacted' => "Computer",
            'items_id_impacted' => $computer2->fields['id'],
        ]);

        $res = $impactRelationManager->add([
            'itemtype_source'   => "Computer",
            'items_id_source'   => $computer1->fields['id'],
            'itemtype_impacted' => "Computer",
            'items_id_impacted' => $computer2->fields['id'],
        ]);

        $this->assertFalse($res);
    }

    public function testPrepareInputForAdd_assetExist()
    {
        $impactRelationManager = new \ImpactRelation();

        $res = $impactRelationManager->add([
            'itemtype_source'   => "Computer",
            'items_id_source'   => -40,
            'itemtype_impacted' => "Computer",
            'items_id_impacted' => -78,
        ]);

        $this->assertFalse($res);
    }

    public function testPrepareInputForAdd_valid()
    {
        $computer1 = getItemByTypeName('Computer', '_test_pc01');
        $computer2 = getItemByTypeName('Computer', '_test_pc02');
        $impactRelationManager = new \ImpactRelation();

        $res = $impactRelationManager->add([
            'itemtype_source'   => "Computer",
            'items_id_source'   => $computer1->fields['id'],
            'itemtype_impacted' => "Computer",
            'items_id_impacted' => $computer2->fields['id'],
        ]);

        $this->assertGreaterThan(0, $res);
    }

    public function testGetIDFromInput_invalid()
    {
        $computer1 = getItemByTypeName('Computer', '_test_pc01');
        $computer2 = getItemByTypeName('Computer', '_test_pc02');

        $input = [
            'itemtype_source'   => "Computer",
            'items_id_source'   => $computer1->fields['id'],
            'itemtype_impacted' => "Computer",
            'items_id_impacted' => $computer2->fields['id'],
        ];

        $id = \ImpactRelation::getIDFromInput($input);
        $this->assertFalse($id);
    }

    public function testGetIDFromInput_valid()
    {
        $computer1 = getItemByTypeName('Computer', '_test_pc01');
        $computer2 = getItemByTypeName('Computer', '_test_pc02');
        $impactRelationManager = new \ImpactRelation();

        $id1 = $impactRelationManager->add([
            'itemtype_source'   => "Computer",
            'items_id_source'   => $computer1->fields['id'],
            'itemtype_impacted' => "Computer",
            'items_id_impacted' => $computer2->fields['id'],
        ]);

        $input = [
            'itemtype_source'   => "Computer",
            'items_id_source'   => $computer1->fields['id'],
            'itemtype_impacted' => "Computer",
            'items_id_impacted' => $computer2->fields['id'],
        ];

        $id2 = \ImpactRelation::getIDFromInput($input);
        $this->assertEquals($id2, $id1);
    }

    public function testCanPurgeItem(): void
    {
        $this->login();
        $this->setEntity('_test_child_1', false);

        $create = fn(string $entity) => $this->createItem(\Computer::class, [
            'name'        => 'impact ' . $entity,
            'entities_id' => getItemByTypeName('Entity', $entity, true),
        ]);
        $visible_1 = $create('_test_child_1');
        $visible_2 = $create('_test_child_1');
        $foreign_1 = $create('_test_child_2');
        $foreign_2 = $create('_test_child_2');

        $can_purge = function (string $source_type, int $source_id, \CommonDBTM $impacted): bool {
            $relation = new \ImpactRelation();
            $relation->fields = [
                'itemtype_source'   => $source_type,
                'items_id_source'   => $source_id,
                'itemtype_impacted' => $impacted::class,
                'items_id_impacted' => $impacted->getID(),
            ];
            return $relation->canPurgeItem();
        };

        $this->assertTrue($can_purge(\Computer::class, $visible_1->getID(), $visible_2));
        $this->assertFalse($can_purge(\Computer::class, $visible_1->getID(), $foreign_1));
        $this->assertFalse($can_purge(\Computer::class, $foreign_1->getID(), $visible_1));
        $this->assertFalse($can_purge(\Computer::class, $foreign_1->getID(), $foreign_2));
        $this->assertFalse($can_purge('NotAClass', 1, $visible_1));
        $this->assertFalse($can_purge(\Computer::class, 999999, $visible_1)); // does not exist
    }
}
