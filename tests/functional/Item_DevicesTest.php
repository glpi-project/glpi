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
use DeviceHardDrive;
use DeviceProcessor;
use Entity;
use Glpi\Asset\Capacity;
use Glpi\Asset\Capacity\HasDevicesCapacity;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Features\Clonable;
use Glpi\Search\SearchOption;
use Glpi\Tests\DbTestCase;
use Item_DeviceHardDrive;
use Item_DeviceProcessor;
use Item_Devices;
use PHPUnit\Framework\Attributes\DataProvider;
use Session;
use Toolbox;

use function Safe\ob_get_clean;
use function Safe\ob_start;

class Item_DevicesTest extends DbTestCase
{
    public function testRelatedItemHasTab(): void
    {
        global $CFG_GLPI;

        $this->initAssetDefinition(capacities: [new Capacity(name: HasDevicesCapacity::class)]);

        $this->login(); // tab will be available only if corresponding right is available in the current session

        /** @var class-string<CommonDBTM> $itemtype */
        foreach ($CFG_GLPI['itemdevices_types'] as $itemtype) {
            $item = $this->createItem(
                $itemtype,
                $this->getMinimalCreationInput($itemtype)
            );

            $tabs = $item->defineAllTabs();
            $this->assertArrayHasKey('Item_Devices$1', $tabs, $itemtype);
        }
    }

    public function testRelatedItemCloneRelations(): void
    {
        global $CFG_GLPI;

        $this->initAssetDefinition(capacities: [new Capacity(name: HasDevicesCapacity::class)]);

        foreach ($CFG_GLPI['itemdevices_types'] as $itemtype) {
            if (!Toolbox::hasTrait($itemtype, Clonable::class)) {
                continue;
            }

            $item = \getItemForItemtype($itemtype);
            if (!$item instanceof CommonDBTM || !method_exists($item, 'getCloneRelations')) {
                $this->fail("$itemtype should be clonable.");
            }
            $this->assertContains(Item_Devices::class, $item->getCloneRelations(), $itemtype);
        }
    }

    /**
     * @return iterable<string, array{itemtype: string, expected: list<string>}>
     */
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

    /**
     * @param list<string> $expected
     */
    #[DataProvider('itemAffinitiesProvider')]
    public function testGetItemAffinities(string $itemtype, array $expected): void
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

    public function testDeviceItemsTabCounterMatchesVisibleItems(): void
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

    private function createComputer(string $entity_name): Computer
    {
        return $this->createItem(Computer::class, [
            'name'        => __FUNCTION__,
            'entities_id' => getItemByTypeName('Entity', $entity_name, true),
        ]);
    }

    private function createHardDrive(): DeviceHardDrive
    {
        return $this->createItem(DeviceHardDrive::class, [
            'designation'  => __FUNCTION__,
            'entities_id'  => $this->getTestRootEntity(true),
            'is_recursive' => 1,
        ]);
    }

