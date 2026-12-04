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

namespace tests\units\Glpi\Inventory\Asset;

use Glpi\Inventory\Asset\NetworkCard;
use Glpi\Inventory\Conf;
use Glpi\Inventory\Converter;
use Glpi\Inventory\MainAsset\Computer;
use Glpi\Tests\AbstractInventoryAsset;
use PHPUnit\Framework\Attributes\DataProvider;

class NetworkCardTest extends AbstractInventoryAsset
{
    public static function assetProvider(): array
    {
        return [
            [
                'xml' => "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
<REQUEST>
  <CONTENT>
    <NETWORKS>
      <DESCRIPTION>lo</DESCRIPTION>
      <IPADDRESS>127.0.0.1</IPADDRESS>
      <IPMASK>255.0.0.0</IPMASK>
      <IPSUBNET>127.0.0.0</IPSUBNET>
      <MACADDR>00:00:00:00:00:00</MACADDR>
      <STATUS>Up</STATUS>
      <TYPE>loopback</TYPE>
      <VIRTUALDEV>1</VIRTUALDEV>
    </NETWORKS>
    <VERSIONCLIENT>FusionInventory-Inventory_v2.4.1-2.fc28</VERSIONCLIENT>
  </CONTENT>
  <DEVICEID>glpixps.teclib.infra-2018-10-03-08-42-36</DEVICEID>
  <QUERY>INVENTORY</QUERY>
  </REQUEST>",
                'expected'  => '{"description": "lo", "ipaddress": "127.0.0.1", "ipmask": "255.0.0.0", "ipsubnet": "127.0.0.0", "status": "up", "type": "loopback", "virtualdev": true, "mac": "00:00:00:00:00:00"}',
                'virtual'   => true,
            ], [
                'xml' => "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
<REQUEST>
  <CONTENT>
    <NETWORKS>
      <DESCRIPTION>lo</DESCRIPTION>
      <IPADDRESS6>::1</IPADDRESS6>
      <IPMASK6>fff0::</IPMASK6>
      <IPSUBNET6>::</IPSUBNET6>
      <MACADDR>00:00:00:00:00:00</MACADDR>
      <STATUS>Up</STATUS>
      <TYPE>loopback</TYPE>
      <VIRTUALDEV>1</VIRTUALDEV>
    </NETWORKS>
    <VERSIONCLIENT>FusionInventory-Inventory_v2.4.1-2.fc28</VERSIONCLIENT>
  </CONTENT>
  <DEVICEID>glpixps.teclib.infra-2018-10-03-08-42-36</DEVICEID>
  <QUERY>INVENTORY</QUERY>
  </REQUEST>",
                'expected'  => '{"description": "lo", "ipaddress6": "::1", "ipmask6": "fff0::", "ipsubnet6": "::", "status": "up", "type": "loopback", "virtualdev": true, "mac": "00:00:00:00:00:00"}',
                'virtual'   => true,
            ], [
                'xml' => "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
<REQUEST>
  <CONTENT>
    <NETWORKS>
      <DESCRIPTION>wlp58s0</DESCRIPTION>
      <DRIVER>iwlwifi</DRIVER>
      <IPADDRESS>192.168.1.119</IPADDRESS>
      <IPGATEWAY>192.168.1.1</IPGATEWAY>
      <IPMASK>255.255.255.0</IPMASK>
      <IPSUBNET>192.168.1.0</IPSUBNET>
      <MACADDR>44:85:00:2b:90:bc</MACADDR>
      <PCIID>8086:24F3:8086:0050</PCIID>
      <PCISLOT>0000:3a:00.0</PCISLOT>
      <STATUS>Up</STATUS>
      <TYPE>wifi</TYPE>
      <VIRTUALDEV>0</VIRTUALDEV>
      <WIFI_BSSID>58:6D:8F:C2:19:BF</WIFI_BSSID>
      <WIFI_MODE>Managed</WIFI_MODE>
      <WIFI_SSID>teclib</WIFI_SSID>
      <WIFI_VERSION>802.11</WIFI_VERSION>
    </NETWORKS>
    <VERSIONCLIENT>FusionInventory-Inventory_v2.4.1-2.fc28</VERSIONCLIENT>
  </CONTENT>
  <DEVICEID>glpixps.teclib.infra-2018-10-03-08-42-36</DEVICEID>
  <QUERY>INVENTORY</QUERY>
  </REQUEST>",
                'expected'  => '{"description": "wlp58s0", "driver": "iwlwifi", "ipaddress": "192.168.1.119", "ipgateway": "192.168.1.1", "ipmask": "255.255.255.0", "ipsubnet": "192.168.1.0", "pciid": "8086:24F3:8086:0050", "pcislot": "0000:3a:00.0", "status": "up", "type": "wifi", "virtualdev": false, "wifi_bssid": "58:6D:8F:C2:19:BF", "wifi_mode": "Managed", "wifi_ssid": "teclib", "wifi_version": "802.11", "mac": "44:85:00:2b:90:bc"}',
                'virtual'   => false,
            ], [
                'xml' => "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
<REQUEST>
  <CONTENT>
    <NETWORKS>
      <DESCRIPTION>wlp58s0</DESCRIPTION>
      <DRIVER>iwlwifi</DRIVER>
      <IPADDRESS6>fe80::92a4:26c6:99dd:2d60</IPADDRESS6>
      <IPMASK6>ffff:ffff:ffff:ffff::</IPMASK6>
      <IPSUBNET6>fe80::</IPSUBNET6>
      <MACADDR>44:85:00:2b:90:bc</MACADDR>
      <PCIID>8086:24F3:8086:0050</PCIID>
      <PCISLOT>0000:3a:00.0</PCISLOT>
      <STATUS>Up</STATUS>
      <TYPE>wifi</TYPE>
      <VIRTUALDEV>0</VIRTUALDEV>
      <WIFI_BSSID>58:6D:8F:C2:19:BF</WIFI_BSSID>
      <WIFI_MODE>Managed</WIFI_MODE>
      <WIFI_SSID>teclib</WIFI_SSID>
      <WIFI_VERSION>802.11</WIFI_VERSION>
    </NETWORKS>
    <VERSIONCLIENT>FusionInventory-Inventory_v2.4.1-2.fc28</VERSIONCLIENT>
  </CONTENT>
  <DEVICEID>glpixps.teclib.infra-2018-10-03-08-42-36</DEVICEID>
  <QUERY>INVENTORY</QUERY>
  </REQUEST>",
                'expected'  => '{"description": "wlp58s0", "driver": "iwlwifi", "ipaddress6": "fe80::92a4:26c6:99dd:2d60", "ipmask6": "ffff:ffff:ffff:ffff::", "ipsubnet6": "fe80::", "pciid": "8086:24F3:8086:0050", "pcislot": "0000:3a:00.0", "status": "up", "type": "wifi", "virtualdev": false, "wifi_bssid": "58:6D:8F:C2:19:BF", "wifi_mode": "Managed", "wifi_ssid": "teclib", "wifi_version": "802.11", "mac": "44:85:00:2b:90:bc"}',
                'virtual'   => false,
            ], [
                'xml' => "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
<REQUEST>
  <CONTENT>
    <NETWORKS>
      <DESCRIPTION>virbr0</DESCRIPTION>
      <IPADDRESS>192.168.122.1</IPADDRESS>
      <IPMASK>255.255.255.0</IPMASK>
      <IPSUBNET>192.168.122.0</IPSUBNET>
      <MACADDR>52:54:00:fa:20:0e</MACADDR>
      <SLAVES></SLAVES>
      <STATUS>Up</STATUS>
      <TYPE>bridge</TYPE>
      <VIRTUALDEV>1</VIRTUALDEV>
    </NETWORKS>
    <VERSIONCLIENT>FusionInventory-Inventory_v2.4.1-2.fc28</VERSIONCLIENT>
  </CONTENT>
  <DEVICEID>glpixps.teclib.infra-2018-10-03-08-42-36</DEVICEID>
  <QUERY>INVENTORY</QUERY>
  </REQUEST>",
                'expected'  => '{"description": "virbr0", "ipaddress": "192.168.122.1", "ipmask": "255.255.255.0", "ipsubnet": "192.168.122.0", "status": "up", "type": "bridge", "virtualdev": true, "mac": "52:54:00:fa:20:0e"}',
                'virtual'   => true,
            ], [
                'xml' => "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
<REQUEST>
  <CONTENT>
    <NETWORKS>
      <DESCRIPTION>virbr0-nic</DESCRIPTION>
      <MACADDR>52:54:00:fa:20:0e</MACADDR>
      <SPEED>10</SPEED>
      <STATUS>Down</STATUS>
      <VIRTUALDEV>1</VIRTUALDEV>
    </NETWORKS>
    <VERSIONCLIENT>FusionInventory-Inventory_v2.4.1-2.fc28</VERSIONCLIENT>
  </CONTENT>
  <DEVICEID>glpixps.teclib.infra-2018-10-03-08-42-36</DEVICEID>
  <QUERY>INVENTORY</QUERY>
  </REQUEST>",
                'expected'  => '{"description": "virbr0-nic", "speed": "10", "status": "down", "virtualdev": true, "mac": "52:54:00:fa:20:0e"}',
                'virtual'   => true,
            ], [
                'xml' => "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
<REQUEST>
  <CONTENT>
    <NETWORKS>
      <DESCRIPTION>tun0</DESCRIPTION>
      <IPADDRESS>192.168.11.47</IPADDRESS>
      <IPMASK>255.255.255.0</IPMASK>
      <IPSUBNET>192.168.11.0</IPSUBNET>
      <SPEED>10</SPEED>
      <STATUS>Up</STATUS>
      <VIRTUALDEV>1</VIRTUALDEV>
    </NETWORKS>
    <VERSIONCLIENT>FusionInventory-Inventory_v2.4.1-2.fc28</VERSIONCLIENT>
  </CONTENT>
  <DEVICEID>glpixps.teclib.infra-2018-10-03-08-42-36</DEVICEID>
  <QUERY>INVENTORY</QUERY>
  </REQUEST>",
                'expected'  => '{"description": "tun0", "ipaddress": "192.168.11.47", "ipmask": "255.255.255.0", "ipsubnet": "192.168.11.0", "speed": "10", "status": "up", "virtualdev": true}',
                'virtual'   => true,
            ], [
                'xml' => "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
<REQUEST>
  <CONTENT>
    <NETWORKS>
      <DESCRIPTION>tun0</DESCRIPTION>
      <IPADDRESS6>fe80::c33a:59c7:61c5:339e</IPADDRESS6>
      <IPMASK6>ffff:ffff:ffff:ffff::</IPMASK6>
      <IPSUBNET6>fe80::</IPSUBNET6>
      <SPEED>10</SPEED>
      <STATUS>Up</STATUS>
      <VIRTUALDEV>1</VIRTUALDEV>
    </NETWORKS>
    <VERSIONCLIENT>FusionInventory-Inventory_v2.4.1-2.fc28</VERSIONCLIENT>
  </CONTENT>
  <DEVICEID>glpixps.teclib.infra-2018-10-03-08-42-36</DEVICEID>
  <QUERY>INVENTORY</QUERY>
  </REQUEST>",
                'expected'  => '{"description": "tun0", "ipaddress6": "fe80::c33a:59c7:61c5:339e", "ipmask6": "ffff:ffff:ffff:ffff::", "ipsubnet6": "fe80::", "speed": "10", "status": "up", "virtualdev": true}',
                'virtual'   => true,
            ],
        ];
    }

