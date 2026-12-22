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

use CommonITILActor;
use CommonITILObject;
use Computer;
use Glpi\Tests\DbTestCase;
use Item_Problem;
use Item_Ticket;
use PHPUnit\Framework\Attributes\DataProvider;
use Problem;
use Problem_User;
use Session;
use Symfony\Component\DomCrawler\Crawler;
use Ticket;
use User;

/* Test for inc/problem.class.php */

class ProblemTest extends DbTestCase
{
    public function testAssignFromCategory()
    {
        $this->login('glpi', 'glpi');
        $entity = new \Entity();
        $entityId = $entity->import([
            'name' => 'an entity configured to check problem auto assignation of user ad group',
            'entities_id' => 0,
            'level' => 0,
            'auto_assign_mode' => \Entity::CONFIG_NEVER,
        ]);
        $this->assertFalse($entity->isNewID($entityId));

        $entity->getFromDB($entityId);
        $this->assertEquals(\Entity::CONFIG_NEVER, (int) $entity->fields['auto_assign_mode']);

        // Login again to access the new entity
        $this->login('glpi', 'glpi');
        $success = Session::changeActiveEntities($entity->getID(), true);
        $this->assertTrue($success);

        $group = new \Group();
        $group->add([
            'name' => 'A group to check automatic tech and group assignation',
            'entities_id' => 0,
            'is_recursive' => '1',
            'level' => 0,
        ]);
        $this->assertFalse($group->isNewItem());

        $itilCategory = new \ITILCategory();
        $itilCategory->add([
            'name' => 'A category to check automatic tech and group assignation',
            'itilcategories_id' => 0,
            'users_id' => 4, // Tech
            'groups_id' => $group->getID(),
        ]);
        $this->assertFalse($itilCategory->isNewItem());

        $problem = new Problem();
        $problem->add([
            'name' => 'A problem to check if it is not automatically assigned user and group',
            'content' => 'foo',
            'itilcategories_id' => $itilCategory->getID(),
        ]);
        $this->assertFalse($problem->isNewItem());
        $problem->getFromDB($problem->getID());
        $problemUser = new Problem_User();
        $groupProblem = new \group_Problem();
        $rows = $problemUser->find([
            'problems_id' => $problem->getID(),
            'type'       => CommonITILActor::ASSIGN,
        ]);
        $this->assertCount(0, $rows);
        $rows = $groupProblem->find([
            'problems_id' => $problem->getID(),
            'type'       => CommonITILActor::ASSIGN,
        ]);
        $this->assertCount(0, $rows);

        // check Entity::AUTO_ASSIGN_HARDWARE_CATEGORY assignment
        $entity->update([
            'id' => $entity->getID(),
            'auto_assign_mode' => \Entity::AUTO_ASSIGN_HARDWARE_CATEGORY,
        ]);

        $problem = new Problem();
        $problem->add([
            'name' => 'A problem to check if it is automatically assigned user and group (1)',
            'content' => 'foo',
            'itilcategories_id' => $itilCategory->getID(),
        ]);
        $this->assertFalse($problem->isNewItem());
        $problem->getFromDB($problem->getID());
        $problemUser = new Problem_User();
        $groupProblem = new \group_Problem();
        $rows = $problemUser->find([
            'problems_id' => $problem->getID(),
            'users_id'    => 4, // tech
            'type'       => CommonITILActor::ASSIGN,
        ]);
        $this->assertCount(0, $rows);
        $rows = $groupProblem->find([
            'problems_id' => $problem->getID(),
            'groups_id'   => $group->getID(),
            'type'       => CommonITILActor::ASSIGN,
        ]);
        $this->assertCount(0, $rows);

        // check Entity::AUTO_ASSIGN_CATEGORY_HARDWARE assignment
        $entity->update([
            'id' => $entity->getID(),
            'auto_assign_mode' => \Entity::AUTO_ASSIGN_CATEGORY_HARDWARE,
        ]);

        $problem = new Problem();
        $problem->add([
            'name' => 'A problem to check if it is automatically assigned user and group (2)',
            'content' => 'foo',
            'itilcategories_id' => $itilCategory->getID(),
        ]);
        $this->assertFalse($problem->isNewItem());
        $problem->getFromDB($problem->getID());
        $problemUser = new Problem_User();
        $groupProblem = new \group_Problem();
        $rows = $problemUser->find([
            'problems_id' => $problem->getID(),
            'users_id'    => 4, // tech
            'type'       => CommonITILActor::ASSIGN,
        ]);
        $this->assertCount(0, $rows);
        $rows = $groupProblem->find([
            'problems_id' => $problem->getID(),
            'groups_id'   => $group->getID(),
            'type'       => CommonITILActor::ASSIGN,
        ]);
        $this->assertCount(0, $rows);
    }

