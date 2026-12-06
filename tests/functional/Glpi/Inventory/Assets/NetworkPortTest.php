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

use DateInterval;
use DateTime;
use Glpi\Inventory\Conf;
use Glpi\Inventory\Converter;
use Glpi\Inventory\Inventory;
use Glpi\Tests\AbstractInventoryAsset;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

class NetworkPortTest extends AbstractInventoryAsset
{
    public static function assetProvider(): array
    {
        return [
            [
                'xml'    => "<?xml version=\"1.0\"?>
<REQUEST>
<CONTENT>
   <DEVICE>
      <INFO>
        <COMMENTS>ProCurve J9085A</COMMENTS>
        <FIRMWARE>R.10.06 R.11.60</FIRMWARE>
        <ID>123</ID>
        <IPS>
          <IP>192.168.1.56</IP>
          <IP>192.168.10.56</IP>
        </IPS>
        <LOCATION>BAT A - Niv 3</LOCATION>
        <MAC>b4:39:d6:3a:7f:00</MAC>
        <MODEL>J9085A</MODEL>
        <NAME>FR-SW01</NAME>
        <SERIAL>CN536H7J</SERIAL>
        <TYPE>NETWORKING</TYPE>
        <UPTIME>8 days, 01:48:57.95</UPTIME>
      </INFO>
      <PORTS>
        <PORT>
          <CONNECTIONS>
            <CONNECTION>
              <MAC>00:40:9d:3b:7f:c4</MAC>
            </CONNECTION>
          </CONNECTIONS>
          <IFDESCR>3</IFDESCR>
          <IFNAME>3</IFNAME>
          <IFNUMBER>3</IFNUMBER>
          <IFSTATUS>1</IFSTATUS>
          <IFTYPE>6</IFTYPE>
          <MAC>b4:39:d6:3b:22:bd</MAC>
          <VLANS>
            <VLAN>
              <NAME>VLAN160</NAME>
              <NUMBER>160</NUMBER>
            </VLAN>
          </VLANS>
        </PORT>
      </PORTS>
   </DEVICE>
</CONTENT>
</REQUEST>",
                'ports'        => ['{"ifdescr":"3","ifname":"3","ifnumber":3,"ifstatus":1,"iftype":6,"trunk":false,"mac":"b4:39:d6:3b:22:bd","instantiation_type":"NetworkPortEthernet","name":"3","logical_number":3}'],
                'connections'  => '{"3":["00:40:9d:3b:7f:c4"]}',
                'vlans'        => '{"3":[{"name":"VLAN160","tag":"160"}]}',
                'aggregates'   => '[]',
            ], [
                'xml'          => "<?xml version=\"1.0\"?>
<REQUEST>
<CONTENT>
   <DEVICE>
      <INFO>
        <COMMENTS>ProCurve J9085A</COMMENTS>
        <FIRMWARE>R.10.06 R.11.60</FIRMWARE>
        <ID>123</ID>
        <IPS>
          <IP>192.168.1.56</IP>
          <IP>192.168.10.56</IP>
        </IPS>
        <LOCATION>BAT A - Niv 3</LOCATION>
        <MAC>b4:39:d6:3a:7f:00</MAC>
        <MODEL>J9085A</MODEL>
        <NAME>FR-SW01</NAME>
        <SERIAL>CN536H7J</SERIAL>
        <TYPE>NETWORKING</TYPE>
        <UPTIME>8 days, 01:48:57.95</UPTIME>
      </INFO>
      <PORTS>
         <PORT>
           <AGGREGATE>
             <PORT>10001</PORT>
             <PORT>10002</PORT>
           </AGGREGATE>
           <IFDESCR>Port-channel10</IFDESCR>
           <IFINERRORS>0</IFINERRORS>
           <IFINOCTETS>1076823325</IFINOCTETS>
           <IFINTERNALSTATUS>1</IFINTERNALSTATUS>
           <IFLASTCHANGE>15 days, 23:20:53.24</IFLASTCHANGE>
           <IFMTU>1500</IFMTU>
           <IFNAME>Po10</IFNAME>
           <IFNUMBER>5010</IFNUMBER>
           <IFOUTERRORS>0</IFOUTERRORS>
           <IFOUTOCTETS>2179528910</IFOUTOCTETS>
           <IFSPEED>4294967295</IFSPEED>
           <IFSTATUS>1</IFSTATUS>
           <IFTYPE>56</IFTYPE>
           <MAC>c4:64:13:8c:7e:b5</MAC>
         </PORT>
         <PORT>
           <IFDESCR>Agg one</IFDESCR>
           <IFINERRORS>0</IFINERRORS>
           <IFINOCTETS>0</IFINOCTETS>
           <IFINTERNALSTATUS>1</IFINTERNALSTATUS>
           <IFLASTCHANGE>18 days, 23:20:53.24</IFLASTCHANGE>
           <IFMTU>1500</IFMTU>
           <IFNAME>Agg01</IFNAME>
           <IFNUMBER>10001</IFNUMBER>
           <IFOUTERRORS>0</IFOUTERRORS>
           <IFOUTOCTETS>0</IFOUTOCTETS>
           <IFSPEED>4294967295</IFSPEED>
           <IFSTATUS>1</IFSTATUS>
           <IFTYPE>6</IFTYPE>
           <MAC>c4:64:13:8c:7e:b6</MAC>
         </PORT>
         <PORT>
           <IFDESCR>Agg two</IFDESCR>
           <IFINERRORS>0</IFINERRORS>
           <IFINOCTETS>0</IFINOCTETS>
           <IFINTERNALSTATUS>1</IFINTERNALSTATUS>
           <IFLASTCHANGE>17 days, 23:20:53.24</IFLASTCHANGE>
           <IFMTU>1500</IFMTU>
           <IFNAME>Agg02</IFNAME>
           <IFNUMBER>10002</IFNUMBER>
           <IFOUTERRORS>0</IFOUTERRORS>
           <IFOUTOCTETS>0</IFOUTOCTETS>
           <IFSPEED>4294967295</IFSPEED>
           <IFSTATUS>1</IFSTATUS>
           <IFTYPE>6</IFTYPE>
           <MAC>c4:64:13:8c:7e:b7</MAC>
         </PORT>
      </PORTS>
   </DEVICE>
</CONTENT>
</REQUEST>",
                'ports'         => [
                    '{"ifdescr":"Port-channel10","ifinerrors":0,"ifinternalstatus":1,"iflastchange":"15 days, 23:20:53.24","ifmtu":1500,"ifname":"Po10","ifnumber":5010,"ifouterrors":0,"ifspeed":4294967295,"ifstatus":1,"iftype":56,"trunk":false,"mac":"c4:64:13:8c:7e:b5","instantiation_type":"NetworkPortFiberchannel","name":"Po10","logical_number":5010,"ifinbytes":1076823325,"ifoutbytes":2179528910}',
                    '{"ifdescr":"Agg one","ifinerrors":0,"ifinternalstatus":1,"iflastchange":"18 days, 23:20:53.24","ifmtu":1500,"ifname":"Agg01","ifnumber":10001,"ifouterrors":0,"ifspeed":4294967295,"ifstatus":1,"iftype":6,"trunk":false,"mac":"c4:64:13:8c:7e:b6","instantiation_type":"NetworkPortEthernet","name":"Agg01","logical_number":10001,"ifinbytes":0,"ifoutbytes":0}',
                    '{"ifdescr":"Agg two","ifinerrors":0,"ifinternalstatus":1,"iflastchange":"17 days, 23:20:53.24","ifmtu":1500,"ifname":"Agg02","ifnumber":10002,"ifouterrors":0,"ifspeed":4294967295,"ifstatus":1,"iftype":6,"trunk":false,"mac":"c4:64:13:8c:7e:b7","instantiation_type":"NetworkPortEthernet","name":"Agg02","logical_number":10002,"ifinbytes":0,"ifoutbytes":0}',
                ],
                'connections'  => '',
                'vlans'        => '',
                'aggregates'   => '{"5010":{"aggregates":{"10001":0,"10002":0}}}',
            ], [
                'xml'          => "<?xml version=\"1.0\"?>
<REQUEST>
<CONTENT>
   <DEVICE>
      <FIRMWARES>
        <DESCRIPTION>device firmware</DESCRIPTION>
        <MANUFACTURER>Cisco</MANUFACTURER>
        <NAME>Catalyst 3750-24/48</NAME>
        <TYPE>device</TYPE>
        <VERSION>12.2(55)SE6</VERSION>
      </FIRMWARES>
      <INFO>
        <COMMENTS>Cisco IOS Software, C3750 Software (C3750-IPSERVICESK9-M), Version 12.2(55)SE6, RELEASE SOFTWARE (fc1)
Technical Support: http://www.cisco.com/techsupport
Copyright (c) 1986-2012 by Cisco Systems, Inc.
Compiled Mon 23-Jul-12 13:22 by prod_rel_team</COMMENTS>
        <CPU>47</CPU>
        <FIRMWARE>12.2(55)SE6</FIRMWARE>
        <ID>0</ID>
        <IPS>
          <IP>10.1.0.100</IP>
          <IP>10.1.0.22</IP>
          <IP>10.1.0.41</IP>
          <IP>10.1.0.45</IP>
          <IP>10.1.0.59</IP>
          <IP>10.11.11.1</IP>
          <IP>10.11.11.5</IP>
          <IP>10.11.13.1</IP>
          <IP>10.11.13.5</IP>
        </IPS>
        <LOCATION>paris</LOCATION>
        <MAC>00:23:ac:6a:01:00</MAC>
        <MANUFACTURER>Cisco</MANUFACTURER>
        <MODEL>Catalyst 3750-24/48</MODEL>
        <NAME>3k-1-pa.glpi-project.org</NAME>
        <RAM>128</RAM>
        <SERIAL>FOC1243W0ED</SERIAL>
        <TYPE>NETWORKING</TYPE>
        <UPTIME>103 days, 13:53:28.28</UPTIME>
      </INFO>
      <PORTS>
        <PORT>
          <AGGREGATE>
            <PORT>11646</PORT>
            <PORT>13645</PORT>
          </AGGREGATE>
          <CONNECTIONS>
            <CONNECTION>
              <MAC>00:14:4f:f2:b7:fd</MAC>
              <MAC>00:14:4f:f2:b7:fe</MAC>
            </CONNECTION>
          </CONNECTIONS>
          <IFALIAS>lag1.glpi-project.org</IFALIAS>
          <IFDESCR>Port-channel6</IFDESCR>
          <IFINERRORS>0</IFINERRORS>
          <IFINOCTETS>82823274</IFINOCTETS>
          <IFINTERNALSTATUS>1</IFINTERNALSTATUS>
          <IFLASTCHANGE>32.65 seconds</IFLASTCHANGE>
          <IFMTU>9000</IFMTU>
          <IFNAME>Po6</IFNAME>
          <IFNUMBER>5006</IFNUMBER>
          <IFOUTERRORS>0</IFOUTERRORS>
          <IFOUTOCTETS>657139488</IFOUTOCTETS>
          <IFSPEED>2000000000</IFSPEED>
          <IFSTATUS>1</IFSTATUS>
          <IFTYPE>56</IFTYPE>
          <MAC>00:14:a9:37:ee:2d</MAC>
          <TRUNK>0</TRUNK>
          <VLANS>
            <VLAN>
              <NAME>san-replication</NAME>
              <NUMBER>206</NUMBER>
            </VLAN>
          </VLANS>
        </PORT>
        <PORT>
          <IFALIAS>net1.glpi-project.org</IFALIAS>
          <IFDESCR>GigabitEthernet4/0/46</IFDESCR>
          <IFINERRORS>0</IFINERRORS>
          <IFINOCTETS>38145664</IFINOCTETS>
          <IFINTERNALSTATUS>1</IFINTERNALSTATUS>
          <IFLASTCHANGE>5 minutes, 50.26</IFLASTCHANGE>
          <IFMTU>9000</IFMTU>
          <IFNAME>Gi4/0/46</IFNAME>
          <IFNUMBER>11646</IFNUMBER>
          <IFOUTERRORS>0</IFOUTERRORS>
          <IFOUTOCTETS>167335360</IFOUTOCTETS>
          <IFPORTDUPLEX>3</IFPORTDUPLEX>
          <IFSPEED>1000000000</IFSPEED>
          <IFSTATUS>1</IFSTATUS>
          <IFTYPE>6</IFTYPE>
          <MAC>00:19:2f:08:8f:2e</MAC>
          <TRUNK>0</TRUNK>
          <VLANS>
            <VLAN>
              <NAME>san-replication</NAME>
              <NUMBER>206</NUMBER>
            </VLAN>
          </VLANS>
        </PORT>
        <PORT>
          <IFALIAS>net2.glpi-project.org</IFALIAS>
          <IFDESCR>GigabitEthernet8/0/45</IFDESCR>
          <IFINERRORS>0</IFINERRORS>
          <IFINOCTETS>40326934</IFINOCTETS>
          <IFINTERNALSTATUS>1</IFINTERNALSTATUS>
          <IFLASTCHANGE>30.69 seconds</IFLASTCHANGE>
          <IFMTU>9000</IFMTU>
          <IFNAME>Gi8/0/45</IFNAME>
          <IFNUMBER>13645</IFNUMBER>
          <IFOUTERRORS>0</IFOUTERRORS>
          <IFOUTOCTETS>454911808</IFOUTOCTETS>
          <IFPORTDUPLEX>3</IFPORTDUPLEX>
          <IFSPEED>1000000000</IFSPEED>
          <IFSTATUS>1</IFSTATUS>
          <IFTYPE>6</IFTYPE>
          <MAC>00:14:a9:37:ee:2d</MAC>
          <TRUNK>0</TRUNK>
          <VLANS>
            <VLAN>
              <NAME>san-replication</NAME>
              <NUMBER>206</NUMBER>
            </VLAN>
          </VLANS>
        </PORT>
     </PORTS>
   </DEVICE>
</CONTENT>
</REQUEST>",
                'ports'  => [
                    '{"ifalias":"lag1.glpi-project.org","ifdescr":"Port-channel6","ifinerrors":0,"ifinternalstatus":1,"iflastchange":"32.65 seconds","ifmtu":9000,"ifname":"Po6","ifnumber":5006,"ifouterrors":0,"ifspeed":2000000000,"ifstatus":1,"iftype":56,"mac":"00:14:a9:37:ee:2d","trunk":false,"instantiation_type":"NetworkPortFiberchannel","name":"Po6","logical_number":5006,"ifinbytes":82823274,"ifoutbytes":657139488}',
                    '{"ifalias":"net1.glpi-project.org","ifdescr":"GigabitEthernet4\/0\/46","ifinerrors":0,"ifinternalstatus":1,"iflastchange":"5 minutes, 50.26","ifmtu":9000,"ifname":"Gi4\/0\/46","ifnumber":11646,"ifouterrors":0,"ifportduplex":3,"ifspeed":1000000000,"ifstatus":1,"iftype":6,"mac":"00:19:2f:08:8f:2e","trunk":false,"instantiation_type":"NetworkPortEthernet","name":"Gi4\/0\/46","logical_number":11646,"portduplex":3,"ifinbytes":38145664,"ifoutbytes":167335360}',
                    '{"ifalias":"net2.glpi-project.org","ifdescr":"GigabitEthernet8\/0\/45","ifinerrors":0,"ifinternalstatus":1,"iflastchange":"30.69 seconds","ifmtu":9000,"ifname":"Gi8\/0\/45","ifnumber":13645,"ifouterrors":0,"ifportduplex":3,"ifspeed":1000000000,"ifstatus":1,"iftype":6,"mac":"00:14:a9:37:ee:2d","trunk":false,"instantiation_type":"NetworkPortEthernet","name":"Gi8\/0\/45","logical_number":13645,"portduplex":3,"ifinbytes":40326934,"ifoutbytes":454911808}',
                ],
                'connections'  => '{"5006":["00:14:4f:f2:b7:fd","00:14:4f:f2:b7:fe"]}',
                'vlans'        => '{"5006":[{"name":"san-replication","tag":"206"}],"11646":[{"name":"san-replication","tag":"206"}],"13645":[{"name":"san-replication","tag":"206"}]}',
                'aggregates'   => '{"5006":{"aggregates":{"11646":0,"13645":0}}}',
            ],
        ];
    }

