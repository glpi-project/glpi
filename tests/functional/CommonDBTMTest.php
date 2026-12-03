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

use Auth;
use CommonDBConnexity;
use CommonDBTM;
use Computer;
use Document;
use Document_Item;
use Entity;
use FieldUnicity;
use Glpi\Event;
use Glpi\Exception\Crud\AddException;
use Glpi\Exception\Crud\DeleteException;
use Glpi\Exception\Crud\PurgeException;
use Glpi\Exception\Crud\RestoreException;
use Glpi\Exception\Crud\UpdateException;
use Glpi\Exception\Crud\ValidationException;
use Glpi\Exception\Database\QueryException;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use Glpi\Exception\RedirectException;
use Glpi\Plugin\Hooks;
use Glpi\Tests\DbTestCase;
use Glpi\Tests\Glpi\Security\ReAuth\ReAuthTrait;
use Group;
use Lockedfield;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LogLevel;
use SoftwareVersion;
use Throwable;
use User;

/* Test for inc/commondbtm.class.php */

class CommonDBTMTest extends DbTestCase
{
    use ReAuthTrait;

    public function tearDown(): void
    {
        $this->restoreWebContext();
        parent::tearDown();
    }

    public function testgetIndexNameOtherThanID()
    {
        $networkport = new \NetworkPort();
        $networkequipment = new \NetworkEquipment();
        $networkportaggregate = new \NetworkPortAggregate();

        $ne_id = $networkequipment->add([
            'entities_id' => 0,
            'name'        => 'switch',
        ]);
        $this->assertGreaterThan(0, $ne_id);

        // Add 5 ports
        $port1 = (int) $networkport->add([
            'name'         => 'if0/1',
            'logicial_number' => 1,
            'items_id' => $ne_id,
            'itemtype' => 'NetworkEquipment',
            'entities_id'  => 0,
        ]);
        $port2 = (int) $networkport->add([
            'name'         => 'if0/2',
            'logicial_number' => 2,
            'items_id' => $ne_id,
            'itemtype' => 'NetworkEquipment',
            'entities_id'  => 0,
        ]);
        $port3 = (int) $networkport->add([
            'name'         => 'if0/3',
            'logicial_number' => 3,
            'items_id' => $ne_id,
            'itemtype' => 'NetworkEquipment',
            'entities_id'  => 0,
        ]);
        $port4 = (int) $networkport->add([
            'name'         => 'if0/4',
            'logicial_number' => 4,
            'items_id' => $ne_id,
            'itemtype' => 'NetworkEquipment',
            'entities_id'  => 0,
        ]);
        $port5 = (int) $networkport->add([
            'name'         => 'if0/5',
            'logicial_number' => 5,
            'items_id' => $ne_id,
            'itemtype' => 'NetworkEquipment',
            'entities_id'  => 0,
        ]);

        $this->assertGreaterThan(0, $port1);
        $this->assertGreaterThan(0, $port2);
        $this->assertGreaterThan(0, $port3);
        $this->assertGreaterThan(0, $port4);
        $this->assertGreaterThan(0, $port5);

        // add an aggregate port use port 3 and 4
        $aggport = (int) $networkportaggregate->add([
            'networkports_id' => $port5,
            'networkports_id_list' => [$port3, $port4],
        ]);

        $this->assertGreaterThan(0, $aggport);
        // Try update to use 2 and 4
        $this->assertTrue($networkportaggregate->update([
            'networkports_id' => $port5,
            'networkports_id_list' => [$port2, $port4],
        ]));

        // Try update with id not exist, it will return false
        $this->assertFalse($networkportaggregate->update([
            'networkports_id' => $port3,
            'networkports_id_list' => [$port2, $port4],
        ]));
    }

    public function testGetFromDBByRequest()
    {
        $instance = new Computer();
        $instance->getFromDbByRequest([
            'LEFT JOIN' => [
                Entity::getTable() => [
                    'FKEY' => [
                        Entity::getTable() => 'id',
                        Computer::getTable() => Entity::getForeignKeyField(),
                    ],
                ],
            ],
            'WHERE' => ['AND' => [
                'contact' => 'johndoe',
            ],
                Entity::getTable() . '.name' => '_test_root_entity',
            ],
        ]);
        // the instance must be populated
        $this->assertFalse($instance->isNewItem());

        $instance = new Computer();

        $this->expectExceptionMessage(
            '`Computer::getFromDBByRequest()` expects to get one result, 2 found in query "SELECT `glpi_computers`.* FROM `glpi_computers` WHERE `contact` = ?" with values "["johndoe"]".'
        );
        $instance->getFromDbByRequest([
            'WHERE' => ['contact' => 'johndoe'],
        ]);
    }

    public function testGetFromResultSet()
    {
        global $DB;
        $result = $DB->request([
            'FROM'   => Computer::getTable(),
            'LIMIT'  => 1,
        ])->current();

        $this->assertArrayHasKey('name', $result);
        $this->assertArrayHasKey('uuid', $result);

        $computer = new Computer();
        $computer->getFromResultSet($result);
        $this->assertSame($result, $computer->fields);
    }

    public function testGetId()
    {
        $comp = new Computer();

        $this->assertSame(-1, $comp->getID());

        $this->assertTrue($comp->getFromDBByCrit(['name' => '_test_pc01']));
        $this->assertGreaterThan(0, $comp->getID());
    }

    public function testGetEmpty()
    {
        $comp = new Computer();

        $this->assertEmpty($comp->fields);

        $this->assertTrue($comp->getEmpty());
        $this->assertSame(0, $comp->fields['entities_id']);

        $_SESSION["glpiactive_entity"] = 12;
        $this->assertTrue($comp->getEmpty());
        unset($_SESSION['glpiactive_entity']);
        $this->assertSame(12, $comp->fields['entities_id']);
    }

    /**
     * Provider for self::testGetTable().
     *
     * @return array
     */
    public static function getTableProvider()
    {
        return [
            [\Item_Devices::class, ''], // "static protected $notable = true;" case
            [\Config::class, 'glpi_configs'],
            [Computer::class, 'glpi_computers'],
            [User::class, 'glpi_users'],
        ];
    }

    /**
     * Test CommonDBTM::getTable() method.
     *
     * @return void
     */
    #[DataProvider('getTableProvider')]
    public function testGetTable($classname, $tablename)
    {
        $this->assertSame($tablename, $classname::getTable());
        $this->assertSame($tablename, CommonDBTM::getTable($classname));
    }

    /**
     * Test CommonDBTM::getTableField() method.
     *
     * @return void
     */
    public function testGetTableField()
    {
        // Base case
        $this->assertSame('glpi_computers.serial', Computer::getTableField('serial'));
        $this->assertSame('glpi_computers.serial', CommonDBTM::getTableField('serial', Computer::class));

        // Wildcard case
        $this->assertSame('glpi_configs.*', \Config::getTableField('*'));
        $this->assertSame('glpi_configs.*', CommonDBTM::getTableField('*', \Config::class));
    }

    /**
     * Test CommonDBTM::getTableField() method.
     *
     * @return void
     */
    public function testGetTableFieldEmpty()
    {
        // Exception if field argument is empty
        $this->expectExceptionMessage('Argument $field cannot be empty.');
        Computer::getTableField('');
    }

    /**
     * Test CommonDBTM::getTableField() method.
     *
     * @return void
     */
    public function testGetTableFieldNoTable()
    {
        // Exception if class has no table
        $this->expectExceptionMessage('Invalid table name.');
        \Item_Devices::getTableField('id');
    }

    public function testupdateOrInsert()
    {
        global $DB;

        //insert case
        $res = (int) $DB->updateOrInsert(
            Computer::getTable(),
            [
                'name'   => 'serial-to-change',
                'serial' => 'serial-one',
            ],
            [
                'name'   => 'serial-to-change',
            ]
        );
        $this->assertGreaterThan(0, $res);

        $check = $DB->request([
            'FROM'   => Computer::getTable(),
            'WHERE'  => ['name' => 'serial-to-change'],
        ])->current();
        $this->assertSame('serial-one', $check['serial']);

        //update case
        $res = $DB->updateOrInsert(
            Computer::getTable(),
            [
                'name'   => 'serial-to-change',
                'serial' => 'serial-changed',
            ],
            [
                'name'   => 'serial-to-change',
            ]
        );
        $this->assertTrue($res);

        $check = $DB->request([
            'FROM'   => Computer::getTable(),
            'WHERE'  => ['name' => 'serial-to-change'],
        ])->current();
        $this->assertSame('serial-changed', $check['serial']);

        $this->assertGreaterThan(
            0,
            (int) $DB->insert(
                Computer::getTable(),
                ['name' => 'serial-to-change']
            )
        );

        //allow multiples
        $res = $DB->updateOrInsert(
            Computer::getTable(),
            [
                'name'   => 'serial-to-change',
                'serial' => 'serial-changed',
            ],
            [
                'name'   => 'serial-to-change',
            ],
            false
        );
        $this->assertTrue($res);

        //multiple update case
        $this->expectExceptionObject(new \RuntimeException('Update would change too many rows!'));
        $DB->updateOrInsert(
            Computer::getTable(),
            [
                'name'   => 'serial-to-change',
                'serial' => 'serial-changed',
            ],
            [
                'name'   => 'serial-to-change',
            ]
        );
    }

    public function testupdateOrInsertMerged()
    {
        global $DB;

        //insert case
        $this->assertTrue(
            $DB->updateOrInsert(
                Computer::getTable(),
                [
                    'serial' => 'serial-one',
                ],
                [
                    'name'   => 'serial-to-change',
                ]
            )
        );

        $check = $DB->request([
            'FROM'   => Computer::getTable(),
            'WHERE'  => ['name' => 'serial-to-change'],
        ])->current();
        $this->assertSame('serial-one', $check['serial']);

        //update case
        $res = $DB->updateOrInsert(
            Computer::getTable(),
            [
                'serial' => 'serial-changed',
            ],
            [
                'name'   => 'serial-to-change',
            ]
        );
        $this->assertTrue($res);

        $check = $DB->request([
            'FROM'   => Computer::getTable(),
            'WHERE'  => ['name' => 'serial-to-change'],
        ])->current();
        $this->assertSame('serial-changed', $check['serial']);

        $this->assertGreaterThan(
            0,
            (int) $DB->insert(
                Computer::getTable(),
                ['name' => 'serial-to-change']
            )
        );

        //allow multiples
        $res = $DB->updateOrInsert(
            Computer::getTable(),
            [
                'serial' => 'serial-changed',
            ],
            [
                'name'   => 'serial-to-change',
            ],
            false
        );
        $this->assertTrue($res);

        //multiple update case
        $this->expectExceptionObject(new \RuntimeException('Update would change too many rows!'));
        $DB->updateOrInsert(
            Computer::getTable(),
            [
                'serial' => 'serial-changed',
            ],
            [
                'name'   => 'serial-to-change',
            ]
        );
    }

    /**
     * Check right on Recursive object
     *
     * @return void
     */
    public function testRecursiveObjectChecks()
    {
        $this->login();

        $ent0 = getItemByTypeName('Entity', '_test_root_entity', true);
        $ent1 = getItemByTypeName('Entity', '_test_child_1', true);
        $ent2 = getItemByTypeName('Entity', '_test_child_2', true);

        $printer = new \Printer();

        $id[0] = (int) $printer->add([
            'name'         => "Printer 1",
            'entities_id'  => $ent0,
            'is_recursive' => 0,
        ]);
        $this->assertGreaterThan(0, $id[0]);

        $id[1] = (int) $printer->add([
            'name'         => "Printer 2",
            'entities_id'  => $ent0,
            'is_recursive' => 1,
        ]);
        $this->assertGreaterThan(0, $id[1]);

        $id[2] = (int) $printer->add([
            'name'         => "Printer 3",
            'entities_id'  => $ent1,
            'is_recursive' => 1,
        ]);
        $this->assertGreaterThan(0, $id[2]);

        $id[3] = (int) $printer->add([
            'name'         => "Printer 4",
            'entities_id'  => $ent2,
        ]);
        $this->assertGreaterThan(0, $id[3]);

        // Super admin
        $this->login('glpi', 'glpi');
        $this->assertEquals(4, $_SESSION['glpiactiveprofile']['id']);
        $this->assertEquals(4095, $_SESSION['glpiactiveprofile']['printer']);

        // See all
        $this->assertTrue(\Session::changeActiveEntities('all'));

        $this->assertTrue($printer->can($id[0], READ), "Fail can read Printer 1");
        $this->assertTrue($printer->can($id[1], READ), "Fail can read Printer 2");
        $this->assertTrue($printer->can($id[2], READ), "Fail can read Printer 3");
        $this->assertTrue($printer->can($id[3], READ), "Fail can read Printer 4");

        $this->assertTrue($printer->canEdit($id[0]), "Fail can write Printer 1");
        $this->assertTrue($printer->canEdit($id[1]), "Fail can write Printer 2");
        $this->assertTrue($printer->canEdit($id[2]), "Fail can write Printer 3");
        $this->assertTrue($printer->canEdit($id[3]), "Fail can write Printer 4");

        // See only in main entity
        $this->assertTrue(\Session::changeActiveEntities($ent0));

        $this->assertTrue($printer->can($id[0], READ), "Fail can read Printer 1");
        $this->assertTrue($printer->can($id[1], READ), "Fail can read Printer 2");
        $this->assertFalse($printer->can($id[2], READ), "Fail can't read Printer 3");
        $this->assertFalse($printer->can($id[3], READ), "Fail can't read Printer 4");

        $this->assertTrue($printer->canEdit($id[0]), "Fail can write Printer 1");
        $this->assertTrue($printer->canEdit($id[1]), "Fail can write Printer 2");
        $this->assertFalse($printer->canEdit($id[2]), "Fail can't write Printer 3");
        $this->assertFalse($printer->canEdit($id[3]), "Fail can't write Printer 4");

        // See only in child entity 1 + parent if recursive
        $this->assertTrue(\Session::changeActiveEntities($ent1));

        $this->assertFalse($printer->can($id[0], READ), "Fail can't read Printer 1");
        $this->assertTrue($printer->can($id[1], READ), "Fail can read Printer 2");
        $this->assertTrue($printer->can($id[2], READ), "Fail can read Printer 3");
        $this->assertFalse($printer->can($id[3], READ), "Fail can't read Printer 4");

        $this->assertFalse($printer->canEdit($id[0]), "Fail can't write Printer 1");
        $this->assertFalse($printer->canEdit($id[1]), "Fail can't write Printer 2");
        $this->assertTrue($printer->canEdit($id[2]), "Fail can write Printer 3");
        $this->assertFalse($printer->canEdit($id[3]), "Fail can't write Printer 4");

        // See only in child entity 2 + parent if recursive
        $this->assertTrue(\Session::changeActiveEntities($ent2));

        $this->assertFalse($printer->can($id[0], READ), "Fail can't read Printer 1");
        $this->assertTrue($printer->can($id[1], READ), "Fail can read Printer 2");
        $this->assertFalse($printer->can($id[2], READ), "Fail can't read Printer 3");
        $this->assertTrue($printer->can($id[3], READ), "Fail can read Printer 4");

        $this->assertFalse($printer->canEdit($id[0]), "Fail can't write Printer 1");
        $this->assertFalse($printer->canEdit($id[1]), "Fail can't write Printer 2");
        $this->assertFalse($printer->canEdit($id[2]), "Fail can't write Printer 3");
        $this->assertTrue($printer->canEdit($id[3]), "Fail can write Printer 4");
    }