    public function testGetTeamRoles(): void
    {
        $roles = Problem::getTeamRoles();
        $this->assertContains(CommonITILActor::ASSIGN, $roles);
        $this->assertContains(CommonITILActor::OBSERVER, $roles);
        $this->assertContains(CommonITILActor::REQUESTER, $roles);
    }

    public function testGetTeamRoleName(): void
    {
        $roles = Problem::getTeamRoles();
        foreach ($roles as $role) {
            $this->assertNotEmpty(Problem::getTeamRoleName($role));
        }
    }

    public function testSearchOptions()
    {
        $this->login();

        $last_followup_date = '2016-01-01 00:00:00';
        $last_task_date = '2017-01-01 00:00:00';
        $last_solution_date = '2018-01-01 00:00:00';

        $problem = new Problem();
        $problem_id = $problem->add(
            [
                'name'        => 'ticket title',
                'content'     => 'a description',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ]
        );

        $followup = new \ITILFollowup();
        $followup->keep_input_author = true;
        $followup->add([
            'itemtype'  => $problem::getType(),
            'items_id' => $problem_id,
            'content'    => 'followup content',
            'date'       => '2015-01-01 00:00:00',
        ]);

        $followup->add([
            'itemtype'  => $problem::getType(),
            'items_id' => $problem_id,
            'content'    => 'followup content',
            'date'       => '2015-02-01 00:00:00',
        ]);

        $task = new \ProblemTask();
        $this->assertGreaterThan(
            0,
            (int) $task->add([
                'problems_id'   => $problem_id,
                'content'      => 'A simple Task',
                'date'         => '2015-01-01 00:00:00',
            ])
        );

        $this->assertGreaterThan(
            0,
            (int) $task->add([
                'problems_id'   => $problem_id,
                'content'      => 'A simple Task',
                'date'         => $last_task_date,
            ])
        );

        $this->assertGreaterThan(
            0,
            (int) $task->add([
                'problems_id'   => $problem_id,
                'content'      => 'A simple Task',
                'date'         => '2016-01-01 00:00:00',
            ])
        );

        $solution = new \ITILSolution();
        $solution->keep_input_author = true;
        $this->assertGreaterThan(
            0,
            (int) $solution->add([
                'itemtype'  => $problem::getType(),
                'items_id' => $problem_id,
                'content'    => 'solution content',
                'date_creation' => '2017-01-01 00:00:00',
                'status' => 2,
            ])
        );

        $this->assertGreaterThan(
            0,
            (int) $followup->add([
                'itemtype'  => $problem::getType(),
                'items_id'  => $problem_id,
                'add_reopen'   => '1',
                'content'      => 'This is required',
                'date'         => $last_followup_date,
            ])
        );

        $this->assertGreaterThan(
            0,
            (int) $solution->add([
                'itemtype'  => $problem::getType(),
                'items_id' => $problem_id,
                'content'    => 'solution content',
                'date_creation' => $last_solution_date,
            ])
        );

        $criteria = [
            [
                'link' => 'AND',
                'field' => 2,
                'searchtype' => 'contains',
                'value' => $problem_id,
            ],
        ];
        $data   = \Search::getDatas($problem->getType(), ["criteria" => $criteria], [72,73,74]);
        $this->assertSame(1, $data['data']['totalcount']);
        $problem_with_so = $data['data']['rows'][0]['raw'];
        $this->assertEquals($problem_id, $problem_with_so['id']);
        $this->assertTrue(array_key_exists('ITEM_Problem_72', $problem_with_so));
        $this->assertEquals($last_followup_date, $problem_with_so['ITEM_Problem_72']);
        $this->assertTrue(array_key_exists('ITEM_Problem_73', $problem_with_so));
        $this->assertEquals($last_task_date, $problem_with_so['ITEM_Problem_73']);
        $this->assertTrue(array_key_exists('ITEM_Problem_74', $problem_with_so));
        $this->assertEquals($last_solution_date, $problem_with_so['ITEM_Problem_74']);
    }