    #[DataProvider('assetProvider')]
    public function testPrepare($xml, $expected, $virtual)
    {
        $converter = new Converter();
        $data = $converter->convert($xml);
        $json = json_decode($data);

        $computer = getItemByTypeName('Computer', '_test_pc01');
        $asset = new NetworkCard($computer, $json->content->networks);
        $asset->setExtraData((array) $json->content);
        $conf = new Conf();
        $asset->checkConf($conf);
        $result = $asset->prepare();
        $this->assertEquals(json_decode($expected), $result[0]);
    }

    #[DataProvider('assetProvider')]
    public function testNoVirtuals($xml, $expected, $virtual)
    {
        $converter = new Converter();
        $data = $converter->convert($xml);
        $json = json_decode($data);

        $computer = getItemByTypeName('Computer', '_test_pc01');
        $asset = new NetworkCard($computer, $json->content->networks);
        $asset->setExtraData((array) $json->content);
        $this->login();
        $conf = new Conf();
        $this->assertTrue($conf->saveConf(['component_networkcardvirtual' => 0]));
        $this->logOut();
        $asset->checkConf($conf);
        $result = $asset->prepare();
        $this->login();
        $this->assertTrue($conf->saveConf(['component_networkcardvirtual' => 1]));
        $this->logOut();
        if ($virtual) {
            $this->assertIsArray($result);
            $this->assertEmpty($result);
        } else {
            $this->assertEquals(json_decode($expected), $result[0]);
        }
    }

    public function testHandle()
    {
        $computer = getItemByTypeName('Computer', '_test_pc01');

        //first, check there are no controller linked to this computer
        $idn = new \Item_DeviceNetworkCard();
        $this->assertFalse(
            $idn->getFromDbByCrit(['items_id' => $computer->fields['id'], 'itemtype' => 'Computer']),
            'A network card is already linked to computer!'
        );

        //convert data
        $expected = $this->assetProvider()[0];

        $converter = new Converter();
        $data = $converter->convert($expected['xml']);
        $json = json_decode($data);

        $computer = getItemByTypeName('Computer', '_test_pc01');
        $asset = new NetworkCard($computer, $json->content->networks);
        $asset->setExtraData((array) $json->content);
        $conf = new Conf();
        $asset->checkConf($conf);
        $result = $asset->prepare();
        $this->assertEquals(json_decode($expected['expected']), $result[0]);

        //handle
        $asset->handleLinks();
        $asset->handle();
        $this->assertTrue(
            $idn->getFromDbByCrit(['items_id' => $computer->fields['id'], 'itemtype' => 'Computer']),
            'Network card has not been linked to computer :('
        );
    }

