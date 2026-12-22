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

use Computer;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\RedirectException;
use Glpi\Tests\DbTestCase;
use Impact;
use ImpactCompound;
use ImpactContext;
use ImpactItem;
use ImpactRelation;
use Throwable;

use function Safe\json_encode;
use function Safe\ob_end_clean;
use function Safe\ob_start;

class ImpactAjaxTest extends DbTestCase
{
    private function createComputerIn(string $entity): Computer
    {
        return $this->createItem(Computer::class, [
            'name'        => 'impact ' . $entity,
            'entities_id' => getItemByTypeName('Entity', $entity, true),
        ]);
    }

    private function impactItem(Computer $computer): ImpactItem
    {
        $impact_item = ImpactItem::findForItem($computer);
        $this->assertInstanceOf(ImpactItem::class, $impact_item);
        return $impact_item;
    }

    private function relationExists(Computer $source, Computer $impacted): bool
    {
        return (new ImpactRelation())->getFromDBByCrit([
            'itemtype_source'   => Computer::class,
            'items_id_source'   => $source->getID(),
            'itemtype_impacted' => Computer::class,
            'items_id_impacted' => $impacted->getID(),
        ]);
    }

    /** @return array<string, mixed> */
    private function edge(int $action, Computer $source, Computer $impacted): array
    {
        return [
            'action'            => $action,
            'itemtype_source'   => Computer::class,
            'items_id_source'   => $source->getID(),
            'itemtype_impacted' => Computer::class,
            'items_id_impacted' => $impacted->getID(),
        ];
    }

    /** @param array<string, mixed> $delta */
    private function saveGraph(Computer $start, array $delta): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['impacts'] = json_encode($delta + [
            'context'   => [
                'node_id'   => Computer::class . Impact::NODE_ID_DELIMITER . $start->getID(),
                'positions' => '{}',
            ],
            'edges'     => [],
            'compounds' => [],
            'items'     => [],
        ]);