    #[DataProvider('assetProvider')]
    public function testPrepare($xml, $ports, $connections, $vlans, $aggregates)
    {
        $converter = new Converter();
        $data = $converter->convert($xml);
        $json = json_decode($data);

        $neteq = new \NetworkEquipment();
        $this->assertGreaterThan(
            0,
            $neteq->add([
                'name'   => 'My network equipment',
                'entities_id'  => 0,
            ])
        );

        $asset = new \Glpi\Inventory\Asset\NetworkPort($neteq, $json->content->network_ports);
        $asset->setMainAsset(new \Glpi\Inventory\MainAsset\NetworkEquipment($neteq, []));
        $asset->setExtraData((array) $json->content);
        $results = $asset->prepare();

        foreach ($results as $key => $result) {
            $this->assertEquals(json_decode($ports[$key]), $result);
        }
        $this->assertEquals((array) json_decode($connections), $asset->getPart('connections'));
        $this->assertEquals((array) json_decode($vlans), $asset->getPart('vlans'));
        $this->assertEquals(json_decode($aggregates, true), $asset->getPart('aggregates'));
    }

    public function testNetworkPortMetrics()
    {
        $networkport = new \NetworkPort();
        $networkmetric = new \NetworkPortMetrics();
        $networkequipment = new \NetworkEquipment();

        $ifinbytes    = 3559673658;
        $ifoutbytes   = 3257789612;
        $ifouterrors  = 2316546841;
        $ifinerrors   = 8974561231;

        //First step : import NetworkEquipement with only one NetworkPort (Ethernet)
        //check metrics data (only one)
        $xml_source = "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
        <REQUEST>
          <CONTENT>
            <DEVICE>
              <COMPONENTS>
                <COMPONENT>
                  <CONTAINEDININDEX>0</CONTAINEDININDEX>
                  <DESCRIPTION>WS-C2960-24TC-L</DESCRIPTION>
                  <FIRMWARE>12.2(58)SE1</FIRMWARE>
                  <FRU>2</FRU>
                  <INDEX>1001</INDEX>
                  <MODEL>WS-C2960-24TC-L</MODEL>
                  <NAME>1</NAME>
                  <REVISION>V05</REVISION>
                  <SERIAL>FOC1247X5DX</SERIAL>
                  <TYPE>chassis</TYPE>
                  <VERSION>12.2(58)SE1</VERSION>
                </COMPONENT>
                <COMPONENT>
                  <CONTAINEDININDEX>1001</CONTAINEDININDEX>
                  <DESCRIPTION>WS-C2960-24TC-L - Fixed Module 0</DESCRIPTION>
                  <FRU>2</FRU>
                  <INDEX>1002</INDEX>
                  <NAME>WS-C2960-24TC-L - Fixed Module 0</NAME>
                  <TYPE>module</TYPE>
                </COMPONENT>
              </COMPONENTS>
              <FIRMWARES>
                <DESCRIPTION>device firmware</DESCRIPTION>
                <MANUFACTURER>Cisco</MANUFACTURER>
                <NAME>Catalyst 2960-24TC</NAME>
                <TYPE>device</TYPE>
                <VERSION>12.2(58)SE1</VERSION>
              </FIRMWARES>
              <INFO>
                <COMMENTS>Cisco IOS Software, C2960 Software (C2960-LANBASEK9-M), Version 12.2(58)SE1, RELEASE SOFTWARE (fc1)
        Technical Support: http://www.cisco.com/techsupport
        Copyright (c) 1986-2011 by Cisco Systems, Inc.
        Compiled Thu 05-May-11 02:53 by prod_rel_team</COMMENTS>
                <FIRMWARE>12.2(58)SE1</FIRMWARE>
                <ID>0</ID>
                <IPS>
                  <IP>192.168.1.27</IP>
                </IPS>
                <MAC>00:24:13:ea:a7:00</MAC>
                <MANUFACTURER>Cisco</MANUFACTURER>
                <MODEL>Catalyst 2960-24TC</MODEL>
                <NAME>CB-27.example.com</NAME>
                <SERIAL>FOC1247X5DX</SERIAL>
                <TYPE>NETWORKING</TYPE>
                <UPTIME>38 days, 4:05:41.99</UPTIME>
              </INFO>
              <PORTS>
                <PORT>
                  <IFALIAS>pixin-int1-inside</IFALIAS>
                  <IFDESCR>FastEthernet0/1</IFDESCR>
                  <IFINERRORS>$ifinerrors</IFINERRORS>
                  <IFINOCTETS>$ifinbytes</IFINOCTETS>
                  <IFINTERNALSTATUS>1</IFINTERNALSTATUS>
                  <IFLASTCHANGE>4 days, 3:53:43.54</IFLASTCHANGE>
                  <IFMTU>1500</IFMTU>
                  <IFNAME>Fa0/1</IFNAME>
                  <IFNUMBER>10001</IFNUMBER>
                  <IFOUTERRORS>$ifouterrors</IFOUTERRORS>
                  <IFOUTOCTETS>$ifoutbytes</IFOUTOCTETS>
                  <IFPORTDUPLEX>2</IFPORTDUPLEX>
                  <IFSPEED>100000000</IFSPEED>
                  <IFSTATUS>1</IFSTATUS>
                  <IFTYPE>6</IFTYPE>
                  <MAC>00:24:13:ea:a7:01</MAC>
                </PORT>
              </PORTS>
            </DEVICE>
            <MODULEVERSION>5.1</MODULEVERSION>
            <PROCESSNUMBER>1</PROCESSNUMBER>
          </CONTENT>
          <DEVICEID>foo</DEVICEID>
          <QUERY>SNMPQUERY</QUERY>
        </REQUEST>";

        //networkequipment inventory
        $inventory = $this->doInventory($xml_source, true);

        //check networkequipment
        $networkequipment_id = $inventory->getItem()->fields['id'];
        $this->assertGreaterThan(0, $networkequipment_id);

        //get networkport
        $this->assertTrue(
            $networkport->getFromDbByCrit(['itemtype' => 'NetworkEquipment', 'items_id' => $networkequipment_id, 'instantiation_type' => 'NetworkPortEthernet'])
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

        //no lock
        $lockedfield = new \Lockedfield();
        $this->assertTrue($lockedfield->isHandled($networkport));
        $this->assertEmpty($lockedfield->getLockedValues($networkport->getType(), $networkport->fields['id']));

        //change 'date' to yesterday to get new metric after reimport (2nd step)
        $currentDate = new DateTime(date('Y-m-d'));
        $yesterdayTime = $currentDate->sub(new DateInterval('P1D'));
        $yesterday = $yesterdayTime->format('Y-m-d');
        $networkmetric->fields['date'] = $yesterday;

        $this->assertTrue($networkmetric->update($networkmetric->fields));
        $this->assertSame($yesterday, $networkmetric->fields['date']);

        //Second step : import NetworkEquipement again but with new metrics
        //check metrics data for today
        $old_ifinbytes    = $ifinbytes;
        $old_ifoutbytes   = $ifoutbytes;
        $old_ifinerrors   = $ifinerrors;
        $old_ifouterrors  = $ifouterrors;

        $ifinbytes    = 7059673658;
        $ifoutbytes   = 6457789612;
        $ifinerrors   = 7894567922;
        $ifouterrors  = 1423578578;

        $xml_source = str_replace($old_ifinbytes, $ifinbytes, $xml_source);
        $xml_source = str_replace($old_ifoutbytes, $ifoutbytes, $xml_source);
        $xml_source = str_replace($old_ifinerrors, $ifinerrors, $xml_source);
        $xml_source = str_replace($old_ifouterrors, $ifouterrors, $xml_source);

        //networkequipment inventory
        $inventory = $this->doInventory($xml_source, true);

        //now we have two metrics, one for yesterday and one for today
        $metrics = $networkmetric->find(['networkports_id' => $networkport->fields['id']]);
        $this->assertCount(2, $metrics);

        //get networkport metric for today
        $this->assertTrue($networkmetric->getFromDbByCrit(['networkports_id' => $networkport->fields['id'], "date" => date('Y-m-d')]));

        $db_input = $networkmetric->fields;
        unset($db_input['date_creation']);
        unset($db_input['date_mod']);
        unset($db_input['id']);

        //check metrics data
        $expected_input = [
            "date"            => date('Y-m-d'),
            "ifinbytes"       => $ifinbytes,
            "ifinerrors"      => $ifinerrors,
            "ifoutbytes"      => $ifoutbytes,
            "ifouterrors"     => $ifouterrors,
            "networkports_id" => $networkport->fields['id'],
        ];
        $this->assertSame($expected_input, $db_input);

        //no lock
        $lockedfield = new \Lockedfield();
        $this->assertTrue($lockedfield->isHandled($networkport));
        $this->assertEmpty($lockedfield->getLockedValues($networkport->getType(), $networkport->fields['id']));

        //Third step : import NetworkEquipement again but with new metrics
        //check that the previous data are updated

        $old_ifinbytes    = $ifinbytes;
        $old_ifoutbytes   = $ifoutbytes;
        $old_ifinerrors   = $ifinerrors;
        $old_ifouterrors  = $ifouterrors;

        $ifinbytes    = 8059673658;
        $ifoutbytes   = 7457789612;
        $ifinerrors   = 7894561232;
        $ifouterrors  = 4521358975;

        $xml_source = str_replace($old_ifinbytes, $ifinbytes, $xml_source);
        $xml_source = str_replace($old_ifoutbytes, $ifoutbytes, $xml_source);
        $xml_source = str_replace($old_ifinerrors, $ifinerrors, $xml_source);
        $xml_source = str_replace($old_ifouterrors, $ifouterrors, $xml_source);

        //networkequipment inventory
        $inventory = $this->doInventory($xml_source, true);

        //we still have two metrics, but today metrics are updated
        $metrics = $networkmetric->find(['networkports_id' => $networkport->fields['id']]);
        $this->assertCount(2, $metrics);

        //get networkport metric for today
        $this->assertTrue($networkmetric->getFromDbByCrit(['networkports_id' => $networkport->fields['id'], "date" => date('Y-m-d')]));

        $db_input = $networkmetric->fields;
        unset($db_input['date_creation']);
        unset($db_input['date_mod']);
        unset($db_input['id']);

        //check metrics data
        $expected_input = [
            "date"            => date('Y-m-d'),
            "ifinbytes"       => $ifinbytes,
            "ifinerrors"      => $ifinerrors,
            "ifoutbytes"      => $ifoutbytes,
            "ifouterrors"     => $ifouterrors,
            "networkports_id" => $networkport->fields['id'],
        ];
        $this->assertSame($expected_input, $db_input);

        //no lock
        $lockedfield = new \Lockedfield();
        $this->assertTrue($lockedfield->isHandled($networkport));
        $this->assertEmpty($lockedfield->getLockedValues($networkport->getType(), $networkport->fields['id']));
    }

    public function testNetworkPortEthernetSpeed()
    {
        $networkport = new \NetworkPort();
        $ethernet    = new \NetworkPortEthernet();

        //import a NetworkEquipment with an Ethernet port reporting a 1 Gbit/s speed.
        //SNMP inventory only provides `ifspeed` (in bits/s), not `speed`.
        $xml_source = "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
        <REQUEST>
          <CONTENT>
            <DEVICE>
              <INFO>
                <IPS>
                  <IP>192.168.1.27</IP>
                </IPS>
                <MAC>00:24:13:ea:a7:00</MAC>
                <MANUFACTURER>Cisco</MANUFACTURER>
                <MODEL>Catalyst 2960-24TC</MODEL>
                <NAME>CB-27.example.com</NAME>
                <SERIAL>FOC1247X5DX</SERIAL>
                <TYPE>NETWORKING</TYPE>
              </INFO>
              <PORTS>
                <PORT>
                  <IFDESCR>GigabitEthernet0/1</IFDESCR>
                  <IFINTERNALSTATUS>1</IFINTERNALSTATUS>
                  <IFMTU>1500</IFMTU>
                  <IFNAME>Gi0/1</IFNAME>
                  <IFNUMBER>10001</IFNUMBER>
                  <IFPORTDUPLEX>2</IFPORTDUPLEX>
                  <IFSPEED>1000000000</IFSPEED>
                  <IFSTATUS>1</IFSTATUS>
                  <IFTYPE>6</IFTYPE>
                  <MAC>00:24:13:ea:a7:01</MAC>
                </PORT>
              </PORTS>
            </DEVICE>
            <MODULEVERSION>5.1</MODULEVERSION>
            <PROCESSNUMBER>1</PROCESSNUMBER>
          </CONTENT>
          <DEVICEID>foo</DEVICEID>
          <QUERY>SNMPQUERY</QUERY>
        </REQUEST>";

        //networkequipment inventory
        $inventory = $this->doInventory($xml_source, true);

        //check networkequipment
        $networkequipment_id = $inventory->getItem()->fields['id'];
        $this->assertGreaterThan(0, $networkequipment_id);

        //get networkport
        $this->assertTrue(
            $networkport->getFromDbByCrit(['itemtype' => 'NetworkEquipment', 'items_id' => $networkequipment_id, 'instantiation_type' => 'NetworkPortEthernet'])
        );

        //the raw speed (in bits/s) is correctly stored on the NetworkPort.
        $this->assertSame(1000000000, $networkport->fields['ifspeed']);

        //the Ethernet instantiation speed (in Mbit/s) must match the reported speed,
        //and not the default value of the column (10 Mbit/s).
        $this->assertTrue($ethernet->getFromDbByCrit(['networkports_id' => $networkport->fields['id']]));
        $this->assertSame(1000, $ethernet->fields['speed']);
    }

    public function testVlanChange()
    {
        $networkport = new \NetworkPort();
        $networkport_vlan = new \NetworkPort_Vlan();
        $vlan = new \Vlan();
        $networkmetric = new \NetworkPortMetrics();
        $networkequipment = new \NetworkEquipment();

        $vlanname = 'FIRSTVLAN';

        //First step : import NetworkEquipement with only one NetworkPort (Ethernet) and one VLAN
        $xml_source = "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
        <REQUEST>
          <CONTENT>
            <DEVICE>
              <INFO>
                <IPS>
                  <IP>192.168.1.27</IP>
                </IPS>
                <MAC>00:24:13:ea:a7:00</MAC>
                <MANUFACTURER>Cisco</MANUFACTURER>
                <MODEL>Catalyst 2960-24TC</MODEL>
                <NAME>CB-27.example.com</NAME>
                <SERIAL>FOC1247X5DX</SERIAL>
                <TYPE>NETWORKING</TYPE>
              </INFO>
              <PORTS>
                <PORT>
                  <IFALIAS>pixin-int1-inside</IFALIAS>
                  <IFDESCR>FastEthernet0/1</IFDESCR>
                  <IFINTERNALSTATUS>1</IFINTERNALSTATUS>
                  <IFLASTCHANGE>4 days, 3:53:43.54</IFLASTCHANGE>
                  <IFMTU>1500</IFMTU>
                  <IFNAME>Fa0/1</IFNAME>
                  <IFNUMBER>10001</IFNUMBER>
                  <IFPORTDUPLEX>2</IFPORTDUPLEX>
                  <IFSPEED>100000000</IFSPEED>
                  <IFSTATUS>1</IFSTATUS>
                  <IFTYPE>6</IFTYPE>
                  <MAC>00:24:13:ea:a7:01</MAC>
                  <VLANS>
                    <VLAN>
                      <NAME>$vlanname</NAME>
                      <NUMBER>160</NUMBER>
                    </VLAN>
                  </VLANS>
                </PORT>
              </PORTS>
            </DEVICE>
            <MODULEVERSION>5.1</MODULEVERSION>
            <PROCESSNUMBER>1</PROCESSNUMBER>
          </CONTENT>
          <DEVICEID>foo</DEVICEID>
          <QUERY>SNMPQUERY</QUERY>
        </REQUEST>";

        //networkequipment inventory
        $inventory = $this->doInventory($xml_source, true);

        //check networkequipment
        $networkequipment_id = $inventory->getItem()->fields['id'];
        $this->assertGreaterThan(0, $networkequipment_id);

        //get networkport
        $this->assertTrue(
            $networkport->getFromDbByCrit(['itemtype' => 'NetworkEquipment', 'items_id' => $networkequipment_id, 'instantiation_type' => 'NetworkPortEthernet'])
        );
        $networkports_id = $networkport->fields['id'];

        //get vlans
        $this->assertTrue(
            $networkport_vlan->getFromDBByCrit(['networkports_id' => $networkports_id])
        );

        $this->assertTrue(
            $vlan->getFromDB($networkport_vlan->fields['vlans_id'])
        );
        $vlans_id = $vlan->fields['id'];

        $this->assertSame($vlanname, $vlan->fields['name']);

        //Second step : import NetworkEquipement again but with new vlan
        $oldname = $vlanname;
        $vlanname = 'SECONDVLAN';

        $xml_source = str_replace($oldname, $vlanname, $xml_source);

        //networkequipment inventory
        $inventory = $this->doInventory($xml_source, true);
        $this->assertSame($inventory->getItem()->fields['id'], $networkequipment_id);

        //get networkport
        $this->assertTrue(
            $networkport->getFromDbByCrit(['itemtype' => 'NetworkEquipment', 'items_id' => $networkequipment_id, 'instantiation_type' => 'NetworkPortEthernet'])
        );
        $this->assertSame($networkport->fields['id'], $networkports_id);

        $this->assertTrue(
            $networkport_vlan->getFromDBByCrit(['networkports_id' => $networkports_id])
        );
        $this->assertNotEquals($networkport_vlan->fields['networkports_id'], $vlans_id);

        $this->assertTrue(
            $vlan->getFromDB($networkport_vlan->fields['vlans_id'])
        );

        $this->assertSame($vlanname, $vlan->fields['name']);
    }

    public function testIfaliasUpdate()
    {
        $networkport = new \NetworkPort();

        $xml_source = "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
        <REQUEST>
          <CONTENT>
            <DEVICE>
              <FIRMWARES>
                <DESCRIPTION>device firmware</DESCRIPTION>
                <MANUFACTURER>Cisco</MANUFACTURER>
                <NAME>Catalyst 2960-24TC</NAME>
                <TYPE>device</TYPE>
                <VERSION>12.2(58)SE1</VERSION>
              </FIRMWARES>
              <INFO>
                <FIRMWARE>12.2(58)SE1</FIRMWARE>
                <IPS>
                  <IP>192.168.1.27</IP>
                </IPS>
                <MAC>00:24:13:ea:a7:00</MAC>
                <MANUFACTURER>Cisco</MANUFACTURER>
                <MODEL>Catalyst 2960-24TC</MODEL>
                <NAME>CB-27.example.com</NAME>
                <SERIAL>FOC1247X5DX</SERIAL>
                <TYPE>NETWORKING</TYPE>
                <UPTIME>38 days, 4:05:41.99</UPTIME>
              </INFO>
              <PORTS>
                <PORT>
                  <IFALIAS>ACCESS vs HAV-S1700</IFALIAS>
                  <IFDESCR>GigabitEthernet1/0/3</IFDESCR>
                  <IFINERRORS>0</IFINERRORS>
                  <IFINOCTETS>0</IFINOCTETS>
                  <IFINTERNALSTATUS>1</IFINTERNALSTATUS>
                  <IFLASTCHANGE>7.90 seconds</IFLASTCHANGE>
                  <IFMTU>9216</IFMTU>
                  <IFNAME>GigabitEthernet1/0/3</IFNAME>
                  <IFNUMBER>4227641</IFNUMBER>
                  <IFOUTERRORS>0</IFOUTERRORS>
                  <IFOUTOCTETS>0</IFOUTOCTETS>
                  <IFPORTDUPLEX>1</IFPORTDUPLEX>
                  <IFSPEED>0</IFSPEED>
                  <IFSTATUS>2</IFSTATUS>
                  <IFTYPE>117</IFTYPE>
                  <MAC>00:0f:e2:59:ef:dd</MAC>
                </PORT>
              </PORTS>
            </DEVICE>
            <MODULEVERSION>5.1</MODULEVERSION>
            <PROCESSNUMBER>1</PROCESSNUMBER>
          </CONTENT>
          <DEVICEID>foo</DEVICEID>
          <QUERY>SNMPQUERY</QUERY>
        </REQUEST>";

        //networkequipment inventory
        $inventory = $this->doInventory($xml_source, true);

        //check networkequipment
        $networkequipment_id = $inventory->getItem()->fields['id'];
        $this->assertGreaterThan(0, $networkequipment_id);

        //get networkport
        $this->assertTrue(
            $networkport->getFromDbByCrit(['itemtype' => 'NetworkEquipment', 'items_id' => $networkequipment_id, 'instantiation_type' => 'NetworkPortEthernet'])
        );

        //check alias
        $this->assertSame('ACCESS vs HAV-S1700', $networkport->fields['ifalias']);

        $xml_source = "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>
        <REQUEST>
          <CONTENT>
            <DEVICE>
              <FIRMWARES>
                <DESCRIPTION>device firmware</DESCRIPTION>
                <MANUFACTURER>Cisco</MANUFACTURER>
                <NAME>Catalyst 2960-24TC</NAME>
                <TYPE>device</TYPE>
                <VERSION>12.2(58)SE1</VERSION>
              </FIRMWARES>
              <INFO>
                <IPS>
                  <IP>192.168.1.27</IP>
                </IPS>
                <MAC>00:24:13:ea:a7:00</MAC>
                <MANUFACTURER>Cisco</MANUFACTURER>
                <MODEL>Catalyst 2960-24TC</MODEL>
                <NAME>CB-27.example.com</NAME>
                <SERIAL>FOC1247X5DX</SERIAL>
                <TYPE>NETWORKING</TYPE>
                <UPTIME>38 days, 4:05:41.99</UPTIME>
              </INFO>
              <PORTS>
                <PORT>
                  <IFALIAS>another alias</IFALIAS>
                  <IFDESCR>GigabitEthernet1/0/3</IFDESCR>
                  <IFINERRORS>0</IFINERRORS>
                  <IFINOCTETS>0</IFINOCTETS>
                  <IFINTERNALSTATUS>1</IFINTERNALSTATUS>
                  <IFLASTCHANGE>7.90 seconds</IFLASTCHANGE>
                  <IFMTU>9216</IFMTU>
                  <IFNAME>GigabitEthernet1/0/3</IFNAME>
                  <IFNUMBER>4227641</IFNUMBER>
                  <IFOUTERRORS>0</IFOUTERRORS>
                  <IFOUTOCTETS>0</IFOUTOCTETS>
                  <IFPORTDUPLEX>1</IFPORTDUPLEX>
                  <IFSPEED>0</IFSPEED>
                  <IFSTATUS>2</IFSTATUS>
                  <IFTYPE>117</IFTYPE>
                  <MAC>00:0f:e2:59:ef:dd</MAC>
                </PORT>
              </PORTS>
            </DEVICE>
            <MODULEVERSION>5.1</MODULEVERSION>
            <PROCESSNUMBER>1</PROCESSNUMBER>
          </CONTENT>
          <DEVICEID>foo</DEVICEID>
          <QUERY>SNMPQUERY</QUERY>
        </REQUEST>";

        //networkequipment inventory
        $inventory = $this->doInventory($xml_source, true);

        //check networkequipment
        $networkequipment_id = $inventory->getItem()->fields['id'];
        $this->assertGreaterThan(0, $networkequipment_id);

        //get networkport
        $this->assertTrue(
            $networkport->getFromDbByCrit(['itemtype' => 'NetworkEquipment', 'items_id' => $networkequipment_id, 'instantiation_type' => 'NetworkPortEthernet'])
        );

        //check alias
        $this->assertSame('another alias', $networkport->fields['ifalias']);
    }

    public function testNetworkEquipmentInstanciationType()
    {
        $networkport = new \NetworkPort();
        $networkequipment = new \NetworkEquipment();

        //First step : import NetworkEquipement with only one NetworkPort (WiFi)
        $xml_source = "<?xml version='1.0' encoding='UTF-8'?>
            <REQUEST>
              <CONTENT>
                <DEVICE>
                  <FIRMWARES>
                    <DESCRIPTION>device firmware</DESCRIPTION>
                    <MANUFACTURER>Aruba</MANUFACTURER>
                    <NAME>AP 315</NAME>
                    <TYPE>device</TYPE>
                    <VERSION>8.6.0.23-8.6.0.23_88342</VERSION>
                  </FIRMWARES>
                  <INFO>
                    <COMMENTS>ArubaOS (MODEL: 315), Version 8.6.0.23-8.6.0.23</COMMENTS>
                    <CPU>5</CPU>
                    <FIRMWARE>8.6.0.23-8.6.0.23_88342</FIRMWARE>
                    <ID>0</ID>
                    <IPS>
                      <IP>172.31.98.1</IP>
                      <IP>192.168.0.140</IP>
                    </IPS>
                    <MAC>24:f2:7f:c4:3d:62</MAC>
                    <MANUFACTURER>Aruba</MANUFACTURER>
                    <MEMORY>41</MEMORY>
                    <MODEL>AP 315</MODEL>
                    <NAME>AP02-ESCRITORIO</NAME>
                    <RAM>512</RAM>
                    <SERIAL>CNF0J0T4TH</SERIAL>
                    <TYPE>NETWORKING</TYPE>
                    <UPTIME>2 hours, 10:13.96</UPTIME>
                  </INFO>
                  <PORTS>
                    <PORT>
                      <IFDESCR>radio0_ssid_id0</IFDESCR>
                      <IFINERRORS>0</IFINERRORS>
                      <IFINOCTETS>0</IFINOCTETS>
                      <IFINTERNALSTATUS>1</IFINTERNALSTATUS>
                      <IFLASTCHANGE>0.00 seconds</IFLASTCHANGE>
                      <IFMTU>1500</IFMTU>
                      <IFNAME>radio0_ssid_id0</IFNAME>
                      <IFNUMBER>50</IFNUMBER>
                      <IFOUTERRORS>0</IFOUTERRORS>
                      <IFOUTOCTETS>0</IFOUTOCTETS>
                      <IFSPEED>0</IFSPEED>
                      <IFSTATUS>1</IFSTATUS>
                      <IFTYPE>71</IFTYPE>
                      <MAC>24:f2:7f:c3:d6:30</MAC>
                    </PORT>
                  </PORTS>
                </DEVICE>
                <MODULEVERSION>6.1</MODULEVERSION>
                <PROCESSNUMBER>1</PROCESSNUMBER>
              </CONTENT>
              <DEVICEID>foo</DEVICEID>
              <QUERY>SNMPQUERY</QUERY>
            </REQUEST>";

        //networkequipment inventory
        $inventory = $this->doInventory($xml_source, true);

        //check networkequipment
        $networkequipment_id = $inventory->getItem()->fields['id'];
        $this->assertGreaterThan(0, $networkequipment_id);

        //get networkport
        $this->assertTrue(
            $networkport->getFromDbByCrit([
                'itemtype' => 'NetworkEquipment',
                'items_id' => $networkequipment_id,
                'name' => 'radio0_ssid_id0',
            ])
        );

        //check type is correct
        $this->assertSame('NetworkPortWifi', $networkport->fields['instantiation_type']);
    }

    public function testInstantiationType()
    {
        global $DB;
        $json_str = '
        {
            "action": "inventory",
            "content": {
                "accesslog": {
                  "logdate": "2023-12-11 09:39:16"
                },
                "bios": {
                  "assettag": "Asset-1234567890",
                  "bdate": "2013-10-29",
                  "bmanufacturer": "American Megatrends Inc.",
                  "bversion": "1602",
                  "mmanufacturer": "ASUSTeK COMPUTER INC.",
                  "mmodel": "Z87-A",
                  "msn": "131219362301208",
                  "skunumber": "All",
                  "smanufacturer": "ASUS",
                  "smodel": "All Series"
                },
                "hardware": {
                  "chassis_type": "Desktop",
                  "datelastloggeduser": "Mon Dec 11 09:34",
                  "defaultgateway": "192.168.1.1",
                  "dns": "127.0.0.53",
                  "lastloggeduser": "teclib",
                  "memory": 32030,
                  "name": "teclib-asus-desktop",
                  "swap": 2047,
                  "uuid": "31042c80-d7da-11dd-93d0-bcee7b8de946",
                  "vmsystem": "Physical",
                  "workgroup": "home"
                },
                "networks": [
                  {
                    "description": "enp3s0",
                    "driver": "r8169",
                    "ipaddress": "192.168.1.20",
                    "ipgateway": "192.168.1.1",
                    "ipmask": "255.255.255.0",
                    "ipsubnet": "192.168.1.0",
                    "mac": "bc:ee:7b:8d:e9:46",
                    "pciid": "10EC:8168:1043:859E",
                    "pcislot": "0000:03:00.0",
                    "speed": "1000",
                    "status": "up",
                    "type": "ethernet",
                    "virtualdev": false
                  },
                  {
                    "description": "lo",
                    "ipaddress": "127.0.0.1",
                    "ipmask": "255.0.0.0",
                    "ipsubnet": "127.0.0.0",
                    "mac": "00:00:00:00:00:00",
                    "status": "up",
                    "type": "loopback",
                    "virtualdev": true
                  },
                  {
                    "description": "br-8f1b5a0d178c",
                    "ipaddress": "172.18.0.1",
                    "ipmask": "255.255.0.0",
                    "ipsubnet": "172.18.0.0",
                    "mac": "02:42:4f:3f:06:74",
                    "slaves": "veth12c6850,vethda9b669",
                    "speed": "10000",
                    "status": "up",
                    "type": "bridge",
                    "virtualdev": true
                  },
                  {
                    "description": "Intel(R) WiFi Link 5100 AGN",
                    "mac": "00:21:6B:36:7F:76",
                    "pciid": "8086:4237:1211:8086",
                    "pnpdeviceid": "PCI_VEN_8086&amp;DEV_4237&amp;SUBSYS_12118086&amp;REV_0000216BFFFF367F7600",
                    "status": "up",
                    "type": "wifi",
                    "virtualdev": true
                  },
                  {
                    "description": "fibrechannel A",
                    "mac": "00:21:6B:36:7F:76",
                    "status": "up",
                    "type": "fibrechannel",
                    "virtualdev": true
                  },
                  {
                    "description": "bond0",
                    "ipaddress": "10.129.17.3",
                    "ipgateway": "10.129.17.1",
                    "ipmask": "255.255.255.0",
                    "ipsubnet": "10.129.17.0",
                    "mac": "ec:b1:d7:af:6a:50",
                    "slaves": "",
                    "speed": "2000",
                    "status": "up",
                    "type": "aggregate",
                    "virtualdev": true
                  },
                  {
                    "description": "eth3",
                    "ipaddress": "10.0.241.99",
                    "ipmask": "255.255.255.0",
                    "ipsubnet": "10.0.241.0",
                    "mac": "bc:ee:7b:8d:e8:f2",
                    "speed": "1000",
                    "status": "up",
                    "type": "alias",
                    "virtualdev": true
                  },
                  {
                    "description": "Bluetooth",
                    "mac": "00:24:33:74:2b:f5",
                    "pnpdeviceid": "bth_ms_bthpan_6&2101603c&0&2",
                    "status": "down",
                    "type": "bluetooth",
                    "virtualdev": false
                  },
                  {
                    "description": "Infiniband",
                    "mac": "00:32:99:98:2b:f8",
                    "status": "down",
                    "type": "infiniband",
                    "virtualdev": false
                  },
                  {
                    "description": "Dialup",
                    "mac": "00:87:01:02:2c:g8",
                    "status": "down",
                    "type": "dialup",
                    "virtualdev": false
                  }
                ],
                "operatingsystem": {
                    "arch": "x86_64",
                    "boot_time": "2023-12-11 08:36:20",
                    "dns_domain": "home",
                    "fqdn": "teclib-asus-desktop.home",
                    "full_name": "Ubuntu 22.04.3 LTS",
                    "hostid": "007f0101",
                    "install_date": "2023-09-11 08:40:42",
                    "kernel_name": "linux",
                    "kernel_version": "5.15.0-89-generic",
                    "name": "Ubuntu",
                    "ssh_key": "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAICYWwKX1KRqEzIjEsWMQrFX5xDHjx8uTv\/aqNaZ6Xk6m",
                    "timezone": {
                        "name": "Europe\/Paris",
                        "offset": "+0100"
                    },
                    "version": "22.04.3 LTS (Jammy Jellyfish)"
                },
                "versionclient": "GLPI-Agent_v1.4-1"
            },
            "deviceid": "teclib-asus-desktop-2022-09-20-16-43-09",
            "itemtype": "Computer"
        }';

        $json = json_decode($json_str);
        $inventory = $this->doInventory($json);

        //check created agent
        $agenttype = $DB->request(['FROM' => \AgentType::getTable(), 'WHERE' => ['name' => 'Core']])->current();
        $agents = $DB->request(['FROM' => \Agent::getTable()]);
        $this->assertCount(1, $agents);
        $agent = $agents->current();
        $this->assertIsArray($agent);
        $this->assertSame('teclib-asus-desktop-2022-09-20-16-43-09', $agent['deviceid']);
        $this->assertSame('teclib-asus-desktop-2022-09-20-16-43-09', $agent['name']);
        $this->assertSame('Computer', $agent['itemtype']);
        $this->assertSame($agenttype['id'], $agent['agenttypes_id']);
        $this->assertGreaterThan(0, $agent['items_id']);

        //check created computer
        $computers_id = $agent['items_id'];
        $this->assertGreaterThan(0, $computers_id);
        $computer = new \Computer();
        $this->assertTrue($computer->getFromDB($computers_id));

        //check created networkport
        $networkport = new \NetworkPort();

        // lo -> ethernet -> NetworkPortEthernet
        $this->assertTrue($networkport->getFromDbByCrit(
            [
                'itemtype' => 'Computer',
                'items_id' => $computers_id,
                'name' => 'enp3s0',
                'instantiation_type' => 'NetworkPortEthernet',
            ]
        ));

        // lo -> loopback -> NetworkPortLocal
        $this->assertTrue($networkport->getFromDbByCrit(
            [
                'itemtype' => 'Computer',
                'items_id' => $computers_id,
                'name' => 'lo',
                'instantiation_type' => 'NetworkPortLocal',
            ]
        ));

        // br-8f1b5a0d178c -> bridge -> NetworkPortEthernet (no NetworkPortBridge so use default NetworkPortEthernet )
        $this->assertTrue($networkport->getFromDbByCrit(
            [
                'itemtype' => 'Computer',
                'items_id' => $computers_id,
                'name' => 'br-8f1b5a0d178c',
                'instantiation_type' => 'NetworkPortEthernet',
            ]
        ));

        // Intel(R) WiFi Link 5100 AGN -> wifi -> NetworkPortWifi
        $this->assertTrue($networkport->getFromDbByCrit(
            [
                'itemtype' => 'Computer',
                'items_id' => $computers_id,
                'name' => 'Intel(R) WiFi Link 5100 AGN',
                'instantiation_type' => 'NetworkPortWifi',
            ]
        ));

        // fibrechannel A -> fibrechannel -> NetworkPortFiberChannel
        $this->assertTrue($networkport->getFromDbByCrit(
            [
                'itemtype' => 'Computer',
                'items_id' => $computers_id,
                'name' => 'fibrechannel A',
                'instantiation_type' => 'NetworkPortFiberChannel',
            ]
        ));

        // bond0 -> aggregate -> NetworkPortAggregate
        $this->assertTrue($networkport->getFromDbByCrit(
            [
                'itemtype' => 'Computer',
                'items_id' => $computers_id,
                'name' => 'bond0',
                'instantiation_type' => 'NetworkPortAggregate',
            ]
        ));

        // eth3 -> alias -> NetworkPortAlias
        $this->assertTrue($networkport->getFromDbByCrit(
            [
                'itemtype' => 'Computer',
                'items_id' => $computers_id,
                'name' => 'eth3',
                'instantiation_type' => 'NetworkPortAlias',
            ]
        ));

        //Bluetooth -> bluetooth -> NetworkPortEthernet (no NetworkPortBluetooth so use default NetworkPortEthernet )
        $this->assertTrue($networkport->getFromDbByCrit(
            [
                'itemtype' => 'Computer',
                'items_id' => $computers_id,
                'name' => 'Bluetooth',
                'instantiation_type' => 'NetworkPortEthernet',
            ]
        ));

        //Infiniband -> infiniband -> NetworkPortEthernet (no NetworkPortInfiniband so use default NetworkPortEthernet )
        $this->assertTrue($networkport->getFromDbByCrit(
            [
                'itemtype' => 'Computer',
                'items_id' => $computers_id,
                'name' => 'Infiniband',
                'instantiation_type' => 'NetworkPortEthernet',
            ]
        ));

        //Dialup -> dialup -> NetworkPortDialup
        $this->assertTrue($networkport->getFromDbByCrit(
            [
                'itemtype' => 'Computer',
                'items_id' => $computers_id,
                'name' => 'Dialup',
                'instantiation_type' => 'NetworkPortDialup',
            ]
        ));
    }

    public function testInstantiationTypeUpdate()
    {
        global $DB;
        $json_str = '
        {
            "action": "inventory",
            "content": {
                "accesslog": {
                  "logdate": "2023-12-11 09:39:16"
                },
                "bios": {
                  "assettag": "Asset-1234567890",
                  "bdate": "2013-10-29",
                  "bmanufacturer": "American Megatrends Inc.",
                  "bversion": "1602",
                  "mmanufacturer": "ASUSTeK COMPUTER INC.",
                  "mmodel": "Z87-A",
                  "msn": "131219362301208",
                  "skunumber": "All",
                  "smanufacturer": "ASUS",
                  "smodel": "All Series"
                },
                "hardware": {
                  "chassis_type": "Desktop",
                  "datelastloggeduser": "Mon Dec 11 09:34",
                  "defaultgateway": "192.168.1.1",
                  "dns": "127.0.0.53",
                  "lastloggeduser": "teclib",
                  "memory": 32030,
                  "name": "teclib-asus-desktop",
                  "swap": 2047,
                  "uuid": "31042c80-d7da-11dd-93d0-bcee7b8de946",
                  "vmsystem": "Physical",
                  "workgroup": "home"
                },
                "networks": [
                  {
                    "description": "lo",
                    "ipaddress": "127.0.0.1",
                    "ipmask": "255.0.0.0",
                    "ipsubnet": "127.0.0.0",
                    "mac": "00:00:00:00:00:00",
                    "type": "ethernet",
                    "status": "up",
                    "virtualdev": true
                  }
                ],
                "operatingsystem": {
                    "arch": "x86_64",
                    "boot_time": "2023-12-11 08:36:20",
                    "dns_domain": "home",
                    "fqdn": "teclib-asus-desktop.home",
                    "full_name": "Ubuntu 22.04.3 LTS",
                    "hostid": "007f0101",
                    "install_date": "2023-09-11 08:40:42",
                    "kernel_name": "linux",
                    "kernel_version": "5.15.0-89-generic",
                    "name": "Ubuntu",
                    "ssh_key": "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAICYWwKX1KRqEzIjEsWMQrFX5xDHjx8uTv\/aqNaZ6Xk6m",
                    "timezone": {
                        "name": "Europe\/Paris",
                        "offset": "+0100"
                    },
                    "version": "22.04.3 LTS (Jammy Jellyfish)"
                },
                "versionclient": "GLPI-Agent_v1.4-1"
            },
            "deviceid": "teclib-asus-desktop-2022-09-20-16-43-09",
            "itemtype": "Computer"
        }';

        $json = json_decode($json_str);
        $this->doInventory($json);

        //check created agent
        $agenttype = $DB->request(['FROM' => \AgentType::getTable(), 'WHERE' => ['name' => 'Core']])->current();
        $agents = $DB->request(['FROM' => \Agent::getTable()]);
        $this->assertCount(1, $agents);
        $agent = $agents->current();
        $this->assertIsArray($agent);
        $this->assertSame('teclib-asus-desktop-2022-09-20-16-43-09', $agent['deviceid']);
        $this->assertSame('teclib-asus-desktop-2022-09-20-16-43-09', $agent['name']);
        $this->assertSame('Computer', $agent['itemtype']);
        $this->assertSame($agenttype['id'], $agent['agenttypes_id']);
        $this->assertGreaterThan(0, $agent['items_id']);

        //check created computer
        $computers_id = $agent['items_id'];
        $this->assertGreaterThan(0, $computers_id);
        $computer = new \Computer();
        $this->assertTrue($computer->getFromDB($computers_id));

        //check created networkport
        $networkport1 = new \NetworkPort();

        // lo -> ethernet -> NetworkPortEthernet
        $this->assertTrue($networkport1->getFromDbByCrit(
            [
                'itemtype' => 'Computer',
                'items_id' => $computers_id,
                'name' => 'lo',
                'instantiation_type' => 'NetworkPortEthernet',
            ]
        ));

        global $DB;
        $json_str = '
        {
            "action": "inventory",
            "content": {
                "accesslog": {
                  "logdate": "2023-12-11 09:39:16"
                },
                "bios": {
                  "assettag": "Asset-1234567890",
                  "bdate": "2013-10-29",
                  "bmanufacturer": "American Megatrends Inc.",
                  "bversion": "1602",
                  "mmanufacturer": "ASUSTeK COMPUTER INC.",
                  "mmodel": "Z87-A",
                  "msn": "131219362301208",
                  "skunumber": "All",
                  "smanufacturer": "ASUS",
                  "smodel": "All Series"
                },
                "hardware": {
                  "chassis_type": "Desktop",
                  "datelastloggeduser": "Mon Dec 11 09:34",
                  "defaultgateway": "192.168.1.1",
                  "dns": "127.0.0.53",
                  "lastloggeduser": "teclib",
                  "memory": 32030,
                  "name": "teclib-asus-desktop",
                  "swap": 2047,
                  "uuid": "31042c80-d7da-11dd-93d0-bcee7b8de946",
                  "vmsystem": "Physical",
                  "workgroup": "home"
                },
                "networks": [
                  {
                    "description": "lo",
                    "ipaddress": "127.0.0.1",
                    "ipmask": "255.0.0.0",
                    "ipsubnet": "127.0.0.0",
                    "mac": "00:00:00:00:00:00",
                    "type": "loopback",
                    "status": "up",
                    "virtualdev": true
                  }
                ],
                "operatingsystem": {
                    "arch": "x86_64",
                    "boot_time": "2023-12-11 08:36:20",
                    "dns_domain": "home",
                    "fqdn": "teclib-asus-desktop.home",
                    "full_name": "Ubuntu 22.04.3 LTS",
                    "hostid": "007f0101",
                    "install_date": "2023-09-11 08:40:42",
                    "kernel_name": "linux",
                    "kernel_version": "5.15.0-89-generic",
                    "name": "Ubuntu",
                    "ssh_key": "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAICYWwKX1KRqEzIjEsWMQrFX5xDHjx8uTv\/aqNaZ6Xk6m",
                    "timezone": {
                        "name": "Europe\/Paris",
                        "offset": "+0100"
                    },
                    "version": "22.04.3 LTS (Jammy Jellyfish)"
                },
                "versionclient": "GLPI-Agent_v1.4-1"
            },
            "deviceid": "teclib-asus-desktop-2022-09-20-16-43-09",
            "itemtype": "Computer"
        }';

        $json = json_decode($json_str);
        $this->doInventory($json);

        //check created networkport
        $networkport2 = new \NetworkPort();

        // lo -> eloopback -> NetworkPortLocal
        $this->assertTrue($networkport2->getFromDbByCrit(
            [
                'itemtype' => 'Computer',
                'items_id' => $computers_id,
                'name' => 'lo',
                'instantiation_type' => 'NetworkPortLocal',
            ]
        ));

        $this->assertSame($networkport2->fields['id'], $networkport1->fields['id']);
    }

    public function testNetworkEquipmentsConnections(): void
    {
        global $CFG_GLPI;

        //checks there are no unmanageds
        $unmanaged = new \Unmanaged();
        $this->assertCount(0, $unmanaged->find());

        //create a network equipment with 00:01:23:45:67:89 MAC
        $equipment1 = new \NetworkEquipment();
        $nport = new \NetworkPort();

        $id_1 = $equipment1->add([
            'name' => 'Equipment One',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $id_1);

        $this->assertGreaterThan(
            0,
            $nport->add([
                'itemtype' => $equipment1::getType(),
                'items_id' => $id_1,
                'name' => 'Linked Port',
                'mac' => '00:01:23:45:67:89',
            ])
        );

        // Import the linked network equipment into GLPI
        $xml_source = file_get_contents(FIXTURE_DIR . '/inventories/connected_switch.xml');
        $converter = new Converter();
        $data = json_decode($converter->convert($xml_source));
        $CFG_GLPI["is_contact_autoupdate"] = 0;
        $inventory = new Inventory($data);
        $CFG_GLPI["is_contact_autoupdate"] = 1; //reset to default

        if ($inventory->inError()) {
            foreach ($inventory->getErrors() as $error) {
                dump($error);
            }
        }
        $this->assertFalse($inventory->inError());
        $this->assertSame([], $inventory->getErrors());

        $equipment2 = new \NetworkEquipment();
        $this->assertTrue(
            $equipment2->getFromDBByCrit(['serial' => '9876543210'])
        );

        //8 connections on port, but one related to existing equipment
        $this->assertCount(7, $unmanaged->find());
    }

    public function testNetworkEquipmentsNoConnections()
    {
        //using same file as testNetworkEquipmentsConnections, but without importing unmanageds
        $this->login();

        //unset import of unmanaged equipments
        $config = new Conf();
        $config->saveConf(['import_unmanaged' => false]);

        global $CFG_GLPI;

        //checks there are no unmanageds
        $unmanaged = new \Unmanaged();
        $this->assertCount(0, $unmanaged->find());

        // Import the network equipment
        $xml_source = file_get_contents(FIXTURE_DIR . '/inventories/connected_switch.xml');
        $converter = new Converter();
        $data = json_decode($converter->convert($xml_source));
        $CFG_GLPI["is_contact_autoupdate"] = 0;
        $inventory = new Inventory($data);
        $CFG_GLPI["is_contact_autoupdate"] = 1; //reset to default

        if ($inventory->inError()) {
            foreach ($inventory->getErrors() as $error) {
                dump($error);
            }
        }
        $this->assertFalse($inventory->inError());
        $this->assertSame([], $inventory->getErrors());

        $equipment2 = new \NetworkEquipment();
        $this->assertTrue(
            $equipment2->getFromDBByCrit(['serial' => '9876543210'])
        );

        //still no unmanageds
        $this->assertCount(0, $unmanaged->find());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testNetworkEquipmentsConnectionsConverted(): void
    {
        global $CFG_GLPI;

        //checks there are no unmanageds
        $unmanaged = new \Unmanaged();
        $this->assertCount(0, $unmanaged->find());

        // Import the network equipment
        $xml_source = file_get_contents(FIXTURE_DIR . '/inventories/connected_switch.xml');
        $converter = new Converter();
        $data = json_decode($converter->convert($xml_source));
        $CFG_GLPI["is_contact_autoupdate"] = 0;
        $inventory = new Inventory($data);
        $CFG_GLPI["is_contact_autoupdate"] = 1; //reset to default

        if ($inventory->inError()) {
            foreach ($inventory->getErrors() as $error) {
                dump($error);
            }
        }
        $this->assertFalse($inventory->inError());
        $this->assertSame([], $inventory->getErrors());

        $equipment2 = new \NetworkEquipment();
        $this->assertTrue(
            $equipment2->getFromDBByCrit(['serial' => '9876543210'])
        );

        //8 connections on port + one hub
        $this->assertCount(9, $unmanaged->find());

        $port = new \NetworkPort();
        $this->assertTrue($port->getFromDBByCrit(['itemtype' => $unmanaged->getType(), 'mac' => '00:01:23:45:67:89']));
        $this->assertTrue($unmanaged->getFromDB($port->fields['items_id']));

        //convert to NetworkEquipment
        $ma = $this->getMockBuilder(\MassiveAction::class)
            ->disableOriginalConstructor()
            ->getMock();

        $ma->method('getAction')->willReturn('convert');
        $ma->method('addMessage')->willReturnCallback(function () {});
        $ma->method('getInput')->willReturn([]);

        // Execute method
        $this->login('glpi', 'glpi');
        $_POST['itemtype'] = \NetworkEquipment::getType();
        \Unmanaged::processMassiveActionsForOneItemtype($ma, $unmanaged, [$unmanaged->fields['id']]);

        //8 connections on port + one hub - 1 converted
        $unmanageds = $unmanaged->find();
        $this->assertCount(8, $unmanageds);
        foreach ($unmanageds as $toremove) {
            $this->assertTrue($unmanaged->delete(['id' => $toremove['id']], true, false));
        }
        $this->assertCount(0, $unmanaged->find());

        // Import the network equipment again
        $xml_source = file_get_contents(FIXTURE_DIR . '/inventories/connected_switch.xml');
        $converter = new Converter();
        $data = json_decode($converter->convert($xml_source));
        $CFG_GLPI["is_contact_autoupdate"] = 0;
        $inventory = new Inventory($data);
        $CFG_GLPI["is_contact_autoupdate"] = 1; //reset to default

        if ($inventory->inError()) {
            foreach ($inventory->getErrors() as $error) {
                dump($error);
            }
        }
        $this->assertFalse($inventory->inError());
        $this->assertSame([], $inventory->getErrors());

        //8 connections on port, but one related to existing equipment
        $this->assertCount(7, $unmanaged->find());
    }

    public function testDefaultInstantiationType()
    {
        global $DB;
        $json_str = '
        {
            "action": "inventory",
            "content": {
                "bios": {
                  "assettag": "Asset-1234567890",
                  "bdate": "2013-10-29",
                  "bmanufacturer": "American Megatrends Inc.",
                  "bversion": "1602",
                  "mmanufacturer": "ASUSTeK COMPUTER INC.",
                  "mmodel": "Z87-A",
                  "msn": "131219362301208",
                  "skunumber": "All",
                  "smanufacturer": "ASUS",
                  "smodel": "All Series"
                },
                "hardware": {
                  "chassis_type": "Desktop",
                  "datelastloggeduser": "Mon Dec 11 09:34",
                  "defaultgateway": "192.168.1.1",
                  "dns": "127.0.0.53",
                  "lastloggeduser": "teclib",
                  "memory": 32030,
                  "name": "teclib-asus-desktop",
                  "swap": 2047,
                  "uuid": "31042c80-d7da-11dd-93d0-bcee7b8de946",
                  "vmsystem": "Physical",
                  "workgroup": "home"
                },
                "networks": [
                  {
                    "description": "vmk1",
                    "ipaddress": "10.15.55.81",
                    "ipmask": "255.255.254.0",
                    "mac": "00:50:56:6b:fa:c6",
                    "mtu": 1500,
                    "status": "up",
                    "virtualdev": true
                  },
                  {
                    "description": "vmk2",
                    "ipaddress": "10.15.55.81",
                    "ipmask": "255.255.254.0",
                    "mtu": 1500,
                    "status": "up",
                    "virtualdev": true
                  }
                ],
                "versionclient": "GLPI-Agent_v1.4-1"
            },
            "deviceid": "teclib-asus-desktop-2022-09-20-16-43-09",
            "itemtype": "Computer"
        }';

        $json = json_decode($json_str);
        $this->doInventory($json);

        //check created agent
        $agenttype = $DB->request(['FROM' => \AgentType::getTable(), 'WHERE' => ['name' => 'Core']])->current();
        $agents = $DB->request(['FROM' => \Agent::getTable()]);
        $this->assertCount(1, $agents);
        $agent = $agents->current();
        $this->assertIsArray($agent);
        $this->assertSame('teclib-asus-desktop-2022-09-20-16-43-09', $agent['deviceid']);
        $this->assertSame('teclib-asus-desktop-2022-09-20-16-43-09', $agent['name']);
        $this->assertSame('Computer', $agent['itemtype']);
        $this->assertSame($agenttype['id'], $agent['agenttypes_id']);
        $this->assertGreaterThan(0, $agent['items_id']);

        //check created computer
        $computers_id = $agent['items_id'];
        $this->assertGreaterThan(0, $computers_id);
        $computer = new \Computer();
        $this->assertTrue($computer->getFromDB($computers_id));

        //check created networkport
        $networkport1 = new \NetworkPort();

        // vmk1 -> ethernet -> NetworkPortEthernet
        $this->assertTrue($networkport1->getFromDbByCrit(
            [
                'itemtype'            => 'Computer',
                'items_id'            => $computers_id,
                'name'                => 'vmk1',
                'instantiation_type'  => 'NetworkPortEthernet',
            ]
        ));

        // vmk2 -> no mac -> no instantiation type
        $this->assertTrue($networkport1->getFromDbByCrit(
            [
                'itemtype'            => 'Computer',
                'items_id'            => $computers_id,
                'name'                => 'vmk2',
                'instantiation_type'  => null,
            ]
        ));
        // update vmk1 to set instantiation_type to null to test update case
        $this->assertTrue($networkport1->update([
            'id'                  => $networkport1->fields['id'],
            'instantiation_type'  => null,
            'is_dynamic'          => 1, // prevent lock
        ]));

        //redo inventory
        $json = json_decode($json_str);
        $this->doInventory($json);

        // vmk1 -> ethernet -> NetworkPortEthernet
        $this->assertTrue($networkport1->getFromDbByCrit(
            [
                'itemtype'            => 'Computer',
                'items_id'            => $computers_id,
                'name'                => 'vmk1',
                'instantiation_type'  => 'NetworkPortEthernet',
            ]
        ));
    }

    public function testPhysicalPortRenameWithoutCardAndLockedName(): void
    {
        $xml_template = static fn(string $ifname): string => <<<XML
<?xml version="1.0" encoding="UTF-8" ?>
<REQUEST>
  <CONTENT>
    <VERSIONCLIENT>GLPI-Agent_v1.16</VERSIONCLIENT>
    <HARDWARE><NAME>LinuxHost01</NAME></HARDWARE>
    <BIOS><SSN>linux-host-01</SSN></BIOS>
    <CONTROLLERS>
      <NAME>Host bridge</NAME>
      <TYPE>Host bridge</TYPE>
      <VENDORID>8086</VENDORID>
      <PRODUCTID>1904</PRODUCTID>
    </CONTROLLERS>
    <NETWORKS>
      <DESCRIPTION>{$ifname}</DESCRIPTION>
      <MACADDR>00:e0:4c:68:01:db</MACADDR>
      <TYPE>ethernet</TYPE>
      <VIRTUALDEV>0</VIRTUALDEV>
      <STATUS>Up</STATUS>
    </NETWORKS>
  </CONTENT>
  <DEVICEID>linux-host-01</DEVICEID>
  <QUERY>INVENTORY</QUERY>
</REQUEST>
XML;

        $inventory = $this->doInventory($xml_template('eth0'), true);
        $computer = $inventory->getItem();
        $this->assertInstanceOf(\Computer::class, $computer);
        $computers_id = $computer->getID();

        $port = new \NetworkPort();
        $this->assertTrue($port->getFromDBByCrit([
            'itemtype' => \Computer::class,
            'items_id' => $computers_id,
            'mac'      => '00:e0:4c:68:01:db',
        ]));
        $original_port_id = $port->getID();
        $this->assertSame('eth0', $port->fields['name']);

        $ethernet = new \NetworkPortEthernet();
        $this->assertTrue($ethernet->getFromDB($original_port_id));
        $this->assertSame(0, $ethernet->fields['items_devicenetworkcards_id']);

        // Rename interface from eth0 -> wan0 without an Item_DeviceNetworkCard link
        $this->doInventory($xml_template('wan0'), true);

        $all_ports = $port->find(['itemtype' => \Computer::class, 'items_id' => $computers_id]);
        $this->assertCount(1, $all_ports);
        $this->assertTrue($port->getFromDB($original_port_id));
        $this->assertSame('wan0', $port->fields['name']);

        // Manually rename in GLPI to create a Lockedfield on name
        $this->assertTrue($port->update([
            'id'   => $original_port_id,
            'name' => 'Custom WAN',
        ]));

        $lockedfield = new \Lockedfield();
        $this->assertTrue($lockedfield->getFromDBByCrit([
            'itemtype' => \NetworkPort::class,
            'items_id' => $original_port_id,
            'field'    => 'name',
        ]));

        // Re-import with yet another OS interface name ("enp3s0")
        $this->doInventory($xml_template('enp3s0'), true);

        $all_ports = $port->find(['itemtype' => \Computer::class, 'items_id' => $computers_id]);
        $this->assertCount(1, $all_ports);
        $this->assertTrue($port->getFromDB($original_port_id));
        $this->assertSame('Custom WAN', $port->fields['name']);

        $this->assertTrue($lockedfield->getFromDBByCrit([
            'itemtype' => \NetworkPort::class,
            'items_id' => $original_port_id,
            'field'    => 'name',
        ]));
        $this->assertSame('enp3s0', $lockedfield->fields['value']);

        $netname = new \NetworkName();
        $this->assertFalse($netname->getFromDBByCrit([
            'itemtype' => \NetworkPort::class,
            'items_id' => $original_port_id,
        ]));
    }

    public function testVirtualSharedMacPortNotTreatedAsRename(): void
    {
        $xml_initial = <<<'XML'
<?xml version="1.0" encoding="UTF-8" ?>
<REQUEST>
  <CONTENT>
    <VERSIONCLIENT>GLPI-Agent_v1.16</VERSIONCLIENT>
    <HARDWARE><NAME>VlanHost01</NAME></HARDWARE>
    <BIOS><SSN>vlan-host-01</SSN></BIOS>
    <NETWORKS>
      <DESCRIPTION>eth0</DESCRIPTION>
      <MACADDR>bc:ee:7b:8d:e9:46</MACADDR>
      <TYPE>ethernet</TYPE>
      <VIRTUALDEV>0</VIRTUALDEV>
      <STATUS>Up</STATUS>
    </NETWORKS>
    <NETWORKS>
      <DESCRIPTION>eth0.100</DESCRIPTION>
      <MACADDR>bc:ee:7b:8d:e9:46</MACADDR>
      <TYPE>alias</TYPE>
      <VIRTUALDEV>1</VIRTUALDEV>
      <STATUS>Up</STATUS>
    </NETWORKS>
  </CONTENT>
  <DEVICEID>vlan-host-01</DEVICEID>
  <QUERY>INVENTORY</QUERY>
</REQUEST>
XML;

        $inventory = $this->doInventory($xml_initial, true);
        $computer = $inventory->getItem();
        $this->assertInstanceOf(\Computer::class, $computer);
        $computers_id = $computer->getID();

        $port = new \NetworkPort();
        $this->assertTrue($port->getFromDBByCrit([
            'itemtype' => \Computer::class,
            'items_id' => $computers_id,
            'name'     => 'eth0',
        ]));
        $eth0_id = $port->getID();

        $this->assertTrue($port->getFromDBByCrit([
            'itemtype' => \Computer::class,
            'items_id' => $computers_id,
            'name'     => 'eth0.100',
        ]));
        $vlan100_id = $port->getID();

        // Replace virtual eth0.100 with eth0.200 sharing eth0's MAC
        $xml_updated = <<<'XML'
<?xml version="1.0" encoding="UTF-8" ?>
<REQUEST>
  <CONTENT>
    <VERSIONCLIENT>GLPI-Agent_v1.16</VERSIONCLIENT>
    <HARDWARE><NAME>VlanHost01</NAME></HARDWARE>
    <BIOS><SSN>vlan-host-01</SSN></BIOS>
    <NETWORKS>
      <DESCRIPTION>eth0</DESCRIPTION>
      <MACADDR>bc:ee:7b:8d:e9:46</MACADDR>
      <TYPE>ethernet</TYPE>
      <VIRTUALDEV>0</VIRTUALDEV>
      <STATUS>Up</STATUS>
    </NETWORKS>
    <NETWORKS>
      <DESCRIPTION>eth0.200</DESCRIPTION>
      <MACADDR>bc:ee:7b:8d:e9:46</MACADDR>
      <TYPE>alias</TYPE>
      <VIRTUALDEV>1</VIRTUALDEV>
      <STATUS>Up</STATUS>
    </NETWORKS>
  </CONTENT>
  <DEVICEID>vlan-host-01</DEVICEID>
  <QUERY>INVENTORY</QUERY>
</REQUEST>
XML;

        $this->doInventory($xml_updated, true);

        $this->assertTrue($port->getFromDB($eth0_id));
        $this->assertSame('eth0', $port->fields['name']);

        $this->assertFalse($port->getFromDB($vlan100_id));
        $this->assertTrue($port->getFromDBByCrit([
            'itemtype' => \Computer::class,
            'items_id' => $computers_id,
            'name'     => 'eth0.200',
        ]));
        $this->assertNotSame($vlan100_id, $port->getID());
    }

    public function testManualPortNotRenamedByFallback(): void
    {
        $computer = $this->createItem(\Computer::class, [
            'name'        => 'ManualPortHost01',
            'serial'      => 'manual-port-host-01',
            'entities_id' => 0,
        ]);
        $computers_id = $computer->getID();

        $manual_port = $this->createItem(\NetworkPort::class, [
            'itemtype'           => \Computer::class,
            'items_id'           => $computers_id,
            'entities_id'        => 0,
            'name'               => 'Uplink',
            'mac'                => '00:e0:4c:68:01:dc',
            'logical_number'     => 1,
            'instantiation_type' => \NetworkPortEthernet::class,
            'is_dynamic'         => 0,
        ]);
        $manual_port_id = $manual_port->getID();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8" ?>
<REQUEST>
  <CONTENT>
    <VERSIONCLIENT>GLPI-Agent_v1.16</VERSIONCLIENT>
    <HARDWARE><NAME>ManualPortHost01</NAME></HARDWARE>
    <BIOS><SSN>manual-port-host-01</SSN></BIOS>
    <NETWORKS>
      <DESCRIPTION>eth0</DESCRIPTION>
      <MACADDR>00:e0:4c:68:01:dc</MACADDR>
      <TYPE>ethernet</TYPE>
      <VIRTUALDEV>0</VIRTUALDEV>
      <STATUS>Up</STATUS>
    </NETWORKS>
  </CONTENT>
  <DEVICEID>manual-port-host-01</DEVICEID>
  <QUERY>INVENTORY</QUERY>
</REQUEST>
XML;

        $this->doInventory($xml, true);

        $this->assertTrue($manual_port->getFromDB($manual_port_id));
        $this->assertSame('Uplink', $manual_port->fields['name']);
        $this->assertSame(0, $manual_port->fields['is_dynamic']);

        $imported_port = new \NetworkPort();
        $this->assertTrue($imported_port->getFromDBByCrit([
            'itemtype' => \Computer::class,
            'items_id' => $computers_id,
            'name'     => 'eth0',
        ]));
        $this->assertNotSame($manual_port_id, $imported_port->getID());
        $this->assertSame(1, $imported_port->fields['is_dynamic']);
    }

    public function testSnmpSharedMacDifferentLogicalNumbersNotTreatedAsRename(): void
    {
        $xml_template = static fn(string $second_name): string => <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<REQUEST>
  <CONTENT>
    <DEVICE>
      <INFO>
        <ID>0</ID>
        <IPS><IP>192.168.10.27</IP></IPS>
        <MAC>c4:64:13:8c:7e:90</MAC>
        <NAME>SW-SHARED-MAC</NAME>
        <SERIAL>SN-SHARED-MAC-01</SERIAL>
        <TYPE>NETWORKING</TYPE>
      </INFO>
      <PORTS>
        <PORT>
          <IFDESCR>Gi1/0/10</IFDESCR>
          <IFINTERNALSTATUS>1</IFINTERNALSTATUS>
          <IFNAME>Gi1/0/10</IFNAME>
          <IFNUMBER>10</IFNUMBER>
          <IFSTATUS>1</IFSTATUS>
          <IFTYPE>6</IFTYPE>
          <MAC>c4:64:13:8c:7e:a0</MAC>
        </PORT>
        <PORT>
          <IFDESCR>{$second_name}</IFDESCR>
          <IFINTERNALSTATUS>1</IFINTERNALSTATUS>
          <IFNAME>{$second_name}</IFNAME>
          <IFNUMBER>20</IFNUMBER>
          <IFSTATUS>1</IFSTATUS>
          <IFTYPE>6</IFTYPE>
          <MAC>c4:64:13:8c:7e:a0</MAC>
        </PORT>
      </PORTS>
    </DEVICE>
    <MODULEVERSION>6.8</MODULEVERSION>
  </CONTENT>
  <DEVICEID>snmp-shared-mac-01</DEVICEID>
  <QUERY>SNMPQUERY</QUERY>
</REQUEST>
XML;

        $inventory = $this->doInventory($xml_template('Gi1/0/20'), true);
        $equipment = $inventory->getItem();
        $this->assertInstanceOf(\NetworkEquipment::class, $equipment);
        $equipments_id = $equipment->getID();

        $port = new \NetworkPort();
        $this->assertTrue($port->getFromDBByCrit([
            'itemtype' => \NetworkEquipment::class,
            'items_id' => $equipments_id,
            'name'     => 'Gi1/0/10',
        ]));
        $port10_id = $port->getID();

        $this->assertTrue($port->getFromDBByCrit([
            'itemtype' => \NetworkEquipment::class,
            'items_id' => $equipments_id,
            'name'     => 'Gi1/0/20',
        ]));
        $port20_id = $port->getID();

        $this->doInventory($xml_template('Gi1/0/21'), true);

        $this->assertTrue($port->getFromDB($port10_id));
        $this->assertFalse($port->getFromDB($port20_id));
        $this->assertTrue($port->getFromDBByCrit([
            'itemtype' => \NetworkEquipment::class,
            'items_id' => $equipments_id,
            'name'     => 'Gi1/0/21',
        ]));
        $this->assertNotSame($port20_id, $port->getID());
    }

    public function testSnmpAggregateNotTreatedAsRename(): void
    {
        $xml_template = static fn(string $agg_name): string => <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<REQUEST>
  <CONTENT>
    <DEVICE>
      <INFO>
        <ID>0</ID>
        <IPS><IP>192.168.10.28</IP></IPS>
        <MAC>c4:64:13:8c:7e:b0</MAC>
        <NAME>SW-AGG-01</NAME>
        <SERIAL>SN-AGG-01</SERIAL>
        <TYPE>NETWORKING</TYPE>
      </INFO>
      <PORTS>
        <PORT>
          <AGGREGATE>
            <PORT>10001</PORT>
          </AGGREGATE>
          <IFDESCR>{$agg_name}</IFDESCR>
          <IFINTERNALSTATUS>1</IFINTERNALSTATUS>
          <IFNAME>{$agg_name}</IFNAME>
          <IFNUMBER>5010</IFNUMBER>
          <IFSTATUS>1</IFSTATUS>
          <IFTYPE>56</IFTYPE>
          <MAC>c4:64:13:8c:7e:b5</MAC>
        </PORT>
        <PORT>
          <IFDESCR>Agg01</IFDESCR>
          <IFINTERNALSTATUS>1</IFINTERNALSTATUS>
          <IFNAME>Agg01</IFNAME>
          <IFNUMBER>10001</IFNUMBER>
          <IFSTATUS>1</IFSTATUS>
          <IFTYPE>6</IFTYPE>
          <MAC>c4:64:13:8c:7e:b6</MAC>
        </PORT>
      </PORTS>
    </DEVICE>
    <MODULEVERSION>6.8</MODULEVERSION>
  </CONTENT>
  <DEVICEID>snmp-agg-01</DEVICEID>
  <QUERY>SNMPQUERY</QUERY>
</REQUEST>
XML;

        $inventory = $this->doInventory($xml_template('Po10'), true);
        $equipment = $inventory->getItem();
        $this->assertInstanceOf(\NetworkEquipment::class, $equipment);
        $equipments_id = $equipment->getID();

        $port = new \NetworkPort();
        $this->assertTrue($port->getFromDBByCrit([
            'itemtype' => \NetworkEquipment::class,
            'items_id' => $equipments_id,
            'name'     => 'Po10',
        ]));
        $po10_id = $port->getID();

        $this->doInventory($xml_template('Po20'), true);

        $this->assertFalse($port->getFromDB($po10_id));
        $this->assertTrue($port->getFromDBByCrit([
            'itemtype' => \NetworkEquipment::class,
            'items_id' => $equipments_id,
            'name'     => 'Po20',
        ]));
        $this->assertNotSame($po10_id, $port->getID());
    }
}
