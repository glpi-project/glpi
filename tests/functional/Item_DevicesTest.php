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
use DeviceProcessor;
use Entity;
use Glpi\Asset\Capacity;
use Glpi\Asset\Capacity\HasDevicesCapacity;
use Glpi\Features\Clonable;
use Glpi\Search\SearchOption;
use Glpi\Tests\DbTestCase;
use Item_DeviceProcessor;
use Item_Devices;
use PHPUnit\Framework\Attributes\DataProvider;
use Session;
use Toolbox;

class Item_DevicesTest extends DbTestCase
{
    public function testRelatedItemHasTab()
    {
        global $CFG_GLPI;

        $this->initAssetDefinition(capacities: [new Capacity(name: HasDevicesCapacity::class)]);

        $this->login(); // tab will be available only if corresponding right is available in the current session

        foreach ($CFG_GLPI['itemdevices_types'] as $itemtype) {
            $item = $this->createItem(
                $itemtype,
                $this->getMinimalCreationInput($itemtype)
            );

            $tabs = $item->defineAllTabs();
            $this->assertArrayHasKey('Item_Devices$1', $tabs, $itemtype);
        }
    }

    public function testRelatedItemCloneRelations()
    {
        global $CFG_GLPI;

        $this->initAssetDefinition(capacities: [new Capacity(name: HasDevicesCapacity::class)]);

        foreach ($CFG_GLPI['itemdevices_types'] as $itemtype) {
            if (!Toolbox::hasTrait($itemtype, Clonable::class)) {
                continue;
            }

            $item = \getItemForItemtype($itemtype);
            $this->assertContains(Item_Devices::class, $item->getCloneRelations(), $itemtype);
        }
    }

    public static function itemAffinitiesProvider(): iterable
    {
        yield 'Computer' => [
            'itemtype' => 'Computer',
            'expected' => [
                'Item_DeviceMotherboard',
                'Item_DeviceFirmware',
                'Item_DeviceProcessor',
                'Item_DeviceMemory',
                'Item_DeviceHardDrive',
                'Item_DeviceNetworkCard',
                'Item_DeviceDrive', // no config, matched due to the presence of `Computer` in $CFG_GLPI['itemdevices_itemaffinity']
                'Item_DeviceBattery',
                'Item_DeviceGraphicCard',
                'Item_DeviceSoundCard',
                'Item_DeviceControl', // no config, matched due to the presence of `Computer` in $CFG_GLPI['itemdevices_itemaffinity']
                'Item_DevicePci', // matches `*`
                'Item_DeviceCase',
                'Item_DevicePowerSupply',
                'Item_DeviceGeneric', // matches `*`
                'Item_DeviceSimcard',
                'Item_DeviceSensor',
                'Item_DeviceCamera',
            ],
        ];

        yield 'Printer' => [
            'itemtype' => 'Printer',
            'expected' => [
                'Item_DeviceFirmware',
                'Item_DeviceMemory',
                'Item_DeviceHardDrive',
                'Item_DeviceNetworkCard',
                'Item_DeviceBattery',
                'Item_DeviceControl',
                'Item_DevicePci', // matches `*`
                'Item_DeviceGeneric', // matches `*`
                'Item_DeviceSimcard',
            ],
        ];

        yield 'Monitor' => [
            'itemtype' => 'Monitor',
            'expected' => [
            ],
        ];
    }

    #[DataProvider('itemAffinitiesProvider')]
    public function testGetItemAffinities(string $itemtype, array $expected)
    {
        $this->assertEqualsCanonicalizing($expected, Item_Devices::getItemAffinities($itemtype));
    }

    /**
     * Test that the default search result columns for Item_Device* include an itemlink to the device
     * @return void
     */
    public function testDeviceSearchHasItemlinkByDefault()
    {
        foreach (Item_Devices::getDeviceTypes() as $device_type) {
            $search_options = SearchOption::getOptionsForItemtype($device_type);
            $default_columns = SearchOption::getDefaultToView($device_type);
            $has_itemlink = false;
            $this->assertNotEmpty($default_columns, "Device type $device_type has no default search result columns");
            foreach ($default_columns as $column) {
                if (($search_options[$column]['datatype'] ?? '') === 'itemlink') {
                    $has_itemlink = true;
                    break;
                }
            }
            $this->assertTrue(
                $has_itemlink,
                "Device type $device_type does not have an itemlink in its default search result columns"
            );
        }
    }

    public function testDeviceItemsTabCounterMatchesVisibleItems()
    {
        $this->login();
        $_SESSION['glpishow_count_on_tabs'] = 1;

        $root_entity_id  = getItemByTypeName(Entity::class, '_test_root_entity', true);
        $child1_entity_id = getItemByTypeName(Entity::class, '_test_child_1', true);

        $device = $this->createItem(DeviceProcessor::class, [
            'designation'  => __FUNCTION__,
            'entities_id'  => $root_entity_id,
            'is_recursive' => 1,
        ]);
        $computer = $this->createItem(Computer::class, [
            'name'        => __FUNCTION__ . ' computer',
            'entities_id' => $child1_entity_id,
        ]);
        $this->createItems(Item_DeviceProcessor::class, [
            [
                'itemtype'            => Computer::class,
                'items_id'            => $computer->getID(),
                'deviceprocessors_id' => $device->getID(),
                'entities_id'         => $child1_entity_id,
            ],
            [
                'itemtype'            => '',
                'items_id'            => 0,
                'deviceprocessors_id' => $device->getID(),
                'entities_id'         => $child1_entity_id,
            ],
        ]);

        $expectations = [
            ['_test_root_entity', true, 2],
            ['_test_child_1', false, 2],
            ['_test_child_2', false, 0],
        ];
        foreach ($expectations as [$entity_name, $subtree, $expected_count]) {
            $this->setEntity($entity_name, $subtree);

            $this->assertSame(
                Item_DeviceProcessor::createTabEntry(_n('Item', 'Items', Session::getPluralNumber()), $expected_count, DeviceProcessor::class),
                (new Item_DeviceProcessor())->getTabNameForItem($device),
                $entity_name
            );

            ob_start();
            Item_DeviceProcessor::showForItem($device);
            $list = ob_get_clean();
            if ($expected_count > 0) {
                $this->assertStringContainsString($computer->getName(), $list, $entity_name);
            } else {
                $this->assertStringNotContainsString($computer->getName(), $list, $entity_name);
            }
        }
    }
}
