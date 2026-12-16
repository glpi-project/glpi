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

use Glpi\Asset\Capacity;
use Glpi\Asset\Capacity\HasNetworkPortCapacity;
use Glpi\Features\Clonable;
use Glpi\Socket;
use Glpi\Tests\DbTestCase;
use NetworkPort;
use NetworkPortEthernet;
use Toolbox;

class NetworkPortTest extends DbTestCase
{
    public function testRelatedItemHasTab()
    {
        global $CFG_GLPI;

        $this->initAssetDefinition(capacities: [new Capacity(name: HasNetworkPortCapacity::class)]);

        $this->login(); // tab will be available only if corresponding right is available in the current session

        foreach ($CFG_GLPI['networkport_types'] as $itemtype) {
            $item = $this->createItem(
                $itemtype,
                $this->getMinimalCreationInput($itemtype)
            );

            $tabs = $item->defineAllTabs();
            $this->assertArrayHasKey('NetworkPort$1', $tabs, $itemtype);
        }
    }

    public function testRelatedItemCloneRelations()
    {
        global $CFG_GLPI;

        $this->initAssetDefinition(capacities: [new Capacity(name: HasNetworkPortCapacity::class)]);

        foreach ($CFG_GLPI['networkport_types'] as $itemtype) {
            if (!Toolbox::hasTrait($itemtype, Clonable::class)) {
                continue;
            }

            $item = \getItemForItemtype($itemtype);
            $this->assertContains(NetworkPort::class, $item->getCloneRelations(), $itemtype);
        }
    }

    public function testAddSimpleNetworkPort()
    {
        $this->login();

        $computer1 = getItemByTypeName('Computer', '_test_pc01');
        $networkport = new NetworkPort();

        // Be sure added
        $nb_log = (int) countElementsInTable('glpi_logs');
        $new_id = $networkport->add([
            'items_id'           => $computer1->getID(),
            'itemtype'           => 'Computer',
            'entities_id'        => $computer1->fields['entities_id'],
            'is_recursive'       => 0,
            'logical_number'     => 1,
            'mac'                => '00:24:81:eb:c6:d0',
            'instantiation_type' => 'NetworkPortEthernet',
            'name'               => 'eth1',
        ]);
        $this->assertGreaterThan(0, (int) $new_id);
        $this->assertGreaterThan($nb_log, (int) countElementsInTable('glpi_logs'));

        // check data in db
        $all_netports = getAllDataFromTable('glpi_networkports', ['ORDER' => 'id']);
        $current_networkport = end($all_netports);
        unset($current_networkport['id']);
        unset($current_networkport['date_mod']);
        unset($current_networkport['date_creation']);
        $expected = [
            'items_id' => $computer1->getID(),
            'itemtype' => 'Computer',
            'entities_id' => $computer1->fields['entities_id'],
            'is_recursive' => 0,
            'logical_number' => 1,
            'name' => 'eth1',
            'instantiation_type' => 'NetworkPortEthernet',
            'mac' => '00:24:81:eb:c6:d0',
            'comment' => null,
            'is_deleted' => 0,
            'is_dynamic' => 0,
            'ifmtu' => 0,
            'ifspeed' => 0,
            'ifinternalstatus' => null,
            'ifconnectionstatus' => 0,
            'iflastchange' => null,
            'ifinbytes' => 0,
            'ifinerrors' => 0,
            'ifoutbytes' => 0,
            'ifouterrors' => 0,
            'ifstatus' => null,
            'ifdescr' => null,
            'ifalias' => null,
            'portduplex' => null,
            'trunk' => 0,
            'lastup' => null,
        ];
        $this->assertSame($expected, $current_networkport);

        $all_netportethernets = getAllDataFromTable('glpi_networkportethernets', ['ORDER' => 'id']);
        $networkportethernet = end($all_netportethernets);
        $this->assertFalse($networkportethernet);

        // be sure added and have no logs
        $nb_log = (int) countElementsInTable('glpi_logs');
        $new_id = $networkport->add([
            'items_id'           => $computer1->getID(),
            'itemtype'           => 'Computer',
            'entities_id'        => $computer1->fields['entities_id'],
            'logical_number'     => 2,
            'mac'                => '00:24:81:eb:c6:d1',
            'instantiation_type' => 'NetworkPortEthernet',
        ], [], false);
        $this->assertGreaterThan(0, (int) $new_id);
        $this->assertSame($nb_log, (int) countElementsInTable('glpi_logs'));
    }