    /**
     * Check right on CommonDBRelation object
     */
    public function testContact_Supplier()
    {

        $ent0 = getItemByTypeName('Entity', '_test_root_entity', true);
        $ent1 = getItemByTypeName('Entity', '_test_child_1', true);
        $ent2 = getItemByTypeName('Entity', '_test_child_2', true);

        // Super admin
        $this->login('glpi', 'glpi');
        $this->assertEquals(4, $_SESSION['glpiactiveprofile']['id']);
        $this->assertEquals(255, $_SESSION['glpiactiveprofile']['contact_enterprise']);

        // See all
        $this->assertTrue(\Session::changeActiveEntities('all'));

        // Create some contacts
        $contact = new \Contact();

        $idc[0] = (int) $contact->add([
            'name'         => "Contact 1",
            'entities_id'  => $ent0,
            'is_recursive' => 0,
        ]);
        $this->assertGreaterThan(0, $idc[0]);

        $idc[1] = (int) $contact->add([
            'name'         => "Contact 2",
            'entities_id'  => $ent0,
            'is_recursive' => 1,
        ]);
        $this->assertGreaterThan(0, $idc[1]);

        $idc[2] = (int) $contact->add([
            'name'         => "Contact 3",
            'entities_id'  => $ent1,
            'is_recursive' => 1,
        ]);
        $this->assertGreaterThan(0, $idc[2]);

        $idc[3] = (int) $contact->add([
            'name'         => "Contact 4",
            'entities_id'  => $ent2,
        ]);
        $this->assertGreaterThan(0, $idc[3]);
        ;

        // Create some suppliers
        $supplier = new \Supplier();

        $ids[0] = (int) $supplier->add([
            'name'         => "Supplier 1",
            'entities_id'  => $ent0,
            'is_recursive' => 0,
        ]);
        $this->assertGreaterThan(0, $ids[0]);

        $ids[1] = (int) $supplier->add([
            'name'         => "Supplier 2",
            'entities_id'  => $ent0,
            'is_recursive' => 1,
        ]);
        $this->assertGreaterThan(0, $ids[1]);

        $ids[2] = (int) $supplier->add([
            'name'         => "Supplier 3",
            'entities_id'  => $ent1,
        ]);
        $this->assertGreaterThan(0, $ids[2]);

        $ids[3] = (int) $supplier->add([
            'name'         => "Supplier 4",
            'entities_id'  => $ent2,
        ]);
        $this->assertGreaterThan(0, $ids[3]);

        // Relation
        $rel = new \Contact_Supplier();
        $input = [
            'contacts_id' =>  $idc[0], // root
            'suppliers_id' => $ids[0],  //root
        ];
        $this->assertTrue($rel->can(-1, CREATE, $input));

        $idr[0] = (int) $rel->add($input);
        $this->assertGreaterThan(0, $idr[0]);
        $this->assertTrue($rel->can($idr[0], READ));
        $this->assertTrue($rel->canEdit($idr[0]));

        $input = [
            'contacts_id' =>  $idc[0], // root
            'suppliers_id' => $ids[1],  // root + rec
        ];
        $this->assertTrue($rel->can(-1, CREATE, $input));
        $idr[1] = (int) $rel->add($input);
        $this->assertGreaterThan(0, $idr[1]);
        $this->assertTrue($rel->can($idr[1], READ));
        $this->assertTrue($rel->canEdit($idr[1]));

        $input = [
            'contacts_id' =>  $idc[0], // root
            'suppliers_id' => $ids[2],  // child 1
        ];
        $this->assertFalse($rel->can(-1, CREATE, $input));

        $input = [
            'contacts_id' =>  $idc[0], // root
            'suppliers_id' => $ids[3],  // child 2
        ];
        $this->assertFalse($rel->can(-1, CREATE, $input));

        $input = [
            'contacts_id' =>  $idc[1], // root + rec
            'suppliers_id' => $ids[0],  // root
        ];
        $this->assertTrue($rel->can(-1, CREATE, $input));
        $idr[2] = (int) $rel->add($input);
        $this->assertGreaterThan(0, $idr[2]);
        $this->assertTrue($rel->can($idr[2], READ));
        $this->assertTrue($rel->canEdit($idr[2]));

        $input = [
            'contacts_id' =>  $idc[1], // root + rec
            'suppliers_id' => $ids[1],  // root + rec
        ];
        $this->assertTrue($rel->can(-1, CREATE, $input));
        $idr[3] = (int) $rel->add($input);
        $this->assertGreaterThan(0, $idr[3]);
        $this->assertTrue($rel->can($idr[3], READ));
        $this->assertTrue($rel->canEdit($idr[3]));

        $input = [
            'contacts_id' =>  $idc[1], // root + rec
            'suppliers_id' => $ids[2],  // child 1
        ];
        $this->assertTrue($rel->can(-1, CREATE, $input));
        $idr[4] = (int) $rel->add($input);
        $this->assertGreaterThan(0, $idr[4]);
        $this->assertTrue($rel->can($idr[4], READ));
        $this->assertTrue($rel->canEdit($idr[4]));

        $input = [
            'contacts_id' =>  $idc[1], // root + rec
            'suppliers_id' => $ids[3],  // child 2
        ];
        $this->assertTrue($rel->can(-1, CREATE, $input));
        $idr[5] = (int) $rel->add($input);
        $this->assertGreaterThan(0, $idr[5]);
        $this->assertTrue($rel->can($idr[5], READ));
        $this->assertTrue($rel->canEdit($idr[5]));

        $input = [
            'contacts_id' =>  $idc[2], // Child 1
            'suppliers_id' => $ids[0],  // root
        ];
        $this->assertFalse($rel->can(-1, CREATE, $input));

        $input = [
            'contacts_id' =>  $idc[2], // Child 1
            'suppliers_id' => $ids[1],  // root + rec
        ];
        $this->assertTrue($rel->can(-1, CREATE, $input));
        $idr[6] = (int) $rel->add($input);
        $this->assertGreaterThan(0, $idr[6]);
        $this->assertTrue($rel->can($idr[6], READ));
        $this->assertTrue($rel->canEdit($idr[6]));

        $input = [
            'contacts_id' =>  $idc[2], // Child 1
            'suppliers_id' => $ids[2],  // Child 1
        ];
        $this->assertTrue($rel->can(-1, CREATE, $input));
        $idr[7] = (int) $rel->add($input);
        $this->assertGreaterThan(0, $idr[7]);
        $this->assertTrue($rel->can($idr[7], READ));
        $this->assertTrue($rel->canEdit($idr[7]));

        $input = [
            'contacts_id' =>  $idc[2], // Child 1
            'suppliers_id' => $ids[3],  // Child 2
        ];
        $this->assertFalse($rel->can(-1, CREATE, $input));

        // See only in child entity 2 + parent if recursive
        $this->assertTrue(\Session::changeActiveEntities($ent2));

        $this->assertFalse($rel->can($idr[0], READ));  // root / root
        //$this->assertFalse($rel->canEdit($idr[0]));
        $this->assertFalse($rel->can($idr[1], READ));  // root / root rec
        //$this->assertFalse($rel->canEdit($idr[1]));
        $this->assertFalse($rel->can($idr[2], READ));  // root rec / root
        //$this->assertFalse($rel->canEdit($idr[2]));
        $this->assertTrue($rel->can($idr[3], READ));   // root rec / root rec
        //$this->assertFalse($rel->canEdit($idr[3]));
        $this->assertFalse($rel->can($idr[4], READ));  // root rec / child 1
        //$this->assertFalse($rel->canEdit($idr[4]));
        $this->assertTrue($rel->can($idr[5], READ));   // root rec / child 2
        $this->assertTrue($rel->canEdit($idr[5]));
        $this->assertFalse($rel->can($idr[6], READ));  // child 1 / root rec
        //$this->assertFalse($rel->canEdit($idr[6]));
        $this->assertFalse($rel->can($idr[7], READ));  // child 1 / child 1
        //$this->assertFalse($rel->canEdit($idr[7]));

        $input = [
            'contacts_id' =>  $idc[0], // root
            'suppliers_id' => $ids[0],  // root
        ];
        $this->assertFalse($rel->can(-1, CREATE, $input));

        $input = [
            'contacts_id'  =>  $idc[0],// root
            'suppliers_id' => $ids[1],  // root + rec
        ];
        $this->assertFalse($rel->can(-1, CREATE, $input));

        $input = [
            'contacts_id'  =>  $idc[1],// root + rec
            'suppliers_id' => $ids[0],  // root
        ];
        $this->assertFalse($rel->can(-1, CREATE, $input));

        $input = [
            'contacts_id' =>  $idc[3], // Child 2
            'suppliers_id' => $ids[0],  // root
        ];
        $this->assertFalse($rel->can(-1, CREATE, $input));

        $input = [
            'contacts_id'  =>  $idc[3],// Child 2
            'suppliers_id' => $ids[1],  // root + rec
        ];
        $this->assertTrue($rel->can(-1, CREATE, $input));
        $idr[7] = (int) $rel->add($input);
        $this->assertGreaterThan(0, $idr[7]);
        $this->assertTrue($rel->can($idr[7], READ));
        $this->assertTrue($rel->canEdit($idr[7]));

        $input = [
            'contacts_id' =>  $idc[3], // Child 2
            'suppliers_id' => $ids[2],  // Child 1
        ];
        $this->assertFalse($rel->can(-1, CREATE, $input));

        $input = [
            'contacts_id' =>  $idc[3], // Child 2
            'suppliers_id' => $ids[3],  // Child 2
        ];
        $this->assertTrue($rel->can(-1, CREATE, $input));
        $idr[8] = (int) $rel->add($input);
        $this->assertGreaterThan(0, $idr[8]);
        $this->assertTrue($rel->can($idr[8], READ));
        $this->assertTrue($rel->canEdit($idr[8]));
    }

    /**
     * Entity right check
     */
    public function testEntity()
    {
        $this->login();

        $ent0 = getItemByTypeName('Entity', '_test_root_entity', true);
        $ent1 = getItemByTypeName('Entity', '_test_child_1', true);
        $ent2 = getItemByTypeName('Entity', '_test_child_2', true);

        $entity = new Entity();
        $ent3 = (int) $entity->add([
            'name'         => '_test_child_2_subchild_1',
            'entities_id'  => $ent2,
        ]);
        $this->assertGreaterThan(0, $ent3);

        $ent4 = (int) $entity->add([
            'name'         => '_test_child_2_subchild_2',
            'entities_id'  => $ent2,
        ]);
        $this->assertGreaterThan(0, $ent4);

        $this->assertTrue(\Session::changeActiveEntities('all'));

        $this->assertTrue($entity->can(0, READ), "Fail: can't read root entity");
        $this->assertTrue($entity->can($ent0, READ), "Fail: can't read entity 0");
        $this->assertTrue($entity->can($ent1, READ), "Fail: can't read entity 1");
        $this->assertTrue($entity->can($ent2, READ), "Fail: can't read entity 2");
        $this->assertTrue($entity->can($ent3, READ), "Fail: can't read entity 2.1");
        $this->assertTrue($entity->can($ent4, READ), "Fail: can't read entity 2.2");
        $this->assertFalse($entity->can(99999, READ), "Fail: can read not existing entity");

        $this->assertTrue($entity->canEdit(0), "Fail: can't write root entity");
        $this->assertTrue($entity->canEdit($ent0), "Fail: can't write entity 0");
        $this->assertTrue($entity->canEdit($ent1), "Fail: can't write entity 1");
        $this->assertTrue($entity->canEdit($ent2), "Fail: can't write entity 2");
        $this->assertTrue($entity->canEdit($ent3), "Fail: can't write entity 2.1");
        $this->assertTrue($entity->canEdit($ent4), "Fail: can't write entity 2.2");
        $this->assertFalse($entity->canEdit(99999), "Fail: can write not existing entity");

        $input = ['entities_id' => $ent1];
        $this->assertTrue($entity->can(-1, CREATE, $input), "Fail: can create entity in root");
        $input = ['entities_id' => $ent2];
        $this->assertTrue($entity->can(-1, CREATE, $input), "Fail: can't create entity in 2");
        $input = ['entities_id' => $ent3];
        $this->assertTrue($entity->can(-1, CREATE, $input), "Fail: can't create entity in 2.1");
        $input = ['entities_id' => 99999];
        $this->assertFalse($entity->can(-1, CREATE, $input), "Fail: can create entity in not existing entity");
        $input = ['entities_id' => -1];
        $this->assertFalse($entity->can(-1, CREATE, $input), "Fail: can create entity in not existing entity");

        $this->assertTrue(\Session::changeActiveEntities($ent2, false));
        $input = ['entities_id' => $ent1];
        $this->assertFalse($entity->can(-1, CREATE, $input), "Fail: can create entity in root");
        $input = ['entities_id' => $ent2];
        // this forbidden creation when not in tree structure
        $this->assertFalse($entity->can(-1, CREATE, $input), "Fail: can't create entity in 2");
        $input = ['entities_id' => $ent3];
        $this->assertFalse($entity->can(-1, CREATE, $input), "Fail: can create entity in 2.1");
    }