    public function testShowFormNewItem(): void
    {
        // Arrange: prepare an empty problem
        $problem = new Problem();
        $problem->getEmpty();

        // Act: render form for a new problem
        $this->login();
        ob_start();
        $problem->showForm($problem->getID());
        $html = ob_get_clean();

        // Assert: make sure some html was generated
        $this->assertNotEmpty($html);
    }

    public function testShowFormFromItemUsesItemEntity(): void
    {
        // Arrange: an asset in a sub-entity, while the current (default)
        // session entity is its parent entity
        $this->login('glpi', 'glpi');

        $root_entity = $this->getTestRootEntity(only_id: true);
        $item_entity = getItemByTypeName('Entity', '_test_child_2', true);
        $computer = $this->createItem(Computer::class, [
            'name'        => 'A computer used to create a problem from item',
            'entities_id' => $item_entity,
        ]);

        // Active entity is the parent entity (with access to its sub-entities),
        // which is not the same as the asset's own entity
        $this->assertTrue(Session::changeActiveEntities($root_entity, true));

        $problem = new Problem();
        $problem->getEmpty();

        // Act: render form for a new problem created from the asset
        ob_start();
        $problem->showForm($problem->getID(), [
            '_add_fromitem' => true,
            'itemtype'      => Computer::class,
            'items_id'      => [Computer::class => [$computer->getID()]],
        ]);
        ob_get_clean();

        // Assert: the problem entity follows the asset entity, not the
        // currently active session entity
        $this->assertEquals($item_entity, (int) $problem->fields['entities_id']);
        $this->assertNotEquals($root_entity, (int) $problem->fields['entities_id']);
    }

    public function testShowFormFromItemIgnoresInaccessibleItemEntity(): void
    {
        // Arrange: an asset in an entity the current session has no access to
        $this->login('glpi', 'glpi');

        $item_entity = getItemByTypeName('Entity', '_test_child_2', true);
        $computer = $this->createItem(Computer::class, [
            'name'        => 'A computer in an entity the session cannot access',
            'entities_id' => $item_entity,
        ]);

        $active_entity = getItemByTypeName('Entity', '_test_child_1', true);
        // Restrict the active session to a sibling entity only (no access to
        // the asset's entity, even though the user's profile is recursive
        // from a common ancestor)
        $this->assertTrue(Session::changeActiveEntities($active_entity, false));

        $problem = new Problem();
        $problem->getEmpty();

        // Act: render form for a new problem created from the (inaccessible) asset
        ob_start();
        $problem->showForm($problem->getID(), [
            '_add_fromitem' => true,
            'itemtype'      => Computer::class,
            'items_id'      => [Computer::class => [$computer->getID()]],
        ]);
        ob_get_clean();

        // Assert: the problem falls back to the active session entity, the
        // asset entity is NOT used since the session has no access to it
        $this->assertEquals($active_entity, (int) $problem->fields['entities_id']);
        $this->assertNotEquals($item_entity, (int) $problem->fields['entities_id']);
    }

    public function testShowFormClosedItem(): void
    {
        // Arrange: prepare an empty change
        $problem = $this->createItem(Problem::class, [
            'name'        => "My problem",
            'content'     => "My description",
            'entities_id' => $this->getTestRootEntity(only_id: true),
            'status'      => CommonITILObject::CLOSED,
        ]);

        // Act: render form for a new change
        $this->login();
        ob_start();
        $problem->showForm($problem->getID());
        $html = ob_get_clean();

        // Assert: make sure some html was generated and no errors were thrown
        $this->assertNotEmpty($html);
    }