    public function testAddCompleteNetworkPort()
    {
        $this->login();

        $computer1 = getItemByTypeName('Computer', '_test_pc01');

        // Do some installations
        $networkport = new NetworkPort();

        // Be sure added
        $nb_log = (int) countElementsInTable('glpi_logs');
        $new_id = $networkport->add([
            'items_id'                    => $computer1->getID(),
            'itemtype'                    => 'Computer',
            'entities_id'                 => $computer1->fields['entities_id'],
            'is_recursive'                => 0,
            'logical_number'              => 3,
            'mac'                         => '00:24:81:eb:c6:d2',
            'instantiation_type'          => 'NetworkPortEthernet',
            'name'                        => 'em3',
            'comment'                     => 'Comment me!',
            'items_devicenetworkcards_id' => 0,
            'type'                        => 'T',
            'speed'                       => 1000,
            'speed_other_value'           => '',
            'NetworkName_name'            => 'test1',
            'NetworkName_comment'         => 'test1 comment',
            'NetworkName_fqdns_id'        => 0,
            'NetworkName__ipaddresses'    => ['-1' => '192.168.20.1'],
            '_create_children'            => true, // automatically add instancation, networkname and ipadresses
        ]);
        $this->assertGreaterThan(0, $new_id);
        $this->assertGreaterThan($nb_log, (int) countElementsInTable('glpi_logs'));

        // check data in db
        // 1 -> NetworkPortEthernet
        $all_netportethernets = getAllDataFromTable('glpi_networkportethernets', ['ORDER' => 'id']);
        $networkportethernet = end($all_netportethernets);
        unset($networkportethernet['id']);
        unset($networkportethernet['date_mod']);
        unset($networkportethernet['date_creation']);
        $expected = [
            'networkports_id'             => $new_id,
            'items_devicenetworkcards_id' => 0,
            'type'                        => 'T',
            'speed'                       => 1000,
        ];
        $this->assertSame($expected, $networkportethernet);

        // 2 -> NetworkName
        $all_networknames = getAllDataFromTable('glpi_networknames', ['ORDER' => 'id']);
        $networkname = end($all_networknames);
        $networknames_id = $networkname['id'];
        unset($networkname['id']);
        unset($networkname['date_mod']);
        unset($networkname['date_creation']);
        $expected = [
            'entities_id'   => $computer1->fields['entities_id'],
            'items_id'      => $new_id,
            'itemtype'      => 'NetworkPort',
            'name'          => 'test1',
            'comment'       => 'test1 comment',
            'fqdns_id'      => 0,
            'ipnetworks_id' => 0,
            'is_deleted'    => 0,
            'is_dynamic'    => 0,
        ];
        $this->assertSame($expected, $networkname);

        // 3 -> IPAddress
        $all_ipadresses = getAllDataFromTable('glpi_ipaddresses', ['ORDER' => 'id']);
        $ipadress = end($all_ipadresses);
        unset($ipadress['id']);
        unset($ipadress['date_mod']);
        unset($ipadress['date_creation']);
        $expected = [
            'entities_id'  => $computer1->fields['entities_id'],
            'items_id'     => $networknames_id,
            'itemtype'     => 'NetworkName',
            'version'      => 4,
            'name'         => '192.168.20.1',
            'binary_0'     => 0,
            'binary_1'     => 0,
            'binary_2'     => 65535,
            'binary_3'     => 3232240641,
            'is_deleted'   => 0,
            'is_dynamic'   => 0,
            'mainitems_id' => $computer1->getID(),
            'mainitemtype' => 'Computer',
        ];
        $this->assertSame($expected, $ipadress);

        // be sure added and have no logs
        $nb_log = (int) countElementsInTable('glpi_logs');
        $new_id = $networkport->add([
            'items_id'                    => $computer1->getID(),
            'itemtype'                    => 'Computer',
            'entities_id'                 => $computer1->fields['entities_id'],
            'is_recursive'                => 0,
            'logical_number'              => 4,
            'mac'                         => '00:24:81:eb:c6:d4',
            'instantiation_type'          => 'NetworkPortEthernet',
            'name'                        => 'em4',
            'comment'                     => 'Comment me!',
            'sockets_id'                => 0,
            'items_devicenetworkcards_id' => 0,
            'type'                        => 'T',
            'speed'                       => 1000,
            'speed_other_value'           => '',
            'NetworkName_name'            => 'test2',
            'NetworkName_fqdns_id'        => 0,
            'NetworkName__ipaddresses'    => ['-1' => '192.168.20.2'],
        ], [], false);
        $this->assertGreaterThan(0, (int) $new_id);
        $this->assertSame($nb_log, (int) countElementsInTable('glpi_logs'));
    }