    public function testAdd()
    {
        $computer = new Computer();
        $ent0 = getItemByTypeName('Entity', '_test_root_entity', true);
        $bkp_current = $_SESSION['glpi_currenttime'];
        $_SESSION['glpi_currenttime'] = '2000-01-01 00:00:00';

        //test with date set
        $computerID = $computer->add([
            'name'            => 'Computer01 \'',
            'date_creation'   => '2018-01-01 11:22:33',
            'date_mod'        => '2018-01-01 22:33:44',
            'entities_id'     => $ent0,
        ]);
        $this->assertSame("Computer01 '", $computer->fields['name']);

        $this->assertGreaterThan(0, $computerID);
        $this->assertTrue(
            $computer->getFromDB($computerID)
        );
        // Verify you can override creation and modifcation dates from add
        $this->assertEquals('2018-01-01 11:22:33', $computer->fields['date_creation']);
        $this->assertEquals('2018-01-01 22:33:44', $computer->fields['date_mod']);
        $this->assertSame("Computer01 '", $computer->fields['name']);

        //test with default date
        $computerID = $computer->add([
            'name'            => 'Computer01 \'',
            'entities_id'     => $ent0,
        ]);
        $this->assertSame("Computer01 '", $computer->fields['name']);

        $this->assertGreaterThan(0, $computerID);
        $this->assertTrue(
            $computer->getFromDB($computerID)
        );
        // Verify default date has been used
        $this->assertEquals('2000-01-01 00:00:00', $computer->fields['date_creation']);
        $this->assertEquals('2000-01-01 00:00:00', $computer->fields['date_mod']);
        $this->assertSame("Computer01 '", $computer->fields['name']);

        $_SESSION['glpi_currenttime'] = $bkp_current;
    }

    public function testUpdate()
    {
        $computer = new Computer();
        $ent0 = getItemByTypeName('Entity', '_test_root_entity', true);
        $_SESSION['glpi_currenttime'] = '2000-01-01 00:00:00';

        //test with date set
        $computerID = $computer->add([
            'name'            => 'Computer01',
            'date_creation'   => '2018-01-01 11:22:33',
            'date_mod'        => '2018-01-01 22:33:44',
            'entities_id'     => $ent0,
        ]);
        $this->assertSame("Computer01", $computer->fields['name']);

        $this->assertGreaterThan(0, $computerID);
        $this->assertTrue(
            $computer->getFromDB($computerID)
        );
        $this->assertSame("Computer01", $computer->fields['name']);

        $this->assertTrue(
            $computer->update(['id' => $computerID, 'name' => 'Computer01 \''])
        );
        $this->assertSame('Computer01 \'', $computer->fields['name']);
        $this->assertTrue($computer->getFromDB($computerID));
        $this->assertSame('Computer01 \'', $computer->fields['name']);

        $this->assertTrue(
            $computer->update(['id' => $computerID, 'name' => null])
        );
        $this->assertNull($computer->fields['name']);
        $this->assertTrue($computer->getFromDB($computerID));
        $this->assertNull($computer->fields['name']);

        $this->assertTrue(
            $computer->update(['id' => $computerID, 'name' => 'renamed'])
        );
        $this->assertSame('renamed', $computer->fields['name']);
        $this->assertTrue($computer->getFromDB($computerID));
        $this->assertSame('renamed', $computer->fields['name']);
    }

    public function testEmptyUpdateInDB()
    {
        // Simulate a call to `updateInDB()` that pass an invalid list of fields.
        // This is only possible if `pre_updateInDB()` modifies the entries of either `$this->updates` and `$this->fields`
        // and results in having an entry in `$this->updates` that does not corresponds to a valid key of `$this->fields`.
        $computer = getItemByTypeName(Computer::class, '_test_pc01');
        $this->assertFalse($computer->updateInDB(['_not_a_real_field']));
        $this->hasPhpLogRecordThatContains(
            'The `_not_a_real_field` field cannot be updated as its value is not defined.',
            LogLevel::WARNING
        );
    }
    public function testTimezones()
    {
        global $DB;

        //check if timezones are available
        $this->assertTrue($DB->use_timezones);
        $this->assertGreaterThan(0, count($DB->getTimezones()));

        //login with default TZ
        $this->realLogin();
        //add a Computer with creation and update dates
        $comp = new Computer();
        $cid = $comp->add([
            'name'            => 'Computer with timezone',
            'date_creation'   => '2019-03-04 10:00:00',
            'date_mod'        => '2019-03-04 10:00:00',
            'entities_id'     => 0,
        ]);
        $this->assertGreaterThan(0, $cid);

        $this->assertTrue($comp->getFromDB($cid));
        $this->assertSame('2019-03-04 10:00:00', $comp->fields['date_creation']);

        $user = getItemByTypeName('User', 'glpi');
        $this->assertTrue($user->update(['id' => $user->fields['id'], 'timezone' => 'Europe/Paris']));

        //check tz is set
        $this->assertTrue($user->getFromDB($user->fields['id']));
        $this->assertSame('Europe/Paris', $user->fields['timezone']);

        $this->realLogin('glpi', 'glpi');
        $this->assertTrue($comp->getFromDB($cid));
        $this->assertMatchesRegularExpression('/2019-03-04 1[12]:00:00/', $comp->fields['date_creation']);
    }

    public function testCircularRelation()
    {
        $project = new \Project();
        $project_id_1 = $project->add([
            'name' => 'Project 1',
            'auto_percent_done' => 1,
        ]);
        $this->assertGreaterThan(0, (int) $project_id_1);
        $project_id_2 = $project->add([
            'name' => 'Project 2',
            'auto_percent_done' => 1,
            'projects_id' => $project_id_1,
        ]);
        $this->assertGreaterThan(0, (int) $project_id_2);
        $project_id_3 = $project->add([
            'name' => 'Project 3',
            'projects_id' => $project_id_2,
        ]);
        $this->assertGreaterThan(0, (int) $project_id_3);
        $project_id_4 = $project->add([
            'name' => 'Project 4',
        ]);
        $this->assertGreaterThan(0, (int) $project_id_4);

        // This should evaluate as a circular relation
        $this->assertTrue(\Project::checkCircularRelation($project_id_1, $project_id_3));
        // This should not evaluate as a circular relation
        $this->assertFalse(\Project::checkCircularRelation($project_id_4, $project_id_3));
    }

    public static function relationConfigProvider()
    {
        return [
            [
                'relation_itemtype' => \Infocom::class,
                'config_name'       => 'infocom_types',
            ],
            [
                'relation_itemtype' => \ReservationItem::class,
                'config_name'       => 'reservation_types',
            ],
            [
                'relation_itemtype' => \Contract_Item::class,
                'config_name'       => 'contract_types',
                'linked_itemtype'   => \Contract::class,
            ],
            [
                'relation_itemtype' => Document_Item::class,
                'config_name'       => 'document_types',
                'linked_itemtype'   => Document::class,
            ],
            [
                'relation_itemtype' => \KnowbaseItem_Item::class,
                'config_name'       => 'kb_types',
                'linked_itemtype'   => \KnowbaseItem::class,
            ],
        ];
    }

    #[DataProvider('relationConfigProvider')]
    public function testCleanRelationTableBasedOnConfiguredTypes(
        $relation_itemtype,
        $config_name,
        $linked_itemtype = null
    ) {
        global $CFG_GLPI;

        $entity_id = getItemByTypeName('Entity', '_test_root_entity', true);

        $this->login(); // must be logged as Document_Item uses Session::getLoginUserID()

        $computer = new Computer();
        $relation_item = new $relation_itemtype();

        $linked_item_input = [];
        if ($linked_itemtype !== null) {
            $linked_item = new $linked_itemtype();
            $linked_item_id = $linked_item->add(
                [
                    'name'        => 'Linked item',
                    'entities_id' => $entity_id,
                ]
            );
            $this->assertGreaterThan(0, $linked_item_id);
            $linked_item_input = [$linked_item->getForeignKeyField() => $linked_item_id];
        }

        // Create computer for which cleaning will be done.
        $computer_1_id = $computer->add(
            [
                'name'        => 'Computer 1',
                'entities_id' => $entity_id,
            ]
        );
        $this->assertGreaterThan(0, $computer_1_id);
        $relation_item_1_id = $relation_item->add(
            [
                'itemtype' => $computer::class,
                'items_id' => $computer_1_id,
            ] + $linked_item_input
        );
        $this->assertGreaterThan(0, $relation_item_1_id);
        $this->assertTrue($relation_item->getFromDB($relation_item_1_id));

        // Create witness computer.
        $computer_2_id = $computer->add(
            [
                'name'        => 'Computer 2',
                'entities_id' => $entity_id,
            ]
        );
        $this->assertGreaterThan(0, $computer_2_id);
        $relation_item_2_id = $relation_item->add(
            [
                'itemtype' => $computer::class,
                'items_id' => $computer_2_id,
            ] + $linked_item_input
        );
        $this->assertGreaterThan(0, $relation_item_2_id);
        $this->assertTrue($relation_item->getFromDB($relation_item_2_id));

        $cfg_backup = $CFG_GLPI;
        $CFG_GLPI[$config_name] = [$computer::class];
        $computer->delete(['id' => $computer_1_id], true);
        $CFG_GLPI = $cfg_backup;

        // Relation with deleted item has been cleaned
        $this->assertFalse($relation_item->getFromDB($relation_item_1_id));
        // Relation with witness object is still present
        $this->assertTrue($relation_item->getFromDB($relation_item_2_id));
    }

    public function testCleanItemDeviceDBOnItemDelete()
    {
        $this->login();

        $entity_id     = getItemByTypeName(Entity::class, '_test_root_entity', true);
        $computer_1    = getItemByTypeName(Computer::class, '_test_pc01');
        $computer_id_1 = $computer_1->getID();
        $computer_2    = getItemByTypeName(Computer::class, '_test_pc02');
        $computer_id_2 = $computer_2->getID();
        $phone         = getItemByTypeName(\Phone::class, '_test_phone_1');
        $phone_id      = $phone->getID();

        $device_battery_1 = $this->createItem(
            \DeviceBattery::class,
            [
                'designation'         => 'Battery 1',
                'entities_id'         => $entity_id,
            ]
        );
        $device_battery_1_id = $device_battery_1->getID();
        $device_battery_2 = $this->createItem(
            \DeviceBattery::class,
            [
                'designation'         => 'Battery 2',
                'entities_id'         => $entity_id,
            ]
        );
        $device_battery_2_id = $device_battery_2->getID();

        $items = [
            [
                'itemtype' => Computer::class,
                'items_id' => $computer_id_1,
            ],
            [
                'itemtype' => Computer::class,
                'items_id' => $computer_id_2,
            ],
            [
                'itemtype' => \Phone::class,
                'items_id' => $phone_id,
            ],
        ];
        foreach ($items as $item) {
            foreach ([$device_battery_1_id, $device_battery_2_id] as $device_battery_id) {
                $this->createItem(
                    \Item_DeviceBattery::class,
                    $item + [
                        'devicebatteries_id' => $device_battery_id,
                        'entities_id'        => $entity_id,
                    ]
                );
            }
        }

        // Check that only created relations exists
        $this->assertSame(
            6,
            countElementsInTable(\Item_DeviceBattery::getTable())
        );
        $this->assertSame(
            2,
            countElementsInTable(\Item_DeviceBattery::getTable(), ['itemtype' => Computer::class, 'items_id' => $computer_id_1])
        );
        $this->assertEquals(
            2,
            countElementsInTable(\Item_DeviceBattery::getTable(), ['itemtype' => Computer::class, 'items_id' => $computer_id_2])
        );
        $this->assertEquals(
            2,
            countElementsInTable(\Item_DeviceBattery::getTable(), ['itemtype' => \Phone::class, 'items_id' => $phone_id])
        );

        $computer_1->delete(['id' => $computer_id_1, 'keep_devices' => 1], true);

        // Check that only relations to computer were cleaned
        $this->assertEquals(
            6,
            countElementsInTable(\Item_DeviceBattery::getTable())
        ); // item devices were preserved but detached
        $this->assertEquals(
            0,
            countElementsInTable(\Item_DeviceBattery::getTable(), ['itemtype' => Computer::class, 'items_id' => $computer_id_1])
        );
        $this->assertEquals(
            2,
            countElementsInTable(\Item_DeviceBattery::getTable(), ['itemtype' => '', 'items_id' => 0])
        );
        $this->assertEquals(
            2,
            countElementsInTable(\Item_DeviceBattery::getTable(), ['itemtype' => Computer::class, 'items_id' => $computer_id_2])
        );
        $this->assertEquals(
            2,
            countElementsInTable(\Item_DeviceBattery::getTable(), ['itemtype' => \Phone::class, 'items_id' => $phone_id])
        );

        $computer_2->delete(['id' => $computer_id_2], true);
        // Check that only relations to computer were cleaned
        $this->assertEquals(
            4,
            countElementsInTable(\Item_DeviceBattery::getTable())
        ); // item devices were deleted
        $this->assertEquals(
            0,
            countElementsInTable(\Item_DeviceBattery::getTable(), ['itemtype' => Computer::class, 'items_id' => $computer_id_1])
        );
        $this->assertEquals(
            2,
            countElementsInTable(\Item_DeviceBattery::getTable(), ['itemtype' => '', 'items_id' => 0])
        );
        $this->assertEquals(
            0,
            countElementsInTable(\Item_DeviceBattery::getTable(), ['itemtype' => Computer::class, 'items_id' => $computer_id_2])
        );
        $this->assertEquals(
            2,
            countElementsInTable(\Item_DeviceBattery::getTable(), ['itemtype' => \Phone::class, 'items_id' => $phone_id])
        );
    }