    public static function canAddDocumentProvider(): iterable
    {
        yield [
            'profilerights' => [
                'followup' => 0,
                'problem'  => 0,
                'document' => 0,
            ],
            'expected' => false,
        ];

        yield [
            'profilerights' => [
                'followup' => \ITILFollowup::ADDMYTICKET,
                'problem'  => 0,
                'document' => 0,
            ],
            'expected' => true,
        ];

        yield [
            'profilerights' => [
                'followup' => 0,
                'problem'  => UPDATE,
                'document' => 0,
            ],
            'expected' => false,
        ];

        yield [
            'profilerights' => [
                'followup' => 0,
                'problem'  => 0,
                'document' => CREATE,
            ],
            'expected' => false,
        ];

        yield [
            'profilerights' => [
                'followup' => \ITILFollowup::ADDMYTICKET,
                'problem'  => UPDATE,
                'document' => 0,
            ],
            'expected' => true,
        ];

        yield [
            'profilerights' => [
                'followup' => \ITILFollowup::ADDMYTICKET,
                'problem'  => 0,
                'document' => CREATE,
            ],
            'expected' => true,
        ];

        yield [
            'profilerights' => [
                'followup' => 0,
                'problem'  => CREATE,
                'document' => CREATE,
            ],
            'expected' => false,
        ];
    }

    #[DataProvider('canAddDocumentProvider')]
    public function testCanAddDocument(array $profilerights, bool $expected): void
    {
        global $DB;

        foreach ($profilerights as $right => $value) {
            $this->assertTrue($DB->update(
                'glpi_profilerights',
                ['rights' => $value],
                [
                    'profiles_id'  => 4,
                    'name'         => $right,
                ]
            ));
        }

        $this->login();

        $problem = $this->createItem(Problem::class, [
            'name' => 'Problem Test',
            'content' => 'Problem content',
            '_actors' => [
                'requester' => [
                    [
                        'itemtype'  => 'User',
                        'items_id'  => Session::getLoginUserID(),
                    ],
                ],
            ],
        ]);

        $input = ['itemtype' => Problem::class, 'items_id' => $problem->getID()];
        $doc = new \Document();
        $this->assertEquals($expected, $doc->can(-1, CREATE, $input));
    }

    public function testClosedProblemWithObserverStatus()
    {
        $this->login('glpi', 'glpi');

        $tech_user = getItemByTypeName(User::class, 'tech');
        $glpi_user = getItemByTypeName(User::class, 'glpi');

        $problem = $this->createItem(
            Problem::class,
            [
                'name' => 'Problem',
                'content' => 'Content of the problem',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                '_actors' => [
                    'requester' => [
                        [
                            'items_id' => $glpi_user->getID(),
                            'itemtype' => 'User',
                        ],
                    ],
                    'assign' => [
                        [
                            'items_id' => $tech_user->getID(),
                            'itemtype' => 'User',
                        ],
                    ],
                ],
            ]
        );

        $user_problem = new Problem_User();
        $this->assertTrue(
            $user_problem->getFromDBByCrit([
                'problems_id' => $problem->getID(),
                'users_id' => $glpi_user->getID(),
                'type' => CommonITILActor::REQUESTER,
            ])
        );
        $this->assertTrue(
            $user_problem->getFromDBByCrit([
                'problems_id' => $problem->getID(),
                'users_id' => $tech_user->getID(),
                'type' => CommonITILActor::ASSIGN,
            ])
        );

        $this->createItem(
            \ITILSolution::class,
            [
                'itemtype' => Problem::class,
                'items_id' => $problem->getID(),
                'content' => 'Solution content',
            ]
        );

        $this->assertTrue($problem->getFromDB($problem->getID()));
        $this->assertEquals(Problem::SOLVED, $problem->fields['status']);
        $this->updateItem(
            Problem::class,
            $problem->getID(),
            [
                'status' => Problem::OBSERVED,
            ]
        );

        $this->createItem(
            \ITILFollowup::class,
            [
                'itemtype' => Problem::class,
                'items_id' => $problem->getID(),
                'content' => 'Followup content',
                'add_reopen' => 1,
            ],
            ['add_reopen']
        );

        $solution = new \ITILSolution();
        $this->assertTrue(
            $solution->getFromDBByCrit([
                'itemtype' => Problem::class,
                'items_id' => $problem->getID(),
                'status' => \CommonITILValidation::REFUSED,
            ])
        );
        $this->assertTrue($problem->getFromDB($problem->getID()));
        $this->assertEquals(Problem::ASSIGNED, $problem->fields['status']);

        $this->createItem(
            \ITILSolution::class,
            [
                'itemtype' => Problem::class,
                'items_id' => $problem->getID(),
                'content' => 'Solution content',
            ]
        );

        $this->assertTrue($problem->getFromDB($problem->getID()));
        $this->assertEquals(Problem::SOLVED, $problem->fields['status']);
        $this->updateItem(
            Problem::class,
            $problem->getID(),
            [
                'status' => Problem::OBSERVED,
            ]
        );

        $this->createItem(
            \ITILFollowup::class,
            [
                'itemtype' => Problem::class,
                'items_id' => $problem->getID(),
                'content' => 'Followup content',
                'add_close' => 1,
            ],
            ['add_close']
        );

        $solution = new \ITILSolution();
        $this->assertTrue(
            $solution->getFromDBByCrit([
                'itemtype' => Problem::class,
                'items_id' => $problem->getID(),
                'status' => \CommonITILValidation::ACCEPTED,
            ])
        );

        $this->assertTrue($problem->getFromDB($problem->getID()));
        $this->assertEquals(Problem::CLOSED, $problem->fields['status']);
    }