    public function testClone()
    {
        $this->login();

        $date = date('Y-m-d H:i:s');
        $_SESSION['glpi_currenttime'] = $date;

        $computer1 = getItemByTypeName('Computer', '_test_pc01');

        // Do some installations
        $networkport = new NetworkPort();

        // Be sure added
        $nb_log = (int) countElementsInTable('glpi_logs');
        $new_id = $networkport->add([
            'items_id'                    => $computer1->getID(),
            'itemtype'                    => 'Computer',
            'entities_id'                 => $computer1->fields['entities_id'],
            'is_recursive'                => 0,
            'logical_number'              => 3,
            'mac'                         => '00:24:81:eb:c6:d2',
            'instantiation_type'          => 'NetworkPortEthernet',
            'name'                        => 'em3',
            'comment'                     => 'Comment me!',
            'sockets_id'                => 0,
            'items_devicenetworkcards_id' => 0,
            'type'                        => 'T',
            'speed'                       => 1000,
            'speed_other_value'           => '',
            'NetworkName_name'            => 'test1',
            'NetworkName_comment'         => 'test1 comment',
            'NetworkName_fqdns_id'        => 0,
            'NetworkName__ipaddresses'    => ['-1' => '192.168.20.1'],
            '_create_children'            => true, // automatically add instancation, networkname and ipadresses
        ]);
        $this->assertGreaterThan(0, $new_id);
        $this->assertGreaterThan($nb_log, (int) countElementsInTable('glpi_logs'));

        // Test item cloning
        $added = $networkport->clone();
        $this->assertGreaterThan(0, (int) $added);

        $clonedNetworkport = new NetworkPort();
        $this->assertTrue($clonedNetworkport->getFromDB($added));

        $fields = $networkport->fields;

        // Check the networkport values. Id and dates must be different, everything else must be equal
        foreach ($fields as $k => $v) {
            switch ($k) {
                case 'id':
                    $this->assertNotEquals(
                        $networkport->getField($k),
                        $clonedNetworkport->getField($k)
                    );
                    break;
                case 'date_mod':
                case 'date_creation':
                    $dateClone = new \DateTime($clonedNetworkport->getField($k));
                    $expectedDate = new \DateTime($date);
                    $this->assertEquals($expectedDate, $dateClone);
                    break;
                case 'name':
                    $this->assertEquals("{$networkport->getField($k)} (copy)", $clonedNetworkport->getField($k));
                    break;
                default:
                    $this->assertEquals($networkport->getField($k), $clonedNetworkport->getField($k));
            }
        }

        $instantiation = $networkport->getInstantiation();
        $clonedInstantiation = $clonedNetworkport->getInstantiation();
        $instantiationFields = $networkport->fields;

        // Check the networkport instantiation values. Id, networkports_id and dates must be different, everything else must be equal
        foreach ($fields as $k => $v) {
            switch ($k) {
                case 'id':
                    $this->assertNotEquals(
                        $instantiation->getField($k),
                        $clonedInstantiation->getField($k)
                    );
                    break;
                case 'networkports_id':
                    $this->assertNotEquals(
                        $instantiation->getField($k),
                        $clonedInstantiation->getField($k)
                    );
                    $this->assertEquals($clonedNetworkport->getID(), $clonedInstantiation->getField($k));
                    break;
                case 'date_mod':
                case 'date_creation':
                    $dateClone = new \DateTime($clonedInstantiation->getField($k));
                    $expectedDate = new \DateTime($date);
                    $this->assertEquals($expectedDate, $dateClone);
                    break;
                default:
                    $this->assertEquals($instantiation->getField($k), $clonedInstantiation->getField($k));
            }
        }
    }

