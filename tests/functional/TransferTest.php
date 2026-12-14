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
use Glpi\Tests\DbTestCase;
use Glpi\Tests\Glpi\TagTrait;
use Item_SoftwareLicense;
use Item_SoftwareVersion;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Printer;
use Software;
use SoftwareLicense;
use SoftwareVersion;
use Tag;
use Tag_Item;

/* Test for inc/transfer.class.php */

class TransferTest extends DbTestCase
{
    use TagTrait;

    #[AllowMockObjectsWithoutExpectations]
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

    #[AllowMockObjectsWithoutExpectations]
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

    /**
     * Get the item with the given name in the given entity.
     *
     * @template T of \CommonDBTM
     * @param class-string<T> $itemtype
     *
     * @return T
     */
    private function getItemInEntity(string $itemtype, string $name, int $entities_id): \CommonDBTM
    {
        $item = getItemForItemtype($itemtype);
        $this->assertInstanceOf($itemtype, $item);
        $this->assertTrue($item->getFromDBByCrit([
            'name'        => $name,
            'entities_id' => $entities_id,
        ]));

        return $item;
    }

    /**
     * Check that the item has been copied in the destination entity with a copy of its tag,
     * and that the original item keeps its tag.
     */
    private function assertTagCopied(\CommonDBTM $item, Tag $tag, int $destination_entity): void
    {
        $item_copy = $this->getItemInEntity($item::class, $item->fields['name'], $destination_entity);
        $this->assertNotEquals($item->getID(), $item_copy->getID());
        $copied_tag = $this->getItemInEntity(Tag::class, $tag->fields['name'], $destination_entity);

        $this->assertSame([$copied_tag->getID()], Tag_Item::getTagIdsForItem($item_copy));
        $this->assertSame([$tag->getID()], Tag_Item::getTagIdsForItem($item));
    }

    public function testKeepTagTransfer(): void
    {
        $this->login();

        $source_entity = getItemByTypeName('Entity', '_test_root_entity', true);
        $destination_entity = getItemByTypeName('Entity', '_test_child_2', true);

        // Visible from the destination entity: kept as is
        $recursive_tag = $this->createTag([
            'name'         => 'Recursive tag to transfer',
            'entities_id'  => $source_entity,
            'is_recursive' => 1,
        ]);
        // Not visible from the destination entity: copied
        $root_tag = $this->createTag([
            'name'         => 'Root tag to transfer',
            'entities_id'  => $source_entity,
            'is_recursive' => 0,
            'comment'      => 'Root tag comment',
            'color'        => '#111111',
            'bg_color'     => '#222222',
            '_itemtypes'   => [Computer::class, Printer::class],
        ]);
        // Inactive: copied as inactive
        $inactive_tag = $this->createTag([
            'name'         => 'Inactive tag to transfer',
            'entities_id'  => $source_entity,
            'is_recursive' => 0,
        ]);

        $computer = $this->createItem(Computer::class, [
            'name'        => 'Computer with tags to transfer',
            'entities_id' => $source_entity,
        ]);
        $other_computer = $this->createItem(Computer::class, [
            'name'        => 'Other computer with tags to transfer',
            'entities_id' => $source_entity,
        ]);
        foreach ([$recursive_tag, $root_tag, $inactive_tag] as $tag) {
            $this->assertTrue(Tag_Item::addTag($computer, $tag->getID()));
        }
        $this->assertTrue(Tag_Item::addTag($other_computer, $root_tag->getID()));
        $this->updateTag($inactive_tag, ['is_active' => 0]);

        $transfer = new \Transfer();
        $transfer->moveItems([Computer::class => [$computer->getID()]], $destination_entity, ['keep_tag' => 1]);

        $copied_tag = $this->getItemInEntity(Tag::class, 'Root tag to transfer', $destination_entity);
        $this->assertNotEquals($root_tag->getID(), $copied_tag->getID());
        $this->assertSame(0, $copied_tag->fields['is_recursive']);
        $this->assertSame(1, $copied_tag->fields['is_active']);
        $this->assertSame('Root tag comment', $copied_tag->fields['comment']);
        $this->assertSame('#111111', $copied_tag->fields['color']);
        $this->assertSame('#222222', $copied_tag->fields['bg_color']);
        $this->assertEqualsCanonicalizing([Computer::class, Printer::class], $copied_tag->getItemtypes(false));

        $copied_inactive_tag = $this->getItemInEntity(Tag::class, 'Inactive tag to transfer', $destination_entity);
        $this->assertSame(0, $copied_inactive_tag->fields['is_active']);

        $this->assertEqualsCanonicalizing(
            [$recursive_tag->getID(), $copied_tag->getID(), $copied_inactive_tag->getID()],
            Tag_Item::getTagIdsForItem($computer)
        );

        // The original tags are left untouched and keep their other associations
        $this->assertTrue($root_tag->getFromDB($root_tag->getID()));
        $this->assertSame($source_entity, $root_tag->fields['entities_id']);
        $this->assertSame([$root_tag->getID()], Tag_Item::getTagIdsForItem($other_computer));

        // A second transfer reuses the copied tag instead of creating a new one
        $transfer = new \Transfer();
        $transfer->moveItems([Computer::class => [$other_computer->getID()]], $destination_entity, ['keep_tag' => 1]);
        $this->assertSame([$copied_tag->getID()], Tag_Item::getTagIdsForItem($other_computer));
        $this->assertSame(1, countElementsInTable(Tag::getTable(), [
            'name'        => 'Root tag to transfer',
            'entities_id' => $destination_entity,
        ]));
    }