    // test with param _users_id_requester e.g in user profile
    // The user must be the requester
    public function testCreateProblemFromUser()
    {
        $this->login();

        $user_id = getItemByTypeName(User::class, 'glpi', true);

        $problems_id = $this->createItem(Problem::class, [
            'name'        => 'Problem created from the user profile',
            'content'     => 'Hello world',
            'entities_id' => $this->getTestRootEntity(true),
            '_users_id_requester' => $user_id,
        ])->getID();

        $problem = new Problem();
        $this->assertTrue($problem->getFromDB($problems_id));

        $problem_user = new Problem_User();
        $found = $problem_user->find([
            'problems_id' => $problems_id,
            'users_id'   => $user_id,
            'type'       => CommonITILActor::REQUESTER, // user is _users_id_requester
        ]);

        $this->assertCount(1, $found);
    }

    public function testTitleIsTruncatedTo255Characters(): void
    {
        $this->login();

        $problem = $this->createItem(Problem::class, [
            'name'        => str_repeat('a', 300),
            'content'     => 'Hello world',
            'entities_id' => $this->getTestRootEntity(true),
        ], ['name']);

        $this->assertSame(255, mb_strlen($problem->fields['name']));
    }

    public function testGetListForItemRestrictWithoutReadAll(): void
    {
        global $DB;

        $this->login();
        $users_id = Session::getLoginUserID();
        $other_users_id = getItemByTypeName(User::class, 'normal', true);
        $entities_id = $this->getTestRootEntity(true);

        $computer = $this->createItem(Computer::class, [
            'name'        => __FUNCTION__,
            'entities_id' => $entities_id,
        ]);

        $cases = [
            'requester' => ['_users_id_requester' => $users_id, 'users_id_recipient' => $other_users_id],
            'observer'  => ['_users_id_observer' => $users_id, 'users_id_recipient' => $other_users_id],
            'assigned'  => ['_users_id_assign' => $users_id, 'users_id_recipient' => $other_users_id],
            'recipient' => ['users_id_recipient' => $users_id],
            'other'     => ['_users_id_observer' => $other_users_id, 'users_id_recipient' => $other_users_id],
        ];
        $ids = [];
        foreach ($cases as $case => $input) {
            $item = $this->createItem(Problem::class, $input + [
                'name'              => __FUNCTION__ . ' ' . $case,
                'content'           => __FUNCTION__,
                'entities_id'       => $entities_id,
                '_skip_auto_assign' => true,
            ], ['content']);
            $this->createItem(Item_Problem::class, [
                'problems_id' => $item->getID(),
                'itemtype'    => Computer::class,
                'items_id'    => $computer->getID(),
            ]);
            $ids[$case] = $item->getID();
        }

        $get_listed_ids = static function () use ($DB, $computer): array {
            $criteria = Problem::getCommonCriteria();
            $criteria['WHERE'] = Problem::getListForItemRestrict($computer) + getEntitiesRestrictCriteria(Problem::getTable());
            return array_column(iterator_to_array($DB->request($criteria), false), 'id');
        };

        $_SESSION['glpiactiveprofile'][Problem::$rightname] = Problem::READMY;
        $this->assertEqualsCanonicalizing(
            [$ids['requester'], $ids['observer'], $ids['assigned'], $ids['recipient']],
            $get_listed_ids()
        );

        $_SESSION['glpiactiveprofile'][Problem::$rightname] = Problem::READMY | Problem::READALL;
        $this->assertEqualsCanonicalizing(array_values($ids), $get_listed_ids());
    }