    public static function checkTemplateEntityProvider()
    {
        $sv1 = getItemByTypeName('SoftwareVersion', '_test_softver_1');

        $sv2 = getItemByTypeName('SoftwareVersion', '_test_softver_1');
        $sv2->fields['entities_id'] = 99999;

        $sv3 = getItemByTypeName('SoftwareVersion', '_test_softver_1');
        $sv3->fields['entities_id'] = 99999;

        return [
            [
                // Case 1: no entites field -> no change
                'data'            => ['test' => "test"],
                'parent_id'       => 999,
                'parent_itemtype' => SoftwareVersion::class,
                'active_entities' => [],
                'expected'        => ['test' => "test"],
            ],
            [
                // Case 2: entity is allowed -> no change
                'data'            => $sv1->fields,
                'parent_id'       => $sv1->fields['softwares_id'],
                'parent_itemtype' => SoftwareVersion::class,
                'active_entities' => [$sv1->fields['entities_id']],
                'expected'        => $sv1->fields,
            ],
            [
                // Case 3: entity is not allowed -> change to parent entity
                'data'            => $sv2->fields, // SV with modified entity
                'parent_id'       => $sv2->fields['softwares_id'],
                'parent_itemtype' => SoftwareVersion::class,
                'active_entities' => [],
                'expected'        => $sv1->fields, // SV with correct entity
            ],
            [
                // Case 4: can't load parent -> no change
                'data'            => $sv3->fields,
                'parent_id'       => 99999,
                'parent_itemtype' => SoftwareVersion::class,
                'active_entities' => [],
                'expected'        => $sv3->fields,
            ],
        ];
    }

    #[DataProvider('checkTemplateEntityProvider')]
    public function testCheckTemplateEntity(
        array $data,
        $parent_id,
        $parent_itemtype,
        array $active_entities,
        array $expected
    ) {
        $_SESSION['glpiactiveentities'] = $active_entities;

        $res = CommonDBTM::checkTemplateEntity($data, $parent_id, $parent_itemtype);
        $this->assertEquals($expected, $res);

        // Reset session
        unset($_SESSION['glpiactiveentities']);
    }

    public function testGetById()
    {
        $itemtype = Computer::class;

        // test null ID
        $output = $itemtype::getById(null);
        $this->assertFalse($output);

        // test existing item
        $instance = new $itemtype();
        $instance->getFromDBByRequest([
            'WHERE' => ['name' => '_test_pc01'],
        ]);
        $this->assertFalse($instance->isNewItem());
        $output = $itemtype::getById($instance->getID());
        $this->assertInstanceOf($itemtype, $output);

        // test non-existing item
        $instance = new $itemtype();
        $instance->add([
            'name' => 'to be deleted',
            'entities_id' => 0,
        ]);
        $this->assertFalse($instance->isNewItem());
        $nonExistingId = $instance->getID();
        $instance->delete([
            'id' => $nonExistingId,
        ], 1);
        $this->assertFalse($instance->getFromDB($nonExistingId));

        $output = $itemtype::getById($nonExistingId);
        $this->assertFalse($output);
    }

    public function testCheckUnicity()
    {
        $this->login();

        $field_unicity = new FieldUnicity();
        $this->assertGreaterThan(
            0,
            $field_unicity->add([
                'name' => 'uuid uniqueness',
                'itemtype' => 'Computer',
                '_fields' => ['uuid'],
                'is_active' => 1,
                'action_refuse' => 1,
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ])
        );

        $computer = new Computer();
        $this->assertGreaterThan(
            0,
            $computers_id1 = $computer->add([
                'name' => __FUNCTION__ . '01',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                'uuid' => '76873749-0813-482f-ac20-eb7102ed3367',
            ])
        );

        $this->assertGreaterThan(
            0,
            $computers_id2 = $computer->add([
                'name' => __FUNCTION__ . '02',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                'uuid' => '81fb7b20-a404-4d1e-aafa-4255b7614eae',
            ])
        );

        $this->assertFalse($computer->update([
            'id' => $computers_id2,
            'uuid' => '76873749-0813-482f-ac20-eb7102ed3367',
        ]));

        $err_msg = 'Impossible record for UUID = 76873749-0813-482f-ac20-eb7102ed3367<br>Other item exist<br>[<a href="/front/computer.form.php?id=' . $computers_id1 . '" data-bs-toggle="tooltip" data-bs-placement="bottom" title="testCheckUnicity01">testCheckUnicity01</a> - ID: ' . $computers_id1 . ' - Serial number:  - Entity: Root entity &gt; _test_root_entity]';
        $this->hasSessionMessages(ERROR, [$err_msg]);

        $this->assertFalse($computer->add([
            'name' => __FUNCTION__ . '03',
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            'uuid' => '76873749-0813-482f-ac20-eb7102ed3367',
        ]));

        $this->hasSessionMessages(ERROR, [$err_msg]);
    }

    public function testCheckUnicityFillsValidationErrors()
    {
        $this->login();

        $field_unicity = new FieldUnicity();
        $this->assertGreaterThan(
            0,
            $field_unicity->add([
                'name' => 'uuid uniqueness',
                'itemtype' => 'Computer',
                '_fields' => ['uuid'],
                'is_active' => 1,
                'action_refuse' => 1,
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ])
        );

        $computer = new Computer();
        $existing_id = $computer->add([
            'name' => __FUNCTION__ . '01',
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            'uuid' => '76873749-0813-482f-ac20-eb7102ed3367',
        ]);
        $this->assertGreaterThan(0, $existing_id);
        $this->assertSame([], $computer->getValidationErrors());

        // A business refusal still returns false, but tells which field is at fault
        $this->assertFalse(
            $computer->add([
                'name' => __FUNCTION__ . '02',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                'uuid' => '76873749-0813-482f-ac20-eb7102ed3367',
            ])
        );
        $this->assertSame(['uuid' => 'This value is already used'], $computer->getValidationErrors());
        $this->hasSessionMessages(ERROR, [
            'Impossible record for UUID = 76873749-0813-482f-ac20-eb7102ed3367<br>Other item exist<br>[<a href="/front/computer.form.php?id=' . $existing_id . '" data-bs-toggle="tooltip" data-bs-placement="bottom" title="' . __FUNCTION__ . '01">' . __FUNCTION__ . '01</a> - ID: ' . $existing_id . ' - Serial number:  - Entity: Root entity &gt; _test_root_entity]',
        ]);
    }