    public function testAllNetwork()
    {
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
<REQUEST>
  <CONTENT>
    <CONTROLLERS>
      <CAPTION>Xeon E3-1200 v5/E3-1500 v5/6th Gen Core Processor Host Bridge/DRAM Registers</CAPTION>
      <DRIVER>skl_uncore</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>Xeon E3-1200 v5/E3-1500 v5/6th Gen Core Processor Host Bridge/DRAM Registers</NAME>
      <PCICLASS>0600</PCICLASS>
      <PCISLOT>00:00.0</PCISLOT>
      <PRODUCTID>1904</PRODUCTID>
      <REV>08</REV>
      <TYPE>Host bridge</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>Skylake GT2 [HD Graphics 520]</CAPTION>
      <DRIVER>i915</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>Skylake GT2 [HD Graphics 520]</NAME>
      <PCICLASS>0300</PCICLASS>
      <PCISLOT>00:02.0</PCISLOT>
      <PRODUCTID>1916</PRODUCTID>
      <REV>07</REV>
      <TYPE>VGA compatible controller</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>Xeon E3-1200 v5/E3-1500 v5/6th Gen Core Processor Thermal Subsystem</CAPTION>
      <DRIVER>proc_thermal</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>Xeon E3-1200 v5/E3-1500 v5/6th Gen Core Processor Thermal Subsystem</NAME>
      <PCICLASS>1180</PCICLASS>
      <PCISLOT>00:04.0</PCISLOT>
      <PRODUCTID>1903</PRODUCTID>
      <REV>08</REV>
      <TYPE>Signal processing controller</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>Sunrise Point-LP USB 3.0 xHCI Controller</CAPTION>
      <DRIVER>xhci_hcd</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>Sunrise Point-LP USB 3.0 xHCI Controller</NAME>
      <PCICLASS>0c03</PCICLASS>
      <PCISLOT>00:14.0</PCISLOT>
      <PRODUCTID>9d2f</PRODUCTID>
      <REV>21</REV>
      <TYPE>USB controller</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>Sunrise Point-LP Thermal subsystem</CAPTION>
      <DRIVER>intel_pch_thermal</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>Sunrise Point-LP Thermal subsystem</NAME>
      <PCICLASS>1180</PCICLASS>
      <PCISLOT>00:14.2</PCISLOT>
      <PRODUCTID>9d31</PRODUCTID>
      <REV>21</REV>
      <TYPE>Signal processing controller</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>Sunrise Point-LP Serial IO I2C Controller #0</CAPTION>
      <DRIVER>intel</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>Sunrise Point-LP Serial IO I2C Controller #0</NAME>
      <PCICLASS>1180</PCICLASS>
      <PCISLOT>00:15.0</PCISLOT>
      <PRODUCTID>9d60</PRODUCTID>
      <REV>21</REV>
      <TYPE>Signal processing controller</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>Sunrise Point-LP Serial IO I2C Controller #1</CAPTION>
      <DRIVER>intel</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>Sunrise Point-LP Serial IO I2C Controller #1</NAME>
      <PCICLASS>1180</PCICLASS>
      <PCISLOT>00:15.1</PCISLOT>
      <PRODUCTID>9d61</PRODUCTID>
      <REV>21</REV>
      <TYPE>Signal processing controller</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>Sunrise Point-LP CSME HECI #1</CAPTION>
      <DRIVER>mei_me</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>Sunrise Point-LP CSME HECI #1</NAME>
      <PCICLASS>0780</PCICLASS>
      <PCISLOT>00:16.0</PCISLOT>
      <PRODUCTID>9d3a</PRODUCTID>
      <REV>21</REV>
      <TYPE>Communication controller</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>Sunrise Point-LP SATA Controller [AHCI mode]</CAPTION>
      <DRIVER>ahci</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>Sunrise Point-LP SATA Controller [AHCI mode]</NAME>
      <PCICLASS>0106</PCICLASS>
      <PCISLOT>00:17.0</PCISLOT>
      <PRODUCTID>9d03</PRODUCTID>
      <REV>21</REV>
      <TYPE>SATA controller</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>Sunrise Point-LP PCI Express Root Port #1</CAPTION>
      <DRIVER>pcieport</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>Sunrise Point-LP PCI Express Root Port #1</NAME>
      <PCICLASS>0604</PCICLASS>
      <PCISLOT>00:1c.0</PCISLOT>
      <PRODUCTID>9d10</PRODUCTID>
      <TYPE>PCI bridge</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>Sunrise Point-LP PCI Express Root Port #5</CAPTION>
      <DRIVER>pcieport</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>Sunrise Point-LP PCI Express Root Port #5</NAME>
      <PCICLASS>0604</PCICLASS>
      <PCISLOT>00:1c.4</PCISLOT>
      <PRODUCTID>9d14</PRODUCTID>
      <TYPE>PCI bridge</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>Sunrise Point-LP PCI Express Root Port #6</CAPTION>
      <DRIVER>pcieport</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>Sunrise Point-LP PCI Express Root Port #6</NAME>
      <PCICLASS>0604</PCICLASS>
      <PCISLOT>00:1c.5</PCISLOT>
      <PRODUCTID>9d15</PRODUCTID>
      <TYPE>PCI bridge</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>Sunrise Point-LP PCI Express Root Port #9</CAPTION>
      <DRIVER>pcieport</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>Sunrise Point-LP PCI Express Root Port #9</NAME>
      <PCICLASS>0604</PCICLASS>
      <PCISLOT>00:1d.0</PCISLOT>
      <PRODUCTID>9d18</PRODUCTID>
      <TYPE>PCI bridge</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>Sunrise Point-LP LPC Controller</CAPTION>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>Sunrise Point-LP LPC Controller</NAME>
      <PCICLASS>0601</PCICLASS>
      <PCISLOT>00:1f.0</PCISLOT>
      <PRODUCTID>9d48</PRODUCTID>
      <REV>21</REV>
      <TYPE>ISA bridge</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>Sunrise Point-LP PMC</CAPTION>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>Sunrise Point-LP PMC</NAME>
      <PCICLASS>0580</PCICLASS>
      <PCISLOT>00:1f.2</PCISLOT>
      <PRODUCTID>9d21</PRODUCTID>
      <REV>21</REV>
      <TYPE>Memory controller</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>Sunrise Point-LP HD Audio</CAPTION>
      <DRIVER>snd_hda_intel</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>Sunrise Point-LP HD Audio</NAME>
      <PCICLASS>0403</PCICLASS>
      <PCISLOT>00:1f.3</PCISLOT>
      <PRODUCTID>9d70</PRODUCTID>
      <REV>21</REV>
      <TYPE>Audio device</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>Sunrise Point-LP SMBus</CAPTION>
      <DRIVER>i801_smbus</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>Sunrise Point-LP SMBus</NAME>
      <PCICLASS>0c05</PCICLASS>
      <PCISLOT>00:1f.4</PCISLOT>
      <PRODUCTID>9d23</PRODUCTID>
      <REV>21</REV>
      <TYPE>SMBus</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>DSL6340 Thunderbolt 3 Bridge [Alpine Ridge 2C 2015]</CAPTION>
      <DRIVER>pcieport</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>DSL6340 Thunderbolt 3 Bridge [Alpine Ridge 2C 2015]</NAME>
      <PCICLASS>0604</PCICLASS>
      <PCISLOT>01:00.0</PCISLOT>
      <PRODUCTID>1576</PRODUCTID>
      <TYPE>PCI bridge</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>DSL6340 Thunderbolt 3 Bridge [Alpine Ridge 2C 2015]</CAPTION>
      <DRIVER>pcieport</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>DSL6340 Thunderbolt 3 Bridge [Alpine Ridge 2C 2015]</NAME>
      <PCICLASS>0604</PCICLASS>
      <PCISLOT>02:00.0</PCISLOT>
      <PRODUCTID>1576</PRODUCTID>
      <TYPE>PCI bridge</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>DSL6340 Thunderbolt 3 Bridge [Alpine Ridge 2C 2015]</CAPTION>
      <DRIVER>pcieport</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>DSL6340 Thunderbolt 3 Bridge [Alpine Ridge 2C 2015]</NAME>
      <PCICLASS>0604</PCICLASS>
      <PCISLOT>02:01.0</PCISLOT>
      <PRODUCTID>1576</PRODUCTID>
      <TYPE>PCI bridge</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>DSL6340 Thunderbolt 3 Bridge [Alpine Ridge 2C 2015]</CAPTION>
      <DRIVER>pcieport</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>DSL6340 Thunderbolt 3 Bridge [Alpine Ridge 2C 2015]</NAME>
      <PCICLASS>0604</PCICLASS>
      <PCISLOT>02:02.0</PCISLOT>
      <PRODUCTID>1576</PRODUCTID>
      <TYPE>PCI bridge</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>DSL6340 Thunderbolt 3 NHI [Alpine Ridge 2C 2015]</CAPTION>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>DSL6340 Thunderbolt 3 NHI [Alpine Ridge 2C 2015]</NAME>
      <PCICLASS>0880</PCICLASS>
      <PCISLOT>03:00.0</PCISLOT>
      <PRODUCTID>1575</PRODUCTID>
      <TYPE>System peripheral</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>DSL6340 USB 3.1 Controller [Alpine Ridge]</CAPTION>
      <DRIVER>xhci_hcd</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>DSL6340 USB 3.1 Controller [Alpine Ridge]</NAME>
      <PCICLASS>0c03</PCICLASS>
      <PCISLOT>39:00.0</PCISLOT>
      <PRODUCTID>15b5</PRODUCTID>
      <TYPE>USB controller</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>Wireless 8260</CAPTION>
      <DRIVER>iwlwifi</DRIVER>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>Wireless 8260</NAME>
      <PCICLASS>0280</PCICLASS>
      <PCISLOT>3a:00.0</PCISLOT>
      <PRODUCTID>24f3</PRODUCTID>
      <TYPE>Network controller</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>RTS525A PCI Express Card Reader</CAPTION>
      <DRIVER>rtsx_pci</DRIVER>
      <MANUFACTURER>Realtek Semiconductor Co., Ltd.</MANUFACTURER>
      <NAME>RTS525A PCI Express Card Reader</NAME>
      <PCICLASS>ff00</PCICLASS>
      <PCISLOT>3b:00.0</PCISLOT>
      <PRODUCTID>525a</PRODUCTID>
      <REV>01</REV>
      <TYPE>Unassigned class</TYPE>
      <VENDORID>10ec</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>NVMe SSD Controller SM951/PM951</CAPTION>
      <DRIVER>nvme</DRIVER>
      <MANUFACTURER>Samsung Electronics Co Ltd</MANUFACTURER>
      <NAME>NVMe SSD Controller SM951/PM951</NAME>
      <PCICLASS>0108</PCICLASS>
      <PCISLOT>3c:00.0</PCISLOT>
      <PRODUCTID>a802</PRODUCTID>
      <REV>01</REV>
      <TYPE>Non-Volatile memory controller</TYPE>
      <VENDORID>144d</VENDORID>
    </CONTROLLERS>
    <NETWORKS>
      <DESCRIPTION>lo</DESCRIPTION>
      <IPADDRESS>127.0.0.1</IPADDRESS>
      <IPMASK>255.0.0.0</IPMASK>
      <IPSUBNET>127.0.0.0</IPSUBNET>
      <MACADDR>00:00:00:00:00:00</MACADDR>
      <STATUS>Up</STATUS>
      <TYPE>loopback</TYPE>
      <VIRTUALDEV>1</VIRTUALDEV>
    </NETWORKS>
    <NETWORKS>
      <DESCRIPTION>lo</DESCRIPTION>
      <IPADDRESS6>::1</IPADDRESS6>
      <IPMASK6>fff0::</IPMASK6>
      <IPSUBNET6>::</IPSUBNET6>
      <MACADDR>00:00:00:00:00:00</MACADDR>
      <STATUS>Up</STATUS>
      <TYPE>loopback</TYPE>
      <VIRTUALDEV>1</VIRTUALDEV>
    </NETWORKS>
    <NETWORKS>
      <DESCRIPTION>wlp58s0</DESCRIPTION>
      <DRIVER>iwlwifi</DRIVER>
      <IPADDRESS>192.168.1.119</IPADDRESS>
      <IPGATEWAY>192.168.1.1</IPGATEWAY>
      <IPMASK>255.255.255.0</IPMASK>
      <IPSUBNET>192.168.1.0</IPSUBNET>
      <MACADDR>44:85:00:2b:90:bc</MACADDR>
      <PCIID>8086:24F3:8086:0050</PCIID>
      <PCISLOT>0000:3a:00.0</PCISLOT>
      <STATUS>Up</STATUS>
      <TYPE>wifi</TYPE>
      <VIRTUALDEV>0</VIRTUALDEV>
      <WIFI_BSSID>58:6D:8F:C2:19:BF</WIFI_BSSID>
      <WIFI_MODE>Managed</WIFI_MODE>
      <WIFI_SSID>teclib</WIFI_SSID>
      <WIFI_VERSION>802.11</WIFI_VERSION>
    </NETWORKS>
    <NETWORKS>
      <DESCRIPTION>wlp58s0</DESCRIPTION>
      <DRIVER>iwlwifi</DRIVER>
      <IPADDRESS6>fe80::92a4:26c6:99dd:2d60</IPADDRESS6>
      <IPMASK6>ffff:ffff:ffff:ffff::</IPMASK6>
      <IPSUBNET6>fe80::</IPSUBNET6>
      <MACADDR>44:85:00:2b:90:bc</MACADDR>
      <PCIID>8086:24F3:8086:0050</PCIID>
      <PCISLOT>0000:3a:00.0</PCISLOT>
      <STATUS>Up</STATUS>
      <TYPE>wifi</TYPE>
      <VIRTUALDEV>0</VIRTUALDEV>
      <WIFI_BSSID>58:6D:8F:C2:19:BF</WIFI_BSSID>
      <WIFI_MODE>Managed</WIFI_MODE>
      <WIFI_SSID>teclib</WIFI_SSID>
      <WIFI_VERSION>802.11</WIFI_VERSION>
    </NETWORKS>
    <NETWORKS>
      <DESCRIPTION>virbr0</DESCRIPTION>
      <IPADDRESS>192.168.122.1</IPADDRESS>
      <IPMASK>255.255.255.0</IPMASK>
      <IPSUBNET>192.168.122.0</IPSUBNET>
      <MACADDR>52:54:00:fa:20:0e</MACADDR>
      <SLAVES></SLAVES>
      <STATUS>Up</STATUS>
      <TYPE>bridge</TYPE>
      <VIRTUALDEV>1</VIRTUALDEV>
    </NETWORKS>
    <NETWORKS>
      <DESCRIPTION>virbr0-nic</DESCRIPTION>
      <MACADDR>52:54:00:fa:20:0e</MACADDR>
      <SPEED>10</SPEED>
      <STATUS>Down</STATUS>
      <VIRTUALDEV>1</VIRTUALDEV>
    </NETWORKS>
    <NETWORKS>
      <DESCRIPTION>tun0</DESCRIPTION>
      <IPADDRESS>192.168.11.47</IPADDRESS>
      <IPMASK>255.255.255.0</IPMASK>
      <IPSUBNET>192.168.11.0</IPSUBNET>
      <SPEED>10</SPEED>
      <STATUS>Up</STATUS>
      <VIRTUALDEV>1</VIRTUALDEV>
    </NETWORKS>
    <NETWORKS>
      <DESCRIPTION>tun0</DESCRIPTION>
      <IPADDRESS6>fe80::c33a:59c7:61c5:339e</IPADDRESS6>
      <IPMASK6>ffff:ffff:ffff:ffff::</IPMASK6>
      <IPSUBNET6>fe80::</IPSUBNET6>
      <SPEED>10</SPEED>
      <STATUS>Up</STATUS>
      <VIRTUALDEV>1</VIRTUALDEV>
    </NETWORKS>
    <VERSIONCLIENT>FusionInventory-Inventory_v2.4.1-2.fc28</VERSIONCLIENT>
  </CONTENT>
  <DEVICEID>glpixps.teclib.infra-2018-10-03-08-42-36</DEVICEID>
  <QUERY>INVENTORY</QUERY>
  </REQUEST>";

        $computer = getItemByTypeName('Computer', '_test_pc01');

        //first, check there are no controller linked to this computer
        $idn = new \Item_DeviceNetworkCard();
        $this->assertFalse(
            $idn->getFromDbByCrit(['items_id' => $computer->fields['id'], 'itemtype' => 'Computer']),
            'A network card is already linked to computer!'
        );

        //convert data
        $converter = new Converter();
        $data = $converter->convert($xml);
        $json = json_decode($data);

        $asset = new NetworkCard($computer, $json->content->networks);
        $asset->setExtraData((array) $json->content);
        $conf = new Conf();
        $asset->checkConf($conf);
        $result = $asset->prepare();

        $this->assertIsArray($result);
        $this->assertEmpty($result);
        $ports = $asset->getNetworkPorts();
        $this->assertIsArray($ports);
        $this->assertCount(5, $ports);
        $this->assertArrayHasKey('lo-00:00:00:00:00:00', $ports);
        $this->assertArrayHasKey('wlp58s0-44:85:00:2b:90:bc', $ports);
        $this->assertArrayHasKey('virbr0-52:54:00:fa:20:0e', $ports);
        $this->assertArrayHasKey('virbr0-nic-52:54:00:fa:20:0e', $ports);
        $this->assertArrayHasKey('tun0-', $ports);

        $this->assertIsArray($ports['lo-00:00:00:00:00:00']->ipaddress);
        $this->assertTrue(in_array('127.0.0.1', $ports['lo-00:00:00:00:00:00']->ipaddress));
        $this->assertTrue(in_array('::1', $ports['lo-00:00:00:00:00:00']->ipaddress));

        $this->assertIsArray($ports['wlp58s0-44:85:00:2b:90:bc']->ipaddress);
        $this->assertTrue(in_array('192.168.1.119', $ports['wlp58s0-44:85:00:2b:90:bc']->ipaddress));
        $this->assertTrue(in_array('fe80::92a4:26c6:99dd:2d60', $ports['wlp58s0-44:85:00:2b:90:bc']->ipaddress));

        //handle
        $asset->handleLinks();
        $asset->handle();

        //TODO: check for created values in database
    }

