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

use Certificate;
use Certificate_Item;
use Computer;
use Glpi\Asset\Asset_PeripheralAsset;
use Glpi\Tests\DbTestCase;
use Item_SoftwareLicense;
use Item_SoftwareVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Software;
use SoftwareLicense;
use SoftwareLicense_User;
use SoftwareVersion;

/* Test for inc/transfer.class.php */

class TransferTest extends DbTestCase
{
    public function testTransfer()
    {
        $this->login();

        //Original entity
        $fentity = (int) getItemByTypeName('Entity', '_test_root_entity', true);
        //Destination entity
        $dentity = (int) getItemByTypeName('Entity', '_test_child_2', true);

        $location_id = getItemByTypeName('Location', '_location01', true);

        $itemtypeslist = self::getClasses(
            'searchOptions',
            [
                '/^Rule.*/',
                '/^Common.*/',
                '/^DB.*/',
                '/^SlaLevel.*/',
                '/^OlaLevel.*/',
                '/^Glpi\\Event$/',
                '/^KnowbaseItem$/',
                '/SavedSearch.*/',
                '/.*Notification.*/',
                '/^Device.*/',
                '/^Network.*/',
                '/^IPNetwork$/',
                '/^FQDN$/',
                '/^SoftwareVersion.*/',
                '/^SoftwareLicense.*/',
                '/^FieldUnicity$/',
                '/^PurgeLogs$/',
                '/^TicketRecurrent$/',
                '/^Agent$/',
                '/^USBVendor$/',
                '/^PCIVendor$/',
                '/^PendingReasonCron$/',
            ]
        );

        $fields_values = [
            'name'            => 'Object to transfer',
            'entities_id'     => $fentity,
            'content'         => 'A content',
            'definition_time' => 'hour',
            'number_time'     => 4,
            'begin_date'      => '2020-01-01',
            'vis_cols'        => 1,
            'vis_rows'        => 1,
        ];

        $count = 0;
        foreach ($itemtypeslist as $itemtype) {
            if (is_a($itemtype, \CommonDBConnexity::class, true)) {
                // Do not check transfer of child items, they are not supposed to be transferred directly.
                continue;
            }

            $item_class = new \ReflectionClass($itemtype);
            if ($item_class->isAbstract()) {
                continue;
            }

            $obj = new $itemtype();
            if (!$obj->isEntityAssign()) {
                continue;
            }

            // Add
            $input = [];
            foreach ($fields_values as $field => $value) {
                if ($obj->isField($field)) {
                    $input[$field] = $value;
                }
            }

            if ($obj->maybeLocated()) {
                $input['locations_id'] = $location_id;
            }

            $id = $obj->add($input);
            $this->assertGreaterThan(
                0,
                $id,
                "Cannot add $itemtype"
            );
            $this->assertTrue($obj->getFromDB($id));

            //transfer to another entity
            $transfer = new \Transfer();

            $ma = $this->getMockBuilder(\MassiveAction::class)
                ->disableOriginalConstructor()
                ->getMock();

            \MassiveAction::processMassiveActionsForOneItemtype(
                $ma,
                $obj,
                [$id]
            );
            $transfer->moveItems([$itemtype => [$id]], $dentity, [$id]);
            unset($_SESSION['glpitransfer_list']);

            $this->assertTrue($obj->getFromDB($id));
            $this->assertSame(
                $dentity,
                $obj->fields['entities_id'],
                "Transfer has failed on $itemtype"
            );

            ++$count;
        }
    }

    public function testDomainTransfer()
    {
        $this->login();

        //Original entity
        $fentity = (int) getItemByTypeName('Entity', '_test_root_entity', true);
        //Destination entity
        $dentity = (int) getItemByTypeName('Entity', '_test_child_2', true);

        //records types
        $type_a = (int) getItemByTypeName('DomainRecordType', 'A', true);
        $type_cname = (int) getItemByTypeName('DomainRecordType', 'CNAME', true);

        $domain = new \Domain();
        $record = new \DomainRecord();

        $did = (int) $domain->add([
            'name'         => 'glpi-project.org',
            'entities_id'  => $fentity,
        ]);
        $this->assertGreaterThan(0, $did);
        $this->assertTrue($domain->getFromDB($did));

        $this->assertGreaterThan(
            0,
            $record->add([
                'name'         => 'glpi-project.org.',
                'type'         => $type_a,
                'data'         => '127.0.1.1',
                'entities_id'  => $fentity,
                'domains_id'   => $did,
            ])
        );

        $this->assertGreaterThan(
            0,
            $record->add([
                'name'         => 'www.glpi-project.org.',
                'type'         => $type_cname,
                'data'         => 'glpi-project.org.',
                'entities_id'  => $fentity,
                'domains_id'   => $did,
            ])
        );

        $this->assertGreaterThan(
            0,
            $record->add([
                'name'         => 'doc.glpi-project.org.',
                'type'         => $type_cname,
                'data'         => 'glpi-doc.rtfd.io',
                'entities_id'  => $fentity,
                'domains_id'   => $did,
            ])
        );

        //transfer to another entity
        $transfer = new \Transfer();

        $ma = $this->getMockBuilder(\MassiveAction::class)
            ->disableOriginalConstructor()
            ->getMock();

        \MassiveAction::processMassiveActionsForOneItemtype(
            $ma,
            $domain,
            [$did]
        );
        $transfer->moveItems(['Domain' => [$did]], $dentity, [$did]);
        unset($_SESSION['glpitransfer_list']);

        $this->assertTrue($domain->getFromDB($did));
        $this->assertSame($dentity, (int) $domain->fields['entities_id']);

        global $DB;
        $records = $DB->request([
            'FROM'   => $record->getTable(),
            'WHERE'  => [
                'domains_id' => $did,
            ],
        ]);

        $this->assertSame(3, count($records));
        foreach ($records as $rec) {
            $this->assertSame($dentity, (int) $rec['entities_id']);
        }
    }

    private function testKeepSoftwareOptionData(): array
    {
        $test_entity = getItemByTypeName('Entity', '_test_root_entity', true);

        // Create test computers
        $computers_to_create = [
            'test_transfer_pc_1',
            'test_transfer_pc_2',
            'test_transfer_pc_3',
            'test_transfer_pc_4',
        ];
        foreach ($computers_to_create as $computer_name) {
            $computer = new Computer();
            $computers_id = $computer->add([
                'name'        => $computer_name,
                'entities_id' => $test_entity,
            ]);
            $this->assertGreaterThan(0, $computers_id);
        }

        // Create test software
        $softwares_to_create = [
            'test_transfer_software_1',
            'test_transfer_software_2',
            'test_transfer_software_3',
        ];
        foreach ($softwares_to_create as $software_name) {
            $software = new Software();
            $softwares_id = $software->add([
                'name'        => $software_name,
                'entities_id' => $test_entity,
            ]);
            $this->assertGreaterThan(0, $softwares_id);
        }

        // Create test software versions
        $softwareversion_ids = [];
        $software_versions_to_create = [
            'test_transfer_software_1' => ['V1', 'V2'],
            'test_transfer_software_2' => ['V1', 'V2'],
            'test_transfer_software_3' => ['V1', 'V2'],
        ];
        foreach ($software_versions_to_create as $software_name => $versions) {
            foreach ($versions as $version) {
                $softwareversion = new SoftwareVersion();
                $softwareversions_id = $softwareversion->add([
                    'name'         => $software_name . '::' . $version,
                    'softwares_id' => getItemByTypeName('Software', $software_name, true),
                    'entities_id'  => $test_entity,
                ]);
                $this->assertGreaterThan(0, $softwareversions_id);
                $softwareversion_ids[] = $softwareversions_id;
            }
        }

        // Link software and computers
        $item_softwareversion_ids = [];
        $item_softwareversion_to_create = [
            'test_transfer_pc_1' => ['test_transfer_software_1::V1', 'test_transfer_software_2::V1'],
            'test_transfer_pc_2' => ['test_transfer_software_1::V2', 'test_transfer_software_2::V2'],
            'test_transfer_pc_3' => ['test_transfer_software_2::V1', 'test_transfer_software_3::V2'],
            'test_transfer_pc_4' => ['test_transfer_software_1::V2', 'test_transfer_software_3::V1'],
        ];
        foreach ($item_softwareversion_to_create as $computer_name => $versions) {
            foreach ($versions as $version) {
                $item_softwareversion = new Item_SoftwareVersion();
                $item_softwareversions_id = $item_softwareversion->add([
                    'items_id'     => getItemByTypeName('Computer', $computer_name, true),
                    'itemtype'     => 'Computer',
                    'softwareversions_id' => getItemByTypeName('SoftwareVersion', $version, true),
                    'entities_id'  => $test_entity,
                ]);
                $this->assertGreaterThan(0, $item_softwareversions_id);
                $item_softwareversion_ids[] = $item_softwareversions_id;
            }
        }

        return [
            [
                'items' => [
                    'Computer' => [
                        getItemByTypeName('Computer', 'test_transfer_pc_1', true),
                        getItemByTypeName('Computer', 'test_transfer_pc_2', true),
                    ],
                ],
                'entities_id_destination' => $test_entity,
                'transfer_options'        => ['keep_software' => 1],
                'expected_softwares_after_transfer' => [
                    'Computer' => [
                        getItemByTypeName('Computer', 'test_transfer_pc_1', true) => [
                            $item_softwareversion_ids[0],
                            $item_softwareversion_ids[1],
                        ],
                        getItemByTypeName('Computer', 'test_transfer_pc_2', true) => [
                            $item_softwareversion_ids[2],
                            $item_softwareversion_ids[3],
                        ],
                    ],
                ],
                'expected_softwares_version_after_transfer' => [
                    'Software' => [
                        getItemByTypeName('Software', 'test_transfer_software_1', true) => [
                            $softwareversion_ids[0],
                            $softwareversion_ids[1],
                        ],
                        getItemByTypeName('Software', 'test_transfer_software_2', true) => [
                            $softwareversion_ids[2],
                            $softwareversion_ids[3],
                        ],
                    ],
                ],
            ],
            [
                'items' => [
                    'Computer' => [
                        getItemByTypeName('Computer', 'test_transfer_pc_3', true),
                        getItemByTypeName('Computer', 'test_transfer_pc_4', true),
                    ],
                ],
                'entities_id_destination' => $test_entity,
                'transfer_options'        => ['keep_software' => 0],
                'expected_softwares_after_transfer' => [
                    'Computer' => [
                        getItemByTypeName('Computer', 'test_transfer_pc_3', true) => [],
                        getItemByTypeName('Computer', 'test_transfer_pc_4', true) => [],
                    ],
                ],
                'expected_softwares_version_after_transfer' => [
                    'Software' => [
                        getItemByTypeName('Software', 'test_transfer_software_1', true) => [],
                        getItemByTypeName('Software', 'test_transfer_software_2', true) => [],
                    ],
                ],
            ],
        ];
    }