    public function testValidationErrorsAreResetBetweenOperations()
    {
        $this->login();

        $field_unicity = new FieldUnicity();
        $this->assertGreaterThan(
            0,
            $field_unicity->add([
                'name' => 'name uniqueness',
                'itemtype' => 'Computer',
                '_fields' => ['name'],
                'is_active' => 1,
                'action_refuse' => 1,
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ])
        );

        $computer = new Computer();
        $existing_id = $computer->add([
            'name' => __FUNCTION__ . '01',
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);
        $this->assertGreaterThan(0, $existing_id);

        $this->assertFalse(
            $computer->add([
                'name' => __FUNCTION__ . '01',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ])
        );
        $this->assertSame(['name' => 'This value is already used'], $computer->getValidationErrors());
        $this->hasSessionMessages(ERROR, [
            'Impossible record for Name = ' . __FUNCTION__ . '01<br>Other item exist<br>[<a href="/front/computer.form.php?id=' . $existing_id . '" data-bs-toggle="tooltip" data-bs-placement="bottom" title="' . __FUNCTION__ . '01">' . __FUNCTION__ . '01</a> - ID: ' . $existing_id . ' - Serial number:  - Entity: Root entity &gt; _test_root_entity]',
        ]);

        // A successful operation must clear the previously recorded errors
        $this->assertGreaterThan(
            0,
            $computer->add([
                'name' => __FUNCTION__ . '02',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ])
        );
        $this->assertSame([], $computer->getValidationErrors());
    }

    public static function replicaCrudProvider(): iterable
    {
        yield 'add' => [
            'callback' => static fn(Computer $computer, int $computers_id) => $computer->add([
                'name' => 'replica',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ]),
            'exception' => AddException::class,
            'message' => 'Cannot add a Computer: the database is a read-only replica.',
        ];
        yield 'update' => [
            'callback' => static fn(Computer $computer, int $computers_id) => $computer->update([
                'id' => $computers_id,
                'name' => 'replica',
            ]),
            'exception' => UpdateException::class,
            'message' => 'Cannot update the Computer #%d: the database is a read-only replica.',
        ];
        yield 'delete' => [
            'callback' => static fn(Computer $computer, int $computers_id) => $computer->delete(['id' => $computers_id]),
            'exception' => DeleteException::class,
            'message' => 'Cannot delete the Computer #%d: the database is a read-only replica.',
        ];
        yield 'purge' => [
            'callback' => static fn(Computer $computer, int $computers_id) => $computer->delete(['id' => $computers_id], true),
            'exception' => PurgeException::class,
            'message' => 'Cannot purge the Computer #%d: the database is a read-only replica.',
        ];
        yield 'restore' => [
            'callback' => static fn(Computer $computer, int $computers_id) => $computer->restore(['id' => $computers_id]),
            'exception' => RestoreException::class,
            'message' => 'Cannot restore the Computer #%d: the database is a read-only replica.',
        ];
    }

    #[DataProvider('replicaCrudProvider')]
    public function testCrudOnReplicaThrows(callable $callback, string $exception, string $message): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $this->login();

        $computer = new Computer();
        $computers_id = $computer->add([
            'name' => __FUNCTION__,
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);
        $this->assertGreaterThan(0, $computers_id);

        $DB->replica = true;
        try {
            $e = $this->getThrownException($exception, fn() => $callback($computer, $computers_id));
        } finally {
            $DB->replica = false;
        }
        $this->assertSame(\sprintf($message, $computers_id), $e->getMessage());
        $this->assertSame('The database is in read-only mode, the changes cannot be saved.', $e->getUserMessage());
    }

    public static function databaseErrorCrudProvider(): iterable
    {
        yield 'add' => [
            'callback' => static fn(Computer $computer, int $computers_id) => $computer->add([
                'name' => 'database error',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ]),
            'exception' => AddException::class,
            'message' => 'Cannot write the new %s into the database.',
        ];
        yield 'update' => [
            'callback' => static fn(Computer $computer, int $computers_id) => $computer->update([
                'id' => $computers_id,
                'name' => 'database error',
            ]),
            'exception' => UpdateException::class,
            'message' => 'Cannot write the changes of the %s #%d into the database.',
        ];
        yield 'delete' => [
            'callback' => static fn(Computer $computer, int $computers_id) => $computer->delete(['id' => $computers_id]),
            'exception' => DeleteException::class,
            'message' => 'Cannot delete the %s #%d from the database.',
        ];
        yield 'purge' => [
            'callback' => static fn(Computer $computer, int $computers_id) => $computer->delete(['id' => $computers_id], true),
            'exception' => PurgeException::class,
            'message' => 'Cannot purge the %s #%d from the database.',
        ];
        yield 'restore' => [
            'callback' => static fn(Computer $computer, int $computers_id) => $computer->restore(['id' => $computers_id]),
            'exception' => RestoreException::class,
            'message' => 'Cannot restore the %s #%d in the database.',
        ];
    }

    #[DataProvider('databaseErrorCrudProvider')]
    public function testDatabaseErrorIsWrappedInCrudException(callable $callback, string $exception, string $message): void
    {
        $this->login();

        $computers_id = $this->createItem(Computer::class, [
            'name' => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
            'is_deleted' => 1,
        ])->getID();

        // Every database write fails, as it would on a broken query
        $computer = new class extends Computer {
            public static function getTable($classname = null)
            {
                return Computer::getTable();
            }

            public function addToDB()
            {
                throw new QueryException('Simulated query failure');
            }

            public function updateInDB($updates, $oldvalues = [])
            {
                throw new QueryException('Simulated query failure');
            }

            public function deleteFromDB($force = false)
            {
                throw new QueryException('Simulated query failure');
            }

            public function restoreInDB()
            {
                throw new QueryException('Simulated query failure');
            }
        };

        $e = $this->getThrownException($exception, fn() => $callback($computer, $computers_id));
        $this->assertSame(\sprintf($message, $computer::class, $computers_id), $e->getMessage());
        $this->assertSame('An error occurred while processing your request.', $e->getUserMessage());
        $this->assertInstanceOf(QueryException::class, $e->getPrevious());
        $this->assertSame('Simulated query failure', $e->getPrevious()->getMessage());
    }

    public function testAddOrFailReturnsTheNewId(): void
    {
        $this->login();

        $computer = new Computer();
        $id = $computer->addOrFail([
            'name' => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->assertSame($computer->getID(), $id);
        $this->assertTrue($computer->getFromDB($id));
    }

    public function testAddOrFailThrowsOnUnicityRefusal(): void
    {
        $this->login();

        $this->createItem(FieldUnicity::class, [
            'name' => 'name uniqueness',
            'itemtype' => Computer::class,
            '_fields' => ['name'],
            'is_active' => 1,
            'action_refuse' => 1,
            'entities_id' => $this->getTestRootEntity(true),
        ], ['_fields']);
        $existing = $this->createItem(Computer::class, [
            'name' => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $computer = new Computer();
        $name = __FUNCTION__; // `__FUNCTION__` is `{closure}` in the arrow function
        $e = $this->getThrownException(
            ValidationException::class,
            fn() => $computer->addOrFail([
                'name' => $name,
                'entities_id' => $this->getTestRootEntity(true),
            ])
        );
        $this->assertSame(['name' => 'This value is already used'], $e->getFieldErrors());
        $this->assertSame(['name' => 'This value is already used'], $computer->getValidationErrors());

        // The non strict method keeps returning false
        $this->assertFalse($computer->add([
            'name' => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]));
        $this->assertSame(['name' => 'This value is already used'], $computer->getValidationErrors());

        $this->hasSessionMessages(ERROR, [
            'Impossible record for Name = ' . __FUNCTION__ . '<br>Other item exist<br>[<a href="/front/computer.form.php?id=' . $existing->getID() . '" data-bs-toggle="tooltip" data-bs-placement="bottom" title="' . __FUNCTION__ . '">' . __FUNCTION__ . '</a> - ID: ' . $existing->getID() . ' - Serial number:  - Entity: Root entity &gt; _test_root_entity]',
        ]);
    }

    public static function cancellingHookProvider(): iterable
    {
        yield Hooks::PRE_ITEM_ADD => [
            'hook' => Hooks::PRE_ITEM_ADD,
            'callback' => static fn(Computer $computer, int $computers_id) => $computer->addOrFail([
                'name' => 'cancelled',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ]),
        ];
        yield Hooks::PRE_ITEM_UPDATE => [
            'hook' => Hooks::PRE_ITEM_UPDATE,
            'callback' => static fn(Computer $computer, int $computers_id) => $computer->updateOrFail([
                'id' => $computers_id,
                'name' => 'cancelled',
            ]),
        ];
        yield Hooks::PRE_ITEM_DELETE => [
            'hook' => Hooks::PRE_ITEM_DELETE,
            'callback' => static fn(Computer $computer, int $computers_id) => $computer->deleteOrFail(['id' => $computers_id]),
        ];
        yield Hooks::PRE_ITEM_PURGE => [
            'hook' => Hooks::PRE_ITEM_PURGE,
            'callback' => static fn(Computer $computer, int $computers_id) => $computer->deleteOrFail(['id' => $computers_id], true),
        ];
        yield Hooks::PRE_ITEM_RESTORE => [
            'hook' => Hooks::PRE_ITEM_RESTORE,
            'callback' => static fn(Computer $computer, int $computers_id) => $computer->restoreOrFail(['id' => $computers_id]),
        ];
    }

    #[DataProvider('cancellingHookProvider')]
    public function testOrFailThrowsWhenAHookCancelsTheOperation(string $hook, callable $callback): void
    {
        global $PLUGIN_HOOKS;

        $this->login();

        $computers_id = $this->createItem(Computer::class, [
            'name' => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
            'is_deleted' => $hook === Hooks::PRE_ITEM_RESTORE ? 1 : 0,
        ])->getID();

        $PLUGIN_HOOKS[$hook]['tester'][Computer::class] = static function (Computer $item) {
            $item->input = false;
        };
        try {
            $e = $this->getThrownException(ValidationException::class, fn() => $callback(new Computer(), $computers_id));
        } finally {
            unset($PLUGIN_HOOKS[$hook]['tester']);
        }
        $this->assertStringContainsString($hook, $e->getMessage());
    }

    public static function notFoundProvider(): iterable
    {
        yield 'update' => [
            'callback' => static fn(Computer $computer, int $id) => $computer->updateOrFail(['id' => $id, 'name' => 'not found']),
        ];
        yield 'delete' => [
            'callback' => static fn(Computer $computer, int $id) => $computer->deleteOrFail(['id' => $id]),
        ];
        yield 'restore' => [
            'callback' => static fn(Computer $computer, int $id) => $computer->restoreOrFail(['id' => $id]),
        ];
    }

    #[DataProvider('notFoundProvider')]
    public function testOrFailThrowsWhenTheItemCannotBeFound(callable $callback): void
    {
        $this->login();

        $e = $this->getThrownException(ValidationException::class, fn() => $callback(new Computer(), 999999));
        $this->assertSame('The Computer #999999 cannot be found.', $e->getMessage());
        $this->assertSame('Item not found', $e->getUserMessage());
    }

    public function testOrFailDoesNotLeakToTheNextOperation(): void
    {
        $this->login();

        $computer = new Computer();
        $this->getThrownException(
            ValidationException::class,
            fn() => $computer->updateOrFail(['id' => 999999, 'name' => 'not found'])
        );

        // The strict mode only applies to the operation called through `*OrFail()`
        $this->assertFalse($computer->update(['id' => 999999, 'name' => 'not found']));
        $this->assertFalse($computer->delete(['id' => 999999]));
    }

    public function testCrudExceptionMessageIsNotTheUserMessage(): void
    {
        $exception = new AddException('Cannot add item to database');

        // The exception message is meant for the logs, not for the end user
        $this->assertSame('Cannot add item to database', $exception->getMessage());
        $this->assertSame('An error occurred while processing your request.', $exception->getUserMessage());

        $exception = new AddException('Cannot add item to database', 'The computer could not be created.');
        $this->assertSame('Cannot add item to database', $exception->getMessage());
        $this->assertSame('The computer could not be created.', $exception->getUserMessage());
    }

    public function testValidationExceptionCarriesFieldErrors(): void
    {
        $exception = new ValidationException('Refused', '', ['name' => 'This value is already used']);

        $this->assertSame(['name' => 'This value is already used'], $exception->getFieldErrors());
        $this->assertSame('An error occurred while processing your request.', $exception->getUserMessage());
    }

    public function testCheckUnicityIgnoresLockedFields()
    {
        $this->login();

        $entities_id = getItemByTypeName(Entity::class, '_test_root_entity', true);

        $field_unicity = new FieldUnicity();
        $this->assertGreaterThan(
            0,
            $field_unicity->add([
                'name' => 'name uniqueness',
                'itemtype' => Computer::class,
                '_fields' => ['name'],
                'is_active' => 1,
                'action_refuse' => 1,
                'entities_id' => $entities_id,
            ])
        );

        $computer = new Computer();
        $this->assertGreaterThan(
            0,
            $computers_id1 = $computer->add([
                'name' => __FUNCTION__ . '01',
                'entities_id' => $entities_id,
                'is_dynamic' => 1,
            ])
        );

        $this->assertGreaterThan(
            0,
            $computers_id2 = $computer->add([
                'name' => __FUNCTION__ . '02',
                'entities_id' => $entities_id,
                'is_dynamic' => 1,
            ])
        );

        // manual rename (no is_dynamic) locks the name field on computer 2
        $this->assertTrue(
            $computer->update([
                'id' => $computers_id2,
                'name' => __FUNCTION__ . '02-locked',
            ])
        );
        $lockedfield = new Lockedfield();
        $this->assertSame(['name'], $lockedfield->getLockedNames(Computer::class, $computers_id2));

        // a later inventory reporting computer 1's name for computer 2 must not be
        // flagged as a duplicate: the locked name field is discarded, never persisted
        $this->assertTrue(
            $computer->update([
                'id' => $computers_id2,
                'name' => __FUNCTION__ . '01',
                'is_dynamic' => 1,
            ])
        );
        $this->hasNoSessionMessages([ERROR]);

        $this->assertTrue($computer->getFromDB($computers_id2));
        $this->assertSame(__FUNCTION__ . '02-locked', $computer->fields['name']);
    }

    public function testCheckUnicityIgnoresLockedFieldsOnReactivation()
    {
        $this->login();

        $entities_id = getItemByTypeName(Entity::class, '_test_root_entity', true);

        $field_unicity = new FieldUnicity();
        $this->assertGreaterThan(
            0,
            $field_unicity->add([
                'name' => 'name uniqueness',
                'itemtype' => Computer::class,
                '_fields' => ['name'],
                'is_active' => 1,
                'action_refuse' => 1,
                'entities_id' => $entities_id,
            ])
        );

        $computer = new Computer();
        $this->assertGreaterThan(
            0,
            $computers_id1 = $computer->add([
                'name' => __FUNCTION__ . '01',
                'entities_id' => $entities_id,
                'is_dynamic' => 1,
            ])
        );

        $this->assertGreaterThan(
            0,
            $computers_id2 = $computer->add([
                'name' => __FUNCTION__ . '02',
                'entities_id' => $entities_id,
                'is_dynamic' => 1,
            ])
        );

        // manual rename (no is_dynamic) locks the name field on computer 2
        $this->assertTrue(
            $computer->update([
                'id' => $computers_id2,
                'name' => __FUNCTION__ . '02-locked',
            ])
        );
        $lockedfield = new Lockedfield();
        $this->assertSame(['name'], $lockedfield->getLockedNames(Computer::class, $computers_id2));

        // computer 2 goes non-dynamic (e.g. inventory agent removed), the lock stays
        $this->assertTrue(
            $computer->update([
                'id' => $computers_id2,
                'is_dynamic' => 0,
            ])
        );
        $this->assertTrue($computer->getFromDB($computers_id2));
        $this->assertSame(0, (int) $computer->fields['is_dynamic']);

        // reactivation: an inventory update turns is_dynamic back on and reports
        // computer 1's name; the locked name field must still be discarded, not checked
        $this->assertTrue(
            $computer->update([
                'id' => $computers_id2,
                'name' => __FUNCTION__ . '01',
                'is_dynamic' => 1,
            ])
        );
        $this->hasNoSessionMessages([ERROR]);

        $this->assertTrue($computer->getFromDB($computers_id2));
        $this->assertSame(__FUNCTION__ . '02-locked', $computer->fields['name']);
    }

    public function testCheckUnicityChecksIncomingValueOnManualEditMissingIsDynamic()
    {
        $this->login();

        $entities_id = getItemByTypeName(Entity::class, '_test_root_entity', true);

        $field_unicity = new FieldUnicity();
        $this->assertGreaterThan(
            0,
            $field_unicity->add([
                'name' => 'name uniqueness',
                'itemtype' => Computer::class,
                '_fields' => ['name'],
                'is_active' => 1,
                'action_refuse' => 1,
                'entities_id' => $entities_id,
            ])
        );

        $computer = new Computer();
        $this->assertGreaterThan(
            0,
            $computers_id1 = $computer->add([
                'name' => __FUNCTION__ . '01',
                'entities_id' => $entities_id,
                'is_dynamic' => 1,
            ])
        );

        $this->assertGreaterThan(
            0,
            $computers_id2 = $computer->add([
                'name' => __FUNCTION__ . '02',
                'entities_id' => $entities_id,
                'is_dynamic' => 1,
            ])
        );

        // manual rename (no is_dynamic) locks the name field on computer 2
        $this->assertTrue(
            $computer->update([
                'id' => $computers_id2,
                'name' => __FUNCTION__ . '02-locked',
            ])
        );
        $lockedfield = new Lockedfield();
        $this->assertSame(['name'], $lockedfield->getLockedNames(Computer::class, $computers_id2));

        // another manual edit, still no is_dynamic: cleanLockeds() won't strip the
        // locked name field, so the duplicate value actually gets persisted and
        // must be reported
        $this->assertFalse(
            $computer->update([
                'id' => $computers_id2,
                'name' => __FUNCTION__ . '01',
            ])
        );
        $this->hasSessionMessageThatContains(__FUNCTION__ . '01', ERROR);
    }

    public function testSkipCheckUnicityWithTemplate()
    {
        $this->login();

        // create field unicity rule
        // for Computer itemtype and name field
        $field_unicity = new FieldUnicity();
        $this->assertGreaterThan(
            0,
            $field_unicity->add([
                'name' => 'name uniqueness',
                'itemtype' => 'Computer',
                '_fields' => ['name'],
                'is_active' => 1,
                'action_refuse' => 1,
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ])
        );
        //create computer with name should be possible
        $computer = new Computer();
        $this->assertGreaterThan(
            0,
            $computers_id = $computer->add([
                'name' => __FUNCTION__ . '01',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ])
        );

        // check if no error message is set in session
        $this->hasNoSessionMessages([ERROR]);

        //create template with same name should be possible
        $template = new Computer();
        $this->assertGreaterThan(
            0,
            $templates_id = $template->add([
                'name' => __FUNCTION__ . '01',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                'is_template' => 1,
            ])
        );

        // check if no error message is set in session
        $this->hasNoSessionMessages([ERROR]);

        // update template with same name should be possible
        $this->assertTrue(
            $template->update([
                'id' => $templates_id,
                'name' => __FUNCTION__ . '01',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                'comment' => 'a comment',
            ])
        );

        // check if no error message is set in session
        $this->hasNoSessionMessages([ERROR]);

        //create computer with same name should not be possible (because of first computer)
        $this->assertFalse(
            $computer->add([
                'name' => __FUNCTION__ . '01',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ])
        );
        $err_msg = 'Impossible record for Name = ' . __FUNCTION__ . '01<br>Other item exist<br>[<a href="/front/computer.form.php?id=' . $computers_id . '" data-bs-toggle="tooltip" data-bs-placement="bottom" title="' . __FUNCTION__ . '01">' . __FUNCTION__ . '01</a> - ID: ' . $computers_id . ' - Serial number:  - Entity: Root entity &gt; _test_root_entity]';
        $this->hasSessionMessages(ERROR, [$err_msg]);

        // purge all computer to check if uniqueness is checked against template when creating a new computer
        $computer->delete(['id' => $computers_id], true);

        //create computer with same name of template should be possible
        $this->assertGreaterThan(
            0,
            $computers_id = $computer->add([
                'name' => __FUNCTION__ . '01',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ])
        );
    }

    public function testCheckUnicitySystemSQLCriteria()
    {
        $this->login();

        $this->createItem(FieldUnicity::class, [
            'entities_id' => $this->getTestRootEntity(true),
            'itemtype' => 'Glpi\\CustomAsset\\Test01Asset',
            'fields' => 'serial',
            'is_active' => 1,
            'action_refuse' => 1,
        ]);
        // No issues expected as these are different itemtypes
        $original_asset_id = $this->createItem('Glpi\\CustomAsset\\Test01Asset', [
            'name' => 'Test asset 1',
            'entities_id' => $this->getTestRootEntity(true),
            'serial' => '123456',
        ])->getID();
        $this->createItem('Glpi\\CustomAsset\\Test02Asset', [
            'name' => 'Test asset 1',
            'entities_id' => $this->getTestRootEntity(true),
            'serial' => '123456',
        ]);

        // This should trigger the unicity error as it's the same itemtype and same serial
        $asset_class = 'Glpi\\CustomAsset\\Test01Asset';
        $asset = new $asset_class();
        $this->assertFalse($asset->add([
            'name' => 'Test asset 2',
            'entities_id' => $this->getTestRootEntity(true),
            'serial' => '123456',
        ]));

        $err_msg = 'Impossible record for Serial number = 123456<br>Other item exist<br>[<a href="/front/asset/asset.form.php?class=Test01&amp;id=' . $original_asset_id . '" data-bs-toggle="tooltip" data-bs-placement="bottom" title="Test asset 1">Test asset 1</a> - ID: ' . $original_asset_id . ' - Serial number: 123456 - Entity: Root entity &gt; _test_root_entity]';
        $this->hasSessionMessages(ERROR, [$err_msg]);
    }

    public static function userDefaultEntityProvider(): iterable
    {
        $child_entity = getItemByTypeName('Entity', '_test_root_entity', true);

        // "Full structure" default entity (-1) is stored as NULL
        yield 'root entity, recursive rule'        => [0, 0, true];
        yield 'root entity, non-recursive rule'    => [0, 0, false];
        yield 'full structure, recursive rule'     => [-1, null, true];
        yield 'full structure, non-recursive rule' => [-1, null, false];
        yield 'child entity, recursive rule'       => [$child_entity, $child_entity, true];
        yield 'child entity, non-recursive rule'   => [$child_entity, $child_entity, false];
    }

    #[DataProvider('userDefaultEntityProvider')]
    public function testCheckUnicityForUserFromAnotherLdapDirectory(
        int $default_entity,
        ?int $stored_entity,
        bool $is_recursive
    ): void {
        $this->login();

        $this->createItem(FieldUnicity::class, [
            'name'          => 'User login uniqueness',
            'itemtype'      => User::class,
            '_fields'       => ['name'],
            'entities_id'   => 0,
            'is_recursive'  => (int) $is_recursive,
            'is_active'     => 1,
            'action_refuse' => 1,
        ], ['_fields']);

        $login = $this->getUniqueString();

        // User imported from a first LDAP directory
        $user = $this->createItem(User::class, [
            'name'        => $login,
            'authtype'    => Auth::LDAP,
            'auths_id'    => 1,
            'entities_id' => $default_entity,
        ], ['entities_id']);
        $this->assertSame($stored_entity, $user->fields['entities_id']);

        // Same login from another LDAP directory must be refused by the unicity rule
        $user = new User();
        $this->assertFalse($user->add([
            'name'     => $login,
            'authtype' => Auth::LDAP,
            'auths_id' => 2,
        ]));
        $this->hasSessionMessageThatContains('Impossible record for Login = ' . $login, ERROR);
    }

    public function testAddFilesWithNewFile()
    {
        // Simulate legit call to `addFiles()` post_addItem / post_updateItem
        $item = getItemByTypeName(Computer::class, '_test_pc01');

        $filename_txt = '65292dc32d6a87.46654965' . 'foo.txt';
        $content = $this->getUniqueString();
        file_put_contents(GLPI_TMP_DIR . '/' . $filename_txt, $content);

        $input = [
            'name' => 'Upload new file',
            '_filename' => [
                0 => $filename_txt,
            ],
            '_tag_filename' => [
                0 => '0bf32119-761764d0-65292dc0770083.87619309',
            ],
            '_prefix_filename' => [
                0 => '65292dc32d6a87.46654965',
            ],
        ];
        $item->input = $input;
        $item->addFiles($input);

        unlink(GLPI_TMP_DIR . '/' . $filename_txt);

        // Check the document exists and is linked to the computer
        $document_item = new Document_Item();
        $this->assertTrue(
            $document_item->getFromDbByCrit(['itemtype' => $item::class, 'items_id' => $item->getID()])
        );
        $document = new Document();
        $this->assertTrue(
            $document->getFromDB($document_item->fields['documents_id'])
        );
        $this->assertEquals('foo.txt', $document->fields['filename']);
    }

    public function testAddFilesSimilarToExistingDocument()
    {
        $root_entity_id = getItemByTypeName(Entity::class, '_test_root_entity', true);

        $content = $this->getUniqueString();

        // Create the document
        $filename1_txt = '6079908c4be820.58460925' . 'foo.txt';
        file_put_contents(GLPI_TMP_DIR . '/' . $filename1_txt, $content);

        $document = new Document();
        $init_document_id = $document->add([
            'entities_id' => $root_entity_id,
            'is_recursive' => 0,
            '_only_if_upload_succeed' => 1,
            '_filename' => [
                0 => $filename1_txt,
            ],
            '_prefix_filename' => [
                0 => '6079908c4be820.58460925',
            ],
        ]);
        $this->assertGreaterThan(0, $init_document_id);

        unlink(GLPI_TMP_DIR . '/' . $filename1_txt);

        $this->assertTrue($document->getFromDB($init_document_id));

        // Simulate legit call to `addFiles()` post_addItem / post_updateItem
        $item = getItemByTypeName(Computer::class, '_test_pc01');

        $filename2_txt = '65292dc32d6a87.22222222' . 'bar.txt';
        file_put_contents(GLPI_TMP_DIR . '/' . $filename2_txt, $content);

        $input = [
            'name' => 'Upload new file',
            '_filename' => [
                0 => $filename2_txt,
            ],
            '_tag_filename' => [
                0 => '0bf32119-761764d0-65292dc0770083.87619309',
            ],
            '_prefix_filename' => [
                0 => '65292dc32d6a87.22222222',
            ],
        ];
        $item->input = $input;
        $item->addFiles($input);

        unlink(GLPI_TMP_DIR . '/' . $filename2_txt);

        // Check the document is linked to the computer
        $document_item = new Document_Item();
        $this->assertTrue(
            $document_item->getFromDbByCrit(['itemtype' => $item::class, 'items_id' => $item->getID()])
        );

        // Check that first document has been updated
        $document = new Document();
        $this->assertTrue(
            $document->getFromDB($document_item->fields['documents_id'])
        );
        $this->assertEquals($init_document_id, $document->getID());
        $this->assertEquals('bar.txt', $document->fields['filename']);
    }

    public function testAddFilesSkipsFileWhenTagNotInContent()
    {
        // Simulate legit call to `addFiles()` post_addItem / post_updateItem
        $item = $this->createItem(Computer::class, [
            'name' => 'Test computer for skipped upload',
            'entities_id' => getItemByTypeName(Entity::class, '_test_root_entity', true),
        ]);

        $filename_txt = '65292dc32d6a87.46654965' . 'image_paste12345678.png';
        $content = $this->getUniqueString();
        file_put_contents(GLPI_TMP_DIR . '/' . $filename_txt, $content);

        $tag = '0bf32119-761764d0-65292dc0770083.87619309';

        $input = [
            'name' => 'Test upload with deleted image',
            'content' => 'Some text without the image tag',
            '_filename' => [
                0 => $filename_txt,
            ],
            '_tag_filename' => [
                0 => $tag,
            ],
            '_prefix_filename' => [
                0 => '65292dc32d6a87.46654965',
            ],
        ];
        $item->input = $input;
        $item->addFiles($input);

        // Temporary file should be cleaned up by the fix
        $this->assertFileDoesNotExist(GLPI_TMP_DIR . '/' . $filename_txt);

        // No document should be created since tag is not in content
        $document_item = new Document_Item();
        $this->assertFalse(
            $document_item->getFromDbByCrit(['itemtype' => $item::class, 'items_id' => $item->getID()])
        );
    }

    /**
     * Test that files are processed normally when their tag is present in content.
     * This is a non-regression test for the fix of issue #22276.
     *
     * @see https://github.com/glpi-project/glpi/issues/22276
     *
     * @return void
     */
    public function testAddFilesProcessesFileWhenTagInContent()
    {
        // Simulate legit call to `addFiles()` post_addItem / post_updateItem
        $item = $this->createItem(Computer::class, [
            'name' => 'Test computer for valid upload',
            'entities_id' => getItemByTypeName(Entity::class, '_test_root_entity', true),
        ]);

        $filename_txt = '65292dc32d6a87.46654965' . 'image_paste87654321.png';
        $content = $this->getUniqueString();
        file_put_contents(GLPI_TMP_DIR . '/' . $filename_txt, $content);

        $tag = '0bf32119-761764d0-65292dc0770083.87619309';

        $input = [
            'name' => 'Test upload with valid image',
            'content' => 'Some text with the image tag ' . $tag . ' present',
            '_filename' => [
                0 => $filename_txt,
            ],
            '_tag_filename' => [
                0 => $tag,
            ],
            '_prefix_filename' => [
                0 => '65292dc32d6a87.46654965',
            ],
        ];
        $item->input = $input;
        $item->addFiles($input);

        unlink(GLPI_TMP_DIR . '/' . $filename_txt);

        // Document should be created and linked since tag is in content
        $document_item = new Document_Item();
        $this->assertTrue(
            $document_item->getFromDbByCrit(['itemtype' => $item::class, 'items_id' => $item->getID()])
        );
        $document = new Document();
        $this->assertTrue(
            $document->getFromDB($document_item->fields['documents_id'])
        );
        $this->assertEquals('image_paste87654321.png', $document->fields['filename']);
    }

    public function testAddFilesAttachesFilePickerFileWithoutTagInContent()
    {
        // Simulate legit call to `addFiles()` post_addItem / post_updateItem
        $item = $this->createItem(Computer::class, [
            'name' => 'Test computer for file picker upload',
            'entities_id' => getItemByTypeName(Entity::class, '_test_root_entity', true),
        ]);

        // File picker files do NOT have the image_paste pattern
        $filename_txt = '65292dc32d6a87.46654965' . 'user_document.pdf';
        $content = $this->getUniqueString();
        file_put_contents(GLPI_TMP_DIR . '/' . $filename_txt, $content);

        $tag = '0bf32119-761764d0-65292dc0770083.87619309';

        $input = [
            'name' => 'Test upload with file picker',
            // Tag is NOT in content - but file should still be attached
            'content' => 'Some text without the file tag',
            '_filename' => [
                0 => $filename_txt,
            ],
            '_tag_filename' => [
                0 => $tag,
            ],
            '_prefix_filename' => [
                0 => '65292dc32d6a87.46654965',
            ],
        ];
        $item->input = $input;
        $item->addFiles($input);

        unlink(GLPI_TMP_DIR . '/' . $filename_txt);

        // Document should be created and linked even though tag is not in content
        // because this is a file picker upload, not a pasted image
        $document_item = new Document_Item();
        $this->assertTrue(
            $document_item->getFromDbByCrit(['itemtype' => $item::class, 'items_id' => $item->getID()])
        );
        $document = new Document();
        $this->assertTrue(
            $document->getFromDB($document_item->fields['documents_id'])
        );
        $this->assertEquals('user_document.pdf', $document->fields['filename']);
    }

    public static function updatedInputProvider(): iterable
    {
        $root_entity_id = getItemByTypeName(Entity::class, '_test_root_entity', true);

        // make sure itemtype change is detected
        yield [
            'itemtype' => \Alert::class,
            'add_input' => [
                'itemtype' => Event::class,
                'items_id' => 1,
            ],
            'update_input' => [
                'itemtype' => \Contract::class,
                'items_id' => 1,
            ],
            'expected_updates' => [
                'itemtype',
            ],
        ];

        // make sure namespaced itemtype is not prone to false positives
        yield [
            'itemtype' => \Alert::class,
            'add_input' => [
                'itemtype' => Event::class,
                'items_id' => 1,
            ],
            'update_input' => [
                'itemtype' => Event::class,
                'items_id' => 1,
            ],
            'expected_updates' => [
            ],
        ];

        // `text` or `string` datatype
        // or `itemlink` datatype on a `name` field
        foreach (['name', 'comment', 'num'] as $fieldname) {
            // null is not considered different from an empty string
            yield [
                'itemtype' => \Contract::class,
                'add_input' => [
                    'entities_id' => $root_entity_id,
                    $fieldname    => null,
                ],
                'update_input' => [
                    $fieldname    => '',
                ],
                'expected_updates' => [
                ],
            ];
            yield [
                'itemtype' => \Contract::class,
                'add_input' => [
                    'entities_id' => $root_entity_id,
                    $fieldname    => '',
                ],
                'update_input' => [
                    $fieldname    => null,
                ],
                'expected_updates' => [
                ],
            ];
            // numeric value is not considered different when its string reprosentation does not differ
            yield [
                'itemtype' => \Contract::class,
                'add_input' => [
                    'entities_id' => $root_entity_id,
                    $fieldname    => 0,
                ],
                'update_input' => [
                    $fieldname    => '0',
                ],
                'expected_updates' => [
                ],
            ];
            // make sure HTML text value change is not prone to false positives
            yield [
                'itemtype' => \Contract::class,
                'add_input' => [
                    'entities_id' => $root_entity_id,
                    $fieldname    => '<p>test \' with quote</p>',
                ],
                'update_input' => [
                    $fieldname    => '<p>test \' with quote</p>',
                ],
                'expected_updates' => [
                ],
            ];
            // make sure text value change is detected
            yield [
                'itemtype' => \Contract::class,
                'add_input' => [
                    'entities_id' => $root_entity_id,
                    $fieldname    => 'init value',
                ],
                'update_input' => [
                    $fieldname    => 'updated value',
                ],
                'expected_updates' => [
                    $fieldname,
                    'date_mod', // date_mod is automatically added
                ],
            ];
            // make sure HTML text value change is detected
            yield [
                'itemtype' => \Contract::class,
                'add_input' => [
                    'entities_id' => $root_entity_id,
                    $fieldname    => '<p>test \' with quote</p>',
                ],
                'update_input' => [
                    $fieldname    => '<p>updated text</p>',
                ],
                'expected_updates' => [
                    $fieldname,
                    'date_mod', // date_mod is automatically added
                ],
            ];
            // make sure numeric value change is detected
            yield [
                'itemtype' => \Contract::class,
                'add_input' => [
                    'entities_id' => $root_entity_id,
                    $fieldname    => 152,
                ],
                'update_input' => [
                    $fieldname    => 459,
                ],
                'expected_updates' => [
                    $fieldname,
                    'date_mod', // date_mod is automatically added
                ],
            ];
        }

        // `number` datatype
        yield [
            'itemtype' => \Contract::class,
            'add_input' => [
                'entities_id' => $root_entity_id,
                'duration'    => 24,
            ],
            'update_input' => [
                'duration'    => 24,
            ],
            'expected_updates' => [
            ],
        ];
        yield [
            'itemtype' => \Contract::class,
            'add_input' => [
                'entities_id' => $root_entity_id,
                'duration'    => 12,
            ],
            'update_input' => [
                'duration'    => 24,
            ],
            'expected_updates' => [
                'duration',
                'date_mod', // date_mod is automatically added
            ],
        ];

        // `email` datatype
        yield [
            'itemtype' => \Contact::class,
            'add_input' => [
                'entities_id' => $root_entity_id,
                'email'    => 'test@domain.tld',
            ],
            'update_input' => [
                'email'    => 'test@domain.tld',
            ],
            'expected_updates' => [
            ],
        ];
        yield [
            'itemtype' => \Contact::class,
            'add_input' => [
                'entities_id' => $root_entity_id,
                'email'    => 'test@domain.tld',
            ],
            'update_input' => [
                'email'    => 'no-reply@domain.tld',
            ],
            'expected_updates' => [
                'email',
                'date_mod', // date_mod is automatically added
            ],
        ];
    }

    #[DataProvider('updatedInputProvider')]
    public function testUpdatedFields(string $itemtype, array $add_input, array $update_input, array $expected_updates): void
    {
        $item = new $itemtype();

        $item_id = $item->add($add_input);
        $this->assertGreaterThan(0, $item_id);

        $updated = $item->update(['id' => $item_id] + $update_input);
        $this->assertTrue($updated, 0);

        sort($item->updates);
        sort($expected_updates);
        $this->assertEquals($expected_updates, $item->updates);
    }

    public static function assignableItemsProvider(): iterable
    {
        return [
            [\CartridgeItem::class], [Computer::class], [\ConsumableItem::class], [\Monitor::class], [\NetworkEquipment::class],
            [\Peripheral::class], [\Phone::class], [\Printer::class], [\Software::class],
        ];
    }

    #[DataProvider('assignableItemsProvider')]
    public function testCanViewAssignableItems($itemtype)
    {
        $this->login();

        $this->assertTrue($itemtype::canView());
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = READ_ASSIGNED;
        $this->assertTrue($itemtype::canView());
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = READ_OWNED;
        $this->assertTrue($itemtype::canView());
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = ALLSTANDARDRIGHT & ~READ;
        $this->assertFalse($itemtype::canView());
    }

    #[DataProvider('assignableItemsProvider')]
    public function testCanViewItemAssignableItems($itemtype)
    {
        $this->login();

        // Add the user to a test group
        $group = new Group();
        $this->assertGreaterThan(
            0,
            $groups_id = $group->add([
                'name' => __FUNCTION__,
                'entities_id' => $this->getTestRootEntity(true),
                'is_recursive' => 1,
            ])
        );
        $group_user = new \Group_User();
        $this->assertGreaterThan(
            0,
            $group_user->add(['groups_id' => $groups_id, 'users_id' => $_SESSION['glpiID']])
        );
        \Session::loadGroups();

        // Create the item
        /** @var CommonDBTM $item */
        $item = new $itemtype();
        $this->assertGreaterThan(
            0,
            $item->add([
                'name' => 'test',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ])
        );

        // User cannot access the item without any right
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = 0;
        $this->assertFalse($item->canViewItem());

        // User can access the item with the global right, even if not own/assigned
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = READ;
        $this->assertTrue($item->canViewItem());

        // User can access the item with the assigned right, but only if item is assigned to himself or one of its groups
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = READ_ASSIGNED;
        $this->assertFalse($item->canViewItem());

        $this->assertTrue($item->update([
            'id' => $item->getID(),
            'users_id_tech' => $_SESSION['glpiID'],
        ]));
        $this->assertTrue($item->canViewItem());

        $this->assertTrue($item->update([
            'id' => $item->getID(),
            'users_id_tech' => 0,
        ]));
        $this->assertFalse($item->canViewItem());

        $this->assertTrue($item->update([
            'id' => $item->getID(),
            'groups_id_tech' => $groups_id,
        ]));
        $this->assertTrue($item->canViewItem());

        // User can access the item with the own right, but only if item is owned by himself or one of its groups
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = READ_OWNED;
        $this->assertFalse($item->canViewItem());

        $this->assertTrue($item->update([
            'id' => $item->getID(),
            'users_id' => $_SESSION['glpiID'],
        ]));
        $this->assertTrue($item->canViewItem());

        $this->assertTrue($item->update([
            'id' => $item->getID(),
            'users_id' => 0,
        ]));
        $this->assertFalse($item->canViewItem());

        $this->assertTrue($item->update([
            'id' => $item->getID(),
            'groups_id' => $groups_id,
        ]));
        $this->assertTrue($item->canViewItem());
    }

    #[DataProvider('assignableItemsProvider')]
    public function testCanUpdateAssignableItems($itemtype)
    {
        $this->login();

        $this->assertTrue($itemtype::canUpdate());
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = UPDATE_ASSIGNED;
        $this->assertTrue($itemtype::canUpdate());
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = UPDATE_OWNED;
        $this->assertTrue($itemtype::canUpdate());
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = ALLSTANDARDRIGHT & ~UPDATE;
        $this->assertFalse($itemtype::canUpdate());
    }

    #[DataProvider('assignableItemsProvider')]
    public function testCanUpdateItemAssignableItems($itemtype)
    {
        $this->login();

        // Add the user to a test group
        $group = new Group();
        $this->assertGreaterThan(
            0,
            $groups_id = $group->add([
                'name' => __FUNCTION__,
                'entities_id' => $this->getTestRootEntity(true),
                'is_recursive' => 1,
            ])
        );
        $group_user = new \Group_User();
        $this->assertGreaterThan(0, $group_user->add(['groups_id' => $groups_id, 'users_id' => $_SESSION['glpiID']]));
        \Session::loadGroups();

        // Create the item
        /** @var CommonDBTM $item */
        $item = new $itemtype();
        $this->assertGreaterThan(
            0,
            $item->add([
                'name' => 'test',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ])
        );

        // User cannot update the item without any right
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = 0;
        $this->assertFalse($item->canUpdateItem());

        // User can update the item with the global right, even if not own/assigned
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = UPDATE;
        $this->assertTrue($item->canUpdateItem());

        // User can update the item with the assigned right, but only if item is assigned to himself or one of its groups
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = UPDATE_ASSIGNED;
        $this->assertFalse($item->canUpdateItem());

        $this->assertTrue($item->update([
            'id' => $item->getID(),
            'users_id_tech' => $_SESSION['glpiID'],
        ]));
        $this->assertTrue($item->canUpdateItem());

        $this->assertTrue($item->update([
            'id' => $item->getID(),
            'users_id_tech' => 0,
        ]));
        $this->assertFalse($item->canUpdateItem());

        $this->assertTrue($item->update([
            'id' => $item->getID(),
            'groups_id_tech' => $groups_id,
        ]));
        $this->assertTrue($item->canUpdateItem());

        // User can update the item with the own right, but only if item is owned by himself or one of its groups
        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = UPDATE_OWNED;
        $this->assertFalse($item->canUpdateItem());

        $this->assertTrue($item->update([
            'id' => $item->getID(),
            'users_id' => $_SESSION['glpiID'],
        ]));
        $this->assertTrue($item->canUpdateItem());

        $this->assertTrue($item->update([
            'id' => $item->getID(),
            'users_id' => 0,
        ]));
        $this->assertFalse($item->canUpdateItem());

        $this->assertTrue($item->update([
            'id' => $item->getID(),
            'groups_id' => $groups_id,
        ]));
        $this->assertTrue($item->canUpdateItem());
    }

    public static function checkProvider(): iterable
    {
        $computer_id = \getItemByTypeName(Computer::class, '_test_pc01', true);

        yield [
            'credentials' => [TU_USER, TU_PASS],
            'itemtype'    => Computer::class,
            'items_id'    => $computer_id,
            'exception'   => null,
        ];

        yield [
            'credentials' => [TU_USER, TU_PASS],
            'itemtype'    => Computer::class,
            'items_id'    => 999999,
            'exception'   => new NotFoundHttpException(),
        ];

        yield [
            'credentials' => ['post-only', 'postonly'],
            'itemtype'    => Computer::class,
            'items_id'    => $computer_id,
            'exception'   => new AccessDeniedHttpException(
                sprintf(
                    'User failed a can* method check for right 4 (CREATE) on item Type: Computer ID: %d',
                    $computer_id
                )
            ),
        ];

        yield [
            'credentials' => ['post-only', 'postonly'],
            'itemtype'    => Computer::class,
            'items_id'    => 999999,
            'exception'   => new NotFoundHttpException(),
        ];
    }

    #[DataProvider('checkProvider')]
    public function testCheck(array $credentials, string $itemtype, int $items_id, ?Throwable $exception): void
    {
        $this->login(...$credentials);

        if ($exception !== null) {
            $this->expectExceptionObject($exception);
        } else {
            // no return value to check, we just ensure that there is no exception thrown
        }

        $item = new $itemtype();
        $item->check($items_id, CREATE);
    }

    public static function checkGlobalProvider(): iterable
    {
        yield [
            'credentials' => [TU_USER, TU_PASS],
            'itemtype'    => Computer::class,
            'exception'   => null,
        ];

        yield [
            'credentials' => ['post-only', 'postonly'],
            'itemtype'    => Computer::class,
            'exception'   => new AccessDeniedHttpException(
                'User failed a global can* method check for right 4 (CREATE) on item Type: Computer'
            ),
        ];
    }

    #[DataProvider('checkGlobalProvider')]
    public function testCheckGlobal(array $credentials, string $itemtype, ?Throwable $exception): void
    {
        $this->login(...$credentials);

        if ($exception !== null) {
            $this->expectExceptionObject($exception);
        } else {
            // no return value to check, we just ensure that there is no exception thrown
        }

        $item = new $itemtype();
        $item->checkGlobal(CREATE);
    }

    // --- Re-authentication ("sudo mode") integration in can()/canGlobal()/check()/checkGlobal() ---

    #[\PHPUnit\Framework\Attributes\Group('reauth')]
    public function testCanNewItemCreateRequiresReauthWhenNotReAuthenticated(): void
    {
        // --- arrange : User is flagged as requiring re-authentication ---
        $this->login();
        $this->fakeWebContext();
        $user = new User();

        // --- act + assert : not re-authenticated → can() returns false and sets reauth_needed ---
        $this->setReauthenticated(false);
        $reauth_needed = null;
        $input = null;
        $this->assertFalse($user->can(-1, CREATE, $input, $reauth_needed));
        $this->assertTrue($reauth_needed);

        // --- act + assert : re-authenticated → can() returns true and clears reauth_needed ---
        $this->setReauthenticated(true);
        $reauth_needed = null;
        $input = null;
        $this->assertTrue($user->can(-1, CREATE, $input, $reauth_needed));
        $this->assertFalse($reauth_needed);
    }

    #[\PHPUnit\Framework\Attributes\Group('reauth')]
    public function testCanExistingItemRequiresReauthForEachRight(): void
    {
        // --- arrange ---
        $this->login();
        $group_id = $this->createItem(Group::class, $this->getMinimalCreationInput(Group::class))->getID();
        $this->fakeWebContext();

        // --- act + assert : each right requires reauth when not re-authenticated, and allows when re-authenticated ---
        foreach ([READ, UPDATE, PURGE] as $right) {
            $this->setReauthenticated(false);
            $reauth_needed = null;
            $input = null;
            $this->assertFalse((new Group())->can($group_id, $right, $input, $reauth_needed), "{$right}: can() should return false when not re-authenticated");
            $this->assertTrue($reauth_needed, "{$right}: reauth should be required");

            $this->setReauthenticated(true);
            $reauth_needed = null;
            $input = null;
            $this->assertTrue((new Group())->can($group_id, $right, $input, $reauth_needed), "{$right}: can() should return true when re-authenticated");
            $this->assertFalse($reauth_needed, "{$right}: reauth should not be required");
        }
    }

    #[\PHPUnit\Framework\Attributes\Group('reauth')]
    public function testCanWithoutRightDoesNotRequireReauth(): void
    {
        // --- arrange ---
        $this->login();
        $group_id = $this->createItem(Group::class, $this->getMinimalCreationInput(Group::class))->getID();
        // post-only has no right on groups : reauth must not be requested.
        $this->login('post-only', 'postonly');
        $this->fakeWebContext();
        $this->setReauthenticated(false);

        // --- act + assert ---
        $reauth_needed = null;
        $input = null;
        $this->assertFalse((new Group())->can($group_id, READ, $input, $reauth_needed));
        $this->assertFalse($reauth_needed);
    }

    #[\PHPUnit\Framework\Attributes\Group('reauth')]
    public function testCanWithMissingItemDoesNotRequireReauth(): void
    {
        // --- arrange ---
        $this->login();
        $this->fakeWebContext();
        $this->setReauthenticated(false);

        // --- act + assert ---
        $reauth_needed = null;
        $input = null;
        $this->assertFalse((new Group())->can(999999, READ, $input, $reauth_needed));
        $this->assertFalse($reauth_needed);
    }

    #[\PHPUnit\Framework\Attributes\Group('reauth')]
    public function testCanIsUnaffectedInCommandLineContext(): void
    {
        // --- arrange : regression guard — on CLI the can() refactor must behave exactly like before ---
        $this->login();
        $group_id = $this->createItem(Group::class, $this->getMinimalCreationInput(Group::class))->getID();
        unset($_SESSION['glpi_reauth_until']);
        assert(Group::itemTypeRequiresReauthentication(), 'Group should require reauthentication');

        // --- act + assert : no reauth, legacy authorization preserved ---
        $reauth_needed = null;
        $input = null;
        $this->assertTrue((new Group())->can($group_id, READ, $input, $reauth_needed));
        $this->assertFalse($reauth_needed, 'On CLI, reauth should not be needed even if itemtype requires it');
    }

    #[\PHPUnit\Framework\Attributes\Group('reauth')]
    public function testCanGlobalReauthSemantics(): void
    {
        // --- arrange ---
        $this->login();
        $this->fakeWebContext();

        // --- act + assert : allowed but not re-authenticated ---
        $this->setReauthenticated(false);
        $reauth_needed = null;
        $this->assertFalse((new Group())->canGlobal(READ, $reauth_needed));
        $this->assertTrue($reauth_needed);

        // --- act + assert : allowed and re-authenticated ---
        $this->setReauthenticated(true);
        $reauth_needed = null;
        $this->assertTrue((new Group())->canGlobal(READ, $reauth_needed));
        $this->assertFalse($reauth_needed);

        // --- act + assert : not allowed at all (no reauth requested) ---
        $this->login('post-only', 'postonly');
        $this->fakeWebContext();
        $this->setReauthenticated(false);
        $reauth_needed = null;
        $this->assertFalse((new Group())->canGlobal(READ, $reauth_needed));
        $this->assertFalse($reauth_needed);
    }

    #[\PHPUnit\Framework\Attributes\Group('reauth')]
    public function testCheckRedirectsToReauthPromptWhenReauthNeeded(): void
    {
        // --- arrange ---
        $this->login();
        $group_id = $this->createItem(Group::class, $this->getMinimalCreationInput(Group::class))->getID();
        $this->fakeWebContext();
        $this->setReauthenticated(false);

        // --- act + assert : reauth needed — a redirect to the prompt is issued instead of access denied ---
        $this->expectException(RedirectException::class);
        (new Group())->check($group_id, READ);
    }

    #[\PHPUnit\Framework\Attributes\Group('reauth')]
    public function testCheckThrowsAccessDeniedWhenNotAllowed(): void
    {
        // --- arrange ---
        $this->login('post-only', 'postonly'); // post-only has no right -> AccessDeniedException
        $group_id = $this->createItem(Group::class, $this->getMinimalCreationInput(Group::class))->getID();
        $this->fakeWebContext();
        $this->setReauthenticated(false);

        // --- act + assert : no right — the legacy AccessDeniedHttpException must still be thrown ---
        $this->expectException(AccessDeniedHttpException::class);
        (new Group())->check($group_id, READ);
    }

    #[\PHPUnit\Framework\Attributes\Group('reauth')]
    public function testCheckGlobalRedirectsToReauthPromptWhenReauthNeeded(): void
    {
        // --- arrange ---
        $this->login(); // test user has Group Read permission -> Redirection to reauth prompt
        $this->fakeWebContext();
        $this->setReauthenticated(false);

        // --- act + assert ---
        $this->expectException(RedirectException::class);
        (new Group())->checkGlobal(READ);
    }

    public static function displayFullPageForItemProvider(): iterable
    {
        $computer_id = \getItemByTypeName(Computer::class, '_test_pc01', true);

        yield [
            'credentials' => [TU_USER, TU_PASS],
            'itemtype'    => Computer::class,
            'items_id'    => -1,
            'exception'   => null,
        ];

        yield [
            'credentials' => [TU_USER, TU_PASS],
            'itemtype'    => Computer::class,
            'items_id'    => $computer_id,
            'exception'   => null,
        ];

        yield [
            'credentials' => [TU_USER, TU_PASS],
            'itemtype'    => Computer::class,
            'items_id'    => 999999,
            'exception'   => new NotFoundHttpException(),
        ];

        yield [
            'credentials' => ['post-only', 'postonly'],
            'itemtype'    => Computer::class,
            'items_id'    => -1,
            // Message comes from CommonDBTM::checkGlobal() (dynamic: right name + itemtype), only the class is asserted
            'exception'   => new AccessDeniedHttpException(),
        ];

        yield [
            'credentials' => ['post-only', 'postonly'],
            'itemtype'    => Computer::class,
            'items_id'    => $computer_id,
            'exception'   => new AccessDeniedHttpException(),
        ];

        yield [
            'credentials' => ['post-only', 'postonly'],
            'itemtype'    => Computer::class,
            'items_id'    => 999999,
            'exception'   => new NotFoundHttpException(),
        ];
    }

    #[DataProvider('displayFullPageForItemProvider')]
    public function testDisplayFullPageForItem(array $credentials, string $itemtype, int $items_id, ?Throwable $exception): void
    {
        $_SERVER['REQUEST_URI'] = $itemtype::getFormURLWithID($items_id);
        $_GET["id"]             = $items_id;

        $this->login(...$credentials);

        if ($exception !== null) {
            if ($exception->getMessage() === '') {
                $this->expectException($exception::class);
            } else {
                $this->expectExceptionObject($exception);
            }
        } else {
            // Tests that something is sent to output
            $this->expectOutputRegex('/.+/');
        }

        $item = new $itemtype();
        $item->displayFullPageForItem($items_id);
    }

    public function testGetFormFields()
    {
        $computer = new Computer();
        $this->assertTrue(!array_diff(['name', 'serial', '_template_is_active'], $computer->getFormFields()));
    }

    public static function getFilterValuesProvider(): iterable
    {
        // This test ensures that fields like 'completename' (when typed as 'itemlink',
        // e.g., in CommonTreeDropdown or its children like IPNetwork) are **excluded**
        // from length validation. These fields are stored as TEXT or MEDIUMTEXT in DB,
        // not as VARCHAR, so values longer than 255 characters must be preserved.
        yield [
            'classname' => \IPNetwork::class,
            'add_input' => [
                'entities_id'     => 0,
                'network'         => '192.168.7.0 / 255.255.255.0',
                'gateway'         => '192.168.7.245',
                'ipnetworks_id'   => 0,
                'name'            => '192.168.7.0/255.255.255.0 - 192.168.7.245',
                'level'           => 1,
            ],
            'update_input' => [
                'entities_id'     => 0,
                'network'         => '192.168.7.0 / 255.255.255.0',
                'gateway'         => '192.168.7.245',
                'ipnetworks_id'   => 0,
                'name'            => '192.168.7.0/255.255.255.0 - 192.168.7.245',
                'level'           => 7,
                'completename'    => '192.168.0.0/255.255.0.0 - 192.168.8.1 > 192.168.0.0/255.255.128.0 - 192.168.6.254 > 192.168.0.0/255.255.240.0 - 192.168.0.1 > 192.168.4.0/255.255.252.0 - 192.168.4.1 > 192.168.6.0/255.255.254.0 - 192.168.6.1 > 192.168.7.0/255.255.255.0 - 192.168.7.254 > 192.168.7.0/255.255.255.0 - 192.168.7.245',
            ],
        ];
    }

    #[DataProvider('getFilterValuesProvider')]
    public function testFilterValues(string $classname, array $add_input, array $update_input): void
    {
        $item = new $classname();

        // Step 1: create the item and assert successful creation
        $this->assertGreaterThan(0, $item->add($add_input));
        $this->assertTrue($item->getFromDB($item->getID()));
        $this->checkInput($item, $item->getID(), $add_input);

        // Step 2: update the item with new values (including long completename) and check again
        $this->assertTrue($item->update(['id' => $item->getID()] + $update_input));
        $this->assertTrue($item->getFromDB($item->getID()));
        $this->checkInput($item, $item->getID(), $update_input);
    }


    public static function getSpecificMassiveActionsProvider()
    {
        global $DB;
        // Test presence of "Add transfer list" action
        foreach (static::getClasses() as $class) {
            if (
                is_subclass_of($class, CommonDBTM::class)
                && !is_subclass_of($class, CommonDBConnexity::class)
                && !is_a($class, \Rule::class, true)
                && $DB->tableExists($class::getTable())
            ) {
                $data = [
                    'itemtype' => $class,
                    'rights'   => [
                        'transfer' => READ,
                    ],
                    'expected' => [],
                    'unexpected' => [
                        \MassiveAction::class . \MassiveAction::CLASS_ACTION_SEPARATOR . 'add_transfer_list',
                    ],
                ];
                if (
                    $DB->fieldExists($class::getTable(), 'entities_id')
                    && $class != User::class
                ) {
                    $data['expected'] = [\MassiveAction::class . \MassiveAction::CLASS_ACTION_SEPARATOR . 'add_transfer_list'];
                    $data['unexpected'] = [];
                }
                yield $data;
            }
        }
    }

    #[DataProvider('getSpecificMassiveActionsProvider')]
    public function testGetSpecificMassiveActions(
        string $itemtype,
        array $rights,
        array $expected,
        array $unexpected
    ): void {
        $this->login();
        foreach ($rights as $rightname => $right) {
            $_SESSION['glpiactiveprofile'][$rightname] = $right;
        }
        $item = new $itemtype();
        $actions = $item->getSpecificMassiveActions();
        foreach ($expected as $expected_action) {
            $this->assertArrayHasKey($expected_action, $actions);
        }
        foreach ($unexpected as $unexpected_action) {
            $this->assertArrayNotHasKey($unexpected_action, $actions);
        }
    }

    public function testGetSeveralFromDBByCrit(): void
    {
        // Arrange: create some computers
        $names = [
            "Computer A1",
            "Computer A2",
            "Computer A3",
            "Computer A4",
            "Computer B1",
            "Computer B2",
        ];
        foreach ($names as $name) {
            $this->createItem(Computer::class, [
                'name' => $name,
                'entities_id' => $this->getTestRootEntity(only_id: true),
            ]);
        }

        // Act: get computer starting by "Computer A"
        $items = Computer::getSeveralFromDBByCrit(['name' => ['LIKE', 'Computer A%']]);

        // Assert: only the expected computers should be found
        $items = iterator_to_array($items);
        $this->assertCount(4, $items);
        $this->assertEquals("Computer A1", $items[0]->getName());
        $this->assertEquals("Computer A2", $items[1]->getName());
        $this->assertEquals("Computer A3", $items[2]->getName());
        $this->assertEquals("Computer A4", $items[3]->getName());
    }

    public function testCleanRelationDataOnSharedTable(): void
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $this->login();

        $manufacturer = $this->createItem(\Manufacturer::class, ['name' => __FUNCTION__]);
        $phone = $this->createItem(\Phone::class, [
            'name'        => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);
        $antivirus = $this->createItem(\ItemAntivirus::class, [
            'name'             => __FUNCTION__,
            'itemtype'         => \Phone::class,
            'items_id'         => $phone->getID(),
            'manufacturers_id' => $manufacturer->getID(),
        ]);

        // Emulate a runtime state in which the `glpi_itemantiviruses` table has been attached to the
        // deprecated `ComputerAntivirus` class, i.e. any code path resolving its table.
        getTableForItemType(\ComputerAntivirus::class);

        $this->assertTrue($manufacturer->delete(['id' => $manufacturer->getID()], true));

        $this->assertTrue($antivirus->getFromDB($antivirus->getID()));
        $this->assertSame(0, $antivirus->fields['manufacturers_id']);
        $this->assertSame(\Phone::class, $antivirus->fields['itemtype']);
        $this->assertSame($phone->getID(), $antivirus->fields['items_id']);
    }

    public function testCleanRelationDataOnTableOwnedByAbstractItemtypeWithGetById(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $this->login();

        $validation_step = $this->createItem(\ValidationStep::class, [
            'name'                                => __FUNCTION__,
            'minimal_required_validation_percent' => 100,
        ]);
        $ticket = $this->createItem(\Ticket::class, ['name' => __FUNCTION__, 'content' => __FUNCTION__]);

        // `glpi_itils_validationsteps` is expected to be owned by the abstract `ITIL_ValidationStep`
        // class. Insert the row directly to not depend on the ITIL validation logic.
        $DB->insert('glpi_itils_validationsteps', [
            'validationsteps_id'                  => $validation_step->getID(),
            'itemtype'                            => \Ticket::class,
            'items_id'                            => $ticket->getID(),
            'minimal_required_validation_percent' => 100,
        ]);

        $validation_step->cleanRelationData();

        // The row is correctly deleted.
        $this->assertSame(
            0,
            countElementsInTable(
                'glpi_itils_validationsteps',
                ['validationsteps_id' => $validation_step->getID()]
            )
        );
    }

    public static function getTemplateProvider(): iterable
    {
        $itemtypes = [
            \Budget::class,
            \Cable::class,
            \Certificate::class,
            Computer::class,
            \Contract::class,
            \Domain::class,
            \Enclosure::class,
            \Monitor::class,
            \NetworkEquipment::class,
            \PDU::class,
            \PassiveDCEquipment::class,
            \Peripheral::class,
            \Phone::class,
            \Printer::class,
            \Project::class,
            \Rack::class,
            \Software::class,
            \SoftwareLicense::class,
        ];

        foreach ($itemtypes as $itemtype) {
            yield [
                'itemtype' => $itemtype,
                'template_input' => [
                    'template_name' => "Test $itemtype Template 1",
                    'name' => "Test $itemtype 1",
                    'entities_id' => getItemByTypeName(Entity::class, '_test_root_entity', true),
                    'is_recursive' => false,
                ],
                'target_entities_id' => getItemByTypeName(Entity::class, '_test_root_entity', true),
                'expected_result' => true,
            ];

            yield [
                'itemtype' => $itemtype,
                'template_input' => [
                    'template_name' => "Test $itemtype Template 2",
                    'name' => "Test $itemtype 2",
                    'entities_id' => getItemByTypeName(Entity::class, '_test_root_entity', true),
                    'is_recursive' => true,
                ],
                'target_entities_id' => getItemByTypeName(Entity::class, '_test_root_entity', true),
                'expected_result' => true,
            ];

            yield [
                'itemtype' => $itemtype,
                'template_input' => [
                    'template_name' => "Test $itemtype Template 3",
                    'name' => "Test $itemtype 3",
                    'entities_id' => getItemByTypeName(Entity::class, '_test_root_entity', true),
                    'is_recursive' => false,
                ],
                'target_entities_id' => getItemByTypeName(Entity::class, '_test_child_1', true),
                'expected_result' => false,
            ];

            yield [
                'itemtype' => $itemtype,
                'template_input' => [
                    'template_name' => "Test $itemtype Template 4",
                    'name' => "Test $itemtype 4",
                    'entities_id' => getItemByTypeName(Entity::class, '_test_root_entity', true),
                    'is_recursive' => true,
                ],
                'target_entities_id' => getItemByTypeName(Entity::class, '_test_child_1', true),
                'expected_result' => true,
            ];

            yield [
                'itemtype' => $itemtype,
                'template_input' => [
                    'template_name' => "Test $itemtype Template 5",
                    'name' => "Test $itemtype 5",
                    'entities_id' => getItemByTypeName(Entity::class, '_test_child_2', true),
                    'is_recursive' => false,
                ],
                'target_entities_id' => getItemByTypeName(Entity::class, '_test_child_1', true),
                'expected_result' => false,
            ];

            yield [
                'itemtype' => $itemtype,
                'template_input' => [
                    'template_name' => "Test $itemtype Template 6",
                    'name' => "Test $itemtype 6",
                    'entities_id' => getItemByTypeName(Entity::class, '_test_child_2', true),
                    'is_recursive' => true,
                ],
                'target_entities_id' => getItemByTypeName(Entity::class, '_test_child_1', true),
                'expected_result' => false,
            ];
        }
    }

    #[DataProvider('getTemplateProvider')]
    public function testCanCreateFromTemplate(
        string $itemtype,
        array $template_input,
        int $target_entities_id,
        bool $expected_result
    ): void {
        $this->login();

        $template_input['is_template'] = true;

        if ($itemtype == \SoftwareLicense::class) {
            $software_id = $this->createItem(\Software::class, [
                'name' => 'Test Software for Template',
                'entities_id' => $template_input['entities_id'],
                'is_recursive' => $template_input['is_recursive'],
            ])->getID();
            $template_input['softwares_id'] = $software_id;
        }

        $template = $this->createItem($itemtype, $template_input);

        $input = $template->fields;
        $input['entities_id'] = $target_entities_id;
        $this->setEntity($target_entities_id, false);

        $this->assertEquals($expected_result, $template->can($template->getID(), CREATE, $input));
    }

    /**
     * Run the callback and return the exception it throws, failing the test if it throws nothing.
     *
     * @template T of Throwable
     *
     * @param class-string<T> $expected_class
     *
     * @return T
     */
    private function getThrownException(string $expected_class, callable $callback): Throwable
    {
        try {
            $callback();
        } catch (Throwable $e) {
            if (!$e instanceof $expected_class) {
                throw $e;
            }
            return $e;
        }

        $this->fail(\sprintf('A %s was expected.', $expected_class));
    }
}