    public function testKeepTagTransferOutsideActiveEntities(): void
    {
        $this->login();

        $source_entity = getItemByTypeName('Entity', '_test_child_1', true);
        $destination_entity = getItemByTypeName('Entity', '_test_child_2', true);

        $tag = $this->createTag([
            'name'        => 'Tag to transfer outside active entities',
            'entities_id' => $source_entity,
        ]);
        $computer = $this->createItem(Computer::class, [
            'name'        => 'Computer transferred outside active entities',
            'entities_id' => $source_entity,
        ]);
        $this->assertTrue(Tag_Item::addTag($computer, $tag->getID()));

        // The destination entity is not one of the active entities
        $this->setEntity('_test_child_1', false);

        $transfer = new \Transfer();
        $transfer->moveItems([Computer::class => [$computer->getID()]], $destination_entity, ['keep_tag' => 1]);

        $copied_tag = $this->getItemInEntity(Tag::class, 'Tag to transfer outside active entities', $destination_entity);
        $this->assertSame([$copied_tag->getID()], Tag_Item::getTagIdsForItem($computer));
    }

    public function testEmptyTagTransfer(): void
    {
        $this->login();

        $source_entity = getItemByTypeName('Entity', '_test_root_entity', true);
        $destination_entity = getItemByTypeName('Entity', '_test_child_2', true);

        $recursive_tag = $this->createTag([
            'name'         => 'Recursive tag to remove',
            'entities_id'  => $source_entity,
            'is_recursive' => 1,
        ]);
        $root_tag = $this->createTag([
            'name'         => 'Root tag to remove',
            'entities_id'  => $source_entity,
            'is_recursive' => 0,
        ]);

        $computer = $this->createItem(Computer::class, [
            'name'        => 'Computer with tags to remove',
            'entities_id' => $source_entity,
        ]);
        $this->assertTrue(Tag_Item::addTag($computer, $recursive_tag->getID()));
        $this->assertTrue(Tag_Item::addTag($computer, $root_tag->getID()));

        $transfer = new \Transfer();
        $transfer->moveItems([Computer::class => [$computer->getID()]], $destination_entity, ['keep_tag' => 0]);

        $this->assertTrue($computer->getFromDB($computer->getID()));
        $this->assertSame($destination_entity, $computer->fields['entities_id']);
        $this->assertSame([], Tag_Item::getTagIdsForItem($computer));

        // No tag has been created in the destination entity
        $this->assertSame(0, countElementsInTable(Tag::getTable(), ['entities_id' => $destination_entity]));
    }

