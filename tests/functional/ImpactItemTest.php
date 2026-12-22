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

class ImpactItemTest extends DbTestCase
{
    public function testFindForItem_inexistent()
    {
        $computer = getItemByTypeName('Computer', '_test_pc02');

        $this->assertFalse(\ImpactItem::findForItem($computer, false));
    }

    public function testFindForItem_exist()
    {
        $impactItemManager = new \ImpactItem();
        $computer = getItemByTypeName('Computer', '_test_pc02');

        $id = $impactItemManager->add([
            'itemtype'  => "Computer",
            'items_id'  => $computer->fields['id'],
            'parent_id' => 0,
        ]);

        $impactItem = \ImpactItem::findForItem($computer);
        $this->assertEquals($id, (int) $impactItem->fields['id']);
    }

    private function createComputerIn(string $entity): \Computer
    {
        return $this->createItem(\Computer::class, [
            'name'        => 'impact ' . $entity,
            'entities_id' => getItemByTypeName('Entity', $entity, true),
        ]);
    }

    public function testCanUpdateAsset(): void
    {
        $this->login();
        $this->setEntity('_test_child_1', false);

        $visible = $this->createComputerIn('_test_child_1');
        $foreign = $this->createComputerIn('_test_child_2');

        $this->assertTrue(\ImpactItem::findForItem($visible)->canUpdateAsset());
        $this->assertFalse(\ImpactItem::findForItem($foreign)->canUpdateAsset());
    }

    public function testCanEditCompound(): void
    {
        $this->login();
        $this->setEntity('_test_child_1', false);

        $visible_item = \ImpactItem::findForItem($this->createComputerIn('_test_child_1'));
        $foreign_item = \ImpactItem::findForItem($this->createComputerIn('_test_child_2'));

        $own_compound     = $this->createItem(\ImpactCompound::class, ['name' => 'own']);
        $foreign_compound = $this->createItem(\ImpactCompound::class, ['name' => 'foreign']);
        $empty_compound   = $this->createItem(\ImpactCompound::class, ['name' => 'empty']);

        $this->updateItem(\ImpactItem::class, $visible_item->getID(), ['parent_id' => $own_compound->getID()]);
        $this->updateItem(\ImpactItem::class, $foreign_item->getID(), ['parent_id' => $foreign_compound->getID()]);

        $this->assertTrue(\ImpactCompound::canEditCompound($own_compound->getID()));
        $this->assertFalse(\ImpactCompound::canEditCompound($foreign_compound->getID()));
        $this->assertTrue(\ImpactCompound::canEditCompound($empty_compound->getID()));
        $this->assertFalse(\ImpactCompound::canEditCompound(999999)); // does not exist

        // One foreign member is enough to lock the compound
        $this->updateItem(\ImpactItem::class, $foreign_item->getID(), ['parent_id' => $own_compound->getID()]);
        $this->assertFalse(\ImpactCompound::canEditCompound($own_compound->getID()));
    }
}