    public function testKeepSoftwareOption(): void
    {
        $data = $this->testKeepSoftwareOptionData();
        foreach ($data as $test_row) {
            $items = $test_row['items'];
            $entities_id_destination = $test_row['entities_id_destination'];
            $transfer_options = $test_row['transfer_options'];
            $expected_softwares_after_transfer = $test_row['expected_softwares_after_transfer'];
            $expected_softwares_version_after_transfer = $test_row['expected_softwares_version_after_transfer'];

            $tranfer = new \Transfer();
            $tranfer->moveItems($items, $entities_id_destination, $transfer_options);

            foreach ($items as $itemtype => $ids) {
                foreach ($ids as $id) {
                    //check item_software
                    $item_softwareversion = new Item_SoftwareVersion();
                    $data = $item_softwareversion->find([
                        'items_id' => $id,
                        'itemtype' => $itemtype,
                    ]);

                    $found_ids = array_column($data, 'id');
                    $this->assertEquals($expected_softwares_after_transfer[$itemtype][$id], $found_ids);

                    if (!empty($data)) {
                        foreach ($data as $db_field) {
                            //check entity foreach Item_SoftwareVersion
                            $this->assertEquals($entities_id_destination, $db_field['entities_id']);

                            //check SoftwareVersion attached to Item_SoftwareVersion
                            $softwareversion = new SoftwareVersion();
                            $softwareversion->getFromDB($db_field['softwareversions_id']);

                            $softversion_id = $softwareversion->fields['id'];
                            $soft_id = $softwareversion->fields['softwares_id'];

                            //check SoftwareVersion exist from expected
                            $this->assertTrue(in_array($softversion_id, $expected_softwares_version_after_transfer['Software'][$soft_id]));
                            //check entity for SoftwareVersion
                            $this->assertEquals($entities_id_destination, $softwareversion->fields['entities_id']);
                        }
                    }
                }
            }
        }
    }