    public function testClearSavedInputAfterUpdate()
    {
        $this->login();

        // Check that there is no saveInput already
        if (isset($_SESSION['saveInput']) && is_array($_SESSION['saveInput'])) {
            $this->assertArrayNotHasKey(NetworkPort::class, $_SESSION['saveInput']);
        }
        $computer1 = getItemByTypeName('Computer', '_test_pc01');
        $networkport = new NetworkPort();

        // Be sure added
        $np_id = $networkport->add([
            'items_id'           => $computer1->getID(),
            'itemtype'           => 'Computer',
            'entities_id'        => $computer1->fields['entities_id'],
            'is_recursive'       => 0,
            'logical_number'     => 5,
            'mac'                => '00:24:81:eb:c6:d5',
            'instantiation_type' => 'NetworkPortEthernet',
            'name'               => 'eth1',
        ]);
        $this->assertGreaterThan(0, (int) $np_id);

        $result = $networkport->update([
            'id'                 => $np_id,
            'comment'            => 'test',
        ]);
        $this->assertTrue($result);

        // Check that there is no savedInput after update
        if (isset($_SESSION['saveInput']) && is_array($_SESSION['saveInput'])) {
            $this->assertArrayNotHasKey(NetworkPort::class, $_SESSION['saveInput']);
        }
    }

    public function testShowForItem()
    {
        $this->login();

        $computer1 = getItemByTypeName('Computer', '_test_pc01');
        $netport = new NetworkPort();

        // Add a network port
        $np_id = $netport->add([
            'items_id'           => $computer1->getID(),
            'itemtype'           => 'Computer',
            'entities_id'        => $computer1->fields['entities_id'],
            'is_recursive'       => 0,
            'logical_number'     => 6,
            'mac'                => '00:24:81:eb:c6:d6',
            'instantiation_type' => 'NetworkPortEthernet',
            'name'               => 'eth1',
        ]);
        $this->assertGreaterThan(0, (int) $np_id);

        // Display all columns
        $so = $netport->rawSearchOptions();
        $displaypref = new \DisplayPreference();
        $so_display = [];
        foreach ($so as $column) {
            if (isset($column['field'])) {
                $input = [
                    'itemtype' => 'NetworkPort',
                    'users_id' => \Session::getLoginUserID(),
                    'num' => $column['id'],
                ];
                $this->assertGreaterThan(0, (int) $displaypref->add($input));
                $so_display[] = $column;
            }
        }

        // Check that all columns are displayed and correct values
        foreach (['showForItem', 'displayTabContentForItem'] as $method) {
            ob_start();
            NetworkPort::$method($computer1);
            $result = ob_get_clean();
            foreach ($so_display as $column) {
                $this->assertStringContainsString($column['name'], $result);
                if (isset($netport->fields[$column['field']])) {
                    $this->assertStringContainsString((string) $netport->fields[$column['field']], $result);
                }
            }
        }
    }

    public function testShowForItemDisplaysLinkedSocket()
    {
        $this->login();

        $computer = getItemByTypeName('Computer', '_test_pc01');

        // Add a network port with a linked socket
        $networkport = new NetworkPort();
        $np_id = $networkport->add([
            'items_id'                    => $computer->getID(),
            'itemtype'                    => 'Computer',
            'entities_id'                 => $computer->fields['entities_id'],
            'is_recursive'                => 0,
            'logical_number'              => 7,
            'mac'                         => '00:24:81:eb:c6:d7',
            'instantiation_type'          => 'NetworkPortEthernet',
            'name'                        => 'eth_socket',
            'items_devicenetworkcards_id' => 0,
            'type'                        => 'T',
            'speed'                       => 1000,
            '_create_children'            => true,
        ]);
        $this->assertGreaterThan(0, (int) $np_id);

        $socket = new Socket();
        $sockets_id = $socket->add([
            'name'        => 'socket_1',
            'items_id'    => '',
            'itemtype'    => '',
        ]);
        $this->assertGreaterThan(0, (int) $sockets_id);

        $ethernetPort = new NetworkPortEthernet();
        $this->assertTrue($ethernetPort->getFromDBByCrit(['networkports_id' => $np_id]));
        $this->assertTrue($ethernetPort->update([
            'id'               => $ethernetPort->getID(),
            'sockets_id'       => $sockets_id,
            'networkports_id'  => $np_id,
        ]));

        // Add the socket display preference (option 9)
        $displaypref = new \DisplayPreference();
        $this->assertGreaterThan(0, (int) $displaypref->add([
            'itemtype' => 'NetworkPort',
            'users_id' => \Session::getLoginUserID(),
            'num'      => 9,
        ]));

        foreach (['showForItem', 'displayTabContentForItem'] as $method) {
            ob_start();
            NetworkPort::$method($computer);
            $result = ob_get_clean();
            $this->assertStringContainsString(Socket::getTypeName(1), $result);
            $this->assertStringContainsString('socket_1', $result);
        }

        // Check that the search engine can filter by the linked socket (option 9).
        // This tests the JOIN between glpi_networkports and glpi_sockets, which is
        // the actual fix for filtering/sorting by socket.
        $data = \Search::getDatas('NetworkPort', [
            'criteria' => [
                ['field' => 9, 'searchtype' => 'contains', 'value' => 'socket_1'],
            ],
        ], [9]);
        $this->assertGreaterThan(0, $data['data']['totalcount']);
    }

