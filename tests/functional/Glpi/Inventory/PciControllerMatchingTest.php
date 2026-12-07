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

namespace tests\units\Glpi\Inventory;

use Closure;
use Glpi\Inventory\Asset\NetworkCard;
use Glpi\Inventory\Conf;
use Glpi\Inventory\Inventory;
use Glpi\Tests\InventoryTestCase;

class PciControllerMatchingTest extends InventoryTestCase
{
    public function testInventoryMatchesAndExcludesWindowsControllersByInstance(): void
    {
        // The two physical interfaces come from GLPI Agent's loadbalance WMI sample.
        // The controller records use the captured instance IDs and the names from pci.ids.
        $xml = <<<'XML'
            <REQUEST>
              <DEVICEID>windows-pci-controller-instances</DEVICEID>
              <QUERY>INVENTORY</QUERY>
              <CONTENT>
                <VERSIONCLIENT>GLPI-Agent_v1.22-dev</VERSIONCLIENT>
                <HARDWARE><NAME>Windows PCI controllers</NAME></HARDWARE>
                <CONTROLLERS>
                  <NAME>NetXtreme BCM5720 Gigabit Ethernet PCIe</NAME>
                  <VENDORID>14e4</VENDORID>
                  <PRODUCTID>165f</PRODUCTID>
                  <PCISUBSYSTEMID>1028:05e5</PCISUBSYSTEMID>
                  <PNPDEVICEID>PCI\VEN_14E4&amp;DEV_165F&amp;SUBSYS_05E51028&amp;REV_00\000020474790784401</PNPDEVICEID>
                </CONTROLLERS>
                <CONTROLLERS>
                  <NAME>NetXtreme BCM5720 Gigabit Ethernet PCIe</NAME>
                  <VENDORID>14e4</VENDORID>
                  <PRODUCTID>165f</PRODUCTID>
                  <PCISUBSYSTEMID>1028:05e5</PCISUBSYSTEMID>
                  <PNPDEVICEID>PCI\VEN_14E4&amp;DEV_165F&amp;SUBSYS_05E51028&amp;REV_00\000020474790784200</PNPDEVICEID>
                </CONTROLLERS>
                <NETWORKS>
                  <DESCRIPTION>Ethernet</DESCRIPTION>
                  <MACADDR>20:47:47:90:78:42</MACADDR>
                  <MODEL>Broadcom NetXtreme Gigabit Ethernet</MODEL>
                  <PCIID>14E4:165F:05E5:1028</PCIID>
                  <PNPDEVICEID>PCI\VEN_14E4&amp;DEV_165F&amp;SUBSYS_05E51028&amp;REV_00\000020474790784200</PNPDEVICEID>
                  <TYPE>ethernet</TYPE>
                </NETWORKS>
                <NETWORKS>
                  <DESCRIPTION>Ethernet 2</DESCRIPTION>
                  <MACADDR>20:47:47:90:78:44</MACADDR>
                  <MODEL>Broadcom NetXtreme Gigabit Ethernet</MODEL>
                  <PCIID>14E4:165F:05E5:1028</PCIID>
                  <PNPDEVICEID>PCI\VEN_14E4&amp;DEV_165F&amp;SUBSYS_05E51028&amp;REV_00\000020474790784401</PNPDEVICEID>
                  <TYPE>ethernet</TYPE>
                </NETWORKS>
              </CONTENT>
            </REQUEST>
            XML;

        $this->assertStableTopologyOnReimport(
            fn() => $this->doInventory($xml, true),
            ['Ethernet' => '20:47:47:90:78:42', 'Ethernet 2' => '20:47:47:90:78:44'],
            0
        );
    }

    public function testInventoryKeepsControllerWhenCardIsDroppedForDuplicateMac(): void
    {
        $fixture = file_get_contents(GLPI_ROOT . '/tests/fixtures/inventories/computer_networkportwifi.json');
        $inventory = $this->doInventory(json_decode($fixture, flags: JSON_THROW_ON_ERROR));

        $computer = $inventory->getItem();
        $this->assertInstanceOf(\Computer::class, $computer);
        $criteria = ['itemtype' => \Computer::class, 'items_id' => $computer->getID()];

        $this->assertEmpty((new \Item_DeviceNetworkCard())->find($criteria));
        $this->assertCount(2, (new \Item_DeviceControl())->find($criteria), 'The Wi-Fi controller remains a standalone component.');
    }

