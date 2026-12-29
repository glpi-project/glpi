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

use Change;
use Change_Item;
use Change_User;
use ChangeValidation;
use CommonITILActor;
use CommonITILObject;
use CommonITILValidation;
use Computer;
use Glpi\Tests\DbTestCase;
use Item_Ticket;
use PHPUnit\Framework\Attributes\DataProvider;
use Session;
use Symfony\Component\DomCrawler\Crawler;
use Ticket;
use User;

/* Test for inc/change.class.php */

class ChangeTest extends DbTestCase
{
    public function testAssignFromCategory()
    {
        $this->login('glpi', 'glpi');
        $entity = new \Entity();
        $entityId = $entity->import([
            'name' => 'an entity configured to check change auto assignation of user ad group',
            'entities_id' => 0,
            'level' => 1,
            'auto_assign_mode' => \Entity::CONFIG_NEVER,
        ]);

        $this->assertFalse($entity->isNewID($entityId));
        $entity->getFromDB($entityId);
        $this->assertEquals(\Entity::CONFIG_NEVER, (int) $entity->fields['auto_assign_mode']);

        // Login again to acess the new entity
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

        $change = new Change();
        $change->add([
            'name' => 'A change to check if it is not automatically assigned user and group',
            'content' => 'foo',
            'itilcategories_id' => $itilCategory->getID(),
        ]);
        $this->assertFalse($change->isNewItem());
        $change->getFromDB($change->getID());
        $changeUser = new Change_User();
        $changeGroup = new \Change_Group();
        $rows = $changeUser->find([
            'changes_id' => $change->getID(),
            'type'       => CommonITILActor::ASSIGN,
        ]);
        $this->assertCount(0, $rows);
        $rows = $changeGroup->find([
            'changes_id' => $change->getID(),
            'type'       => CommonITILActor::ASSIGN,
        ]);

        // check Entity::AUTO_ASSIGN_HARDWARE_CATEGORY assignment
        $entity->update([
            'id' => $entity->getID(),
            'auto_assign_mode' => \Entity::AUTO_ASSIGN_HARDWARE_CATEGORY,
        ]);

        $change = new Change();
        $change->add([
            'name' => 'A change to check if it is automatically assigned user and group (1)',
            'content' => 'foo',
            'itilcategories_id' => $itilCategory->getID(),
        ]);
        $this->assertFalse($change->isNewItem());
        $change->getFromDB($change->getID());
        $changeUser = new Change_User();
        $changeGroup = new \Change_Group();
        $rows = $changeUser->find([
            'changes_id' => $change->getID(),
            'users_id'   => 4, // Tech
            'type'       => CommonITILActor::ASSIGN,
        ]);
        $this->assertCount(0, $rows);
        $rows = $changeGroup->find([
            'changes_id' => $change->getID(),
            'groups_id'  => $group->getID(),
            'type'       => CommonITILActor::ASSIGN,
        ]);

        // check Entity::AUTO_ASSIGN_CATEGORY_HARDWARE assignment
        $entity->update([
            'id' => $entity->getID(),
            'auto_assign_mode' => \Entity::AUTO_ASSIGN_CATEGORY_HARDWARE,
        ]);

        $change = new Change();
        $change->add([
            'name' => 'A change to check if it is automatically assigned user and group (2)',
            'content' => 'foo',
            'itilcategories_id' => $itilCategory->getID(),
        ]);
        $this->assertFalse($change->isNewItem());
        $change->getFromDB($change->getID());
        $changeUser = new Change_User();
        $changeGroup = new \Change_Group();
        $rows = $changeUser->find([
            'changes_id' => $change->getID(),
            'users_id'   => 4, // Tech
            'type'       => CommonITILActor::ASSIGN,
        ]);
        $this->assertCount(0, $rows);
        $rows = $changeGroup->find([
            'changes_id' => $change->getID(),
            'groups_id'  => $group->getID(),
            'type'       => CommonITILActor::ASSIGN,
        ]);
        $this->assertCount(0, $rows);
    }

    public function testGetTeamRoles(): void
    {
        $roles = Change::getTeamRoles();
        $this->assertContains(CommonITILActor::ASSIGN, $roles);
        $this->assertContains(CommonITILActor::OBSERVER, $roles);
        $this->assertContains(CommonITILActor::REQUESTER, $roles);
    }

