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

use CommonDBTM;
use Computer;
use Dropdown;
use DropdownVisibility;
use Glpi\Features\StateInterface;
use Glpi\Tests\DbTestCase;
use Phone;
use Printer;
use ReflectionClass;
use Session;

class StateTest extends DbTestCase
{
    protected function testIsUniqueProvider(): iterable
    {
        // Insert test data
        $this->createItems("State", [
            ['name' => "Test"],
            ['name' => "Tést 2"],
            ['name' => "abcdefg"],
        ]);

        yield [
            'input'  => ['name' => 'Test'],
            'expected' => false,
        ];

        yield [
            'input'  => ['name' => "Test'"],
            'expected' => true,
        ];

        yield [
            'input'  => ['name' => "Tést"],
            'expected' => true,
        ];

        yield [
            'input'  => ['name' => "Test 2"],
            'expected' => true,
        ];

        yield [
            'input'  => ['name' => "Tést 2"],
            'expected' => false,
        ];
    }

    public function testIsUnique()
    {
        $provider = $this->testIsUniqueProvider();
        foreach ($provider as $row) {
            $input = $row['input'];
            $expected = $row['expected'];

            $state = new \State();
            $this->assertSame($expected, $state->isUnique($input));
        }
    }

    public function testUnicityPerEntity(): void
    {
        $this->login();

        $root_entity_id = getItemByTypeName('Entity', '_test_root_entity', true);
        $entity_a_id = $this->createItem('Entity', ['name' => 'child A', 'entities_id' => $root_entity_id])->getID();
        $entity_b_id = $this->createItem('Entity', ['name' => 'child B', 'entities_id' => $root_entity_id])->getID();

        // Same name in two different entities is allowed
        $this->createItem(\State::class, ['name' => 'Test', 'entities_id' => $entity_a_id]);
        $state_b_id = $this->createItem(\State::class, ['name' => 'Test', 'entities_id' => $entity_b_id])->getID();

        // Same name in the same entity is refused with a message
        $input = ['name' => 'Test', 'entities_id' => $entity_b_id, 'states_id' => 0];
        $state = new \State();
        $state->check(-1, CREATE, $input); // as done by DropdownFormController
        $this->assertFalse($state->add($input));
        $this->hasSessionMessages(ERROR, ['Status of items must be unique!']);

        // Renaming to a name used in another entity is allowed
        $other_b = $this->createItem(\State::class, ['name' => 'Other B', 'entities_id' => $entity_b_id]);
        $other_a = $this->createItem(\State::class, ['name' => 'Other A', 'entities_id' => $entity_a_id]);
        $this->updateItem(\State::class, $other_a->getID(), ['name' => 'Other B']);

        // Renaming to a name used in the same entity is refused with a message
        $this->assertFalse($other_b->update(['id' => $other_b->getID(), 'name' => 'Test']));
        $this->hasSessionMessages(ERROR, ['Status of items must be unique per level!']);

        // Updating an item without changing its unicity fields is allowed
        $this->updateItem(\State::class, $state_b_id, ['comment' => 'foo']);
    }