        ob_start();
        try {
            include GLPI_ROOT . '/ajax/impact.php';
            ob_end_clean();
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        } finally {
            unset($_POST['impacts'], $_SERVER['REQUEST_METHOD']);
        }
    }

    private function postSettingsForm(int $context_id, int $max_depth): void
    {
        $_POST = ['update' => 1, 'id' => $context_id, 'max_depth' => $max_depth];
        try {
            include GLPI_ROOT . '/front/impactitem.form.php';
        } finally {
            $_POST = [];
        }
    }

    public function testSaveIgnoresForeignChanges(): void
    {
        $this->login();
        $this->setEntity('_test_child_1', false);

        $own_1     = $this->createComputerIn('_test_child_1');
        $own_2     = $this->createComputerIn('_test_child_1');
        $foreign_1 = $this->createComputerIn('_test_child_2');
        $foreign_2 = $this->createComputerIn('_test_child_2');

        $foreign_relation = $this->createItem(ImpactRelation::class, [
            'itemtype_source'   => Computer::class,
            'items_id_source'   => $foreign_1->getID(),
            'itemtype_impacted' => Computer::class,
            'items_id_impacted' => $foreign_2->getID(),
        ]);
        $foreign_compound = $this->createItem(ImpactCompound::class, ['name' => 'foreign']);
        $foreign_item     = $this->impactItem($foreign_1);
        $this->updateItem(ImpactItem::class, $foreign_item->getID(), ['parent_id' => $foreign_compound->getID()]);
        $own_item = $this->impactItem($own_1);

        $this->saveGraph($own_1, [
            'edges' => [
                $this->edge(Impact::DELTA_ACTION_DELETE, $foreign_1, $foreign_2),
                $this->edge(Impact::DELTA_ACTION_ADD, $foreign_1, $own_1),
                $this->edge(Impact::DELTA_ACTION_ADD, $own_1, $own_2),
            ],
            'compounds' => [
                $foreign_compound->getID() => ['action' => Impact::DELTA_ACTION_UPDATE, 'name' => 'hacked', 'color' => ''],
            ],
            'items' => [
                $foreign_item->getID() => ['action' => Impact::DELTA_ACTION_UPDATE, 'parent_id' => 0],
                $own_item->getID()     => [
                    'action'   => Impact::DELTA_ACTION_UPDATE,
                    'itemtype' => 'Monitor',
                    'items_id' => $foreign_2->getID(),
                ],
            ],
        ]);

        // Foreign relation, compound and item are untouched
        $this->assertTrue((new ImpactRelation())->getFromDB($foreign_relation->getID()));
        $this->assertFalse($this->relationExists($foreign_1, $own_1));
        $this->assertTrue($foreign_compound->getFromDB($foreign_compound->getID()));
        $this->assertSame('foreign', $foreign_compound->fields['name']);
        $this->assertTrue($foreign_item->getFromDB($foreign_item->getID()));
        $this->assertSame($foreign_compound->getID(), $foreign_item->fields['parent_id']);

        // Own item only accepts its parent, own relation is saved
        $this->assertTrue($own_item->getFromDB($own_item->getID()));
        $this->assertSame(Computer::class, $own_item->fields['itemtype']);
        $this->assertSame($own_1->getID(), $own_item->fields['items_id']);
        $this->assertTrue($this->relationExists($own_1, $own_2));
    }

    public function testSaveDetachesMembersOfDeletedCompound(): void
    {
        $this->login();
        $this->setEntity('_test_child_1', false);

        $own       = $this->createComputerIn('_test_child_1');
        $foreign   = $this->createComputerIn('_test_child_2');
        $own_item  = $this->impactItem($own);

        $own_compound     = $this->createItem(ImpactCompound::class, ['name' => 'own']);
        $foreign_compound = $this->createItem(ImpactCompound::class, ['name' => 'foreign']);
        $this->updateItem(ImpactItem::class, $own_item->getID(), ['parent_id' => $own_compound->getID()]);
        $this->updateItem(ImpactItem::class, $this->impactItem($foreign)->getID(), [
            'parent_id' => $foreign_compound->getID(),
        ]);

        // Delete the own compound and try to move its member into the foreign one
        $this->saveGraph($own, [
            'compounds' => [
                $own_compound->getID() => ['action' => Impact::DELTA_ACTION_DELETE],
            ],
            'items' => [
                $own_item->getID() => ['action' => Impact::DELTA_ACTION_UPDATE, 'parent_id' => $foreign_compound->getID()],
            ],
        ]);

        $this->assertFalse((new ImpactCompound())->getFromDB($own_compound->getID()));
        $this->assertTrue($own_item->getFromDB($own_item->getID()));
        $this->assertSame(0, $own_item->fields['parent_id']);
    }

    public function testSettingsFormRefusesForeignContext(): void
    {
        $this->login();
        $this->setEntity('_test_child_1', false);

        $foreign = $this->createComputerIn('_test_child_2');
        $context = $this->createItem(ImpactContext::class, ['positions' => '{}', 'max_depth' => 3]);
        $this->updateItem(ImpactItem::class, $this->impactItem($foreign)->getID(), [
            'impactcontexts_id' => $context->getID(),
            'is_slave'          => 0,
        ]);

        try {
            $this->postSettingsForm($context->getID(), 7);
            $this->fail('Expected an access denied exception');
        } catch (AccessDeniedHttpException) {
            // expected
        }

        $this->assertTrue($context->getFromDB($context->getID()));
        $this->assertSame(3, $context->fields['max_depth']);
    }

    public function testSettingsFormUpdatesMaxDepth(): void
    {
        $this->login();
        $this->setEntity('_test_child_1', false);

        $own     = $this->createComputerIn('_test_child_1');
        $context = $this->createItem(ImpactContext::class, ['positions' => '{}', 'max_depth' => 3]);
        $this->updateItem(ImpactItem::class, $this->impactItem($own)->getID(), [
            'impactcontexts_id' => $context->getID(),
            'is_slave'          => 0,
        ]);

        try {
            $this->postSettingsForm($context->getID(), 7);
            $this->fail('Expected a redirection');
        } catch (RedirectException) {
            // expected
        }

        $this->assertTrue($context->getFromDB($context->getID()));
        $this->assertSame(7, $context->fields['max_depth']);
    }
}