    /**
     * Create a hard drive link in the given entity, attached to the given computer or left free.
     */
    private function createHardDriveLink(
        string $entity_name,
        ?Computer $owner,
        ?DeviceHardDrive $device = null
    ): Item_DeviceHardDrive {
        $device ??= $this->createHardDrive();

        return $this->createItem(Item_DeviceHardDrive::class, [
            'itemtype'            => $owner !== null ? Computer::class : '',
            'items_id'            => $owner?->getID() ?? 0,
            'deviceharddrives_id' => $device->getID(),
            'entities_id'         => getItemByTypeName('Entity', $entity_name, true),
            'serial'              => 'SN-' . $entity_name,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function getAddDevicesInput(Computer $computer, Item_DeviceHardDrive $link): array
    {
        return [
            'itemtype'                  => Computer::class,
            'items_id'                  => $computer->getID(),
            'devicetype'                => DeviceHardDrive::class,
            'devices_id'                => $link->fields['deviceharddrives_id'],
            'items_deviceharddrives_id' => [$link->getID()],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getUpdateAllInput(
        string $itemtype,
        int $items_id,
        Item_DeviceHardDrive $link,
        string $link_key = ''
    ): array {
        return [
            'itemtype' => $itemtype,
            'items_id' => $items_id,
            'value_DeviceHardDrive_' . $link->getID() . $link_key . '_serial' => 'changed',
        ];
    }

    public function testAddDevicesFromPOST(): void
    {
        $this->login();
        $link = $this->createHardDriveLink('_test_child_1', null);
        $computer = $this->createComputer('_test_child_1');
        $this->setEntity('_test_child_1', false);

        Item_Devices::addDevicesFromPOST($this->getAddDevicesInput($computer, $link));

        $this->assertTrue($link->getFromDB($link->getID()));
        $this->assertSame(Computer::class, $link->fields['itemtype']);
        $this->assertSame($computer->getID(), $link->fields['items_id']);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function addDevicesFromPOSTLinkProvider(): iterable
    {
        yield 'attached link from another entity' => ['_test_child_2', true];
        yield 'attached link from the same entity' => ['_test_child_1', true];
        yield 'free link from another entity' => ['_test_child_2', false];
    }

    #[DataProvider('addDevicesFromPOSTLinkProvider')]
    public function testAddDevicesFromPOSTLinks(string $entity_name, bool $attached): void
    {
        $this->login();
        $link = $this->createHardDriveLink($entity_name, $attached ? $this->createComputer($entity_name) : null);
        $computer = $this->createComputer('_test_child_1');
        $this->setEntity('_test_child_1', false);

        Item_Devices::addDevicesFromPOST($this->getAddDevicesInput($computer, $link));

        $fields = $link->fields;
        $this->assertTrue($link->getFromDB($link->getID()));
        $this->assertSame($fields['itemtype'], $link->fields['itemtype']);
        $this->assertSame($fields['items_id'], $link->fields['items_id']);
    }

    public function testAddDevicesFromPOSTItem(): void
    {
        $this->login();
        $link = $this->createHardDriveLink('_test_child_1', null);
        $computer = $this->createComputer('_test_child_2');
        $this->setEntity('_test_child_1', false);

        $this->expectException(AccessDeniedHttpException::class);
        Item_Devices::addDevicesFromPOST($this->getAddDevicesInput($computer, $link));
    }

    public function testUpdateAll(): void
    {
        $this->login();
        $computer = $this->createComputer('_test_child_1');
        $link = $this->createHardDriveLink('_test_child_1', $computer);
        $this->setEntity('_test_child_1', false);

        Item_Devices::updateAll($this->getUpdateAllInput(Computer::class, $computer->getID(), $link));

        $this->assertTrue($link->getFromDB($link->getID()));
        $this->assertSame('changed', $link->fields['serial']);
    }

    public function testUpdateAllFromDevice(): void
    {
        $this->login();
        $link = $this->createHardDriveLink('_test_child_2', null);
        $this->setEntity('_test_root_entity', false);

        Item_Devices::updateAll($this->getUpdateAllInput(DeviceHardDrive::class, $link->fields['deviceharddrives_id'], $link));

        $this->assertTrue($link->getFromDB($link->getID()));
        $this->assertSame('SN-_test_child_2', $link->fields['serial']);
    }

    public function testRecursiveLink(): void
    {
        $this->login();
        $device = $this->createHardDrive();
        // Links take the entity of the device
        $free_link = $this->createItem(Item_DeviceHardDrive::class, [
            'itemtype'            => '',
            'items_id'            => 0,
            'deviceharddrives_id' => $device->getID(),
        ]);
        $computer = $this->createComputer('_test_child_1');
        $attached_link = $this->createItem(Item_DeviceHardDrive::class, [
            'itemtype'            => Computer::class,
            'items_id'            => $computer->getID(),
            'deviceharddrives_id' => $device->getID(),
        ]);
        $this->setEntity('_test_child_1', false);

        Item_Devices::addDevicesFromPOST($this->getAddDevicesInput($computer, $free_link));
        Item_Devices::updateAll($this->getUpdateAllInput(Computer::class, $computer->getID(), $attached_link));

        $this->assertTrue($free_link->getFromDB($free_link->getID()));
        $this->assertSame($computer->getID(), $free_link->fields['items_id']);
        $this->assertTrue($attached_link->getFromDB($attached_link->getID()));
        $this->assertSame('changed', $attached_link->fields['serial']);
    }

    public function testUpdateAllLinkId(): void
    {
        $this->login();
        $computer = $this->createComputer('_test_child_1');
        $link = $this->createHardDriveLink('_test_child_1', $computer);
        $this->setEntity('_test_child_1', false);

        Item_Devices::updateAll($this->getUpdateAllInput(Computer::class, $computer->getID(), $link, 'x1'));

        $this->assertTrue($link->getFromDB($link->getID()));
        $this->assertSame('changed', $link->fields['serial']);
    }

    public function testAddDevicesFromPOSTItemId(): void
    {
        $this->login();
        $computer = $this->createComputer('_test_child_1');
        $link = $this->createHardDriveLink('_test_child_1', null);
        $this->setEntity('_test_child_1', false);

        Item_Devices::addDevicesFromPOST(
            ['items_id' => '0.' . $computer->getID()] + $this->getAddDevicesInput($computer, $link)
        );

        $this->assertTrue($link->getFromDB($link->getID()));
        $this->assertSame($computer->getID(), $link->fields['items_id']);
    }

    public function testAddDevicesItemId(): void
    {
        $this->login();
        $computer = $this->createComputer('_test_child_1');
        $device = $this->createHardDrive();
        $this->setEntity('_test_child_1', false);

        // @phpstan-ignore argument.type (a non-integer id is sent on purpose)
        (new Item_DeviceHardDrive())->addDevices(1, Computer::class, $computer->getID() . '.6', $device->getID());

        $this->assertSame(1, countElementsInTable(Item_DeviceHardDrive::getTable(), [
            'deviceharddrives_id' => $device->getID(),
            'itemtype'            => Computer::class,
            'items_id'            => $computer->getID(),
        ]));
    }

    public function testUpdateItem(): void
    {
        $this->login();
        $owner = $this->createComputer('_test_child_1');
        $link = $this->createHardDriveLink('_test_child_1', $owner);
        $computer = $this->createComputer('_test_child_1');
        $other_computer = $this->createComputer('_test_child_2');
        $this->setEntity('_test_child_1', false);
        // The update right on devices is enough to attach a device to another item
        $_SESSION['glpiactiveprofile']['device'] = READ | UPDATE;

        $this->assertFalse($link->update(['id' => $link->getID(), 'items_id' => $other_computer->getID()]));
        $this->hasSessionMessages(ERROR, [
            sprintf(
                'Cannot update item %s #%s: not enough right on the parent(s) item(s)',
                Item_DeviceHardDrive::getTypeName(1),
                $link->getID()
            ),
        ]);
        $this->assertTrue($link->getFromDB($link->getID()));
        $this->assertSame($owner->getID(), $link->fields['items_id']);

        $this->updateItem(Item_DeviceHardDrive::class, $link->getID(), ['items_id' => $computer->getID()]);

        $this->updateItem(Item_DeviceHardDrive::class, $link->getID(), ['items_id' => $owner->getID() . '.4'], ['items_id']);
        $this->assertTrue($link->getFromDB($link->getID()));
        $this->assertSame($owner->getID(), $link->fields['items_id']);
    }

    public function testAddDevicesFromPOSTNewDevicesItem(): void
    {
        $this->login();
        $computer = $this->createComputer('_test_child_1');
        $device = $this->createHardDrive();
        $this->setEntity('_test_child_1', false);
        $_SESSION['glpiactiveprofile']['computer'] = READ;

        $this->expectException(AccessDeniedHttpException::class);
        Item_Devices::addDevicesFromPOST([
            'itemtype'    => Computer::class,
            'items_id'    => $computer->getID(),
            'devicetype'  => DeviceHardDrive::class,
            'devices_id'  => $device->getID(),
            'new_devices' => 1,
        ]);
    }

    private function getUnaffectedDevicesDropdown(DeviceHardDrive $device): string
    {
        $_POST = [
            'itemtype' => DeviceHardDrive::class,
            'items_id' => $device->getID(),
        ];

        // isCommandLine() makes Session::canViewAllEntities() true under PHPUnit:
        // simulate a web request so that the entity restriction applies
        $GLOBALS['GLPI_IS_COMMAND_LINE'] = false;

        ob_start();
        try {
            include GLPI_ROOT . '/ajax/selectUnaffectedOrNewItem_Device.php';
        } finally {
            $output = ob_get_clean();
            $_POST = [];
            unset($GLOBALS['GLPI_IS_COMMAND_LINE']);
        }

        return $output;
    }

    public function testUnaffectedDevicesDropdown(): void
    {
        $this->login();
        $device = $this->createHardDrive();
        $this->createHardDriveLink('_test_child_1', null, $device);
        $this->createHardDriveLink('_test_child_2', null, $device);
        $this->setEntity('_test_child_1', false);

        $dropdown = $this->getUnaffectedDevicesDropdown($device);

        $this->assertStringContainsString('SN-_test_child_1', $dropdown);
        $this->assertStringNotContainsString('SN-_test_child_2', $dropdown);
    }

    public function testUnaffectedDevicesDropdownRight(): void
    {
        $this->login();
        $device = $this->createHardDrive();
        $_SESSION['glpiactiveprofile']['device'] = 0;

        $this->expectException(AccessDeniedHttpException::class);
        $this->getUnaffectedDevicesDropdown($device);
    }

    public function testUnaffectedDevicesDropdownDeniedForInaccessibleDevice(): void
    {
        $this->login();
        $device = $this->createItem(DeviceHardDrive::class, [
            'designation'  => __FUNCTION__,
            'entities_id'  => getItemByTypeName(Entity::class, '_test_child_2', true),
            'is_recursive' => 0,
        ]);
        $this->setEntity('_test_child_1', false);

        $this->expectException(AccessDeniedHttpException::class);
        $this->getUnaffectedDevicesDropdown($device);
    }

    public function testAddDevicesFromPOSTRejectsMismatchedDeviceLink(): void
    {
        $this->login();
        $root_entity_id = getItemByTypeName(Entity::class, '_test_root_entity', true);
        $computer = $this->createComputer('_test_root_entity');
        $device_a = $this->createHardDrive();
        $device_b = $this->createItem(DeviceHardDrive::class, [
            'designation'  => __FUNCTION__ . ' B',
            'entities_id'  => $root_entity_id,
            'is_recursive' => 1,
        ]);
        $link_a = $this->createHardDriveLink('_test_root_entity', null, $device_a);

        // Submitting link belonging to device A under selected device B must be rejected
        Item_Devices::addDevicesFromPOST([
            'itemtype'                  => Computer::class,
            'items_id'                  => $computer->getID(),
            'devicetype'                => DeviceHardDrive::class,
            'devices_id'                => $device_b->getID(),
            'items_deviceharddrives_id' => [$link_a->getID()],
        ]);
        $this->hasSessionMessages(ERROR, [
            'Some devices were not added because they do not match the selected device.',
        ]);
        $this->assertTrue($link_a->getFromDB($link_a->getID()));
        $this->assertSame('', $link_a->fields['itemtype']);
        $this->assertSame(0, (int) $link_a->fields['items_id']);

        // Submitting link belonging to device A under selected device A must succeed
        Item_Devices::addDevicesFromPOST([
            'itemtype'                  => Computer::class,
            'items_id'                  => $computer->getID(),
            'devicetype'                => DeviceHardDrive::class,
            'devices_id'                => $device_a->getID(),
            'items_deviceharddrives_id' => [$link_a->getID()],
        ]);
        $this->assertTrue($link_a->getFromDB($link_a->getID()));
        $this->assertSame(Computer::class, $link_a->fields['itemtype']);
        $this->assertSame($computer->getID(), (int) $link_a->fields['items_id']);
    }

    public function testAddDevicesFromPOSTRejectsMissingDeviceId(): void
    {
        $this->login();
        $computer = $this->createComputer('_test_root_entity');
        $device = $this->createHardDrive();
        $link = $this->createHardDriveLink('_test_root_entity', null, $device);

        Item_Devices::addDevicesFromPOST([
            'itemtype'                  => Computer::class,
            'items_id'                  => $computer->getID(),
            'devicetype'                => DeviceHardDrive::class,
            'devices_id'                => 0,
            'items_deviceharddrives_id' => [$link->getID()],
        ]);
        $this->hasSessionMessages(ERROR, [
            'Some devices were not added because they do not match the selected device.',
        ]);
        $this->assertTrue($link->getFromDB($link->getID()));
        $this->assertSame('', $link->fields['itemtype']);
        $this->assertSame(0, (int) $link->fields['items_id']);
    }
}