    public function testGetTeamRoleName(): void
    {
        $roles = Change::getTeamRoles();
        foreach ($roles as $role) {
            $this->assertNotEmpty(Change::getTeamRoleName($role));
        }
    }

    public function testAutomaticStatusChange()
    {
        $this->login();
        // Create a change
        $change = new Change();
        $changes_id = $change->add([
            'name' => "test automatic status change",
            'content' => "test automatic status change",
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);

        // Initial status is new (incoming)
        $this->assertSame(CommonITILObject::INCOMING, $change->fields['status']);

        $change->update([
            'id' => $changes_id,
            '_itil_assign' => [
                '_type' => "user",
                'users_id' => getItemByTypeName('User', TU_USER, true),
            ],
        ]);
        $test_users_id = getItemByTypeName('User', TU_USER, true);
        $this->assertGreaterThan(0, $test_users_id);

        // Verify user was assigned and status doesn't change
        $change->loadActors();
        $this->assertSame(1, $change->countUsers(CommonITILActor::ASSIGN));
        $this->assertSame(CommonITILObject::INCOMING, $change->fields['status']);

        // Change status to accepted
        $change->update([
            'id' => $changes_id,
            'status' => CommonITILObject::ACCEPTED,
        ]);
        // Unassign change and expect the status to stay accepted
        $change_user = new Change_User();
        $change_user->deleteByCriteria([
            'changes_id' => $changes_id,
            'type' => CommonITILActor::ASSIGN,
            'users_id' => getItemByTypeName('User', TU_USER, true),
        ]);
        $change->getFromDB($changes_id);
        $this->assertSame(0, $change->countUsers(CommonITILActor::ASSIGN));
        $this->assertSame(CommonITILObject::ACCEPTED, $change->fields['status']);
    }

    public function testAddAdditionalActorsDuplicated()
    {
        $this->login();
        $change = new Change();
        $changes_id = $change->add([
            'name'           => "test add additional actors duplicated",
            'content'        => "test add additional actors duplicated",
        ]);
        $this->assertGreaterThan(0, $changes_id);

        $users_id = getItemByTypeName('User', TU_USER, true);

        $result = $change->update([
            'id'                       => $changes_id,
            '_additional_requesters'   => [
                [
                    'users_id' => $users_id,
                    'use_notification'  => 0,
                ],
            ],
        ]);
        $this->assertTrue($result);

        $result = $change->update([
            'id'                       => $changes_id,
            '_additional_requesters'   => [
                [
                    'users_id' => $users_id,
                    'use_notification'  => 0,
                ],
            ],
        ]);
        $this->assertTrue($result);
    }

    public function testInitialStatus()
    {
        $this->login();
        $change = new Change();
        $changes_id = $change->add([
            'name' => "test initial status",
            'content' => "test initial status",
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            '_users_id_assign' => getItemByTypeName('User', TU_USER, true),
        ]);
        $this->assertGreaterThan(0, $changes_id);
        // Even when automatically assigning a user, the initial status should be set to New
        $this->assertSame(CommonITILObject::INCOMING, $change->fields['status']);
    }

    public function testStatusWhenSolutionIsRefused()
    {
        $this->login();
        $change = new Change();
        $changes_id = $change->add([
            'name' => "test initial status",
            'content' => "test initial status",
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            '_users_id_assign' => getItemByTypeName('User', TU_USER, true),
            'status'    => CommonITILObject::SOLVED,
        ]);
        $this->assertGreaterThan(0, $changes_id);

        $followup = new \ITILFollowup();
        $followup_id = $followup->add([
            'itemtype' => 'Change',
            'items_id' => $changes_id,
            'users_id' => getItemByTypeName('User', TU_USER, true),
            'users_id_editor' => getItemByTypeName('User', TU_USER, true),
            'content' => 'Test followup content',
            'requesttypes_id' => 1,
            'timeline_position' => CommonITILObject::TIMELINE_LEFT,
            'add_reopen' => '',
        ]);
        $this->assertGreaterThan(0, $followup_id);

        $item = $change->getById($changes_id);
        $this->assertSame(CommonITILObject::INCOMING, $item->fields['status']);
    }

    public function testSearchOptions()
    {
        $this->login();

        $last_followup_date = '2016-01-01 00:00:00';
        $last_task_date = '2017-01-01 00:00:00';
        $last_solution_date = '2018-01-01 00:00:00';

        $change = new Change();
        $change_id = $change->add(
            [
                'name'        => 'ticket title',
                'content'     => 'a description',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ]
        );

        $followup = new \ITILFollowup();
        $followup->keep_input_author = true;
        $followup->add([
            'itemtype'  => $change::getType(),
            'items_id' => $change_id,
            'content'    => 'followup content',
            'date'       => '2015-01-01 00:00:00',
        ]);

        $followup->add([
            'itemtype'  => $change::getType(),
            'items_id' => $change_id,
            'content'    => 'followup content',
            'date'       => '2015-02-01 00:00:00',
        ]);

        $task = new \ChangeTask();
        $this->assertGreaterThan(
            0,
            (int) $task->add([
                'changes_id'   => $change_id,
                'content'      => 'A simple Task',
                'date'         => '2015-01-01 00:00:00',
            ])
        );

        $this->assertGreaterThan(
            0,
            (int) $task->add([
                'changes_id'   => $change_id,
                'content'      => 'A simple Task',
                'date'         => $last_task_date,
            ])
        );

        $this->assertGreaterThan(
            0,
            (int) $task->add([
                'changes_id'   => $change_id,
                'content'      => 'A simple Task',
                'date'         => '2016-01-01 00:00:00',
            ])
        );

        $solution = new \ITILSolution();
        $solution->keep_input_author = true;
        $this->assertGreaterThan(
            0,
            (int) $solution->add([
                'itemtype'  => $change::getType(),
                'items_id' => $change_id,
                'content'    => 'solution content',
                'date_creation' => '2017-01-01 00:00:00',
                'status' => 2,
            ])
        );

        $this->assertGreaterThan(
            0,
            (int) $followup->add([
                'itemtype'  => $change::getType(),
                'items_id'  => $change_id,
                'add_reopen'   => '1',
                'content'      => 'This is required',
                'date'         => $last_followup_date,
            ])
        );

        $this->assertGreaterThan(
            0,
            (int) $solution->add([
                'itemtype'  => $change::getType(),
                'items_id' => $change_id,
                'content'    => 'solution content',
                'date_creation' => $last_solution_date,
            ])
        );

        $criteria = [
            [
                'link' => 'AND',
                'field' => 2,
                'searchtype' => 'contains',
                'value' => $change_id,
            ],
        ];
        $data   = \Search::getDatas($change->getType(), ["criteria" => $criteria], [72,73,74]);
        $this->assertSame(1, $data['data']['totalcount']);
        $change_with_so = $data['data']['rows'][0]['raw'];
        $this->assertEquals($change_id, $change_with_so['id']);
        $this->assertTrue(array_key_exists('ITEM_Change_72', $change_with_so));
        $this->assertEquals($last_followup_date, $change_with_so['ITEM_Change_72']);
        $this->assertTrue(array_key_exists('ITEM_Change_73', $change_with_so));
        $this->assertEquals($last_task_date, $change_with_so['ITEM_Change_73']);
        $this->assertTrue(array_key_exists('ITEM_Change_74', $change_with_so));
        $this->assertEquals($last_solution_date, $change_with_so['ITEM_Change_74']);
    }

    public function testCentralChangeValidationList()
    {
        $this->login();
        $users_id = getItemByTypeName('User', TU_USER, true);

        // create change
        $change = $this->createItem('Change', [
            'name'         => 'test change',
            'content'      => '<p>test content</p>',
            'entities_id'  => getItemByTypeName('Entity', '_test_child_2', true),
        ]);

        // create change validation
        $this->createItem('ChangeValidation', [
            'changes_id'        => $change->getID(),
            'items_id_target'   => $users_id,
            'itemtype_target'   => User::class,
        ]);

        ob_start();
        Change::showCentralList(0, 'tovalidate', false);
        $output = ob_get_clean();
        $this->assertStringContainsString("Your changes to approve <span class='primary-bg primary-fg count'>1</span>", $output);
        $this->assertMatchesRegularExpression("/href='\/front\/change.form.php\?id=" . $change->getID() . "[^']+'>/", $output);

        // login as tech to check if the change validation is not shown
        $this->login('tech', 'tech');

        ob_start();
        Change::showCentralList(0, 'tovalidate', false);
        $output = ob_get_clean();
        $this->assertStringNotContainsString("Your changes to approve", $output);
    }

    public function testShowFormNewItem(): void
    {
        // Arrange: prepare an empty change
        $change = new Change();
        $change->getEmpty();

        // Act: render form for a new change
        $this->login();
        ob_start();
        $change->showForm($change->getID());
        $html = ob_get_clean();

        // Assert: make sure some html was generated
        $this->assertNotEmpty($html);

        // Assert: the approval request field is displayed
        $crawler = new Crawler($html);
        $this->assertCount(1, $crawler->filter('#itil-data input[name="_add_validation"]'));
        $this->assertCount(1, $crawler->filter('#itil-data select[name="_validation_targets[0][validatortype]"]'));
    }

    public function testShowFormFromItemUsesItemEntity(): void
    {
        // Arrange: an asset in a sub-entity, while the current (default)
        // session entity is its parent entity
        $this->login('glpi', 'glpi');

        $root_entity = $this->getTestRootEntity(only_id: true);
        $item_entity = getItemByTypeName('Entity', '_test_child_2', true);
        $computer = $this->createItem(Computer::class, [
            'name'        => 'A computer used to create a change from item',
            'entities_id' => $item_entity,
        ]);

        // Active entity is the parent entity (with access to its sub-entities),
        // which is not the same as the asset's own entity
        $this->assertTrue(Session::changeActiveEntities($root_entity, true));

        $change = new Change();
        $change->getEmpty();

        // Act: render form for a new change created from the asset
        ob_start();
        $change->showForm($change->getID(), [
            '_add_fromitem' => true,
            'itemtype'      => Computer::class,
            'items_id'      => [Computer::class => [$computer->getID()]],
        ]);
        ob_get_clean();

        // Assert: the change entity follows the asset entity, not the
        // currently active session entity
        $this->assertEquals($item_entity, (int) $change->fields['entities_id']);
        $this->assertNotEquals($root_entity, (int) $change->fields['entities_id']);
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

        $change = new Change();
        $change->getEmpty();

        // Act: render form for a new change created from the (inaccessible) asset
        ob_start();
        $change->showForm($change->getID(), [
            '_add_fromitem' => true,
            'itemtype'      => Computer::class,
            'items_id'      => [Computer::class => [$computer->getID()]],
        ]);
        ob_get_clean();

        // Assert: the change falls back to the active session entity, the
        // asset entity is NOT used since the session has no access to it
        $this->assertEquals($active_entity, (int) $change->fields['entities_id']);
        $this->assertNotEquals($item_entity, (int) $change->fields['entities_id']);
    }

    public function testShowFormClosedItem(): void
    {
        // Arrange: prepare an empty change
        $change = $this->createItem(Change::class, [
            'name'        => "My change",
            'content'     => "My description",
            'entities_id' => $this->getTestRootEntity(only_id: true),
            'status'      => CommonITILObject::CLOSED,
        ]);

        // Act: render form for a new change
        $this->login();
        ob_start();
        $change->showForm($change->getID());
        $html = ob_get_clean();

        // Assert: make sure some html was generated and no errors were thrown
        $this->assertNotEmpty($html);
    }

    public function testShowFormWithoutUpdateRight(): void
    {
        $this->login();
        $change = $this->createItem(Change::class, [
            'name'        => __FUNCTION__,
            'content'     => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);

        // Observer profile: READALL without UPDATE, any input would be dropped on save
        $this->login('normal', 'normal');
        $this->assertFalse($change->can($change->getID(), UPDATE));
        $this->assertTrue($change->can($change->getID(), READ));

        ob_start();
        $change->showForm($change->getID());
        $crawler = new Crawler(ob_get_clean());

        $this->assertNotNull($crawler->filter('#itil-data select[name=itilcategories_id]')->attr('disabled'));
        $this->assertNotNull($crawler->filter('#itil-data select[name=urgency]')->attr('disabled'));
        $this->assertCount(0, $crawler->filter('.edit-timeline-item'));
    }

    public static function canAddDocumentProvider(): iterable
    {
        yield [
            'profilerights' => [
                'followup' => 0,
                'change'   => 0,
                'document' => 0,
            ],
            'expected' => false,
        ];

        yield [
            'profilerights' => [
                'followup' => \ITILFollowup::ADDMYTICKET,
                'change'   => 0,
                'document' => 0,
            ],
            'expected' => true,
        ];

        yield [
            'profilerights' => [
                'followup' => 0,
                'change'   => UPDATE,
                'document' => 0,
            ],
            'expected' => false,
        ];

        yield [
            'profilerights' => [
                'followup' => 0,
                'change'   => 0,
                'document' => CREATE,
            ],
            'expected' => false,
        ];

        yield [
            'profilerights' => [
                'followup' => \ITILFollowup::ADDMYTICKET,
                'change'   => UPDATE,
                'document' => 0,
            ],
            'expected' => true,
        ];

        yield [
            'profilerights' => [
                'followup' => \ITILFollowup::ADDMYTICKET,
                'change'   => 0,
                'document' => CREATE,
            ],
            'expected' => true,
        ];

        yield [
            'profilerights' => [
                'followup' => 0,
                'change'   => CREATE,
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

        $change = $this->createItem(Change::class, [
            'name' => 'Change Test',
            'content' => 'Change content',
            '_actors' => [
                'requester' => [
                    [
                        'itemtype'  => 'User',
                        'items_id'  => Session::getLoginUserID(),
                    ],
                ],
            ],
        ]);

        $input = ['itemtype' => Change::class, 'items_id' => $change->getID()];
        $doc = new \Document();
        $this->assertEquals($expected, $doc->can(-1, CREATE, $input));
    }

    // test with param _users_id_requester e.g in user profile
    // The user must be the requester
    public function testCreateChangeFromUser()
    {
        $this->login();

        $user_id = getItemByTypeName(User::class, 'glpi', true);

        $changes_id = $this->createItem(Change::class, [
            'name'        => 'Change created from the user profile',
            'content'     => 'Hello world',
            'entities_id' => $this->getTestRootEntity(true),
            '_users_id_requester' => $user_id,
        ])->getID();

        $change = new Change();
        $this->assertTrue($change->getFromDB($changes_id));

        $changes_user = new Change_User();
        $found = $changes_user->find([
            'changes_id' => $changes_id,
            'users_id'   => $user_id,
            'type'       => CommonITILActor::REQUESTER, // user is _users_id_requester
        ]);

        $this->assertCount(1, $found);
    }

    public function testCreateChangeFromTicket()
    {
        // ensure change created from ticket displays
        // ticket information
        $options = [
            "tickets_id" => "1",
            "_target" => "/front/change.form.php",
            "id" => "0",
            "withtemplate" => 0,
        ];
        $change = new Change();
        $change->getEmpty();

        $this->login();
        ob_start();
        $change->showForm($change->getID(), $options);
        $html = ob_get_clean();

        $this->assertNotEmpty($html);
        $this->assertStringContainsString("_ticket01", $html);
        $this->assertStringContainsString("Content for ticket _ticket01", $html);
    }

    public function testCreateChangeFromProblem()
    {
        // ensure change created from problem displays
        // problem information
        $options = [
            "problems_id" => "1",
            "_target" => "/front/change.form.php",
            "id" => "0",
            "withtemplate" => 0,
        ];
        $change = new Change();
        $change->getEmpty();

        $this->login();
        ob_start();
        $change->showForm($change->getID(), $options);
        $html = ob_get_clean();

        $this->assertNotEmpty($html);
        $this->assertStringContainsString("_problem01", $html);
        $this->assertStringContainsString("Content for problem _problem01", $html);

    }

    public function testChangeFromTicketSetCatecory()
    {
        $options = [
            "tickets_id" => "1",
            "_target" => "/front/change.form.php",
            "id" => "0",
            "withtemplate" => 0,
        ];
        $change = new Change();
        $change->getEmpty();

        $this->login();
        // User input done before changing catecory or other page reload
        $_SESSION["saveInput"][Change::class]['content'] = "New test content";
        ob_start();
        $change->showForm($change->getID(), $options);
        $html = ob_get_clean();

        $this->assertNotEmpty($html);
        $this->assertStringContainsString("_ticket01", $html);
        $this->assertStringContainsString("New test content", $html);
    }

    public function testChangeFromProblemCatecoryReload(): void
    {
        $options = [
            "problems_id" => "1",
            "_target" => "/front/change.form.php",
            "id" => "0",
            "withtemplate" => 0,
        ];
        $change = new Change();
        $change->getEmpty();

        $this->login();
        ob_start();
        // User input done before changing catecory or other page reload
        $_SESSION["saveInput"][Change::class]['content'] = "New test content";
        $change->showForm($change->getID(), $options);
        $html = ob_get_clean();

        $this->assertNotEmpty($html);
        $this->assertStringContainsString("_problem01", $html);
        $this->assertStringNotContainsString("Content for problem _problem01", $html);
        $this->assertStringContainsString("New test content", $html);
    }



    public function testTitleIsTruncatedTo255Characters(): void
    {
        $this->login();

        $change = $this->createItem(Change::class, [
            'name'        => str_repeat('a', 300),
            'content'     => 'Hello world',
            'entities_id' => $this->getTestRootEntity(true),
        ], ['name']);

        $this->assertSame(255, mb_strlen($change->fields['name']));
    }

    public function testCronSurveyCreation(): void
    {
        $this->login();

        $root_entity_id    = $this->getTestRootEntity(true);
        $child_1_entity_id = getItemByTypeName('Entity', '_test_child_1', true);
        $child_2_entity_id = getItemByTypeName('Entity', '_test_child_2', true);

        $twelve_hours_ago = date("Y-m-d H:i:s", strtotime('-12 hours'));
        $six_hours_ago    = date("Y-m-d H:i:s", strtotime('-6 hours'));
        $four_hours_ago   = date("Y-m-d H:i:s", strtotime('-4 hours'));
        $two_hours_ago    = date("Y-m-d H:i:s", strtotime('-2 hours'));

        $this->updateItem(
            \Entity::class,
            0,
            [
                'inquest_config_change' => 1, // GLPI native survey
                'inquest_rate_change'   => 100, // always generate a survey for closed changes
                'inquest_delay_change'  => 0, // instant survey generation
            ]
        );
        foreach ([$root_entity_id, $child_1_entity_id] as $entity_id) {
            $this->updateItem(
                \Entity::class,
                $entity_id,
                [
                    'inquest_config_change' => \Entity::CONFIG_PARENT, // inherits
                ]
            );
        }
        $this->updateItem(
            \Entity::class,
            $child_2_entity_id,
            [
                'inquest_config_change' => 1, // GLPI native survey
                'inquest_rate_change'   => 100, // always generate a survey for closed changes
                'inquest_delay_change'  => 0, // instant survey generation
            ]
        );

        foreach ([0, $root_entity_id, $child_1_entity_id, $child_2_entity_id] as $entity_id) {
            $this->updateItem(
                \Entity::class,
                $entity_id,
                [
                    'max_closedate_change' => $twelve_hours_ago,
                ]
            );
        }

        $original_currenttime = $_SESSION['glpi_currenttime'];

        // Create a closed change on test root entity
        $_SESSION['glpi_currenttime'] = $six_hours_ago;
        $root_change = $this->createItem(
            Change::class,
            [
                'name'        => "test root entity survey",
                'content'     => "test root entity survey",
                'entities_id' => $root_entity_id,
                'status'      => CommonITILObject::CLOSED,
            ]
        );

        // Create a closed change on test child entity 1
        $_SESSION['glpi_currenttime'] = $four_hours_ago;
        $child_1_change = $this->createItem(
            Change::class,
            [
                'name'        => "test child entity 1 survey",
                'content'     => "test child entity 1 survey",
                'entities_id' => $child_1_entity_id,
                'status'      => CommonITILObject::CLOSED,
            ]
        );

        // Create a closed change on test child entity 2
        $_SESSION['glpi_currenttime'] = $two_hours_ago;
        $child_2_change = $this->createItem(
            Change::class,
            [
                'name'        => "test child entity 2 survey",
                'content'     => "test child entity 2 survey",
                'entities_id' => $child_2_entity_id,
                'status'      => CommonITILObject::CLOSED,
            ]
        );

        $_SESSION['glpi_currenttime'] = $original_currenttime;

        // Ensure no survey has been created yet
        $change_satisfaction = new \ChangeSatisfaction();
        $this->assertEquals(0, count($change_satisfaction->find(['changes_id' => $root_change->getID()])));
        $this->assertEquals(0, count($change_satisfaction->find(['changes_id' => $child_1_change->getID()])));
        $this->assertEquals(0, count($change_satisfaction->find(['changes_id' => $child_2_change->getID()])));

        // Launch cron to create surveys
        \CronTask::launch(
            - \CronTask::MODE_INTERNAL, // force
            1,
            'createinquestchange'
        );

        // Ensure survey has been created
        $this->assertEquals(1, count($change_satisfaction->find(['changes_id' => $root_change->getID()])));
        $this->assertEquals(1, count($change_satisfaction->find(['changes_id' => $child_1_change->getID()])));
        $this->assertEquals(1, count($change_satisfaction->find(['changes_id' => $child_2_change->getID()])));

        // Check `max_closedate` values in DB
        $expected_db_values = [
            0                  => $four_hours_ago,   // last change closedate from entities that inherits the config
            $root_entity_id    => $twelve_hours_ago, // not updated as it inherits the config
            $child_1_entity_id => $twelve_hours_ago, // not updated as it inherits the config
            $child_2_entity_id => $two_hours_ago,    // last change closedate from self as it has its own config
        ];
        $entity = new \Entity();
        foreach ($expected_db_values as $entity_id => $date) {
            $this->assertTrue($entity->getFromDB($entity_id));
            $this->assertEquals($date, $entity->fields['max_closedate_change']);
        }

        // Check `max_closedate` returned by `Entity::getUsedConfig()`
        $expected_config_values = [
            0                  => $four_hours_ago, // last change closedate from entities that inherits the config
            $root_entity_id    => $four_hours_ago, // inherited value
            $child_1_entity_id => $four_hours_ago, // inherited value
            $child_2_entity_id => $two_hours_ago,  // last change closedate from self as it has its own config
        ];
        foreach ($expected_config_values as $entity_id => $date) {
            $this->assertEquals($date, \Entity::getUsedConfig('inquest_config_change', $entity_id, 'max_closedate_change'));
        }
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
            $item = $this->createItem(Change::class, $input + [
                'name'              => __FUNCTION__ . ' ' . $case,
                'content'           => __FUNCTION__,
                'entities_id'       => $entities_id,
                '_skip_auto_assign' => true,
            ], ['content']);
            $this->createItem(Change_Item::class, [
                'changes_id' => $item->getID(),
                'itemtype'   => Computer::class,
                'items_id'   => $computer->getID(),
            ]);
            $ids[$case] = $item->getID();
        }

        $get_listed_ids = static function () use ($DB, $computer): array {
            $criteria = Change::getCommonCriteria();
            $criteria['WHERE'] = Change::getListForItemRestrict($computer) + getEntitiesRestrictCriteria(Change::getTable());
            return array_column(iterator_to_array($DB->request($criteria), false), 'id');
        };

        $_SESSION['glpiactiveprofile'][Change::$rightname] = Change::READMY;
        $this->assertEqualsCanonicalizing(
            [$ids['requester'], $ids['observer'], $ids['assigned'], $ids['recipient']],
            $get_listed_ids()
        );

        $_SESSION['glpiactiveprofile'][Change::$rightname] = Change::READMY | Change::READALL;
        $this->assertEqualsCanonicalizing(array_values($ids), $get_listed_ids());
    }

    private function createChangesForApproverTests(): array
    {
        $this->login();
        $entities_id = $this->getTestRootEntity(only_id: true);
        $approver    = getItemByTypeName(User::class, 'tech', true);
        $other       = getItemByTypeName(User::class, 'normal', true);

        $ids = [];
        foreach (['approver' => $approver, 'other' => $other, 'none' => null] as $case => $target) {
            $change = $this->createItem(Change::class, [
                'name'              => __FUNCTION__ . ' ' . $case,
                'content'           => __FUNCTION__,
                'entities_id'       => $entities_id,
                '_skip_auto_assign' => true,
            ], ['content']);
            if ($target !== null) {
                $this->createItem(ChangeValidation::class, [
                    'changes_id'      => $change->getID(),
                    'itemtype_target' => User::class,
                    'items_id_target' => $target,
                ]);
            }
            $ids[$case] = $change->getID();
        }

        $this->login('tech', 'tech');
        $_SESSION['glpiactiveprofile'][Change::$rightname] = Change::READMY;
        $_SESSION['glpiactiveprofile'][ChangeValidation::$rightname] = ChangeValidation::VALIDATE;
        Session::changeActiveEntities($entities_id, true);

        return $ids;
    }

    public function testApproverCanViewChange(): void
    {
        $ids = $this->createChangesForApproverTests();

        $this->assertTrue(Change::canView());
        $this->assertTrue($this->getChange($ids['approver'])->canViewItem());
        $this->assertFalse($this->getChange($ids['other'])->canViewItem());
        $this->assertFalse($this->getChange($ids['none'])->canViewItem());

        // Without the approve right, being a target is not enough
        $_SESSION['glpiactiveprofile'][ChangeValidation::$rightname] = CREATE;
        $this->assertFalse($this->getChange($ids['approver'])->canViewItem());
    }

    public function testApproverOnlyCanView(): void
    {
        $this->createChangesForApproverTests();

        $_SESSION['glpiactiveprofile'][Change::$rightname] = 0;
        $this->assertTrue(Change::canView());

        $_SESSION['glpiactiveprofile'][ChangeValidation::$rightname] = 0;
        $this->assertFalse(Change::canView());
    }

    public function testApproverSearchListsPendingChange(): void
    {
        $ids = $this->createChangesForApproverTests();

        $search = function (): array {
            $data = \Search::getDatas(Change::class, [
                'criteria' => [
                    ['field' => 1, 'searchtype' => 'contains', 'value' => 'createChangesForApproverTests'],
                ],
            ]);
            return array_map(static fn($row) => (int) $row['raw']['id'], $data['data']['rows']);
        };

        $this->assertSame([$ids['approver']], $search());

        // Actor visibility still applies in addition to the approval
        $change = $this->getChange($ids['none']);
        $this->login();
        $this->createItem(Change_User::class, [
            'changes_id' => $change->getID(),
            'users_id'   => getItemByTypeName(User::class, 'tech', true),
            'type'       => CommonITILActor::OBSERVER,
        ]);
        $this->login('tech', 'tech');
        $_SESSION['glpiactiveprofile'][Change::$rightname] = Change::READMY;
        $_SESSION['glpiactiveprofile'][ChangeValidation::$rightname] = ChangeValidation::VALIDATE;
        Session::changeActiveEntities($this->getTestRootEntity(only_id: true), true);
        $this->assertEqualsCanonicalizing([$ids['approver'], $ids['none']], $search());

        // Without any approve right, only actor visibility remains
        $_SESSION['glpiactiveprofile'][ChangeValidation::$rightname] = 0;
        $this->assertSame([$ids['none']], $search());
    }

    private function getChange(int $id): Change
    {
        $change = new Change();
        $this->assertTrue($change->getFromDB($id));
        return $change;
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

        $change = $this->createItem(Change::class, [
            'name'        => __FUNCTION__,
            'content'     => __FUNCTION__,
            'entities_id' => $entity_id,
            '_tickets_id' => $ticket->getID(),
        ]);

        // Only the valid linked item is copied
        $links = iterator_to_array($DB->request([
            'SELECT' => ['itemtype', 'items_id'],
            'FROM'   => Change_Item::getTable(),
            'WHERE'  => ['changes_id' => $change->getID()],
        ]), false);
        $this->assertSame([['itemtype' => Computer::class, 'items_id' => $computer->getID()]], $links);
    }

    /**
     * @return iterable<string, array{change_right: int, expected_status: int, expected_approval: int}>
     */
    public static function protectedFieldsOnAddProvider(): iterable
    {
        // CREATE without UPDATE (assign right is UPDATE for changes): values are ignored
        yield 'without update' => [
            'change_right'      => CREATE | READ,
            'expected_status'   => CommonITILObject::INCOMING,
            'expected_approval' => CommonITILValidation::NONE,
        ];
        // UPDATE right: values are kept, as for an update
        yield 'with update' => [
            'change_right'      => CREATE | READ | UPDATE,
            'expected_status'   => CommonITILObject::SOLVED,
            'expected_approval' => CommonITILValidation::ACCEPTED,
        ];
    }

    #[DataProvider('protectedFieldsOnAddProvider')]
    public function testCannotForceProtectedFieldsOnAdd(int $change_right, int $expected_status, int $expected_approval): void
    {
        $this->login();
        $_SESSION['glpiactiveprofile'][Change::$rightname] = $change_right;

        $change = $this->createItem(
            Change::class,
            [
                'name'              => __FUNCTION__,
                'content'           => 'test content',
                'entities_id'       => $this->getTestRootEntity(true),
                'status'            => CommonITILObject::SOLVED,
                'global_validation' => CommonITILValidation::ACCEPTED,
            ],
            ['status', 'global_validation']
        );

        $this->assertEquals($expected_status, $change->fields['status']);
        $this->assertEquals($expected_approval, $change->fields['global_validation']);

        // the creation form offers the status only if it can be defined
        $new_change = new Change();
        $new_change->getEmpty();
        ob_start();
        $new_change->showForm($new_change->getID());
        $crawler = new Crawler(ob_get_clean());

        $can_define_status = $expected_status === CommonITILObject::SOLVED;
        $this->assertCount($can_define_status ? 1 : 0, $crawler->filter('#itil-data select[name=status]'));
        $this->assertCount($can_define_status ? 0 : 1, $crawler->filter('#itil-data input[type=hidden][name=status]'));
    }
}