    public function testInventoryKeepsUnmatchedControllerWithSameName(): void
    {
        $fixture = file_get_contents(self::INV_FIXTURES . 'computer_3.json');
        $inventory = json_decode($fixture, flags: JSON_THROW_ON_ERROR);
        $content = $inventory->content;
        $controllers = array_column($content->controllers, null, 'pcislot');
        $networks = array_column($content->networks, null, 'description');

        $ethernet_controller = $controllers['00:19.0'];
        $wifi_controller = $controllers['02:00.0'];
        $wifi_controller->name = $ethernet_controller->name;
        unset($ethernet_controller->pcislot, $wifi_controller->pcislot);

        $inventory->content = (object) [
            'versionclient' => $content->versionclient,
            'hardware' => $content->hardware,
            'bios' => $content->bios,
            'controllers' => [$ethernet_controller, $wifi_controller],
            'networks' => [$networks['enp0s25']],
        ];

        $this->assertImportedTopology(
            $this->doInventory($inventory),
            ['enp0s25' => 'b8:6b:23:e0:5c:81'],
            1
        );
    }

    public function testLegacyLookupSkipsControllerClaimedByPci(): void
    {
        $fixture = file_get_contents(self::INV_FIXTURES . 'computer_3.json');
        $content = json_decode($fixture, flags: JSON_THROW_ON_ERROR)->content;
        $controllers = array_column($content->controllers, null, 'pcislot');
        $networks = array_column($content->networks, null, 'description');

        $ethernet_controller = $controllers['00:19.0'];
        $wifi_controller = $controllers['02:00.0'];
        $wifi_controller->type = $ethernet_controller->type;
        $legacy_network = $networks['wlp2s0'];
        $legacy_network->description = $wifi_controller->type;
        unset($legacy_network->pcislot);

        $asset = new NetworkCard(new \Computer(), [$networks['enp0s25'], $legacy_network]);
        $asset->checkConf(new Conf());
        $asset->setExtraData(['controllers' => [$wifi_controller, $ethernet_controller]]);

        $cards = $asset->prepare();
        $this->assertSame(
            ['b8:6b:23:e0:5c:81' => 'Ethernet Connection I218-V', '30:3a:64:ee:65:88' => 'Wireless 3160'],
            array_column($cards, 'designation', 'mac')
        );
    }

    public function testPciEnrichmentKeepsNetworkCardRowForTheSameInstance(): void
    {
        $hardware_name = 'Broadcom NetXtreme Gigabit Ethernet #2';
        $mac = '20:47:47:90:78:44';
        $pnp_device_id = 'PCI\VEN_14E4&DEV_165F&SUBSYS_05E51028&REV_00\000020474790784401';
        $replacement_pnp_device_id = 'PCI\VEN_14E4&DEV_165F&SUBSYS_05E51028&REV_00\000020474790784200';
        $make_inventory = static function (string $description, ?string $pnp, bool $enriched = false) use ($hardware_name, $mac): \stdClass {
            $controller = ['name' => $hardware_name, 'type' => $description];
            $network = ['description' => $description, 'mac' => $mac, 'type' => 'ethernet'];
            if ($pnp !== null) {
                $controller['pnpdeviceid'] = $pnp;
                $network['pnpdeviceid'] = $pnp;
            }
            if ($enriched) {
                $controller += ['vendorid' => '14e4', 'productid' => '165f'];
                $network['pciid'] = '14E4:165F:05E5:1028';
            }

            return (object) [
                'action' => 'inventory',
                'deviceid' => 'pci-card-enrichment',
                'content' => (object) [
                    'versionclient' => 'GLPI-Agent_v1.21',
                    'hardware' => (object) ['name' => 'PCI Card Enrichment'],
                    'bios' => (object) ['ssn' => 'pci-card-enrichment'],
                    'controllers' => [(object) $controller],
                    'networks' => [(object) $network],
                ],
            ];
        };

        $computer = $this->doInventory($make_inventory($hardware_name, $pnp_device_id))->getItem();
        $this->assertInstanceOf(\Computer::class, $computer);
        $criteria = ['itemtype' => \Computer::class, 'items_id' => $computer->getID(), 'mac' => $mac];

        $card = new \Item_DeviceNetworkCard();
        $this->assertTrue($card->getFromDBByCrit($criteria));
        $card_id = $card->getID();
        $device_id = $card->fields['devicenetworkcards_id'];
        $this->assertSame(strtolower($pnp_device_id), $card->fields['busID']);
        $lockedfield = new \Lockedfield();
        $this->assertNotContains('busID', $lockedfield->getLockedNames(\Item_DeviceNetworkCard::class, $card_id));

        $this->doInventory($make_inventory($hardware_name, null));
        $this->assertTrue($card->getFromDB($card_id));
        $this->assertSame(strtolower($pnp_device_id), $card->fields['busID']);

        $enriched = $this->doInventory($make_inventory('Ethernet 2', strtolower($pnp_device_id), true));
        $this->assertSame($computer->getID(), $enriched->getItem()->getID());
        $this->assertTrue($card->getFromDBByCrit($criteria));
        $this->assertSame($card_id, $card->getID());
        $this->assertNotSame($device_id, $card->fields['devicenetworkcards_id']);

        $device = new \DeviceNetworkCard();
        $this->assertTrue($device->getFromDB($card->fields['devicenetworkcards_id']));
        $this->assertSame('NetXtreme BCM5720 Gigabit Ethernet PCIe', $device->fields['designation']);

        // A different PCI instance with the same model and MAC still gets its own row.
        $this->doInventory($make_inventory('Ethernet 3', $replacement_pnp_device_id, true));
        $this->assertTrue($card->getFromDBByCrit($criteria));
        $this->assertNotSame($card_id, $card->getID());
        $this->assertSame(strtolower($replacement_pnp_device_id), $card->fields['busID']);

        // A manual clear locks the blank bus ID against subsequent inventory updates.
        $replacement_id = $card->getID();
        $this->assertTrue($card->update(['id' => $replacement_id, 'busID' => null]));
        $this->assertContains('busID', $lockedfield->getLockedNames(\Item_DeviceNetworkCard::class, $replacement_id));

        $this->doInventory($make_inventory('Ethernet 3', $replacement_pnp_device_id, true));
        $this->assertTrue($card->getFromDBByCrit($criteria));
        $this->assertSame($replacement_id, $card->getID());
        $this->assertNull($card->fields['busID']);
    }