    public function testKeepTagTransferWithSameNameTags(): void
    {
        $this->login();

        $source_entity = getItemByTypeName('Entity', '_test_root_entity', true);
        $destination_entity = getItemByTypeName('Entity', '_test_child_2', true);

        // Tags not visible from the destination entity, replaced by the tag with the same name there
        $source_tags = [];
        foreach (['Active same name tag', 'Inactive same name tag', 'Printer same name tag'] as $name) {
            $source_tags[] = $this->createTag([
                'name'         => $name,
                'entities_id'  => $source_entity,
                'is_recursive' => 0,
            ]);
        }
        $active_destination_tag = $this->createTag([
            'name'        => 'Active same name tag',
            'entities_id' => $destination_entity,
        ]);
        $inactive_destination_tag = $this->createTag([
            'name'        => 'Inactive same name tag',
            'entities_id' => $destination_entity,
            'is_active'   => 0,
        ]);
        // Restricted to printers: not transferred
        $printer_destination_tag = $this->createTag([
            'name'        => 'Printer same name tag',
            'entities_id' => $destination_entity,
            '_itemtypes'  => [Printer::class],
        ]);

        $computer = $this->createItem(Computer::class, [
            'name'        => 'Computer with same name tags to transfer',
            'entities_id' => $source_entity,
        ]);
        foreach ($source_tags as $tag) {
            $this->assertTrue(Tag_Item::addTag($computer, $tag->getID()));
        }

        $transfer = new \Transfer();
        $transfer->moveItems([Computer::class => [$computer->getID()]], $destination_entity, ['keep_tag' => 1]);

        $this->assertEqualsCanonicalizing(
            [$active_destination_tag->getID(), $inactive_destination_tag->getID()],
            Tag_Item::getTagIdsForItem($computer)
        );
        // The itemtype restrictions of the destination tag are left untouched
        $this->assertSame([Printer::class], $printer_destination_tag->getItemtypes(false));
    }