    public function testPhysicalAndVirtualNetworkCardsFallback()
    {
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
<REQUEST>
  <CONTENT>
    <CONTROLLERS>
      <CAPTION>NetXtreme BCM5720 Gigabit Ethernet PCIe</CAPTION>
      <MANUFACTURER>Broadcom Inc. and subsidiaries</MANUFACTURER>
      <NAME>NetXtreme BCM5720 Gigabit Ethernet PCIe</NAME>
      <PCISUBSYSTEMID>1028:05e5</PCISUBSYSTEMID>
      <PRODUCTID>165f</PRODUCTID>
      <TYPE>Broadcom NetXtreme Gigabit Ethernet</TYPE>
      <VENDORID>14e4</VENDORID>
    </CONTROLLERS>
    <NETWORKS>
      <DESCRIPTION>Ethernet</DESCRIPTION>
      <MACADDR>20:47:47:90:78:42</MACADDR>
      <MANUFACTURER>Microsoft</MANUFACTURER>
      <MODEL>Broadcom NetXtreme Gigabit Ethernet</MODEL>
      <MTU>1500</MTU>
      <PCIID>14E4:165F:05E5:1028</PCIID>
      <SPEED>1000</SPEED>
      <STATUS>Up</STATUS>
      <TYPE>ethernet</TYPE>
      <VIRTUALDEV>0</VIRTUALDEV>
    </NETWORKS>
    <NETWORKS>
      <DESCRIPTION>Ethernet 2</DESCRIPTION>
      <MACADDR>20:47:47:90:78:44</MACADDR>
      <MANUFACTURER>Microsoft</MANUFACTURER>
      <MODEL>Broadcom NetXtreme Gigabit Ethernet</MODEL>
      <MTU>1500</MTU>
      <PCIID>14E4:165F:05E5:1028</PCIID>
      <SPEED>1000</SPEED>
      <STATUS>Up</STATUS>
      <TYPE>ethernet</TYPE>
      <VIRTUALDEV>0</VIRTUALDEV>
    </NETWORKS>
    <NETWORKS>
      <DESCRIPTION>LoadBalance</DESCRIPTION>
      <IPADDRESS>192.168.10.250</IPADDRESS>
      <IPGATEWAY>192.168.10.254</IPGATEWAY>
      <IPMASK>255.255.255.0</IPMASK>
      <IPSUBNET>192.168.10.0</IPSUBNET>
      <MACADDR>20:47:47:90:78:42</MACADDR>
      <MANUFACTURER>Microsoft</MANUFACTURER>
      <MODEL>Microsoft Network Adapter Multiplexor Driver</MODEL>
      <MTU>1500</MTU>
      <SPEED>2000</SPEED>
      <STATUS>Up</STATUS>
      <TYPE>ethernet</TYPE>
      <VIRTUALDEV>1</VIRTUALDEV>
    </NETWORKS>
    <VERSIONCLIENT>FusionInventory-Inventory_v2.4.1</VERSIONCLIENT>
  </CONTENT>
  <DEVICEID>glpi-server.local-2023-11-22</DEVICEID>
  <QUERY>INVENTORY</QUERY>
</REQUEST>";

        $computer = getItemByTypeName('Computer', '_test_pc01');

        $converter = new Converter();
        $data = $converter->convert($xml);
        $json = json_decode($data);

        $asset = new NetworkCard($computer, $json->content->networks);
        $asset->setExtraData((array) $json->content);
        $conf = new Conf();
        $this->login();
        $conf->saveConf(['component_networkcardvirtual' => 1]);
        $this->logOut();
        $asset->checkConf($conf);
        $result = $asset->prepare();

        $this->assertIsArray($result);
        $this->assertCount(2, $result); // 2 physical network cards should be identified

        // First component check
        $this->assertEquals('NetXtreme BCM5720 Gigabit Ethernet PCIe', $result[0]->designation);
        $this->assertEquals('20:47:47:90:78:42', $result[0]->mac);

        // Second component check
        $this->assertEquals('NetXtreme BCM5720 Gigabit Ethernet PCIe', $result[1]->designation);
        $this->assertEquals('20:47:47:90:78:44', $result[1]->mac);

        // Matched controller must be marked ignored so Controller does not duplicate it
        $this->assertSame(
            ['NetXtreme BCM5720 Gigabit Ethernet PCIe' => 'NetXtreme BCM5720 Gigabit Ethernet PCIe'],
            $asset->getIgnored('controllers')
        );

        // The virtual LoadBalance adapter should be filtered out from the physical components
        // but remain in ports.
        $ports = $asset->getNetworkPorts();
        $this->assertIsArray($ports);
        $this->assertCount(3, $ports);
        $this->assertArrayHasKey('Ethernet-20:47:47:90:78:42', $ports);
        $this->assertArrayHasKey('Ethernet 2-20:47:47:90:78:44', $ports);
        $this->assertArrayHasKey('LoadBalance-20:47:47:90:78:42', $ports);

        // Check MAC Address mapping
        $this->assertEquals('20:47:47:90:78:42', $ports['Ethernet-20:47:47:90:78:42']->mac);
        $this->assertEquals('20:47:47:90:78:44', $ports['Ethernet 2-20:47:47:90:78:44']->mac);
        $this->assertEquals('20:47:47:90:78:42', $ports['LoadBalance-20:47:47:90:78:42']->mac);

        // Check normalized speed (in Mbit/s) and MTU -> ifmtu mapping on prepared ports
        $this->assertEquals(1000, $ports['Ethernet-20:47:47:90:78:42']->speed);
        $this->assertEquals(1000, $ports['Ethernet 2-20:47:47:90:78:44']->speed);
        $this->assertEquals(2000, $ports['LoadBalance-20:47:47:90:78:42']->speed);

        $this->assertEquals(1500, $ports['Ethernet-20:47:47:90:78:42']->ifmtu);
        $this->assertEquals(1500, $ports['Ethernet 2-20:47:47:90:78:44']->ifmtu);
        $this->assertEquals(1500, $ports['LoadBalance-20:47:47:90:78:42']->ifmtu);

        // Persist ports and check ifspeed (in bit/s) and ifmtu in database
        $mainAsset = new Computer($computer, []);
        $mainAsset->checkConf($conf);
        $mainAsset->addNetworkPorts($ports);
        $mainAsset->handlePorts($computer::class, $computer->fields['id']);

        $networkport = new \NetworkPort();
        foreach (
            [
                ['name' => 'Ethernet', 'mac' => '20:47:47:90:78:42', 'ifspeed' => 1_000_000_000, 'ifmtu' => 1500],
                ['name' => 'Ethernet 2', 'mac' => '20:47:47:90:78:44', 'ifspeed' => 1_000_000_000, 'ifmtu' => 1500],
                ['name' => 'LoadBalance', 'mac' => '20:47:47:90:78:42', 'ifspeed' => 2_000_000_000, 'ifmtu' => 1500],
            ] as $expected_port
        ) {
            $this->assertTrue(
                $networkport->getFromDBByCrit([
                    'itemtype' => 'Computer',
                    'items_id' => $computer->fields['id'],
                    'name'     => $expected_port['name'],
                    'mac'      => $expected_port['mac'],
                ])
            );
            $this->assertSame($expected_port['ifspeed'], $networkport->fields['ifspeed']);
            $this->assertSame($expected_port['ifmtu'], $networkport->fields['ifmtu']);
        }
    }