    public function testUpdateWithoutSocketKeepsLinkedSocket()
    {
        $this->login();

        $computer = getItemByTypeName(\Computer::class, '_test_pc01');

        $np_id = $this->createItem(NetworkPort::class, [
            'items_id'           => $computer->getID(),
            'itemtype'           => \Computer::class,
            'entities_id'        => $computer->fields['entities_id'],
            'logical_number'     => 8,
            'mac'                => '00:24:81:eb:c6:d8',
            'instantiation_type' => NetworkPortEthernet::class,
            'name'               => 'eth_keep_socket',
            'items_devicenetworkcards_id' => 0,
            'type'               => 'T',
            'speed'              => 100,
            '_create_children'   => true,
        ], ['items_devicenetworkcards_id', 'type', 'speed'])->getID();

        $sockets_id = $this->createItem(Socket::class, [
            'name' => 'socket_keep',
        ])->getID();

        $ethernet_port = new NetworkPortEthernet();
        $this->assertTrue($ethernet_port->getFromDBByCrit(['networkports_id' => $np_id]));
        $this->assertTrue($ethernet_port->update([
            'id'              => $ethernet_port->getID(),
            'networkports_id' => $np_id,
            'sockets_id'      => $sockets_id,
        ]));

        $socket = new Socket();
        $this->assertTrue($socket->getFromDB($sockets_id));
        $this->assertSame($np_id, $socket->fields['networkports_id']);

        // An update that does not provide the socket (e.g. done by the inventory) must keep it
        $this->assertTrue($ethernet_port->update([
            'id'              => $ethernet_port->getID(),
            'networkports_id' => $np_id,
            'speed'           => 1000,
        ]));
        $this->assertTrue($socket->getFromDB($sockets_id));
        $this->assertSame($np_id, $socket->fields['networkports_id']);

        // Explicitly unsetting the socket (e.g. from the form) still disconnects it
        $this->assertTrue($ethernet_port->update([
            'id'              => $ethernet_port->getID(),
            'networkports_id' => $np_id,
            'sockets_id'      => 0,
        ]));
        $this->assertTrue($socket->getFromDB($sockets_id));
        $this->assertSame(0, $socket->fields['networkports_id']);
    }

    public function testCanViewItemWithoutGlobalReadRight()
    {
        $this->login();

        $computer = getItemByTypeName('Computer', '_test_pc01');

        $networkport = $this->createItem(
            NetworkPort::class,
            [
                'items_id'           => $computer->getID(),
                'itemtype'           => $computer->getType(),
                'entities_id'        => $computer->fields['entities_id'],
                'is_recursive'       => 0,
                'logical_number'     => 10,
                'mac'                => '00:00:00:aa:bb:c0',
                'instantiation_type' => NetworkPortEthernet::class,
                'name'               => 'eth_test_rights',
            ]
        );

        $this->assertTrue($networkport->canViewItem());

        $old_networking_right = $_SESSION['glpiactiveprofile']['networking'] ?? 0;
        $_SESSION['glpiactiveprofile']['networking'] = CREATE | UPDATE | DELETE | PURGE;

        $this->assertTrue(NetworkPort::canView());
        $this->assertTrue($networkport->canViewItem());

        $_SESSION['glpiactiveprofile']['networking'] = 0;

        $this->assertTrue(NetworkPort::canView());
        $this->assertTrue($networkport->canViewItem());

        $_SESSION['glpiactiveprofile']['networking'] = $old_networking_right;
    }
}