    public function testVisibility(): void
    {
        global $CFG_GLPI;

        $state = new \State();

        $states_id = $state->add([
            'name' => 'Test computer and phone',
            'is_visible_computer' => '1',
            'is_visible_phone' => '1',
        ]);

        $this->assertGreaterThan(0, $states_id);

        $statevisibility = new DropdownVisibility();
        $visibilities = $statevisibility->find(['itemtype' => \State::getType(), 'items_id' => $states_id]);
        $this->assertCount(2, $visibilities);
        $this->assertTrue(
            $statevisibility->getFromDBByCrit([
                'itemtype' => \State::getType(),
                'items_id' => $states_id,
                'visible_itemtype' => Computer::getType(),
                'is_visible' => 1,
            ])
        );
        $this->assertTrue(
            $statevisibility->getFromDBByCrit([
                'itemtype' => \State::getType(),
                'items_id' => $states_id,
                'visible_itemtype' => Phone::getType(),
                'is_visible' => 1,
            ])
        );
        $this->assertFalse(
            $statevisibility->getFromDBByCrit([
                'itemtype' => \State::getType(),
                'items_id' => $states_id,
                'visible_itemtype' => Printer::getType(),
                'is_visible' => 0,
            ])
        );

        $this->assertTrue(
            $state->update([
                'id' => $states_id,
                'is_visible_computer' => '0',
                'is_visible_printer' => '1',
            ])
        );
        $visibilities = $statevisibility->find(['itemtype' => \State::getType(), 'items_id' => $states_id]);
        $this->assertCount(3, $visibilities);
        $visibilities = $statevisibility->find(['itemtype' => \State::getType(), 'items_id' => $states_id, 'is_visible' => 1]);
        $this->assertCount(2, $visibilities);
        $this->assertTrue(
            $statevisibility->getFromDBByCrit([
                'itemtype' => \State::getType(),
                'items_id' => $states_id,
                'visible_itemtype' => Computer::getType(),
                'is_visible' => 0,
            ])
        );
        $this->assertTrue(
            $statevisibility->getFromDBByCrit([
                'itemtype' => \State::getType(),
                'items_id' => $states_id,
                'visible_itemtype' => Phone::getType(),
                'is_visible' => 1,
            ])
        );
        $this->assertTrue(
            $statevisibility->getFromDBByCrit([
                'itemtype' => \State::getType(),
                'items_id' => $states_id,
                'visible_itemtype' => Printer::getType(),
                'is_visible' => 1,
            ])
        );

        $this->assertTrue($state->getFromDB($states_id));
        $this->assertEquals('Test computer and phone', $state->fields['name']);

        $expected_values = [];
        // Default values
        foreach ($CFG_GLPI['state_types'] as $type) {
            $expected_values['is_visible_' . strtolower($type)] = 0;
        }
        $expected_values['is_visible_computer'] = 0;
        $expected_values['is_visible_phone']    = 1;
        $expected_values['is_visible_printer']  = 1;
        foreach ($expected_values as $field => $expected_value) {
            $this->assertSame($expected_value, $state->fields[$field]);
        }
    }

    public function testHasFeature(): void
    {
        global $CFG_GLPI;

        foreach ($CFG_GLPI['state_types'] as $itemtype) {
            $this->assertTrue(
                is_a($itemtype, StateInterface::class, true),
                $itemtype . ' must implement ' . StateInterface::class
            );
        }
    }

    public function testRegisteredTypes(): void
    {
        global $CFG_GLPI, $DB;

        foreach ($CFG_GLPI['state_types'] as $itemtype) {
            $this->assertTrue(
                $DB->fieldExists($itemtype::getTable(), 'states_id'),
                $itemtype . ' should have a `states_id` field.'
            );
        }

        foreach ($DB->listTables() as $table_data) {
            $table_name = $table_data['TABLE_NAME'];
            $classname  = getItemTypeForTable($table_name);

            if (
                $classname === \State::class
                || !is_a($classname, CommonDBTM::class, true)
                || (new ReflectionClass($classname))->isAbstract()
            ) {
                continue;
            }

            $has_field  = $DB->fieldExists($table_name, 'states_id');
            if ($has_field) {
                $this->assertContains(
                    $classname,
                    $CFG_GLPI['state_types'],
                    $classname . ' should be declared in `$CFG_GLPI[\'state_types\']`.'
                );
            } else {
                $this->assertNotContains(
                    $classname,
                    $CFG_GLPI['state_types'],
                    $classname . ' should not be declared in `$CFG_GLPI[\'state_types\']`.'
                );
            }
        }
    }

    public function testIsStateVisible(): void
    {
        global $CFG_GLPI;

        $itemtype = $CFG_GLPI['state_types'][0];

        $state = new \State();
        $states_id = $state->add([
            'name' => 'Test computer and phone',
            'is_visible_' . strtolower($itemtype) => '1',
        ]);
        $this->assertGreaterThan(0, $states_id);

        $item = new $itemtype();
        $this->assertTrue(method_exists($itemtype, 'isStateVisible'), $itemtype . ' misses isStateVisible() method!');
        $this->assertTrue($item->isStateVisible($states_id));

        unset($CFG_GLPI['state_types'][0]);
        $this->assertTrue(method_exists($itemtype, 'isStateVisible'), $itemtype . ' misses isStateVisible() method!');

        $this->assertFalse($item->isStateVisible($states_id));
    }