    public function testKeepTagTransferOnCopy(): void
    {
        $this->login();

        $source_entity = getItemByTypeName('Entity', '_test_root_entity', true);
        $destination_entity = getItemByTypeName('Entity', '_test_child_2', true);

        // Inactive and visible from the destination entity
        $recursive_tag = $this->createTag([
            'name'         => 'Recursive tag of a copied contract',
            'entities_id'  => $source_entity,
            'is_recursive' => 1,
        ]);
        $root_tag = $this->createTag([
            'name'         => 'Root tag of a copied contract',
            'entities_id'  => $source_entity,
            'is_recursive' => 0,
        ]);

        // Also linked to a computer not transferred: copied
        $contract = $this->createItem(\Contract::class, [
            'name'        => 'Contract with tags to copy',
            'entities_id' => $source_entity,
        ]);
        $this->assertTrue(Tag_Item::addTag($contract, $recursive_tag->getID()));
        $this->assertTrue(Tag_Item::addTag($contract, $root_tag->getID()));
        $this->updateTag($recursive_tag, ['is_active' => 0]);

        $computer = $this->createItem(Computer::class, [
            'name'        => 'Transferred computer with a contract',
            'entities_id' => $source_entity,
        ]);
        $other_computer = $this->createItem(Computer::class, [
            'name'        => 'Not transferred computer with a contract',
            'entities_id' => $source_entity,
        ]);
        foreach ([$computer, $other_computer] as $linked_computer) {
            $this->createItem(\Contract_Item::class, [
                'contracts_id' => $contract->getID(),
                'itemtype'     => Computer::class,
                'items_id'     => $linked_computer->getID(),
            ]);
        }

        $transfer = new \Transfer();
        $transfer->moveItems(
            [Computer::class => [$computer->getID()]],
            $destination_entity,
            ['keep_contract' => 1, 'keep_tag' => 1]
        );

        $contract_copy = $this->getItemInEntity(\Contract::class, 'Contract with tags to copy', $destination_entity);
        $this->assertNotEquals($contract->getID(), $contract_copy->getID());

        $copied_tag = $this->getItemInEntity(Tag::class, 'Root tag of a copied contract', $destination_entity);

        $this->assertEqualsCanonicalizing(
            [$recursive_tag->getID(), $copied_tag->getID()],
            Tag_Item::getTagIdsForItem($contract_copy)
        );
        // The original contract keeps its tags
        $this->assertEqualsCanonicalizing(
            [$recursive_tag->getID(), $root_tag->getID()],
            Tag_Item::getTagIdsForItem($contract)
        );
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function linkedTicketTagTransferProvider(): iterable
    {
        yield 'keep tags' => [1];
        yield 'remove tags' => [0];
    }

    #[DataProvider('linkedTicketTagTransferProvider')]
    public function testLinkedTicketTagTransfer(int $keep_tag): void
    {
        $this->login();

        $source_entity = getItemByTypeName('Entity', '_test_root_entity', true);
        $destination_entity = getItemByTypeName('Entity', '_test_child_2', true);

        $tag = $this->createTag([
            'name'         => 'Tag of a linked ticket',
            'entities_id'  => $source_entity,
            'is_recursive' => 0,
        ]);

        $computer = $this->createItem(Computer::class, [
            'name'        => 'Computer with a tagged ticket',
            'entities_id' => $source_entity,
        ]);
        $ticket = $this->createItem(\Ticket::class, [
            'name'        => 'Tagged ticket linked to a transferred computer',
            'content'     => 'content',
            'entities_id' => $source_entity,
        ]);
        $this->createItem(\Item_Ticket::class, [
            'tickets_id' => $ticket->getID(),
            'itemtype'   => Computer::class,
            'items_id'   => $computer->getID(),
        ]);
        $this->assertTrue(Tag_Item::addTag($ticket, $tag->getID()));

        $transfer = new \Transfer();
        $transfer->moveItems(
            [Computer::class => [$computer->getID()]],
            $destination_entity,
            ['keep_ticket' => 2, 'keep_tag' => $keep_tag]
        );

        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertSame($destination_entity, $ticket->fields['entities_id']);

        if ($keep_tag) {
            $copied_tag = $this->getItemInEntity(Tag::class, 'Tag of a linked ticket', $destination_entity);
            $this->assertSame([$copied_tag->getID()], Tag_Item::getTagIdsForItem($ticket));
        } else {
            $this->assertSame([], Tag_Item::getTagIdsForItem($ticket));
        }
    }

    public function testTagsOfItemNotMovedAreKept(): void
    {
        $this->login();

        $source_entity = getItemByTypeName('Entity', '_test_root_entity', true);
        $destination_entity = getItemByTypeName('Entity', '_test_child_2', true);

        $tag = $this->createTag([
            'name'         => 'Tag of an item not moved',
            'entities_id'  => $source_entity,
            'is_recursive' => 0,
        ]);
        $computer = $this->createItem(Computer::class, [
            'name'        => 'Computer not moved',
            'entities_id' => $source_entity,
        ]);
        $this->assertTrue(Tag_Item::addTag($computer, $tag->getID()));

        // As if the item update had been refused
        foreach ([1, 0] as $keep_tag) {
            $transfer = new \Transfer();
            $transfer->to = $destination_entity;
            $transfer->options = ['keep_tag' => $keep_tag];
            (new \ReflectionMethod($transfer, 'transferTags'))->invoke($transfer, $computer, $computer->getID(), $computer->getID());

            $this->assertSame([$tag->getID()], Tag_Item::getTagIdsForItem($computer));
        }
    }

    public function testKeepTagTransferOnSoftwareCopy(): void
    {
        $this->login();

        $source_entity = getItemByTypeName('Entity', '_test_root_entity', true);
        $destination_entity = getItemByTypeName('Entity', '_test_child_2', true);

        $tag = $this->createTag([
            'name'         => 'Tag of a copied software',
            'entities_id'  => $source_entity,
            'is_recursive' => 0,
        ]);
        $software = $this->createItem(Software::class, [
            'name'        => 'Software with a tag to copy',
            'entities_id' => $source_entity,
        ]);
        $this->assertTrue(Tag_Item::addTag($software, $tag->getID()));
        $version = $this->createItem(SoftwareVersion::class, [
            'name'         => '1.0',
            'softwares_id' => $software->getID(),
            'entities_id'  => $source_entity,
        ]);

        // Also installed on a computer not transferred: copied
        $computer = $this->createItem(Computer::class, [
            'name'        => 'Transferred computer with a software',
            'entities_id' => $source_entity,
        ]);
        $other_computer = $this->createItem(Computer::class, [
            'name'        => 'Not transferred computer with a software',
            'entities_id' => $source_entity,
        ]);
        foreach ([$computer, $other_computer] as $linked_computer) {
            $this->createItem(Item_SoftwareVersion::class, [
                'items_id'            => $linked_computer->getID(),
                'itemtype'            => Computer::class,
                'softwareversions_id' => $version->getID(),
                'entities_id'         => $source_entity,
            ]);
        }

        $transfer = new \Transfer();
        $transfer->moveItems(
            [Computer::class => [$computer->getID()]],
            $destination_entity,
            ['keep_software' => 1, 'keep_tag' => 1]
        );

        $this->assertTagCopied($software, $tag, $destination_entity);
    }

    public function testKeepTagTransferOnLicenseCopy(): void
    {
        $this->login();

        $source_entity = getItemByTypeName('Entity', '_test_root_entity', true);
        $destination_entity = getItemByTypeName('Entity', '_test_child_2', true);

        $tag = $this->createTag([
            'name'         => 'Tag of a copied license',
            'entities_id'  => $source_entity,
            'is_recursive' => 0,
        ]);
        $software = $this->createItem(Software::class, [
            'name'        => 'Software with a license to copy',
            'entities_id' => $source_entity,
        ]);
        // Used by two computers, only one is transferred: copied
        $license = $this->createItem(SoftwareLicense::class, [
            'name'         => 'License with a tag to copy',
            'softwares_id' => $software->getID(),
            'entities_id'  => $source_entity,
            'number'       => 2,
        ]);
        $this->assertTrue(Tag_Item::addTag($license, $tag->getID()));

        $computer = $this->createItem(Computer::class, [
            'name'        => 'Transferred computer with a license',
            'entities_id' => $source_entity,
        ]);
        $other_computer = $this->createItem(Computer::class, [
            'name'        => 'Not transferred computer with a license',
            'entities_id' => $source_entity,
        ]);
        foreach ([$computer, $other_computer] as $linked_computer) {
            $this->createItem(Item_SoftwareLicense::class, [
                'items_id'            => $linked_computer->getID(),
                'itemtype'            => Computer::class,
                'softwarelicenses_id' => $license->getID(),
            ]);
        }

        $transfer = new \Transfer();
        $transfer->moveItems(
            [Computer::class => [$computer->getID()]],
            $destination_entity,
            ['keep_software' => 1, 'keep_tag' => 1]
        );

        $this->assertTagCopied($license, $tag, $destination_entity);
    }

    public function testKeepTagTransferOnLinkedSupplierCopy(): void
    {
        $this->login();

        $source_entity = getItemByTypeName('Entity', '_test_child_1', true);
        $destination_entity = getItemByTypeName('Entity', '_test_child_2', true);

        $tag = $this->createTag([
            'name'        => 'Tag of a copied supplier',
            'entities_id' => $source_entity,
        ]);
        $supplier = $this->createItem(\Supplier::class, [
            'name'        => 'Supplier with a tag to copy',
            'entities_id' => $source_entity,
        ]);
        $this->assertTrue(Tag_Item::addTag($supplier, $tag->getID()));

        $ticket = $this->createItem(\Ticket::class, [
            'name'        => 'Ticket with a tagged supplier',
            'content'     => 'content',
            'entities_id' => $source_entity,
        ]);
        $this->createItem(\Supplier_Ticket::class, [
            'tickets_id'   => $ticket->getID(),
            'suppliers_id' => $supplier->getID(),
            'type'         => \CommonITILActor::ASSIGN,
        ]);

        $transfer = new \Transfer();
        $transfer->moveItems([\Ticket::class => [$ticket->getID()]], $destination_entity, ['keep_tag' => 1]);

        $this->assertTagCopied($supplier, $tag, $destination_entity);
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

    #[AllowMockObjectsWithoutExpectations]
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
    #[AllowMockObjectsWithoutExpectations]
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
}