    public function testInventoryUpdate()
    {
        $computer = new \Computer();
        $device_net = new \DeviceNetworkCard();
        $item_net = new \Item_DeviceNetworkCard();
        $network_port = new \NetworkPort();

        $xml_source = "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
<REQUEST>
  <CONTENT>
    <CONTROLLERS>
      <CAPTION>82540EM Gigabit Ethernet Controller</CAPTION>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>PRO/1000 MT Desktop Adapter</NAME>
      <PCISUBSYSTEMID>8086:001e</PCISUBSYSTEMID>
      <PRODUCTID>100e</PRODUCTID>
      <TYPE>Carte Intel(R) PRO/1000 MT pour station de travail</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>Ethernet Connection I219-LM</CAPTION>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>Ethernet Connection I219-LM</NAME>
      <PCISUBSYSTEMID>1028:06dd</PCISUBSYSTEMID>
      <PRODUCTID>156f</PRODUCTID>
      <TYPE>Intel(R) Ethernet Connection I219-LM</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <NETWORKS>
      <DESCRIPTION>Carte Intel(R) PRO/1000 MT pour station de travail</DESCRIPTION>
      <IPADDRESS>172.28.211.63</IPADDRESS>
      <IPDHCP>172.28.200.22</IPDHCP>
      <IPGATEWAY>172.28.211.1</IPGATEWAY>
      <IPMASK>255.255.255.0</IPMASK>
      <IPSUBNET>172.28.211.0</IPSUBNET>
      <MACADDR>08:00:27:16:9C:60</MACADDR>
      <PCIID>8086:100E:001E:8086</PCIID>
      <SPEED>1000</SPEED>
      <STATUS>Up</STATUS>
      <VIRTUALDEV>0</VIRTUALDEV>
    </NETWORKS>
    <NETWORKS>
      <DESCRIPTION>Intel(R) Ethernet Connection I219-LM</DESCRIPTION>
      <IPADDRESS>10.16.9.64</IPADDRESS>
      <IPDHCP>10.1.2.11</IPDHCP>
      <IPGATEWAY>10.16.1.1</IPGATEWAY>
      <IPMASK>255.255.240.0</IPMASK>
      <IPSUBNET>10.16.0.0</IPSUBNET>
      <MACADDR>18:DB:F2:29:99:35</MACADDR>
      <PCIID>8086:156F:06DD:1028</PCIID>
      <SPEED>1000</SPEED>
      <STATUS>Up</STATUS>
      <VIRTUALDEV>0</VIRTUALDEV>
    </NETWORKS>
    <HARDWARE>
      <NAME>pc002</NAME>
    </HARDWARE>
    <BIOS>
      <SSN>ggheb7ne7</SSN>
    </BIOS>
    <VERSIONCLIENT>FusionInventory-Agent_v2.3.19</VERSIONCLIENT>
  </CONTENT>
  <DEVICEID>test-pc002</DEVICEID>
  <QUERY>INVENTORY</QUERY>
</REQUEST>";

        //create manually a computer, with 3 network cards
        $computers_id = $computer->add([
            'name'   => 'pc002',
            'serial' => 'ggheb7ne7',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $computers_id);

        $manufacturer = new \Manufacturer();
        $manufacturers_id = $manufacturer->add([
            'name' => 'Intel Corporation',
        ]);
        $this->assertGreaterThan(0, $manufacturers_id);

        $card_1_id = $device_net->add([
            'designation' => '82540EM Gigabit Ethernet Controller',
            'manufacturers_id' => $manufacturers_id,
            'mac_default' => '08:00:27:16:9C:60',
            'entities_id'  => 0,
        ]);
        $this->assertGreaterThan(0, $card_1_id);

        $item_card_1_id = $item_net->add([
            'items_id'     => $computers_id,
            'itemtype'     => 'Computer',
            'devicenetworkcards_id' => $card_1_id,
            'mac' => '08:00:27:16:9C:60',
        ]);
        $this->assertGreaterThan(0, $item_card_1_id);

        $card_2_id = $device_net->add([
            'designation' => 'Ethernet Connection I219-LM',
            'manufacturers_id' => $manufacturers_id,
            'mac_default' => '18:db:f2:29:99:35',
            'entities_id'  => 0,
        ]);
        $this->assertGreaterThan(0, $card_2_id);

        $item_card_2_id = $item_net->add([
            'items_id'     => $computers_id,
            'itemtype'     => 'Computer',
            'devicenetworkcards_id' => $card_2_id,
            'mac' => '18:db:f2:29:99:35',
        ]);
        $this->assertGreaterThan(0, $item_card_2_id);

        $card_3_id = $device_net->add([
            'designation' => 'Me Ethernet Controller',
            'manufacturers_id' => $manufacturers_id,
            'mac_default' => '00:b1:00:00:00',
            'entities_id'  => 0,
        ]);
        $this->assertGreaterThan(0, $card_3_id);

        $item_card_3_id = $item_net->add([
            'items_id'     => $computers_id,
            'itemtype'     => 'Computer',
            'devicenetworkcards_id' => $card_3_id,
        ]);
        $this->assertGreaterThan(0, $item_card_3_id);

        $cards = $item_net->find(['itemtype' => 'Computer', 'items_id' => $computers_id]);
        $this->assertCount(3, $cards);
        foreach ($cards as $card) {
            $this->assertEquals(0, $card['is_dynamic']);
        }

        //computer inventory knows only 2 network cards
        $this->doInventory($xml_source, true);

        //we still have 3 network cards
        $cards = $device_net->find();
        $this->assertCount(3, $cards);

        //we still have 3 network cards items linked to the computer
        $cards = $item_net->find(['itemtype' => 'Computer', 'items_id' => $computers_id]);
        $this->assertCount(3, $cards);

        //network cards present in the inventory source are now dynamic
        $cards = $item_net->find(['itemtype' => 'Computer', 'items_id' => $computers_id, 'is_dynamic' => 1]);
        $this->assertCount(2, $cards);

        //network card not present in the inventory is still not dynamic
        $cards = $item_net->find(['itemtype' => 'Computer', 'items_id' => $computers_id, 'is_dynamic' => 0]);
        $this->assertCount(1, $cards);

        $this->assertTrue(
            $network_port->getFromDBByCrit(['mac' => '08:00:27:16:9c:60'])
        );
        // the port is up
        $this->assertEquals('1', $network_port->fields['ifinternalstatus']);
        $this->assertEquals('1', $network_port->fields['ifstatus']);

        //Redo inventory, but with removed last network card
        //and the port on the first card is down
        $xml_source = "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
<REQUEST>
  <CONTENT>
    <CONTROLLERS>
      <CAPTION>82540EM Gigabit Ethernet Controller</CAPTION>
      <MANUFACTURER>Intel Corporation</MANUFACTURER>
      <NAME>PRO/1000 MT Desktop Adapter</NAME>
      <PCISUBSYSTEMID>8086:001e</PCISUBSYSTEMID>
      <PRODUCTID>100e</PRODUCTID>
      <TYPE>Carte Intel(R) PRO/1000 MT pour station de travail</TYPE>
      <VENDORID>8086</VENDORID>
    </CONTROLLERS>
    <NETWORKS>
      <DESCRIPTION>Carte Intel(R) PRO/1000 MT pour station de travail</DESCRIPTION>
      <IPADDRESS>172.28.211.63</IPADDRESS>
      <IPDHCP>172.28.200.22</IPDHCP>
      <IPGATEWAY>172.28.211.1</IPGATEWAY>
      <IPMASK>255.255.255.0</IPMASK>
      <IPSUBNET>172.28.211.0</IPSUBNET>
      <MACADDR>08:00:27:16:9C:60</MACADDR>
      <PCIID>8086:100E:001E:8086</PCIID>
      <SPEED>-1</SPEED>
      <STATUS>Up</STATUS>
      <VIRTUALDEV>0</VIRTUALDEV>
    </NETWORKS>
    <HARDWARE>
      <NAME>pc002</NAME>
    </HARDWARE>
    <BIOS>
      <SSN>ggheb7ne7</SSN>
    </BIOS>
    <VERSIONCLIENT>FusionInventory-Agent_v2.3.19</VERSIONCLIENT>
  </CONTENT>
  <DEVICEID>test-pc002</DEVICEID>
  <QUERY>INVENTORY</QUERY>
</REQUEST>";

        $this->doInventory($xml_source, true);

        //we still have 3 network cards
        $cards = $device_net->find();
        $this->assertCount(3, $cards);

        //we now have 2 network cards linked to computer only
        $cards = $item_net->find(['itemtype' => 'Computer', 'items_id' => $computers_id]);
        $this->assertCount(2, $cards);

        //network card present in the inventory source is still dynamic
        $cards = $item_net->find(['itemtype' => 'Computer', 'items_id' => $computers_id, 'is_dynamic' => 1]);
        $this->assertCount(1, $cards);

        //network card not present in the inventory is still not dynamic
        $cards = $item_net->find(['itemtype' => 'Computer', 'items_id' => $computers_id, 'is_dynamic' => 0]);
        $this->assertCount(1, $cards);

        $this->assertTrue(
            $network_port->getFromDBByCrit(['mac' => '08:00:27:16:9c:60'])
        );
        // the port is up
        $this->assertEquals('1', $network_port->fields['ifinternalstatus']);
        // but the connection is down
        $this->assertEquals('2', $network_port->fields['ifstatus']);
    }

    public function testComputerNetworkPortMetrics()
    {
        $networkport = new \NetworkPort();
        $networkmetric = new \NetworkPortMetrics();

        $ifinbytes    = 3559673658;
        $ifoutbytes   = 3257789612;
        $ifouterrors  = 2316546841;
        $ifinerrors   = 8974561231;

        $xml_source = "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
        <REQUEST>
          <CONTENT>
            <NETWORKS>
              <DESCRIPTION>Ethernet</DESCRIPTION>
              <MACADDR>00:24:13:ea:a7:01</MACADDR>
              <STATUS>Up</STATUS>
              <TYPE>ethernet</TYPE>
              <IFINERRORS>$ifinerrors</IFINERRORS>
              <IFINBYTES>$ifinbytes</IFINBYTES>
              <IFOUTERRORS>$ifouterrors</IFOUTERRORS>
              <IFOUTBYTES>$ifoutbytes</IFOUTBYTES>
            </NETWORKS>
            <VERSIONCLIENT>FusionInventory-Inventory_v2.4.1</VERSIONCLIENT>
          </CONTENT>
          <DEVICEID>foo-computer</DEVICEID>
          <QUERY>INVENTORY</QUERY>
        </REQUEST>";

        $computer = getItemByTypeName('Computer', '_test_pc01');
        $computer_id = $computer->fields['id'];
        $this->assertGreaterThan(0, $computer_id);

        $converter = new Converter();
        $data = $converter->convert($xml_source);
        $json = json_decode($data);

        $conf = new Conf();

        $cardAsset = new NetworkCard($computer, $json->content->networks);
        $cardAsset->setExtraData((array) $json->content);
        $cardAsset->checkConf($conf);
        $cardAsset->prepare();

        // Simulate the MainAsset flow: collect NetworkCard ports and create them via handlePorts()
        // on the Computer main asset, which calls portCreated() → handlePortMetrics().
        $mainAsset = new Computer($computer, []);
        $mainAsset->checkConf($conf);
        $mainAsset->addNetworkPorts($cardAsset->getNetworkPorts());
        $mainAsset->handlePorts($computer::class, $computer_id);

        //get networkport
        $this->assertTrue(
            $networkport->getFromDbByCrit(['itemtype' => 'Computer', 'items_id' => $computer_id, 'instantiation_type' => 'NetworkPortEthernet', 'mac' => '00:24:13:ea:a7:01'])
        );

        //get networkport metric
        $this->assertTrue($networkmetric->getFromDbByCrit(['networkports_id' => $networkport->fields['id']]));

        $db_input = $networkmetric->fields;
        unset($db_input['date_creation']);
        unset($db_input['date_mod']);
        unset($db_input['id']);

        $expected_input = [
            "date"            => date('Y-m-d'),
            "ifinbytes"       => $ifinbytes,
            "ifinerrors"      => $ifinerrors,
            "ifoutbytes"      => $ifoutbytes,
            "ifouterrors"     => $ifouterrors,
            "networkports_id" => $networkport->fields['id'],
        ];
        $this->assertSame($expected_input, $db_input);

        // Test update path: new metric values
        $ifinbytes2   = 4559673658;
        $ifoutbytes2  = 4257789612;
        $ifouterrors2 = 3316546841;
        $ifinerrors2  = 9974561231;

        $xml_source2 = "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
        <REQUEST>
          <CONTENT>
            <NETWORKS>
              <DESCRIPTION>Ethernet</DESCRIPTION>
              <MACADDR>00:24:13:ea:a7:01</MACADDR>
              <STATUS>Up</STATUS>
              <TYPE>ethernet</TYPE>
              <IFINERRORS>$ifinerrors2</IFINERRORS>
              <IFINBYTES>$ifinbytes2</IFINBYTES>
              <IFOUTERRORS>$ifouterrors2</IFOUTERRORS>
              <IFOUTBYTES>$ifoutbytes2</IFOUTBYTES>
            </NETWORKS>
            <VERSIONCLIENT>FusionInventory-Inventory_v2.4.1</VERSIONCLIENT>
          </CONTENT>
          <DEVICEID>foo-computer</DEVICEID>
          <QUERY>INVENTORY</QUERY>
        </REQUEST>";

        $data2 = $converter->convert($xml_source2);
        $json2 = json_decode($data2);

        $cardAsset2 = new NetworkCard($computer, $json2->content->networks);
        $cardAsset2->setExtraData((array) $json2->content);
        $cardAsset2->checkConf($conf);
        $cardAsset2->prepare();

        $mainAsset2 = new Computer($computer, []);
        $mainAsset2->checkConf($conf);
        $mainAsset2->addNetworkPorts($cardAsset2->getNetworkPorts());
        $mainAsset2->handlePorts($computer::class, $computer_id);

        $this->assertTrue($networkmetric->getFromDbByCrit(['networkports_id' => $networkport->fields['id']]));

        $db_input2 = $networkmetric->fields;
        unset($db_input2['date_creation']);
        unset($db_input2['date_mod']);
        unset($db_input2['id']);

        $expected_input2 = [
            "date"            => date('Y-m-d'),
            "ifinbytes"       => $ifinbytes2,
            "ifinerrors"      => $ifinerrors2,
            "ifoutbytes"      => $ifoutbytes2,
            "ifouterrors"     => $ifouterrors2,
            "networkports_id" => $networkport->fields['id'],
        ];
        $this->assertSame($expected_input2, $db_input2);
    }

    public static function wifiNetworkPortSpeedProvider(): array
    {
        return [
            'current agent speeds in Mbit/s' => [258, 258_000_000, 2500, 2_500_000_000],
            'legacy agent speeds in bit/s' => [1_001_000, 1_001_000, 2_500_000, 2_500_000],
        ];
    }

    #[DataProvider('wifiNetworkPortSpeedProvider')]
    public function testWifiNetworkPortMTUSpeed(
        int $initial_speed,
        int $expected_initial_ifspeed,
        int $updated_speed,
        int $expected_updated_ifspeed
    ): void {
        $networkport = new \NetworkPort();
        $networkport_wifi = new \NetworkPortWifi();

        $xml_source = "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
        <REQUEST>
          <CONTENT>
            <NETWORKS>
              <DESCRIPTION>Wi-Fi</DESCRIPTION>
              <MACADDR>12:dd:31:e6:c3:d7</MACADDR>
              <STATUS>up</STATUS>
              <TYPE>wifi</TYPE>
              <SPEED>{$initial_speed}</SPEED>
              <MTU>1500</MTU>
            </NETWORKS>
          </CONTENT>
          <DEVICEID>foo-computer</DEVICEID>
          <QUERY>INVENTORY</QUERY>
        </REQUEST>";

        $computer = getItemByTypeName('Computer', '_test_pc01');
        $computer_id = $computer->fields['id'];
        $this->assertGreaterThan(0, $computer_id);

        $converter = new Converter();
        $data = $converter->convert($xml_source);
        $json = json_decode($data);

        $conf = new Conf();

        $cardAsset = new NetworkCard($computer, $json->content->networks);
        $cardAsset->setExtraData((array) $json->content);
        $cardAsset->checkConf($conf);
        $cardAsset->prepare();

        $mainAsset = new Computer($computer, []);
        $mainAsset->checkConf($conf);
        $mainAsset->addNetworkPorts($cardAsset->getNetworkPorts());
        $mainAsset->handlePorts($computer::class, $computer_id);

        //get networkport
        $this->assertTrue(
            $networkport->getFromDbByCrit(['itemtype' => 'Computer', 'items_id' => $computer_id, 'instantiation_type' => 'NetworkPortWifi', 'mac' => '12:dd:31:e6:c3:d7'])
        );

        $this->assertSame(1500, $networkport->fields['ifmtu']);
        $this->assertSame($expected_initial_ifspeed, $networkport->fields['ifspeed']);

        // Test update of existing port (this was failing before we added ifmtu/ifspeed to $np_dyn_props)
        $xml_source2 = "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
        <REQUEST>
          <CONTENT>
            <NETWORKS>
              <DESCRIPTION>Wi-Fi</DESCRIPTION>
              <MACADDR>12:dd:31:e6:c3:d7</MACADDR>
              <STATUS>up</STATUS>
              <TYPE>wifi</TYPE>
              <SPEED>{$updated_speed}</SPEED>
              <MTU>9000</MTU>
            </NETWORKS>
          </CONTENT>
          <DEVICEID>foo-computer</DEVICEID>
          <QUERY>INVENTORY</QUERY>
        </REQUEST>";

        $data2 = $converter->convert($xml_source2);
        $json2 = json_decode($data2);

        $cardAsset2 = new NetworkCard($computer, $json2->content->networks);
        $cardAsset2->setExtraData((array) $json2->content);
        $cardAsset2->checkConf($conf);
        $cardAsset2->prepare();

        $mainAsset2 = new Computer($computer, []);
        $mainAsset2->checkConf($conf);
        $mainAsset2->addNetworkPorts($cardAsset2->getNetworkPorts());
        $mainAsset2->handlePorts($computer::class, $computer_id);

        $this->assertTrue(
            $networkport->getFromDbByCrit(['itemtype' => 'Computer', 'items_id' => $computer_id, 'instantiation_type' => 'NetworkPortWifi', 'mac' => '12:dd:31:e6:c3:d7'])
        );

        $this->assertSame(9000, $networkport->fields['ifmtu']);
        $this->assertSame($expected_updated_ifspeed, $networkport->fields['ifspeed']);
    }

    public function testInventoryUpdateModernAgent()
    {
        $computer = new \Computer();
        $item_net = new \Item_DeviceNetworkCard();
        $device_net = new \DeviceNetworkCard();

        $xml_source = "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
<REQUEST>
  <CONTENT>
    <CONTROLLERS>
      <CAPTION>NetXtreme BCM5720 Gigabit Ethernet PCIe</CAPTION>
      <MANUFACTURER>Broadcom Inc. and subsidiaries</MANUFACTURER>
      <NAME>NetXtreme BCM5720 Gigabit Ethernet PCIe</NAME>
      <PCISUBSYSTEMID>1028:05e5</PCISUBSYSTEMID>
      <PRODUCTID>165f</PRODUCTID>
      <TYPE>Broadcom NetXtreme Gigabit Ethernet</TYPE>
      <VENDORID>14e4</VENDORID>
    </CONTROLLERS>
    <NETWORKS>
      <DESCRIPTION>Ethernet</DESCRIPTION>
      <MACADDR>00:11:22:33:44:55</MACADDR>
      <MANUFACTURER>Broadcom Inc. and subsidiaries</MANUFACTURER>
      <MODEL>Broadcom NetXtreme Gigabit Ethernet</MODEL>
      <PCIID>14E4:165F:05E5:1028</PCIID>
      <PNPDEVICEID>PCI\\VEN_14E4&amp;DEV_165F&amp;SUBSYS_05E51028&amp;REV_00\\000000112233445500</PNPDEVICEID>
      <SPEED>1000</SPEED>
      <STATUS>Up</STATUS>
      <TYPE>ethernet</TYPE>
      <VIRTUALDEV>0</VIRTUALDEV>
    </NETWORKS>
    <NETWORKS>
      <DESCRIPTION>Ethernet 2</DESCRIPTION>
      <MACADDR>00:11:22:33:44:66</MACADDR>
      <MANUFACTURER>Broadcom Inc. and subsidiaries</MANUFACTURER>
      <MODEL>Broadcom NetXtreme Gigabit Ethernet</MODEL>
      <PCIID>14E4:165F:05E5:1028</PCIID>
      <PNPDEVICEID>PCI\\VEN_14E4&amp;DEV_165F&amp;SUBSYS_05E51028&amp;REV_00\\000000112233446601</PNPDEVICEID>
      <SPEED>1000</SPEED>
      <STATUS>Up</STATUS>
      <TYPE>ethernet</TYPE>
      <VIRTUALDEV>0</VIRTUALDEV>
    </NETWORKS>
    <NETWORKS>
      <DESCRIPTION>LoadBalance</DESCRIPTION>
      <IPADDRESS>10.0.0.1</IPADDRESS>
      <IPGATEWAY>10.0.0.254</IPGATEWAY>
      <IPMASK>255.255.255.0</IPMASK>
      <IPSUBNET>10.0.0.0</IPSUBNET>
      <MACADDR>00:11:22:33:44:55</MACADDR>
      <MANUFACTURER>Microsoft</MANUFACTURER>
      <MODEL>Microsoft Network Adapter Multiplexor Driver</MODEL>
      <PNPDEVICEID>COMPOSITEBUS\MS_IMPLAT_MP\{12345678-1234-5678-1234-123456789012}</PNPDEVICEID>
      <SPEED>2000</SPEED>
      <STATUS>Up</STATUS>
      <TYPE>ethernet</TYPE>
      <VIRTUALDEV>1</VIRTUALDEV>
    </NETWORKS>
    <HARDWARE>
      <NAME>Server01</NAME>
      <UUID>4C4C4544-0000-0000-0000-000000000000</UUID>
    </HARDWARE>
    <VERSIONCLIENT>GLPI-Agent_v1.7</VERSIONCLIENT>
  </CONTENT>
  <DEVICEID>test-server01</DEVICEID>
  <QUERY>INVENTORY</QUERY>
</REQUEST>";

        $this->doInventory($xml_source, true);

        $computers_id = $computer->getFromDBByCrit(['name' => 'Server01']);
        $this->assertTrue($computers_id);
        $computers_id = $computer->fields['id'];

        // LoadBalance is discarded as a component in NetworkCard::prepare() because its description/model
        // matches no controller in CONTROLLERS.
        $cards = $item_net->find(['itemtype' => 'Computer', 'items_id' => $computers_id]);
        $this->assertCount(2, $cards);

        // Check if the designations were populated correctly based on model and controller matching
        $cards_by_mac = [];
        $device_cards = [];
        foreach ($cards as $card) {
            $cards_by_mac[$card['mac']] = $card['id'];
            $device_net->getFromDB($card['devicenetworkcards_id']);
            $device_cards[] = $device_net->fields['designation'];
        }

        $this->assertSame(
            ['NetXtreme BCM5720 Gigabit Ethernet PCIe', 'NetXtreme BCM5720 Gigabit Ethernet PCIe'],
            $device_cards
        );

        $item_control = new \Item_DeviceControl();
        $this->assertCount(0, $item_control->find(['itemtype' => 'Computer', 'items_id' => $computers_id]));

        // Ports must be linked to their Item_DeviceNetworkCard components on first inventory
        $networkport = new \NetworkPort();
        $networkport_ethernet = new \NetworkPortEthernet();
        $initial_port_ids = [];
        foreach (
            [
                'Ethernet'   => '00:11:22:33:44:55',
                'Ethernet 2' => '00:11:22:33:44:66',
            ] as $port_name => $mac
        ) {
            $this->assertTrue(
                $networkport->getFromDBByCrit([
                    'itemtype' => 'Computer',
                    'items_id' => $computers_id,
                    'name'     => $port_name,
                    'mac'      => $mac,
                ])
            );
            $initial_port_ids[$port_name] = $networkport->fields['id'];
            $this->assertTrue(
                $networkport_ethernet->getFromDBByCrit([
                    'networkports_id' => $networkport->fields['id'],
                ])
            );
            $this->assertGreaterThan(0, $networkport_ethernet->fields['items_devicenetworkcards_id']);
            $this->assertSame($cards_by_mac[$mac], $networkport_ethernet->fields['items_devicenetworkcards_id']);
        }

        // Simulate a computer inventoried before this fix:
        // generic "Network card item" designation and a duplicate dynamic controller entry
        $legacy_device = new \DeviceNetworkCard();
        $legacy_device_id = $legacy_device->add([
            'designation' => 'Network card item',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $legacy_device_id);

        $legacy_card_ids = [];
        foreach ($cards as $card) {
            $legacy_card_ids[] = $card['id'];
            $this->assertTrue(
                $item_net->update([
                    'id'                    => $card['id'],
                    'devicenetworkcards_id' => $legacy_device_id,
                ])
            );
        }

        $device_control = new \DeviceControl();
        $device_control_id = $device_control->add([
            'designation' => 'NetXtreme BCM5720 Gigabit Ethernet PCIe',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $device_control_id);
        $this->assertGreaterThan(
            0,
            $item_control->add([
                'itemtype'          => 'Computer',
                'items_id'          => $computers_id,
                'devicecontrols_id' => $device_control_id,
                'is_dynamic'        => 1,
            ])
        );
        $this->assertCount(1, $item_control->find(['itemtype' => 'Computer', 'items_id' => $computers_id]));

        // Re-run inventory: duplicate controller must be removed, cards recreated with the proper
        // designation (with no leftover legacy card rows), and ports re-linked to the new card IDs.
        $this->doInventory($xml_source, true);

        $this->assertCount(0, $item_control->find(['itemtype' => 'Computer', 'items_id' => $computers_id]));

        foreach ($legacy_card_ids as $legacy_card_id) {
            $this->assertFalse($item_net->getFromDB($legacy_card_id));
        }

        $upgraded_cards = $item_net->find(['itemtype' => 'Computer', 'items_id' => $computers_id]);
        $this->assertCount(2, $upgraded_cards);

        $upgraded_cards_by_mac = [];
        $upgraded_device_cards = [];
        foreach ($upgraded_cards as $card) {
            $upgraded_cards_by_mac[$card['mac']] = $card['id'];
            $device_net->getFromDB($card['devicenetworkcards_id']);
            $upgraded_device_cards[] = $device_net->fields['designation'];
        }

        $this->assertSame(
            ['NetXtreme BCM5720 Gigabit Ethernet PCIe', 'NetXtreme BCM5720 Gigabit Ethernet PCIe'],
            $upgraded_device_cards
        );

        foreach (
            [
                'Ethernet'   => '00:11:22:33:44:55',
                'Ethernet 2' => '00:11:22:33:44:66',
            ] as $port_name => $mac
        ) {
            $this->assertTrue(
                $networkport->getFromDBByCrit([
                    'itemtype' => 'Computer',
                    'items_id' => $computers_id,
                    'name'     => $port_name,
                    'mac'      => $mac,
                ])
            );
            $this->assertSame($initial_port_ids[$port_name], $networkport->fields['id']);
            $this->assertTrue(
                $networkport_ethernet->getFromDBByCrit([
                    'networkports_id' => $networkport->fields['id'],
                ])
            );
            $this->assertSame($upgraded_cards_by_mac[$mac], $networkport_ethernet->fields['items_devicenetworkcards_id']);
        }
    }

    public function testMultipleSameDriverFamilyNetworkCardsPciMatch(): void
    {
        $computer = new \Computer();
        $item_net = new \Item_DeviceNetworkCard();
        $device_net = new \DeviceNetworkCard();
        $item_control = new \Item_DeviceControl();

        $xml_source = "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
<REQUEST>
  <CONTENT>
    <CONTROLLERS>
      <CAPTION>NetXtreme BCM5720 Gigabit Ethernet PCIe</CAPTION>
      <MANUFACTURER>Broadcom Inc. and subsidiaries</MANUFACTURER>
      <NAME>NetXtreme BCM5720 Gigabit Ethernet PCIe</NAME>
      <PCISUBSYSTEMID>1028:05e5</PCISUBSYSTEMID>
      <PRODUCTID>165f</PRODUCTID>
      <TYPE>Broadcom NetXtreme Gigabit Ethernet</TYPE>
      <VENDORID>14e4</VENDORID>
    </CONTROLLERS>
    <CONTROLLERS>
      <CAPTION>NetXtreme BCM5719 Gigabit Ethernet PCIe</CAPTION>
      <MANUFACTURER>Broadcom Inc. and subsidiaries</MANUFACTURER>
      <NAME>NetXtreme BCM5719 Gigabit Ethernet PCIe</NAME>
      <PCISUBSYSTEMID>1028:05e5</PCISUBSYSTEMID>
      <PRODUCTID>1657</PRODUCTID>
      <TYPE>Broadcom NetXtreme Gigabit Ethernet</TYPE>
      <VENDORID>14e4</VENDORID>
    </CONTROLLERS>
    <NETWORKS>
      <DESCRIPTION>Ethernet</DESCRIPTION>
      <MACADDR>00:11:22:33:44:77</MACADDR>
      <MANUFACTURER>Broadcom Inc. and subsidiaries</MANUFACTURER>
      <MODEL>Broadcom NetXtreme Gigabit Ethernet</MODEL>
      <PCIID>14E4:165F:05E5:1028</PCIID>
      <SPEED>1000</SPEED>
      <STATUS>Up</STATUS>
      <TYPE>ethernet</TYPE>
      <VIRTUALDEV>0</VIRTUALDEV>
    </NETWORKS>
    <NETWORKS>
      <DESCRIPTION>Ethernet 2</DESCRIPTION>
      <MACADDR>00:11:22:33:44:88</MACADDR>
      <MANUFACTURER>Broadcom Inc. and subsidiaries</MANUFACTURER>
      <MODEL>Broadcom NetXtreme Gigabit Ethernet</MODEL>
      <PCIID>14E4:1657:05E5:1028</PCIID>
      <SPEED>1000</SPEED>
      <STATUS>Up</STATUS>
      <TYPE>ethernet</TYPE>
      <VIRTUALDEV>0</VIRTUALDEV>
    </NETWORKS>
    <HARDWARE>
      <NAME>Server02</NAME>
      <UUID>4C4C4544-0000-0000-0000-000000000002</UUID>
    </HARDWARE>
    <VERSIONCLIENT>GLPI-Agent_v1.7</VERSIONCLIENT>
  </CONTENT>
  <DEVICEID>test-server02</DEVICEID>
  <QUERY>INVENTORY</QUERY>
</REQUEST>";

        $this->doInventory($xml_source, true);

        $this->assertTrue($computer->getFromDBByCrit(['name' => 'Server02']));
        $computers_id = $computer->fields['id'];

        $cards = $item_net->find(['itemtype' => 'Computer', 'items_id' => $computers_id]);
        $this->assertCount(2, $cards);

        $designations_by_mac = [];
        foreach ($cards as $card) {
            $this->assertTrue($device_net->getFromDB($card['devicenetworkcards_id']));
            $designations_by_mac[$card['mac']] = $device_net->fields['designation'];
        }

        $this->assertSame([
            '00:11:22:33:44:77' => 'NetXtreme BCM5720 Gigabit Ethernet PCIe',
            '00:11:22:33:44:88' => 'NetXtreme BCM5719 Gigabit Ethernet PCIe',
        ], $designations_by_mac);

        $this->assertCount(0, $item_control->find(['itemtype' => 'Computer', 'items_id' => $computers_id]));
    }

    public function testWindowsPortRenamePreservesIdAndLinksNetworkCards(): void
    {
        $computer = new \Computer();
        $item_net = new \Item_DeviceNetworkCard();
        $device_net = new \DeviceNetworkCard();
        $item_control = new \Item_DeviceControl();
        $networkport = new \NetworkPort();
        $networkport_ethernet = new \NetworkPortEthernet();

        $xml_v118 = "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
<REQUEST>
  <CONTENT>
    <CONTROLLERS>
      <CAPTION>NetXtreme BCM5720 Gigabit Ethernet PCIe</CAPTION>
      <MANUFACTURER>Broadcom Inc. and subsidiaries</MANUFACTURER>
      <NAME>NetXtreme BCM5720 Gigabit Ethernet PCIe</NAME>
      <PCISUBSYSTEMID>1028:05e5</PCISUBSYSTEMID>
      <PRODUCTID>165f</PRODUCTID>
      <TYPE>Broadcom NetXtreme Gigabit Ethernet</TYPE>
      <VENDORID>14e4</VENDORID>
    </CONTROLLERS>
    <NETWORKS>
      <DESCRIPTION>Broadcom NetXtreme Gigabit Ethernet</DESCRIPTION>
      <MACADDR>00:11:22:33:55:11</MACADDR>
      <PCIID>14E4:165F:05E5:1028</PCIID>
      <PNPDEVICEID>PCI\\VEN_14E4&amp;DEV_165F&amp;SUBSYS_05E51028&amp;REV_00\\000000112233551100</PNPDEVICEID>
      <SPEED>1000</SPEED>
      <STATUS>Up</STATUS>
      <TYPE>ethernet</TYPE>
      <VIRTUALDEV>0</VIRTUALDEV>
    </NETWORKS>
    <NETWORKS>
      <DESCRIPTION>Broadcom NetXtreme Gigabit Ethernet #2</DESCRIPTION>
      <MACADDR>00:11:22:33:55:22</MACADDR>
      <PCIID>14E4:165F:05E5:1028</PCIID>
      <PNPDEVICEID>PCI\\VEN_14E4&amp;DEV_165F&amp;SUBSYS_05E51028&amp;REV_00\\000000112233552201</PNPDEVICEID>
      <SPEED>1000</SPEED>
      <STATUS>Up</STATUS>
      <TYPE>ethernet</TYPE>
      <VIRTUALDEV>0</VIRTUALDEV>
    </NETWORKS>
    <NETWORKS>
      <DESCRIPTION>Microsoft Network Adapter Multiplexor Driver</DESCRIPTION>
      <IPADDRESS>10.0.0.1</IPADDRESS>
      <IPGATEWAY>10.0.0.254</IPGATEWAY>
      <IPMASK>255.255.255.0</IPMASK>
      <IPSUBNET>10.0.0.0</IPSUBNET>
      <MACADDR>00:11:22:33:55:11</MACADDR>
      <PNPDEVICEID>COMPOSITEBUS\MS_IMPLAT_MP\{12345678-1234-5678-1234-567890129999}</PNPDEVICEID>
      <SPEED>2000</SPEED>
      <STATUS>Up</STATUS>
      <TYPE>ethernet</TYPE>
      <VIRTUALDEV>1</VIRTUALDEV>
    </NETWORKS>
    <HARDWARE>
      <NAME>ServerRename01</NAME>
      <UUID>4C4C4544-0000-0000-0000-000000000099</UUID>
    </HARDWARE>
    <VERSIONCLIENT>GLPI-Agent_v1.18</VERSIONCLIENT>
  </CONTENT>
  <DEVICEID>test-server-rename01</DEVICEID>
  <QUERY>INVENTORY</QUERY>
</REQUEST>";

        $this->doInventory($xml_v118, true);

        $this->assertTrue($computer->getFromDBByCrit(['name' => 'ServerRename01']));
        $computers_id = $computer->fields['id'];

        $ports = $networkport->find(['itemtype' => 'Computer', 'items_id' => $computers_id]);
        $this->assertCount(3, $ports);

        $expected_renames = [
            'Broadcom NetXtreme Gigabit Ethernet'          => 'Ethernet',
            'Broadcom NetXtreme Gigabit Ethernet #2'       => 'Ethernet 2',
            'Microsoft Network Adapter Multiplexor Driver' => 'LoadBalance',
        ];
        $initial_port_ids = [];
        foreach ($ports as $port) {
            $new_name = $expected_renames[$port['name']] ?? null;
            $this->assertNotNull($new_name);
            $initial_port_ids[$new_name] = $port['id'];
        }
        $this->assertCount(3, $initial_port_ids);

        $xml_v121 = "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
<REQUEST>
  <CONTENT>
    <CONTROLLERS>
      <CAPTION>NetXtreme BCM5720 Gigabit Ethernet PCIe</CAPTION>
      <MANUFACTURER>Broadcom Inc. and subsidiaries</MANUFACTURER>
      <NAME>NetXtreme BCM5720 Gigabit Ethernet PCIe</NAME>
      <PCISUBSYSTEMID>1028:05e5</PCISUBSYSTEMID>
      <PRODUCTID>165f</PRODUCTID>
      <TYPE>Broadcom NetXtreme Gigabit Ethernet</TYPE>
      <VENDORID>14e4</VENDORID>
    </CONTROLLERS>
    <NETWORKS>
      <DESCRIPTION>Ethernet</DESCRIPTION>
      <MACADDR>00:11:22:33:55:11</MACADDR>
      <MANUFACTURER>Broadcom Inc. and subsidiaries</MANUFACTURER>
      <MODEL>Broadcom NetXtreme Gigabit Ethernet</MODEL>
      <PCIID>14E4:165F:05E5:1028</PCIID>
      <PNPDEVICEID>PCI\\VEN_14E4&amp;DEV_165F&amp;SUBSYS_05E51028&amp;REV_00\\000000112233551100</PNPDEVICEID>
      <SPEED>1000</SPEED>
      <STATUS>Up</STATUS>
      <TYPE>ethernet</TYPE>
      <VIRTUALDEV>0</VIRTUALDEV>
    </NETWORKS>
    <NETWORKS>
      <DESCRIPTION>Ethernet 2</DESCRIPTION>
      <MACADDR>00:11:22:33:55:22</MACADDR>
      <MANUFACTURER>Broadcom Inc. and subsidiaries</MANUFACTURER>
      <MODEL>Broadcom NetXtreme Gigabit Ethernet</MODEL>
      <PCIID>14E4:165F:05E5:1028</PCIID>
      <PNPDEVICEID>PCI\\VEN_14E4&amp;DEV_165F&amp;SUBSYS_05E51028&amp;REV_00\\000000112233552201</PNPDEVICEID>
      <SPEED>1000</SPEED>
      <STATUS>Up</STATUS>
      <TYPE>ethernet</TYPE>
      <VIRTUALDEV>0</VIRTUALDEV>
    </NETWORKS>
    <NETWORKS>
      <DESCRIPTION>LoadBalance</DESCRIPTION>
      <IPADDRESS>10.0.0.1</IPADDRESS>
      <IPGATEWAY>10.0.0.254</IPGATEWAY>
      <IPMASK>255.255.255.0</IPMASK>
      <IPSUBNET>10.0.0.0</IPSUBNET>
      <MACADDR>00:11:22:33:55:11</MACADDR>
      <MANUFACTURER>Microsoft</MANUFACTURER>
      <MODEL>Microsoft Network Adapter Multiplexor Driver</MODEL>
      <PNPDEVICEID>COMPOSITEBUS\MS_IMPLAT_MP\{12345678-1234-5678-1234-567890129999}</PNPDEVICEID>
      <SPEED>2000</SPEED>
      <STATUS>Up</STATUS>
      <TYPE>ethernet</TYPE>
      <VIRTUALDEV>1</VIRTUALDEV>
    </NETWORKS>
    <HARDWARE>
      <NAME>ServerRename01</NAME>
      <UUID>4C4C4544-0000-0000-0000-000000000099</UUID>
    </HARDWARE>
    <VERSIONCLIENT>GLPI-Agent_v1.21</VERSIONCLIENT>
  </CONTENT>
  <DEVICEID>test-server-rename01</DEVICEID>
  <QUERY>INVENTORY</QUERY>
</REQUEST>";

        $this->doInventory($xml_v121, true);

        $upgraded_ports = $networkport->find(['itemtype' => 'Computer', 'items_id' => $computers_id]);
        $this->assertCount(3, $upgraded_ports);

        $cards = $item_net->find(['itemtype' => 'Computer', 'items_id' => $computers_id]);
        $this->assertCount(2, $cards);

        $cards_by_mac = [];
        $device_cards = [];
        foreach ($cards as $card) {
            $cards_by_mac[$card['mac']] = $card['id'];
            $this->assertTrue($device_net->getFromDB($card['devicenetworkcards_id']));
            $device_cards[] = $device_net->fields['designation'];
        }
        $this->assertSame(
            ['NetXtreme BCM5720 Gigabit Ethernet PCIe', 'NetXtreme BCM5720 Gigabit Ethernet PCIe'],
            $device_cards
        );
        $this->assertCount(0, $item_control->find(['itemtype' => 'Computer', 'items_id' => $computers_id]));

        foreach (
            [
                'Ethernet'    => '00:11:22:33:55:11',
                'Ethernet 2'  => '00:11:22:33:55:22',
                'LoadBalance' => '00:11:22:33:55:11',
            ] as $port_name => $mac
        ) {
            $this->assertTrue(
                $networkport->getFromDBByCrit([
                    'itemtype' => 'Computer',
                    'items_id' => $computers_id,
                    'name'     => $port_name,
                    'mac'      => $mac,
                ])
            );
            $this->assertSame($initial_port_ids[$port_name], $networkport->fields['id']);

            if ($port_name !== 'LoadBalance') {
                $this->assertTrue(
                    $networkport_ethernet->getFromDBByCrit([
                        'networkports_id' => $networkport->fields['id'],
                    ])
                );
                $this->assertSame($cards_by_mac[$mac], $networkport_ethernet->fields['items_devicenetworkcards_id']);
            }
        }
    }
}