    public function testInventoryMatchesLinuxControllersByPciSlot(): void
    {
        $inventory = json_decode(file_get_contents(self::INV_FIXTURES . 'computer_3.json'), flags: JSON_THROW_ON_ERROR);
        $content = $inventory->content;
        $networks = array_values(array_filter($content->networks, static fn($network) => isset($network->pcislot)));
        foreach ($networks as $network) {
            // Exercise the recorded slots without a vendor and product fallback.
            unset($network->pciid);
        }

        $inventory->content = (object) [
            'versionclient' => $content->versionclient,
            'hardware' => $content->hardware,
            'bios' => $content->bios,
            'controllers' => array_values(array_filter(
                $content->controllers,
                static fn($controller) => in_array($controller->pcislot, ['00:19.0', '01:00.0', '02:00.0'], true)
            )),
            'networks' => $networks,
        ];
        $json = json_encode($inventory, JSON_THROW_ON_ERROR);

        $this->assertStableTopologyOnReimport(
            fn() => $this->doInventory(json_decode($json, flags: JSON_THROW_ON_ERROR)),
            ['enp0s25' => 'b8:6b:23:e0:5c:81', 'wlp2s0' => '30:3a:64:ee:65:88'],
            1
        );
    }

    /**
     * @param Closure(): Inventory $import
     * @param array<string, string> $expected_ports Map of port names to MAC addresses
     */
    private function assertStableTopologyOnReimport(Closure $import, array $expected_ports, int $expected_controllers): void
    {
        $first_import = $this->assertImportedTopology($import(), $expected_ports, $expected_controllers);
        $second_import = $this->assertImportedTopology($import(), $expected_ports, $expected_controllers);

        $this->assertSame($first_import, $second_import);
    }

    /**
     * @param array<string, string> $expected_ports Map of port names to MAC addresses
     */
    private function assertImportedTopology(Inventory $inventory, array $expected_ports, int $expected_controllers): array
    {
        $computer = $inventory->getItem();
        $this->assertInstanceOf(\Computer::class, $computer);
        $criteria = ['itemtype' => \Computer::class, 'items_id' => $computer->getID()];

        $cards = (new \Item_DeviceNetworkCard())->find($criteria, ['mac']);
        $this->assertEqualsCanonicalizing(array_values($expected_ports), array_column($cards, 'mac'));

        $controllers = (new \Item_DeviceControl())->find($criteria);
        $this->assertCount($expected_controllers, $controllers, 'Only unmatched controllers should be imported as standalone components.');

        $ports = (new \NetworkPort())->find($criteria, ['name']);
        $this->assertCount(count($expected_ports), $ports);
        $this->assertSame($expected_ports, array_column($ports, 'mac', 'name'));

        return [
            'computer' => $computer->getID(),
            'cards' => array_column($cards, 'id', 'mac'),
            'controllers' => array_keys($controllers),
            'ports' => array_column($ports, 'id', 'name'),
        ];
    }
}