    public function testCreateFromTicketWithUnknownLinkedItemtype(): void
    {
        global $DB;

        $this->login();
        $entity_id = $this->getTestRootEntity(true);

        $ticket = $this->createItem(Ticket::class, [
            'name'        => __FUNCTION__,
            'content'     => __FUNCTION__,
            'entities_id' => $entity_id,
        ]);
        $computer = $this->createItem(Computer::class, [
            'name'        => __FUNCTION__,
            'entities_id' => $entity_id,
        ]);
        $this->createItem(Item_Ticket::class, [
            'tickets_id' => $ticket->getID(),
            'itemtype'   => Computer::class,
            'items_id'   => $computer->getID(),
        ]);
        // Relation kept by the Formcreator migration, whose itemtype no longer exists
        $DB->insert(Item_Ticket::getTable(), [
            'tickets_id' => $ticket->getID(),
            'itemtype'   => 'PluginFormcreatorFormAnswer',
            'items_id'   => 1,
        ]);

        $problem = $this->createItem(Problem::class, [
            'name'        => __FUNCTION__,
            'content'     => __FUNCTION__,
            'entities_id' => $entity_id,
            '_tickets_id' => $ticket->getID(),
        ]);

        // Only the valid linked item is copied
        $links = iterator_to_array($DB->request([
            'SELECT' => ['itemtype', 'items_id'],
            'FROM'   => Item_Problem::getTable(),
            'WHERE'  => ['problems_id' => $problem->getID()],
        ]), false);
        $this->assertSame([['itemtype' => Computer::class, 'items_id' => $computer->getID()]], $links);
    }

    /**
     * @return iterable<string, array{problem_right: int, expected_status: int}>
     */
    public static function protectedFieldsOnAddProvider(): iterable
    {
        // CREATE without UPDATE (assign right is UPDATE for problems): status is ignored
        yield 'without update' => [
            'problem_right'   => CREATE | READ,
            'expected_status' => CommonITILObject::INCOMING,
        ];
        // UPDATE right: status is kept, as for an update
        yield 'with update' => [
            'problem_right'   => CREATE | READ | UPDATE,
            'expected_status' => CommonITILObject::SOLVED,
        ];
    }

    #[DataProvider('protectedFieldsOnAddProvider')]
    public function testCannotForceProtectedFieldsOnAdd(int $problem_right, int $expected_status): void
    {
        $this->login();
        $_SESSION['glpiactiveprofile'][Problem::$rightname] = $problem_right;

        $problem = $this->createItem(
            Problem::class,
            [
                'name'        => __FUNCTION__,
                'content'     => 'test content',
                'entities_id' => $this->getTestRootEntity(true),
                'status'      => CommonITILObject::SOLVED,
            ],
            ['status']
        );

        $this->assertEquals($expected_status, $problem->fields['status']);

        // the creation form offers the status only if it can be defined
        $new_problem = new Problem();
        $new_problem->getEmpty();
        ob_start();
        $new_problem->showForm($new_problem->getID());
        $crawler = new Crawler(ob_get_clean());

        $can_define_status = $expected_status === CommonITILObject::SOLVED;
        $this->assertCount($can_define_status ? 1 : 0, $crawler->filter('#itil-data select[name=status]'));
        $this->assertCount($can_define_status ? 0 : 1, $crawler->filter('#itil-data input[type=hidden][name=status]'));
    }
}