    public function testGetStateVisibilityCriteria(): void
    {
        global $CFG_GLPI;

        $itemtype = $CFG_GLPI['state_types'][0];

        $item = new $itemtype();
        $this->assertSame(
            [
                'LEFT JOIN' => [
                    DropdownVisibility::getTable() => [
                        'ON' => [
                            DropdownVisibility::getTable() => 'items_id',
                            \State::getTable() => 'id', [
                                'AND' => [
                                    DropdownVisibility::getTable() . '.itemtype' => \State::getType(),
                                ],
                            ],
                        ],
                    ],
                ],
                'WHERE' => [
                    DropdownVisibility::getTable() . '.itemtype' => \State::getType(),
                    DropdownVisibility::getTable() . '.visible_itemtype' => $itemtype,
                    DropdownVisibility::getTable() . '.is_visible' => 1,
                ],
            ],
            $item->getStateVisibilityCriteria()
        );
    }

    public function testShowSummary()
    {
        $this->login('glpi', 'glpi');

        // Create a state
        $state = $this->createItem(\State::class, ['name' => 'Test State', 'entities_id' => 0]);

        // Create items linked to this state
        $this->createItem(Computer::class, ['name' => 'Computer with state', 'states_id' => $state->getID(), 'entities_id' => 0]);
        $this->createItem(\Monitor::class, ['name' => 'Monitor with state', 'states_id' => $state->getID(), 'entities_id' => 0]);
        $this->createItem(
            'Glpi\\CustomAsset\\Test01Asset',
            [
                'name' => 'Custom asset with state',
                'states_id' => $state->getID(),
                'entities_id' => 0,
            ]
        );

        $criteria = [
            [
                'field' => "31",
                'searchtype' => 'contains',
                'value' => '$$$$' . $state->getID(),
            ],
        ];

        // Search all assets with this state
        $data = \Search::getDatas(\AllAssets::class, [
            "criteria" => $criteria,
        ]);

        // There should be 3 items with this state
        $this->assertSame(3, $data['data']['totalcount']);
        foreach ($data['data']['rows'] as $row) {
            $raw = $row['raw'];
            $this->assertTrue(array_key_exists('ITEM_AllAssets_31', $raw));
        }
    }

    public function testVisibilityIsAddedOnCustomAssetCreation(): void
    {
        // --- arrange - create a state
        $this->login();
        $state = $this->createItem(
            \State::class,
            $this->getMinimalCreationInput(\State::class),
        );

        // --- act - create a custom asset (asset definition)
        $custom_asset = $this->initAssetDefinition();

        // --- assert - state visibility associated to custom asset
        $this->assertEquals(1, countElementsInTable(
            DropdownVisibility::getTable(),
            ['itemtype' => \State::getType(), 'items_id' => $state->getID(), 'visible_itemtype' => $custom_asset->getAssetClassName()],
        ));

    }

    public function testDropdownGetDropdownValueCombinesMultipleVisibilityCriteriaWithOr(): void
    {
        // getDropdownValue() used to collapse a list of per-itemtype OR'd conditions
        // (see Glpi\Inventory\Conf::showConfigForm()) into just the last one via array_merge().
        $this->login();

        $entities_id = $this->getTestRootEntity(true);

        $state_computer_only = $this->createItem(\State::class, [
            'name' => __FUNCTION__ . ' computer only',
            'entities_id' => $entities_id,
            'is_visible_computer' => 1,
            'is_visible_phone' => 0,
        ]);
        $state_phone_only = $this->createItem(\State::class, [
            'name' => __FUNCTION__ . ' phone only',
            'entities_id' => $entities_id,
            'is_visible_computer' => 0,
            'is_visible_phone' => 1,
        ]);
        $state_neither = $this->createItem(\State::class, [
            'name' => __FUNCTION__ . ' neither',
            'entities_id' => $entities_id,
            'is_visible_computer' => 0,
            'is_visible_phone' => 0,
        ]);

        // Mirrors the exact pattern used in Glpi\Inventory\Conf::showConfigForm().
        $condition = [
            (new Computer())->getStateVisibilityCriteria(),
            (new Phone())->getStateVisibilityCriteria(),
        ];
        $condition_key = Dropdown::addNewCondition($condition);

        $results = Dropdown::getDropdownValue([
            'itemtype'            => \State::getType(),
            'display_emptychoice' => 0,
            'condition'           => $condition_key,
            '_idor_token'         => Session::getNewIDORToken(\State::getType(), ['condition' => $condition_key]),
        ], false)['results'];

        // Results are grouped by entity (single optgroup here, since all test states
        // belong to the same entity).
        $names = array_column($results[0]['children'] ?? [], 'text');
        $this->assertContains($state_computer_only->fields['name'], $names);
        $this->assertContains($state_phone_only->fields['name'], $names);
        $this->assertNotContains($state_neither->fields['name'], $names);
    }
}