    public function testCleanSoftware()
    {
        global $DB;
        $test_entity = getItemByTypeName('Entity', '_test_root_entity', true);
        $dest_entity = getItemByTypeName('Entity', '_test_child_1', true);

        // Create test computers

        $computer = new Computer();
        $computers_id_1 = $computer->add([
            'name'        => 'test_transfer_pc_1',
            'entities_id' => $test_entity,
        ]);
        $this->assertGreaterThan(0, $computers_id_1);
        $computers_id_2 = $computer->add([
            'name'        => 'test_transfer_pc_2',
            'entities_id' => $test_entity,
        ]);
        $this->assertGreaterThan(0, $computers_id_2);

        // Create test software and versions. One software is linked to both computers, the other is linked to only one.
        $software = new Software();
        $software_id_1 = $software->add([
            'name'        => 'test_transfer_software_1',
            'entities_id' => $test_entity,
        ]);
        $this->assertGreaterThan(0, $software_id_1);
        $software_id_2 = $software->add([
            'name'        => 'test_transfer_software_2',
            'entities_id' => $test_entity,
        ]);
        $this->assertGreaterThan(0, $software_id_2);
        $softwareversion = new SoftwareVersion();
        $softwareversion_id_1 = $softwareversion->add([
            'name'         => 'test_transfer_software_1::V1',
            'softwares_id' => $software_id_1,
            'entities_id'  => $test_entity,
        ]);
        $this->assertGreaterThan(0, $softwareversion_id_1);
        $softwareversion_id_2 = $softwareversion->add([
            'name'         => 'test_transfer_software_1::V2',
            'softwares_id' => $software_id_2,
            'entities_id'  => $test_entity,
        ]);
        $this->assertGreaterThan(0, $softwareversion_id_2);

        $item_softwareversion = new Item_SoftwareVersion();
        $item_softwareversion_id_1 = $item_softwareversion->add([
            'items_id'     => $computers_id_1,
            'itemtype'     => 'Computer',
            'softwareversions_id' => $softwareversion_id_1,
            'entities_id'  => $test_entity,
        ]);
        $this->assertGreaterThan(0, $item_softwareversion_id_1);
        $item_softwareversion_id_2 = $item_softwareversion->add([
            'items_id'     => $computers_id_1,
            'itemtype'     => 'Computer',
            'softwareversions_id' => $softwareversion_id_2,
            'entities_id'  => $test_entity,
        ]);
        $this->assertGreaterThan(0, $item_softwareversion_id_2);
        $item_softwareversion_id_3 = $item_softwareversion->add([
            'items_id'     => $computers_id_2,
            'itemtype'     => 'Computer',
            'softwareversions_id' => $softwareversion_id_1,
            'entities_id'  => $test_entity,
        ]);
        $this->assertGreaterThan(0, $item_softwareversion_id_3);

        // Transfer the first computer to another entity
        $transfer = new \Transfer();
        $transfer->moveItems(['Computer' => [$computers_id_1]], $dest_entity, ['keep_software' => 1, 'clean_software' => 1]);

        // Software 2 should be deleted since it was only linked to the first computer
        //TODO Why not just move?
        $this->assertTrue($software->getFromDB($software_id_2));
        $this->assertEquals(1, $software->fields['is_deleted']);
        // There should be a non-deleted copy of software 2 in the destination entity
        $it = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => $software::getTable(),
            'WHERE'  => [
                'name' => 'test_transfer_software_2',
                'entities_id' => $dest_entity,
                'is_deleted' => 0,
            ],
        ]);
        $this->assertCount(1, $it);
        $software_id_2_dest = $it->current()['id'];

        // Transfer computer 1 back to the original entity but purge software instead
        $transfer = new \Transfer();
        $transfer->moveItems(['Computer' => [$computers_id_1]], $test_entity, ['keep_software' => 1, 'clean_software' => 2]);
        $this->assertFalse($software->getFromDB($software_id_2_dest));
    }

    protected function testKeepCertificateOptionData(): array
    {
        $test_entity = getItemByTypeName('Entity', '_test_root_entity', true);

        // Create test computers
        $computers_to_create = [
            'test_transfer_pc_1',
            'test_transfer_pc_2',
            'test_transfer_pc_3',
            'test_transfer_pc_4',
        ];
        foreach ($computers_to_create as $computer_name) {
            $computer = new Computer();
            $computers_id = $computer->add([
                'name'        => $computer_name,
                'entities_id' => $test_entity,
            ]);
            $this->assertGreaterThan(0, $computers_id);
        }

        // Create test certificates
        $certificates_to_create = [
            'test_transfer_certificate_1',
            'test_transfer_certificate_2',
            'test_transfer_certificate_3',
            'test_transfer_certificate_4',
        ];
        foreach ($certificates_to_create as $certificate_name) {
            $certificate = new Certificate();
            $certificates_id = $certificate->add([
                'name'        => $certificate_name,
                'entities_id' => $test_entity,
            ]);
            $this->assertGreaterThan(0, $certificates_id);
        }

        // Link certificates and computers
        $certificate_item_ids = [];
        $certificate_item_to_create = [
            'test_transfer_pc_1' => 'test_transfer_certificate_1',
            'test_transfer_pc_2' => 'test_transfer_certificate_2',
            'test_transfer_pc_3' => 'test_transfer_certificate_3',
            'test_transfer_pc_4' => 'test_transfer_certificate_4',
        ];
        foreach ($certificate_item_to_create as $computer_name => $certificate) {
            $certificate_item = new Certificate_Item();
            $certificate_items_id = $certificate_item->add([
                'items_id'     => getItemByTypeName('Computer', $computer_name, true),
                'itemtype'     => 'Computer',
                'certificates_id' => getItemByTypeName('Certificate', $certificate, true),
            ]);
            $this->assertGreaterThan(0, $certificate_items_id);
            $certificate_item_ids[] = $certificate_items_id;
        }

        return [
            [
                'items' => [
                    'Computer' => [
                        getItemByTypeName('Computer', 'test_transfer_pc_1', true),
                        getItemByTypeName('Computer', 'test_transfer_pc_2', true),
                    ],
                ],
                'entities_id_destination' => $test_entity,
                'transfer_options'        => ['keep_certificate' => 1],
                'expected_certificates_after_transfer' => [
                    'Computer' => [
                        getItemByTypeName('Computer', 'test_transfer_pc_1', true) => [
                            $certificate_item_ids[0],
                        ],
                        getItemByTypeName('Computer', 'test_transfer_pc_2', true) => [
                            $certificate_item_ids[1],
                        ],
                    ],
                ],
            ],
            [
                'items' => [
                    'Computer' => [
                        getItemByTypeName('Computer', 'test_transfer_pc_3', true),
                        getItemByTypeName('Computer', 'test_transfer_pc_4', true),
                    ],
                ],
                'entities_id_destination' => $test_entity,
                'transfer_options'        => ['keep_certificate' => 0],
                'expected_certificates_after_transfer' => [
                    'Computer' => [
                        getItemByTypeName('Computer', 'test_transfer_pc_3', true) => [],
                        getItemByTypeName('Computer', 'test_transfer_pc_4', true) => [],
                    ],
                ],
            ],
        ];
    }

    public function testKeepCertificateOption(): void
    {
        $data = $this->testKeepCertificateOptionData();
        foreach ($data as $test_row) {
            $items = $test_row['items'];
            $entities_id_destination = $test_row['entities_id_destination'];
            $transfer_options = $test_row['transfer_options'];
            $expected_certificates_after_transfer = $test_row['expected_certificates_after_transfer'];

            $tranfer = new \Transfer();
            $tranfer->moveItems($items, $entities_id_destination, $transfer_options);

            foreach ($items as $itemtype => $ids) {
                foreach ($ids as $id) {
                    $certificate_item = new Certificate_Item();
                    $data = $certificate_item->find([
                        'items_id' => $id,
                        'itemtype' => $itemtype,
                    ]);
                    $found_ids = array_column($data, 'id');
                    $this->assertEquals(
                        $expected_certificates_after_transfer[$itemtype][$id],
                        $found_ids
                    );
                }
            }
        }
    }


    public function testKeepLocationTransfer()
    {
        $this->login();

        //Original entity
        $fentity = (int) getItemByTypeName('Entity', '_test_root_entity', true);
        //Destination entity
        $dentity = (int) getItemByTypeName('Entity', '_test_child_2', true);

        $location = new \Location();
        $location_id = (int) $location->add([
            'name'          => 'location',
            'entities_id'   => $fentity,
            'is_recursive'  => 1,
        ]);
        $this->assertGreaterThan(0, $location_id);
        $this->assertTrue($location->getFromDB($location_id));

        $ticket = new \Ticket();
        $ticket_id = (int) $ticket->add([
            'name'         => 'ticket',
            'content'         => 'content ticket',
            'locations_id' => $location_id,
            'entities_id'  => $fentity,
        ]);
        $this->assertGreaterThan(0, $ticket_id);
        $this->assertTrue($ticket->getFromDB($ticket_id));

        //transfer to another entity
        $transfer = new \Transfer();
        $this->assertTrue($transfer->getFromDB(1));

        //update transfer model to keep location
        $transfer->fields["keep_location"] = 1;
        $this->assertTrue($transfer->update($transfer->fields));

        $item_to_transfer = [\Ticket::class => [$ticket_id => $ticket_id]];
        $transfer->moveItems($item_to_transfer, $dentity, $transfer->fields);

        //reload ticket
        $this->assertTrue($ticket->getFromDB($ticket_id));
        $this->assertEquals($location_id, $ticket->fields['locations_id']);
    }

    public function testEmptyLocationTransfer()
    {
        $this->login();

        //Original entity
        $fentity = (int) getItemByTypeName('Entity', '_test_root_entity', true);
        //Destination entity
        $dentity = (int) getItemByTypeName('Entity', '_test_child_2', true);

        $location = new \Location();
        $location_id = (int) $location->add([
            'name'          => 'location',
            'entities_id'   => $fentity,
            'is_recursive'  => 1,
        ]);
        $this->assertGreaterThan(0, $location_id);
        $this->assertTrue($location->getFromDB($location_id));


        $ticket = new \Ticket();
        $ticket_id = (int) $ticket->add([
            'name'         => 'ticket',
            'content'         => 'content ticket',
            'locations_id' => $location_id,
            'entities_id'  => $fentity,
        ]);
        $this->assertGreaterThan(0, $ticket_id);
        $this->assertTrue($ticket->getFromDB($ticket_id));


        //transfer to another entity
        $transfer = new \Transfer();
        $this->assertTrue($transfer->getFromDB(1));

        //update transfer model to empty location
        $transfer->fields["keep_location"] = 0;
        $this->assertTrue($transfer->update($transfer->fields));

        $item_to_transfer = [\Ticket::class => [$ticket_id => $ticket_id]];
        $transfer->moveItems($item_to_transfer, $dentity, $transfer->fields);

        //reload ticket
        $this->assertTrue($ticket->getFromDB($ticket_id));
        $this->assertEquals(0, $ticket->fields['locations_id']);
    }

    public function testTransferLinkedSuppliers()
    {
        $this->login();
        $source_entity = getItemByTypeName('Entity', '_test_child_1', true);
        $destination_entity = getItemByTypeName('Entity', '_test_child_2', true);

        $supplier = new \Supplier();
        $supplier_id = $supplier->add([
            'name' => __FUNCTION__,
            'entities_id' => $source_entity,
        ]);
        $this->assertGreaterThan(0, $supplier_id);

        $ticket = new \Ticket();
        $ticket_id = $ticket->add([
            'name' => 'ticket',
            'content' => 'content ticket',
            'entities_id' => $source_entity,
        ]);
        $this->assertGreaterThan(0, $ticket_id);

        $supplier_ticket = new \Supplier_Ticket();
        $this->assertGreaterThan(0, $supplier_ticket->add([
            'tickets_id'   => $ticket_id,
            'suppliers_id' => $supplier_id,
            'type'         => \CommonITILActor::ASSIGN,
        ]));

        $transfer = new \Transfer();
        $transfer->moveItems(['Ticket' => [$ticket_id]], $destination_entity, []);

        $this->assertTrue($ticket->getFromDB($ticket_id));
        $this->assertEquals($destination_entity, $ticket->fields['entities_id']);

        $suppliers = $supplier->find([
            'name' => __FUNCTION__,
            'entities_id' => $destination_entity,
        ]);
        $this->assertCount(1, $suppliers);
        $supplier = reset($suppliers);
        $this->assertCount(1, $supplier_ticket->find([
            'tickets_id' => $ticket_id,
            'suppliers_id' => $supplier['id'],
            'type'         => \CommonITILActor::ASSIGN,
        ]));
    }

    public function testTransferTaskCategory()
    {
        $this->login();
        $source_entity = getItemByTypeName('Entity', '_test_child_1', true);
        $destination_entity = getItemByTypeName('Entity', '_test_child_2', true);

        $ticket = new \Ticket();
        $ticket_id = $ticket->add([
            'name' => 'ticket',
            'content' => 'content ticket',
            'entities_id' => $source_entity,
        ]);
        $this->assertGreaterThan(0, $ticket_id);

        $task_cat = new \TaskCategory();
        $task_cat_id = $task_cat->add([
            'name' => __FUNCTION__,
            'entities_id' => $source_entity,
        ]);
        $this->assertGreaterThan(0, $task_cat_id);

        $ticket_task = new \TicketTask();
        $task_id = $ticket_task->add([
            'name' => 'task',
            'content' => 'content task',
            'taskcategories_id' => $task_cat_id,
            'tickets_id' => $ticket_id,
        ]);
        $this->assertGreaterThan(0, $task_id);

        $transfer = new \Transfer();
        $transfer->moveItems(['Ticket' => [$ticket_id]], $destination_entity, []);
        $this->assertTrue($ticket->getFromDB($ticket_id));
        $this->assertEquals($destination_entity, $ticket->fields['entities_id']);

        $task_cats = $task_cat->find([
            'name' => __FUNCTION__,
            'entities_id' => $destination_entity,
        ]);
        $this->assertCount(1, $task_cats);
        $task_cat = reset($task_cats);
        $this->assertTrue($ticket_task->getFromDB($task_id));
        $this->assertEquals($task_cat['id'], $ticket_task->fields['taskcategories_id']);
    }

    public function testTransferTicketKeepsLegacyEncodedRecursiveITILCategory(): void
    {
        global $DB;

        $this->login();
        $source_entity      = getItemByTypeName('Entity', '_test_root_entity', true);
        $destination_entity = getItemByTypeName('Entity', '_test_child_1', true);

        $level1 = $this->createItem(\ITILCategory::class, [
            'name'         => __FUNCTION__,
            'entities_id'  => $source_entity,
            'is_recursive' => 1,
        ]);
        // Simulate GLPI 10.0.x encoded data
        $level2 = $this->createItem(\ITILCategory::class, [
            'name'              => 'TELECOM &#38; RESEAU',
            'itilcategories_id' => $level1->getID(),
            'entities_id'       => $source_entity,
            'is_recursive'      => 1,
        ]);
        $level3 = $this->createItem(\ITILCategory::class, [
            'name'              => 'Incident',
            'itilcategories_id' => $level2->getID(),
            'entities_id'       => $source_entity,
            'is_recursive'      => 1,
        ]);
        $DB->setMustUnsanitizeData(true);

        $ticket = $this->createItem(\Ticket::class, [
            'name'              => __FUNCTION__,
            'content'           => 'content',
            'entities_id'       => $source_entity,
            'itilcategories_id' => $level3->getID(),
        ]);

        $count_before = countElementsInTable(\ITILCategory::getTable());

        $transfer = new \Transfer();
        $transfer->moveItems([\Ticket::class => [$ticket->getID()]], $destination_entity, []);

        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertEquals($destination_entity, $ticket->fields['entities_id']);
        $this->assertEquals($level3->getID(), $ticket->fields['itilcategories_id']);
        $this->assertEquals($count_before, countElementsInTable(\ITILCategory::getTable()));
    }

    public function testGenericAssetTransfer(): void
    {
        $this->login();
        $source_entity = getItemByTypeName('Entity', '_test_child_1', true);
        $destination_entity = getItemByTypeName('Entity', '_test_child_2', true);

        //create Smartphone generic asset
        $definition = $this->initAssetDefinition(
            system_name: 'Smartphone' . $this->getUniqueString()
        );
        $classname  = $definition->getAssetClassName();

        $item = new $classname();
        $item_id = $item->add([
            'name' => 'To transfer Smartphone',
            'entities_id' => $source_entity,
        ]);
        $this->assertGreaterThan(0, $item_id);

        $transfer = new \Transfer();
        $transfer->moveItems([$classname => [$item_id]], $destination_entity, []);
        $this->assertTrue($item->getFromDB($item_id));
        $this->assertEquals($destination_entity, $item->fields['entities_id']);
    }

    public function testTicketWithDocumentTransfer()
    {
        $this->login();

        //Original entity
        $fentity = (int) getItemByTypeName('Entity', '_test_root_entity', true);
        //Destination entity
        $dentity = (int) getItemByTypeName('Entity', '_test_child_2', true);

        $ticket = new \Ticket();
        $ticket_id = (int) $ticket->add([
            'name' => 'ticket',
            'content' => 'content ticket',
            'entities_id' => $fentity,
        ]);
        $this->assertGreaterThan(0, $ticket_id);
        $this->assertTrue($ticket->getFromDB($ticket_id));

        // Create a document stub.
        $mdoc = $this->getMockBuilder(\Document::class)
            ->onlyMethods(['moveUploadedDocument'])
            ->getMock();
        $mdoc->method('moveUploadedDocument')->willReturn(true);

        $input['upload_file'] = 'filename.ext';
        $input['itemtype'] = \Ticket::class;
        $input['items_id'] = $ticket_id;
        $input['entities_id'] = $fentity;

        $docid = $mdoc->add($input);
        $this->assertGreaterThan(0, $docid);

        $doc_item = new \Document_Item();
        $this->assertTrue($doc_item->getFromDBByCrit(['documents_id' => $docid]));
        $this->assertSame($fentity, $doc_item->fields['entities_id']);

        //transfer to another entity
        $transfer = new \Transfer();
        $this->assertTrue($transfer->getFromDB(1));

        //update transfer model to keep documents
        $transfer->fields["keep_document"] = 1;
        $this->assertTrue($transfer->update($transfer->fields));

        $item_to_transfer = [\Ticket::class => [$ticket_id => $ticket_id]];
        $transfer->moveItems($item_to_transfer, $dentity, $transfer->fields);

        //reload ticket
        $this->assertTrue($ticket->getFromDB($ticket_id));
        $doc_item = new \Document_Item();
        $this->assertTrue($doc_item->getFromDBByCrit(['documents_id' => $docid]));
        $this->assertSame($dentity, $doc_item->fields['entities_id']);
    }

    public function testComputerWithContractTransfer()
    {
        //Login as a user
        $this->login();

        //Original entity
        $fentity = (int) getItemByTypeName('Entity', '_test_root_entity', true);
        //Destination entity
        $dentity = (int) getItemByTypeName('Entity', '_test_child_2', true);

        //Create a contract
        $contract = $this->createItem(\Contract::class, [
            'name'        => 'contract for computer',
            'entities_id' => $fentity,
        ]);

        //Create computers
        $computer = $this->createItem(Computer::class, [
            'name'        => 'computer with contract',
            'entities_id' => $fentity,
        ]);

        $computer_deleted = $this->createItem(Computer::class, [
            'name'        => 'computer deleted',
            'entities_id' => $fentity,
            'is_deleted'   => 1,
        ]);

        //Link computer to contract
        $this->createItems(\Contract_Item::class, [
            [
                'contracts_id' => $contract->getID(),
                'itemtype'     => Computer::class,
                'items_id'     => $computer->getID(),
            ],
            [
                'contracts_id' => $contract->getID(),
                'itemtype'     => Computer::class,
                'items_id'     => $computer_deleted->getID(),
            ],
        ]);

        //Check contract items count before transfer
        $contract_item = new \Contract_Item();
        $this->assertEquals(count($contract_item->find([
            'contracts_id' => $contract->getID(),
            'itemtype' => Computer::class,
        ])), 2);

        //transfer to another entity with keep contract option
        $this->updateItem(\Transfer::class, 1, [
            'keep_contract' => 1,
        ]);

        /* First, test the contract transfer */

        //Get transfer object
        $transfer = new \Transfer();
        $this->assertTrue($transfer->getFromDB(1));

        //Prepare items to transfer
        $item_to_transfer = [\Contract::class => [$contract->getID() => $contract->getID()]];
        $transfer->moveItems($item_to_transfer, $dentity, $transfer->fields);

        $this->assertTrue($contract->getFromDB($contract->getID()));

        //Check that contract is still linked to computers after transfer
        $this->assertEquals(count($contract_item->find([
            'contracts_id' => $contract->getID(),
            'itemtype' => 'Computer',
        ])), 2);

        //Check that contract is now in destination entity
        $this->assertEquals(count($contract->find([
            'id' => $contract->getID(),
            'entities_id' => $dentity,
        ])), 1);

        /* Test the computer transfer and verify that contract link is kept */

        //Prepare items to transfer
        $transfer = new \Transfer();
        $this->assertTrue($transfer->getFromDB(1));
        $item_to_transfer = [Computer::class => [
            $computer->getID() => $computer->getID(),
        ],
        ];
        $transfer->moveItems($item_to_transfer, $dentity, $transfer->fields);

        //Check that contract is still linked to computer after transfer
        $this->assertEquals(count($contract_item->find([
            'contracts_id' => $contract->getID(),
            'itemtype' => 'Computer',
        ])), 2);

        $this->assertEquals(count($contract_item->find([
            'contracts_id' => $contract->getID(),
            'itemtype' => 'Computer',
            'items_id' => $computer->getID(),
        ])), 1);

        $this->assertEquals(count($contract_item->find([
            'contracts_id' => $contract->getID(),
            'itemtype' => 'Computer',
            'items_id' => $computer_deleted->getID(),
        ])), 1);

        //Check that computer is now in destination entity
        $this->assertEquals(count($computer->find([
            'id' => $computer->getID(),
            'entities_id' => $dentity,
        ])), 1);

        $this->assertEquals(count($computer_deleted->find([
            'id' => $computer_deleted->getID(),
            'entities_id' => $fentity,
        ])), 1);
    }

    public function testTransferSoftwareNoDuplicates(): void
    {
        $this->login();

        //Get entities
        $source_entity = (int) getItemByTypeName('Entity', '_test_root_entity', true);
        $dest_entity = (int) getItemByTypeName('Entity', '_test_child_1', true);

        //Create computer to transfer
        $computer = $this->createItem(Computer::class, [
            'name' => 'TestComputer',
            'entities_id' => $source_entity,
        ]);

        //Create software
        //software_source in source entity with 2 versions
        //software_dest in dest entity with same version as software_source
        [$software_source, $software_dest] = $this->createItems(Software::class, [
            [
                'name' => 'TestSoftware',
                'entities_id' => $source_entity,
            ], [
                'name' => 'TestSoftware',
                'entities_id' => $dest_entity,
            ],
        ]);

        [$softversion_1, $softversion_2] = $this->createItems(SoftwareVersion::class, [
            [
                'name' => 'V1.0',
                'softwares_id' => $software_source->getID(),
                'entities_id' => $source_entity,
            ],
            [
                'name' => 'V1.0',
                'softwares_id' => $software_dest->getID(),
                'entities_id' => $dest_entity,
            ],
        ]);

        //Link both software versions to computer
        $item_softwareversion = $this->createItems(Item_SoftwareVersion::class, [
            [
                'items_id' => $computer->getID(),
                'itemtype' => Computer::class,
                'softwareversions_id' => $softversion_1->getID(),
                'entities_id' => $source_entity,
            ],
            [
                'items_id' => $computer->getID(),
                'itemtype' => Computer::class,
                'softwareversions_id' => $softversion_2->getID(),
                'entities_id' => $source_entity,
            ],
        ]);

        //Prepare transfer with keep_software option
        $transfer = new \Transfer();
        $this->assertTrue($transfer->getFromDB(1));

        $itemsToTransfer = [Computer::class => [$computer->getID() => $computer->getID()]];
        $transfer->moveItems($itemsToTransfer, $dest_entity, ['keep_software' => 1]);

        //Verify if computer is in destination entity
        $computer->getFromDB($computer->getID());
        $this->assertEquals($dest_entity, $computer->fields['entities_id']);

        //Verify that only one Item_SoftwareVersion exists for the merged SoftwareVersion in destination entity
        $item_softwareversion = new Item_SoftwareVersion();
        $item_softwareversion->getFromDBByCrit([
            'items_id' => $computer->getID(),
            'itemtype' => Computer::class,
        ]);

        $this->assertEquals($dest_entity, $item_softwareversion->fields['entities_id']);
    }

    public function testTransferDocumentsHandlesDuplicateLinksCorrectly(): void
    {
        $this->login();

        $sourceEntity = (int) getItemByTypeName('Entity', '_test_root_entity', true);
        $destinationEntity = (int) getItemByTypeName('Entity', '_test_child_2', true);

        $document = new \Document();
        $docId = (int) $document->add([
            'name' => 'duplicate_document.pdf',
            'entities_id' => $destinationEntity,
            'filename' => 'duplicate_document.pdf',
        ]);
        $this->assertGreaterThan(0, $docId);

        $ticketSource = new \Ticket();
        $ticketSourceId = (int) $ticketSource->add([
            'name' => 'source_ticket',
            'content' => 'source ticket content',
            'entities_id' => $sourceEntity,
        ]);
        $this->assertGreaterThan(0, $ticketSourceId);

        $ticketDestination = new \Ticket();
        $ticketDestinationId = (int) $ticketDestination->add([
            'name' => 'destination_ticket',
            'content' => 'destination ticket content',
            'entities_id' => $destinationEntity,
        ]);
        $this->assertGreaterThan(0, $ticketDestinationId);

        $docItemSource = new \Document_Item();
        $docItemSourceId = (int) $docItemSource->add([
            'documents_id' => $docId,
            'itemtype' => \Ticket::class,
            'items_id' => $ticketSourceId,
            'entities_id' => $sourceEntity,
        ]);
        $this->assertGreaterThan(0, $docItemSourceId);

        $docItemDestination = new \Document_Item();
        $docItemDestinationId = (int) $docItemDestination->add([
            'documents_id' => $docId,
            'itemtype' => \Ticket::class,
            'items_id' => $ticketDestinationId,
            'entities_id' => $destinationEntity,
        ]);
        $this->assertGreaterThan(0, $docItemDestinationId);

        $transfer = new \Transfer();
        $this->assertTrue($transfer->getFromDB(1));
        $transfer->fields['keep_document'] = 1;
        $this->assertTrue($transfer->update($transfer->fields));

        $itemsToTransfer = [\Ticket::class => [$ticketSourceId => $ticketSourceId]];
        $transfer->moveItems($itemsToTransfer, $destinationEntity, $transfer->fields);

        $this->assertTrue($ticketSource->getFromDB($ticketSourceId));
        $this->assertEquals($destinationEntity, $ticketSource->fields['entities_id']);

        $docItems = $docItemSource->find([
            'documents_id' => $docId,
            'itemtype' => \Ticket::class,
            'items_id' => $ticketSourceId,
        ]);
        $this->assertCount(1, $docItems);

        global $DB;
        $count = $DB->request([
            'COUNT' => 'cpt',
            'FROM' => 'glpi_documents_items',
            'WHERE' => [
                'documents_id' => $docId,
                'itemtype' => \Ticket::class,
                'items_id' => $ticketSourceId,
            ],
        ])->current()['cpt'];
        $this->assertEquals(1, $count);
    }

    public function testTransferDocumentsUnlinksWhenKeepDocumentIsFalse(): void
    {
        $this->login();

        $sourceEntity = (int) getItemByTypeName('Entity', '_test_root_entity', true);

        $document = new \Document();
        $docId = (int) $document->add([
            'name' => 'unlink_document.pdf',
            'entities_id' => $sourceEntity,
            'filename' => 'unlink_document.pdf',
        ]);
        $this->assertGreaterThan(0, $docId);

        $ticket = new \Ticket();
        $ticketId = (int) $ticket->add([
            'name' => 'unlink_ticket',
            'content' => 'unlink ticket content',
            'entities_id' => $sourceEntity,
        ]);
        $this->assertGreaterThan(0, $ticketId);

        $docItem = new \Document_Item();
        $docItemId = (int) $docItem->add([
            'documents_id' => $docId,
            'itemtype' => \Ticket::class,
            'items_id' => $ticketId,
            'entities_id' => $sourceEntity,
        ]);
        $this->assertGreaterThan(0, $docItemId);

        $transfer = new \Transfer();
        $this->assertTrue($transfer->getFromDB(1));
        $transfer->fields['keep_document'] = 0;
        $this->assertTrue($transfer->update($transfer->fields));

        $itemsToTransfer = [\Ticket::class => [$ticketId => $ticketId]];
        $transfer->moveItems($itemsToTransfer, $sourceEntity, $transfer->fields);

        $docItems = $docItem->find([
            'documents_id' => $docId,
            'itemtype' => \Ticket::class,
            'items_id' => $ticketId,
        ]);
        $this->assertCount(0, $docItems);
    }

    public static function transferDocumentsOfCopiedItemProvider(): iterable
    {
        // Document also linked to an item that is not transferred
        yield 'shared document' => [true];
        // Document only linked to the contract, that is kept in source entity
        yield 'contract only document' => [false];
    }

    #[DataProvider('transferDocumentsOfCopiedItemProvider')]
    public function testTransferDocumentsOfCopiedItem(bool $is_document_shared): void
    {
        global $DB;

        $this->login();

        $source_entity = $this->getTestRootEntity(only_id: true);
        $destination_entity = (int) getItemByTypeName('Entity', '_test_child_2', true);

        $computer = $this->createItem(Computer::class, [
            'name'        => 'computer to transfer',
            'entities_id' => $source_entity,
        ]);
        $other_computer = $this->createItem(Computer::class, [
            'name'        => 'computer kept in source entity',
            'entities_id' => $source_entity,
        ]);

        // Contract also linked to a computer that is not transferred: it will be copied
        $contract = $this->createItem(\Contract::class, [
            'name'         => 'contract to copy',
            'entities_id'  => $source_entity,
            'is_recursive' => 0,
        ]);
        $this->createItems(\Contract_Item::class, [
            [
                'contracts_id' => $contract->getID(),
                'itemtype'     => Computer::class,
                'items_id'     => $computer->getID(),
            ],
            [
                'contracts_id' => $contract->getID(),
                'itemtype'     => Computer::class,
                'items_id'     => $other_computer->getID(),
            ],
        ]);

        $document = $this->createItem(\Document::class, [
            'name'         => 'contract document',
            'entities_id'  => $source_entity,
            'is_recursive' => 0,
        ]);
        $this->createItem(\Document_Item::class, [
            'documents_id'      => $document->getID(),
            'itemtype'          => \Contract::class,
            'items_id'          => $contract->getID(),
            'timeline_position' => \CommonITILObject::TIMELINE_LEFT,
        ]);
        if ($is_document_shared) {
            $this->createItem(\Document_Item::class, [
                'documents_id' => $document->getID(),
                'itemtype'     => Computer::class,
                'items_id'     => $other_computer->getID(),
            ]);
        }

        $this->updateItem(\Transfer::class, 1, [
            'keep_contract' => 1,
            'keep_document' => 1,
        ]);

        $transfer = new \Transfer();
        $this->assertTrue($transfer->getFromDB(1));
        $transfer->moveItems(
            [Computer::class => [$computer->getID() => $computer->getID()]],
            $destination_entity,
            $transfer->fields
        );

        $this->assertTrue($computer->getFromDB($computer->getID()));
        $this->assertEquals($destination_entity, $computer->fields['entities_id']);

        // Computer is now linked to a copy of the contract in the destination entity
        $contract_item = new \Contract_Item();
        $this->assertTrue($contract_item->getFromDBByCrit([
            'itemtype' => Computer::class,
            'items_id' => $computer->getID(),
        ]));
        $new_contract_id = $contract_item->fields['contracts_id'];
        $this->assertNotEquals($contract->getID(), $new_contract_id);

        // Copied contract is linked to the document, with the same timeline position
        $links = iterator_to_array($DB->request([
            'SELECT' => ['documents_id', 'timeline_position'],
            'FROM'   => \Document_Item::getTable(),
            'WHERE'  => [
                'itemtype' => \Contract::class,
                'items_id' => $new_contract_id,
            ],
        ]), false);
        $this->assertCount(1, $links);
        $this->assertEquals(\CommonITILObject::TIMELINE_LEFT, $links[0]['timeline_position']);

        // Contract copy is linked to a copy of the document
        $this->assertNotEquals($document->getID(), $links[0]['documents_id']);

        // Original contract keeps its document, in source entity
        $this->assertTrue($document->getFromDB($document->getID()));
        $this->assertEquals($source_entity, $document->fields['entities_id']);
        $this->assertEquals(1, countElementsInTable(\Document_Item::getTable(), [
            'documents_id' => $document->getID(),
            'itemtype'     => \Contract::class,
            'items_id'     => $contract->getID(),
        ]));
    }

    public function testTransferAlreadyTransferredDocumentOfCopiedItem(): void
    {
        $this->login();

        $source_entity = $this->getTestRootEntity(only_id: true);
        $destination_entity = (int) getItemByTypeName('Entity', '_test_child_2', true);

        $computer_with_document = $this->createItem(Computer::class, [
            'name'        => 'computer with document',
            'entities_id' => $source_entity,
        ]);
        $computer_with_contract = $this->createItem(Computer::class, [
            'name'        => 'computer with contract',
            'entities_id' => $source_entity,
        ]);
        $other_computer = $this->createItem(Computer::class, [
            'name'        => 'computer kept in source entity',
            'entities_id' => $source_entity,
        ]);

        // Contract also linked to a computer that is not transferred: it will be copied
        $contract = $this->createItem(\Contract::class, [
            'name'         => 'contract to copy',
            'entities_id'  => $source_entity,
            'is_recursive' => 0,
        ]);
        $this->createItems(\Contract_Item::class, [
            [
                'contracts_id' => $contract->getID(),
                'itemtype'     => Computer::class,
                'items_id'     => $computer_with_contract->getID(),
            ],
            [
                'contracts_id' => $contract->getID(),
                'itemtype'     => Computer::class,
                'items_id'     => $other_computer->getID(),
            ],
        ]);

        // Document is transferred with the first computer, before the contract is copied
        $document = $this->createItem(\Document::class, [
            'name'         => 'shared document',
            'entities_id'  => $source_entity,
            'is_recursive' => 0,
        ]);
        $this->createItems(\Document_Item::class, [
            [
                'documents_id' => $document->getID(),
                'itemtype'     => Computer::class,
                'items_id'     => $computer_with_document->getID(),
            ],
            [
                'documents_id' => $document->getID(),
                'itemtype'     => \Contract::class,
                'items_id'     => $contract->getID(),
            ],
        ]);

        $this->updateItem(\Transfer::class, 1, [
            'keep_contract' => 1,
            'keep_document' => 1,
        ]);

        $transfer = new \Transfer();
        $this->assertTrue($transfer->getFromDB(1));
        $transfer->moveItems(
            [
                Computer::class => [
                    $computer_with_document->getID() => $computer_with_document->getID(),
                    $computer_with_contract->getID() => $computer_with_contract->getID(),
                ],
            ],
            $destination_entity,
            $transfer->fields
        );

        $contract_item = new \Contract_Item();
        $this->assertTrue($contract_item->getFromDBByCrit([
            'itemtype' => Computer::class,
            'items_id' => $computer_with_contract->getID(),
        ]));
        $new_contract_id = $contract_item->fields['contracts_id'];
        $this->assertNotEquals($contract->getID(), $new_contract_id);

        // Both original contract and its copy are linked to the document
        foreach ([$contract->getID(), $new_contract_id] as $contract_id) {
            $this->assertEquals(1, countElementsInTable(\Document_Item::getTable(), [
                'documents_id' => $document->getID(),
                'itemtype'     => \Contract::class,
                'items_id'     => $contract_id,
            ]));
        }
    }

    public function testTransferContractsOfCopiedItem(): void
    {
        $this->login();

        $source_entity = $this->getTestRootEntity(only_id: true);
        $destination_entity = (int) getItemByTypeName('Entity', '_test_child_2', true);

        $computer = $this->createItem(Computer::class, [
            'name'        => 'computer to transfer',
            'entities_id' => $source_entity,
        ]);
        $other_computer = $this->createItem(Computer::class, [
            'name'        => 'computer kept in source entity',
            'entities_id' => $source_entity,
        ]);

        // Global monitor also connected to a computer that is not transferred: it will be copied
        $monitor = $this->createItem(\Monitor::class, [
            'name'        => 'global monitor',
            'entities_id' => $source_entity,
            'is_global'   => 1,
        ]);
        foreach ([$computer, $other_computer] as $connected_computer) {
            $this->createItem(Asset_PeripheralAsset::class, [
                'itemtype_asset'      => Computer::class,
                'items_id_asset'      => $connected_computer->getID(),
                'itemtype_peripheral' => \Monitor::class,
                'items_id_peripheral' => $monitor->getID(),
            ]);
        }

        $contract = $this->createItem(\Contract::class, [
            'name'         => 'monitor contract',
            'entities_id'  => $source_entity,
            'is_recursive' => 0,
        ]);
        $this->createItem(\Contract_Item::class, [
            'contracts_id' => $contract->getID(),
            'itemtype'     => \Monitor::class,
            'items_id'     => $monitor->getID(),
        ]);

        // Documents are not kept: the contract copy gets none, the original contract keeps its own
        $document = $this->createItem(\Document::class, [
            'name'         => 'contract document',
            'entities_id'  => $source_entity,
            'is_recursive' => 0,
        ]);
        $this->createItem(\Document_Item::class, [
            'documents_id' => $document->getID(),
            'itemtype'     => \Contract::class,
            'items_id'     => $contract->getID(),
        ]);

        $this->updateItem(\Transfer::class, 1, [
            'keep_dc_monitor' => 1,
            'keep_contract'   => 1,
            'keep_document'   => 0,
        ]);

        $transfer = new \Transfer();
        $this->assertTrue($transfer->getFromDB(1));
        $transfer->moveItems(
            [Computer::class => [$computer->getID() => $computer->getID()]],
            $destination_entity,
            $transfer->fields
        );

        $connection = new Asset_PeripheralAsset();
        $this->assertTrue($connection->getFromDBByCrit([
            'itemtype_asset'      => Computer::class,
            'items_id_asset'      => $computer->getID(),
            'itemtype_peripheral' => \Monitor::class,
        ]));
        $new_monitor_id = $connection->fields['items_id_peripheral'];
        $this->assertNotEquals($monitor->getID(), $new_monitor_id);

        // Monitor copy is linked to a copy of the contract
        $contract_item = new \Contract_Item();
        $this->assertTrue($contract_item->getFromDBByCrit([
            'itemtype' => \Monitor::class,
            'items_id' => $new_monitor_id,
        ]));
        $this->assertNotEquals($contract->getID(), $contract_item->fields['contracts_id']);

        // Original monitor keeps its contract, in source entity
        $this->assertTrue($contract->getFromDB($contract->getID()));
        $this->assertEquals($source_entity, $contract->fields['entities_id']);
        $this->assertEquals(1, countElementsInTable(\Contract_Item::getTable(), [
            'contracts_id' => $contract->getID(),
            'itemtype'     => \Monitor::class,
            'items_id'     => $monitor->getID(),
        ]));
        $this->assertEquals(1, countElementsInTable(\Document_Item::getTable(), [
            'documents_id' => $document->getID(),
            'itemtype'     => \Contract::class,
            'items_id'     => $contract->getID(),
        ]));
        $this->assertEquals(0, countElementsInTable(\Document_Item::getTable(), [
            'itemtype' => \Contract::class,
            'items_id' => $contract_item->fields['contracts_id'],
        ]));
    }

    public static function transferCertificatesOfCopiedItemProvider(): iterable
    {
        yield 'certificate copied' => [false, 1];
        yield 'certificate found in destination entity' => [true, 1];
        // Both certificates resolve to the same one in destination entity
        yield 'certificates with the same name' => [false, 2];
    }

    #[DataProvider('transferCertificatesOfCopiedItemProvider')]
    public function testTransferCertificatesOfCopiedItem(bool $exists_in_destination, int $certificates_count): void
    {
        $this->login();

        $source_entity = $this->getTestRootEntity(only_id: true);
        $destination_entity = (int) getItemByTypeName('Entity', '_test_child_2', true);

        $computer = $this->createItem(Computer::class, [
            'name'        => 'computer to transfer',
            'entities_id' => $source_entity,
        ]);
        $other_computer = $this->createItem(Computer::class, [
            'name'        => 'computer kept in source entity',
            'entities_id' => $source_entity,
        ]);

        // Global peripheral also connected to a computer that is not transferred: it will be copied
        $peripheral = $this->createItem(\Peripheral::class, [
            'name'        => 'global peripheral',
            'entities_id' => $source_entity,
            'is_global'   => 1,
        ]);
        foreach ([$computer, $other_computer] as $connected_computer) {
            $this->createItem(Asset_PeripheralAsset::class, [
                'itemtype_asset'      => Computer::class,
                'items_id_asset'      => $connected_computer->getID(),
                'itemtype_peripheral' => \Peripheral::class,
                'items_id_peripheral' => $peripheral->getID(),
            ]);
        }

        $certificates = [];
        for ($i = 0; $i < $certificates_count; $i++) {
            $certificates[] = $this->createItem(Certificate::class, [
                'name'         => 'peripheral certificate',
                'entities_id'  => $source_entity,
                'is_recursive' => 0,
            ]);
            $this->createItem(Certificate_Item::class, [
                'certificates_id' => end($certificates)->getID(),
                'itemtype'        => \Peripheral::class,
                'items_id'        => $peripheral->getID(),
            ]);
        }

        $existing_certificate = null;
        if ($exists_in_destination) {
            $existing_certificate = $this->createItem(Certificate::class, [
                'name'         => 'peripheral certificate',
                'entities_id'  => $destination_entity,
                'is_recursive' => 0,
            ]);
        }

        $this->updateItem(\Transfer::class, 1, [
            'keep_dc_peripheral' => 1,
            'keep_certificate'   => 1,
        ]);

        $transfer = new \Transfer();
        $this->assertTrue($transfer->getFromDB(1));
        $transfer->moveItems(
            [Computer::class => [$computer->getID() => $computer->getID()]],
            $destination_entity,
            $transfer->fields
        );

        $connection = new Asset_PeripheralAsset();
        $this->assertTrue($connection->getFromDBByCrit([
            'itemtype_asset'      => Computer::class,
            'items_id_asset'      => $computer->getID(),
            'itemtype_peripheral' => \Peripheral::class,
        ]));
        $new_peripheral_id = $connection->fields['items_id_peripheral'];
        $this->assertNotEquals($peripheral->getID(), $new_peripheral_id);

        // Peripheral copy is linked to a single certificate of the destination entity
        $certificate_item = new Certificate_Item();
        $this->assertTrue($certificate_item->getFromDBByCrit([
            'itemtype' => \Peripheral::class,
            'items_id' => $new_peripheral_id,
        ]));
        $new_certificate = new Certificate();
        $this->assertTrue($new_certificate->getFromDB($certificate_item->fields['certificates_id']));
        $this->assertEquals($destination_entity, $new_certificate->fields['entities_id']);
        if ($existing_certificate !== null) {
            $this->assertEquals($existing_certificate->getID(), $new_certificate->getID());
        }

        // Original peripheral keeps its certificates, in source entity
        foreach ($certificates as $certificate) {
            $this->assertNotEquals($certificate->getID(), $new_certificate->getID());
            $this->assertTrue($certificate->getFromDB($certificate->getID()));
            $this->assertEquals($source_entity, $certificate->fields['entities_id']);
            $this->assertEquals(1, countElementsInTable(Certificate_Item::getTable(), [
                'certificates_id' => $certificate->getID(),
                'itemtype'        => \Peripheral::class,
                'items_id'        => $peripheral->getID(),
            ]));
        }
    }

    public static function transferSupplierContactsOfCopiedSupplierProvider(): iterable
    {
        yield 'contacts kept' => [true];
        yield 'contacts not kept' => [false];
    }

    #[DataProvider('transferSupplierContactsOfCopiedSupplierProvider')]
    public function testTransferSupplierContactsOfCopiedSupplier(bool $keep_contact): void
    {
        $this->login();

        $source_entity = $this->getTestRootEntity(only_id: true);
        $destination_entity = (int) getItemByTypeName('Entity', '_test_child_2', true);

        $supplier = $this->createItem(\Supplier::class, [
            'name'         => 'shared supplier',
            'entities_id'  => $source_entity,
            'is_recursive' => 0,
        ]);
        $contact = $this->createItem(\Contact::class, [
            'name'         => 'supplier contact',
            'entities_id'  => $source_entity,
            'is_recursive' => 0,
        ]);
        $this->createItem(\Contact_Supplier::class, [
            'contacts_id'  => $contact->getID(),
            'suppliers_id' => $supplier->getID(),
        ]);

        // Supplier is also used by a computer that is not transferred: it will be copied
        $computer = $this->createItem(Computer::class, [
            'name'        => 'computer to transfer',
            'entities_id' => $source_entity,
        ]);
        $other_computer = $this->createItem(Computer::class, [
            'name'        => 'computer kept in source entity',
            'entities_id' => $source_entity,
        ]);
        foreach ([$computer, $other_computer] as $supplied_computer) {
            $this->createItem(\Infocom::class, [
                'itemtype'     => Computer::class,
                'items_id'     => $supplied_computer->getID(),
                'suppliers_id' => $supplier->getID(),
            ]);
        }

        $this->updateItem(\Transfer::class, 1, [
            'keep_infocom'  => 1,
            'keep_supplier' => 1,
            'keep_contact'  => (int) $keep_contact,
        ]);

        $transfer = new \Transfer();
        $this->assertTrue($transfer->getFromDB(1));
        $transfer->moveItems(
            [Computer::class => [$computer->getID() => $computer->getID()]],
            $destination_entity,
            $transfer->fields
        );

        $infocom = new \Infocom();
        $this->assertTrue($infocom->getFromDBByCrit([
            'itemtype' => Computer::class,
            'items_id' => $computer->getID(),
        ]));
        $new_supplier_id = $infocom->fields['suppliers_id'];
        $this->assertNotEquals($supplier->getID(), $new_supplier_id);

        // Supplier copy is linked to a copy of the contact, if contacts are kept
        $contact_supplier = new \Contact_Supplier();
        if ($keep_contact) {
            $this->assertTrue($contact_supplier->getFromDBByCrit(['suppliers_id' => $new_supplier_id]));
            $this->assertNotEquals($contact->getID(), $contact_supplier->fields['contacts_id']);
        } else {
            $this->assertEquals(0, countElementsInTable(\Contact_Supplier::getTable(), [
                'suppliers_id' => $new_supplier_id,
            ]));
        }

        // Original supplier keeps its contact, in source entity
        $this->assertTrue($contact->getFromDB($contact->getID()));
        $this->assertEquals($source_entity, $contact->fields['entities_id']);
        $this->assertEquals(1, countElementsInTable(\Contact_Supplier::getTable(), [
            'contacts_id'  => $contact->getID(),
            'suppliers_id' => $supplier->getID(),
        ]));
    }

    /**
     * Test the transfer of tickets with associated contracts.
     * Verifies that:
     * - With keep_contract = 1: The ticket AND contract are transferred to the destination entity
     * - With keep_contract = 0: The ticket-contract link is removed and the contract is deleted (if orphaned)
     */
    public function testTicketWithContractTransfer()
    {
        $this->login();

        $entity_source = (int) getItemByTypeName('Entity', '_test_root_entity', true);
        $entity_destination = (int) getItemByTypeName('Entity', '_test_child_2', true);

        $contract = $this->createItem(\Contract::class, [
            'name' => 'contract for ticket preserve',
            'entities_id' => $entity_source,
        ]);

        $ticket = $this->createItem(\Ticket::class, [
            'name'        => 'ticket with contract preserve',
            'content'     => 'ticket content',
            'entities_id' => $entity_source,
        ]);
        $ticket_id = $ticket->getID();

        $this->createItem(\Ticket_Contract::class, [
            'tickets_id' => $ticket_id,
            'contracts_id' => $contract->getID(),
        ]);

        $transfer = new \Transfer();
        $this->assertTrue($transfer->getFromDB(1));
        $transfer->fields['keep_contract'] = 1;
        $this->assertTrue($transfer->update($transfer->fields));

        $transfer->moveItems([\Ticket::class => [$ticket_id => $ticket_id]], $entity_destination, $transfer->fields);

        $ticket->getFromDB($ticket_id);
        $this->assertEquals($entity_destination, $ticket->fields['entities_id']);

        $contract->getFromDB($contract->getID());
        $this->assertEquals($entity_destination, $contract->fields['entities_id']);

        $contract2 = $this->createItem(\Contract::class, [
            'name' => 'contract for ticket delete',
            'entities_id' => $entity_destination,
        ]);

        $ticket2 = $this->createItem(\Ticket::class, [
            'name' => 'ticket for contract delete',
            'content' => 'ticket content',
            'entities_id' => $entity_destination,
        ]);
        $ticket2_id = $ticket2->getID();


        $this->createItem(\Ticket_Contract::class, [
            'tickets_id' => $ticket2_id,
            'contracts_id' => $contract2->getID(),
        ]);
        $contract2_id = $contract2->getID();

        $transfer = new \Transfer();
        $this->assertTrue($transfer->getFromDB(1));
        $transfer->fields['keep_contract'] = 0;
        $transfer->fields['clean_contract'] = 0;
        $this->assertTrue($transfer->update($transfer->fields));

        $transfer->moveItems([\Ticket::class => [$ticket2_id => $ticket2_id]], $entity_destination, $transfer->fields);

        $ticket_contracts = new \Ticket_Contract();
        $this->assertCount(0, $ticket_contracts->find([
            'tickets_id' => $ticket2_id,
            'contracts_id' => $contract2_id,
        ]));

        $this->assertCount(0, $contract2->find(['id' => $contract2_id]));
    }

    /**
     * When "add to transfer list" is executed on Document_Item records, the transfer list
     * must contain the related Documents (not the Document_Item relations themselves).
     * The Document_Item:add_transfer_list action key ensures the Document_Item processor
     * handles the dispatch and can redirect to the entity-owning peer (the Document).
     */
    public function testAddTransferListResolvesRelationToEntityOwner(): void
    {
        $this->login();

        $entity_id = $this->getTestRootEntity(only_id: true);

        $document = $this->createItem(\Document::class, [
            'name'        => 'Test document linked to FAQ',
            'entities_id' => $entity_id,
        ]);

        $kb_item = $this->createItem(\KnowbaseItem::class, [
            'name'        => 'Test FAQ article',
            'answer'      => 'Test answer content',
            'is_faq'      => 1,
            'entities_id' => $entity_id,
        ]);

        $doc_item = $this->createItem(\Document_Item::class, [
            'documents_id' => $document->getID(),
            'itemtype'     => \KnowbaseItem::class,
            'items_id'     => $kb_item->getID(),
            'entities_id'  => $entity_id,
        ]);

        // Verify the action is registered under Document_Item processor, not MassiveAction.
        $actions = (new \Document_Item())->getSpecificMassiveActions();
        $this->assertArrayNotHasKey(
            \MassiveAction::class . \MassiveAction::CLASS_ACTION_SEPARATOR . 'add_transfer_list',
            $actions
        );
        $this->assertArrayHasKey(
            \Document_Item::class . \MassiveAction::CLASS_ACTION_SEPARATOR . 'add_transfer_list',
            $actions
        );

        // Verify that processing the action adds the Document to the transfer list.
        unset($_SESSION['glpitransfer_list']);

        \Document_Item::processMassiveActionsForOneItemtype(
            $this->createMassiveActionMock('add_transfer_list'),
            new \Document_Item(),
            [$doc_item->getID()]
        );

        $this->assertArrayNotHasKey(\Document_Item::class, $_SESSION['glpitransfer_list'] ?? []);
        $this->assertArrayHasKey(\Document::class, $_SESSION['glpitransfer_list'] ?? []);
        $this->assertArrayHasKey(
            $document->getID(),
            $_SESSION['glpitransfer_list'][\Document::class]
        );

        unset($_SESSION['glpitransfer_list']);
    }

    public function testShowTransferListWithItemDevicesDoesNotFailOnMissingNameField(): void
    {
        $this->login();

        $entity_id = $this->getTestRootEntity(only_id: true);

        $computer = $this->createItem(Computer::class, [
            'name'        => 'Transfer test computer',
            'entities_id' => $entity_id,
        ]);

        $soundcard = $this->createItem(\DeviceSoundCard::class, [
            'designation' => 'Transfer test soundcard',
            'entities_id' => $entity_id,
        ]);

        $item_soundcard = $this->createItem(\Item_DeviceSoundCard::class, [
            'itemtype'            => Computer::class,
            'items_id'            => $computer->getID(),
            'devicesoundcards_id' => $soundcard->getID(),
            'entities_id'         => $entity_id,
        ]);

        $_SESSION['glpitransfer_list'] = [
            \Item_DeviceSoundCard::class => [$item_soundcard->getID() => $item_soundcard->getID()],
        ];

        $transfer = new \Transfer();
        ob_start();
        try {
            $transfer->showTransferList();
            $output = ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        } finally {
            unset($_SESSION['glpitransfer_list']);
        }

        $this->assertStringContainsString('<tbody>', $output);

        $this->assertStringContainsString(
            sprintf('(%d)', $item_soundcard->getID()),
            $output
        );
    }

    private function createMassiveActionMock(string $action): \MassiveAction
    {
        $ma = $this->getMockBuilder(\MassiveAction::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAction', 'itemDone', 'setRedirect'])
            ->getMock();
        $ma->method('getAction')->willReturn($action);
        return $ma;
    }

    /**
     * A ticket linked to the transferred computer moves to the new entity with it, whether open or closed
     * (closed items only accept an entity change as part of a transfer).
     */
    #[TestWith([\CommonITILObject::INCOMING], 'open ticket')]
    #[TestWith([\CommonITILObject::CLOSED], 'closed ticket')]
    public function testTransferComputerMovesLinkedTicket(int $status): void
    {
        // --- arrange ---
        $this->login();
        $initial_entity_id = getItemByTypeName(\Entity::class, '_test_child_1', true);
        $new_entity_id = getItemByTypeName(\Entity::class, '_test_child_2', true);

        $computer = $this->createItem(Computer::class, ['name' => __FUNCTION__, 'entities_id' => $initial_entity_id]);
        $ticket = $this->createItem(\Ticket::class, ['name' => __FUNCTION__, 'content' => 'content', 'entities_id' => $initial_entity_id]);
        // link before setting the status: a closed ticket may refuse new item links
        $item_ticket = $this->createItem(\Item_Ticket::class, ['tickets_id' => $ticket->getID(), 'itemtype' => Computer::class, 'items_id' => $computer->getID()]);
        $ticket = $this->updateItem(\Ticket::class, $ticket->getID(), ['status' => $status]);
        assert((int) $ticket->fields['status'] === $status, 'The linked ticket must have the status of the tested case (open or closed) before the transfer.');

        // --- act ---
        // keep_ticket = 2: tickets linked to the transferred computer are transferred with it
        (new \Transfer())->moveItems([Computer::class => [$computer->getID()]], $new_entity_id, ['keep_ticket' => 2]);

        // --- assert ---
        $computer->getFromDB($computer->getID());
        $this->assertEquals($new_entity_id, $computer->fields['entities_id']);
        $ticket->getFromDB($ticket->getID());
        $this->assertEquals($new_entity_id, $ticket->fields['entities_id']);
        $item_ticket->getFromDB($item_ticket->getID());
        $this->assertEquals($computer->getID(), $item_ticket->fields['items_id']);
    }

    /**
     * Create a software, a license and a computer for each given name, the license being assigned to every computer.
     *
     * @return array{0: Software, 1: SoftwareLicense, 2: Computer[]}
     */
    private function createAssignedLicense(
        int $entities_id,
        bool $is_recursive_software,
        int $number,
        array $computer_names,
        bool $is_recursive_license = false
    ): array {
        $software = $this->createItem(Software::class, [
            'name'         => 'Transferred software',
            'entities_id'  => $entities_id,
            'is_recursive' => (int) $is_recursive_software,
        ]);
        $license = $this->createItem(SoftwareLicense::class, [
            'name'         => 'OEM license',
            'serial'       => 'OEM-SERIAL',
            'softwares_id' => $software->getID(),
            'entities_id'  => $entities_id,
            'is_recursive' => (int) $is_recursive_license,
            'number'       => $number,
        ]);
        $computers = [];
        foreach ($computer_names as $name) {
            $computer = $this->createItem(Computer::class, [
                'name'        => $name,
                'entities_id' => $entities_id,
            ]);
            $this->createItem(Item_SoftwareLicense::class, [
                'items_id'            => $computer->getID(),
                'itemtype'            => Computer::class,
                'softwarelicenses_id' => $license->getID(),
            ]);
            $computers[] = $computer;
        }

        return [$software, $license, $computers];
    }

    private function getAssignedLicenseId(Computer $computer): int
    {
        $item_license = new Item_SoftwareLicense();
        $this->assertTrue($item_license->getFromDBByCrit([
            'items_id' => $computer->getID(),
            'itemtype' => Computer::class,
        ]));

        return (int) $item_license->fields['softwarelicenses_id'];
    }

    public function testTransferToSameEntityKeepsLicense(): void
    {
        $this->login();

        $entities_id = $this->getTestRootEntity(only_id: true);
        [, $license, [$computer]] = $this->createAssignedLicense($entities_id, false, 1, ['Computer 1']);

        (new \Transfer())->moveItems([Computer::class => [$computer->getID()]], $entities_id, ['keep_software' => 1]);

        $this->assertTrue($license->getFromDB($license->getID()));
        $this->assertEquals(0, $license->fields['is_deleted']);
        $this->assertEquals(1, $license->fields['number']);
        $this->assertEquals($license->getID(), $this->getAssignedLicenseId($computer));
    }

    public function testTransferKeepsRecursiveLicenseOfAncestorEntity(): void
    {
        $this->login();

        $source_entity = $this->getTestRootEntity(only_id: true);
        $destination_entity = (int) getItemByTypeName('Entity', '_test_child_1', true);
        [$software, $license, [$computer]] = $this->createAssignedLicense($source_entity, false, 1, ['Computer 1'], true);

        (new \Transfer())->moveItems([Computer::class => [$computer->getID()]], $destination_entity, ['keep_software' => 1]);

        $this->assertEquals($license->getID(), $this->getAssignedLicenseId($computer));
        $this->assertTrue($license->getFromDB($license->getID()));
        $this->assertEquals(0, $license->fields['is_deleted']);
        $this->assertEquals(1, $license->fields['number']);
        $this->assertEquals($source_entity, $license->fields['entities_id']);
        $this->assertEquals($software->getID(), $license->fields['softwares_id']);
    }

    public function testTransferMovesLicenseWhenAllAssignedItemsAreTransferred(): void
    {
        $this->login();

        $source_entity = $this->getTestRootEntity(only_id: true);
        $destination_entity = (int) getItemByTypeName('Entity', '_test_child_1', true);
        [, $license, $computers] = $this->createAssignedLicense($source_entity, false, 2, ['Computer 1', 'Computer 2']);

        (new \Transfer())->moveItems(
            [Computer::class => array_map(static fn(Computer $computer) => $computer->getID(), $computers)],
            $destination_entity,
            ['keep_software' => 1]
        );

        foreach ($computers as $computer) {
            $this->assertEquals($license->getID(), $this->getAssignedLicenseId($computer));
        }
        $this->assertTrue($license->getFromDB($license->getID()));
        $this->assertEquals(0, $license->fields['is_deleted']);
        $this->assertEquals(2, $license->fields['number']);
        $this->assertEquals($destination_entity, $license->fields['entities_id']);
    }

    public function testTransferKeepsFreeSeatsInSourceLicense(): void
    {
        $this->login();

        $source_entity = $this->getTestRootEntity(only_id: true);
        $destination_entity = (int) getItemByTypeName('Entity', '_test_child_1', true);
        [, $license, [$computer, $other_computer]] = $this->createAssignedLicense(
            $source_entity,
            false,
            3,
            ['Computer 1', 'Computer 2']
        );

        (new \Transfer())->moveItems(
            [Computer::class => [$computer->getID(), $other_computer->getID()]],
            $destination_entity,
            ['keep_software' => 1]
        );

        // The free seat stays in source, both assignments share one destination license
        $this->assertTrue($license->getFromDB($license->getID()));
        $this->assertEquals(0, $license->fields['is_deleted']);
        $this->assertEquals(1, $license->fields['number']);
        $this->assertEquals($source_entity, $license->fields['entities_id']);

        $new_license_id = $this->getAssignedLicenseId($computer);
        $this->assertNotEquals($license->getID(), $new_license_id);
        $this->assertEquals($new_license_id, $this->getAssignedLicenseId($other_computer));
        $new_license = new SoftwareLicense();
        $this->assertTrue($new_license->getFromDB($new_license_id));
        $this->assertEquals($destination_entity, $new_license->fields['entities_id']);
        $this->assertEquals(2, $new_license->fields['number']);
    }

    public function testTransferMovesLicenseAssignedOnlyToTransferredItem(): void
    {
        $this->login();

        $source_entity = $this->getTestRootEntity(only_id: true);
        $destination_entity = (int) getItemByTypeName('Entity', '_test_child_1', true);
        [$software, $license, [$computer]] = $this->createAssignedLicense($source_entity, false, 1, ['Computer 1']);
        $document = $this->createItem(\Document::class, [
            'name'         => 'license document',
            'entities_id'  => $source_entity,
            'is_recursive' => 0,
        ]);
        $document_item = $this->createItem(\Document_Item::class, [
            'documents_id' => $document->getID(),
            'itemtype'     => SoftwareLicense::class,
            'items_id'     => $license->getID(),
        ]);

        (new \Transfer())->moveItems(
            [Computer::class => [$computer->getID()]],
            $destination_entity,
            ['keep_software' => 1, 'keep_document' => 1]
        );

        // The license itself is moved with its document, instead of being trashed and copied
        $this->assertEquals($license->getID(), $this->getAssignedLicenseId($computer));
        $this->assertTrue($document_item->getFromDB($document_item->getID()));
        $this->assertEquals($document->getID(), $document_item->fields['documents_id']);
        $this->assertTrue($document->getFromDB($document->getID()));
        $this->assertEquals($destination_entity, $document->fields['entities_id']);
        $this->assertTrue($license->getFromDB($license->getID()));
        $this->assertEquals(0, $license->fields['is_deleted']);
        $this->assertEquals(1, $license->fields['number']);
        $this->assertEquals($destination_entity, $license->fields['entities_id']);

        $new_software = new Software();
        $this->assertTrue($new_software->getFromDB($license->fields['softwares_id']));
        $this->assertNotEquals($software->getID(), $new_software->getID());
        $this->assertEquals($destination_entity, $new_software->fields['entities_id']);
    }

    public function testTransferSharedLicenseKeepsSourceLicense(): void
    {
        $this->login();

        $source_entity = $this->getTestRootEntity(only_id: true);
        $destination_entity = (int) getItemByTypeName('Entity', '_test_child_1', true);
        [, $license, [$computer, $other_computer]] = $this->createAssignedLicense(
            $source_entity,
            false,
            1,
            ['Computer 1', 'Computer 2']
        );

        (new \Transfer())->moveItems([Computer::class => [$computer->getID()]], $destination_entity, ['keep_software' => 1]);

        $this->assertTrue($license->getFromDB($license->getID()));
        $this->assertEquals(0, $license->fields['is_deleted']);
        $this->assertEquals(1, $license->fields['number']);
        $this->assertEquals($license->getID(), $this->getAssignedLicenseId($other_computer));

        $new_license = new SoftwareLicense();
        $this->assertTrue($new_license->getFromDB($this->getAssignedLicenseId($computer)));
        $this->assertNotEquals($license->getID(), $new_license->getID());
        $this->assertEquals($destination_entity, $new_license->fields['entities_id']);
        $this->assertEquals(1, $new_license->fields['number']);
    }

    public function testTransferLicenseOfRecursiveSoftware(): void
    {
        $this->login();

        $source_entity = $this->getTestRootEntity(only_id: true);
        $destination_entity = (int) getItemByTypeName('Entity', '_test_child_1', true);
        [$software, $license, [$computer]] = $this->createAssignedLicense($source_entity, true, 2, ['Computer 1']);

        (new \Transfer())->moveItems([Computer::class => [$computer->getID()]], $destination_entity, ['keep_software' => 1]);

        $this->assertTrue($license->getFromDB($license->getID()));
        $this->assertEquals(0, $license->fields['is_deleted']);
        $this->assertEquals(1, $license->fields['number']);
        $this->assertEquals($source_entity, $license->fields['entities_id']);

        $new_license = new SoftwareLicense();
        $this->assertTrue($new_license->getFromDB($this->getAssignedLicenseId($computer)));
        $this->assertNotEquals($license->getID(), $new_license->getID());
        $this->assertEquals($destination_entity, $new_license->fields['entities_id']);
        $this->assertEquals($software->getID(), $new_license->fields['softwares_id']);
        $this->assertEquals(1, $new_license->fields['number']);
    }

    public function testTransferKeepsLicenseAssignedToUser(): void
    {
        $this->login();

        $source_entity = $this->getTestRootEntity(only_id: true);
        $destination_entity = (int) getItemByTypeName('Entity', '_test_child_1', true);
        [, $license] = $this->createAssignedLicense($source_entity, false, 1, []);
        // User first: a user cannot take a seat on a full license, unlike an item
        $license_user = $this->createItem(SoftwareLicense_User::class, [
            'softwarelicenses_id' => $license->getID(),
            'users_id'            => getItemByTypeName('User', TU_USER, true),
        ]);
        $computer = $this->createItem(Computer::class, [
            'name'        => 'Computer 1',
            'entities_id' => $source_entity,
        ]);
        $this->createItem(Item_SoftwareLicense::class, [
            'items_id'            => $computer->getID(),
            'itemtype'            => Computer::class,
            'softwarelicenses_id' => $license->getID(),
        ]);

        (new \Transfer())->moveItems([Computer::class => [$computer->getID()]], $destination_entity, ['keep_software' => 1]);

        $this->assertTrue($license->getFromDB($license->getID()));
        $this->assertEquals($source_entity, $license->fields['entities_id']);
        $this->assertTrue($license_user->getFromDB($license_user->getID()));
        $this->assertEquals($license->getID(), $license_user->fields['softwarelicenses_id']);
        $this->assertNotEquals($license->getID(), $this->getAssignedLicenseId($computer));
    }

    public function testTransferMovedLicenseRefreshesSoftwareValidity(): void
    {
        $this->login();

        $source_entity = $this->getTestRootEntity(only_id: true);
        $destination_entity = (int) getItemByTypeName('Entity', '_test_child_1', true);
        // Two assignments on a single seat: the license is invalid
        [$software, $license, $computers] = $this->createAssignedLicense($source_entity, false, 1, ['Computer 1', 'Computer 2']);
        $destination_software = $this->createItem(Software::class, [
            'name'        => 'Transferred software',
            'entities_id' => $destination_entity,
        ]);
        $this->assertTrue($software->getFromDB($software->getID()));
        $this->assertEquals(0, $software->fields['is_valid']);
        $this->assertEquals(1, $destination_software->fields['is_valid']);

        (new \Transfer())->moveItems(
            [Computer::class => array_map(static fn(Computer $computer) => $computer->getID(), $computers)],
            $destination_entity,
            ['keep_software' => 1]
        );

        $this->assertTrue($license->getFromDB($license->getID()));
        $this->assertEquals($destination_software->getID(), $license->fields['softwares_id']);
        $this->assertTrue($destination_software->getFromDB($destination_software->getID()));
        $this->assertEquals(0, $destination_software->fields['is_valid']);
        $this->assertTrue($software->getFromDB($software->getID()));
        $this->assertEquals(1, $software->fields['is_valid']);
    }

    public function testTransferWithSeveralMatchingDestinationLicenses(): void
    {
        $this->login();

        $source_entity = $this->getTestRootEntity(only_id: true);
        $destination_entity = (int) getItemByTypeName('Entity', '_test_child_1', true);
        [, $license, [$computer]] = $this->createAssignedLicense($source_entity, false, 1, ['Computer 1', 'Computer 2']);
        $destination_software = $this->createItem(Software::class, [
            'name'        => 'Transferred software',
            'entities_id' => $destination_entity,
        ]);
        $destination_licenses = [];
        foreach ([1, 2] as $i) {
            $destination_licenses[] = $this->createItem(SoftwareLicense::class, [
                'name'         => $license->fields['name'],
                'serial'       => $license->fields['serial'],
                'softwares_id' => $destination_software->getID(),
                'entities_id'  => $destination_entity,
                'number'       => 1,
            ]);
        }

        (new \Transfer())->moveItems([Computer::class => [$computer->getID()]], $destination_entity, ['keep_software' => 1]);

        $this->assertTrue($computer->getFromDB($computer->getID()));
        $this->assertEquals($destination_entity, $computer->fields['entities_id']);
        $this->assertEquals($destination_licenses[0]->getID(), $this->getAssignedLicenseId($computer));
        $this->assertTrue($destination_licenses[0]->getFromDB($destination_licenses[0]->getID()));
        $this->assertEquals(2, $destination_licenses[0]->fields['number']);
    }
}
