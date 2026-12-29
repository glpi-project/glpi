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

namespace Glpi\Tests;

use PHPUnit\Framework\Attributes\DataProvider;

use function Safe\ob_get_clean;
use function Safe\ob_start;

abstract class CommonITILTaskTestCase extends DbTestCase
{
    /** @return class-string<\CommonITILTask> */
    abstract protected static function getTaskClass(): string;

    public function testAddMyAsRecipient()
    {
        global $DB;

        $profile_id = getItemByTypeName(\Profile::class, 'Super-Admin', true);

        $task_class = static::getTaskClass();

        $itil_class = $task_class::getItilObjectItemType();
        $itil_fkey  = getForeignKeyFieldForItemType($itil_class);

        // Create ITIL items
        $this->login('tech', 'tech');
        $tech_item = $this->createItem(
            $itil_class,
            [
                'name'          => 'ITIL item from the tech user',
                'content'       => __FUNCTION__,
                'entities_id'   => getItemByTypeName(\Entity::class, '_test_root_entity', true),
            ]
        );
        $this->login();
        $my_item = $this->createItem(
            $itil_class,
            [
                'name'          => 'My ITIL item',
                'content'       => __FUNCTION__,
                'entities_id'   => getItemByTypeName(\Entity::class, '_test_root_entity', true),
            ]
        );

        $task_item = new $task_class();
        $task_input = [
            'state'     => \Planning::TODO,
            'content'   => __FUNCTION__,
        ];

        // Cannot add task from my ITIL items without rights
        $DB->update(
            'glpi_profilerights',
            [
                'rights'        => 0,
            ],
            [
                'profiles_id'   => $profile_id,
                'name'          => $task_class::$rightname,
            ]
        );
        $this->login();
        $task_item->fields = $task_input + [$itil_fkey  => $my_item->getID()];
        $this->assertFalse($task_item->canCreateItem());

        // Can add task from my ITIL items with the ADDMY right
        $DB->update(
            'glpi_profilerights',
            [
                'rights'        => \CommonITILTask::ADDMY,
            ],
            [
                'profiles_id'   => $profile_id,
                'name'          => $task_class::$rightname,
            ]
        );
        $this->login();
        $task_item->fields = $task_input + [$itil_fkey  => $my_item->getID()];
        $this->assertTrue($task_item->canCreateItem());
        $task_item->fields = $task_input + [$itil_fkey  => $tech_item->getID()];
        $this->assertFalse($task_item->canCreateItem());
    }

    public static function addAsUserActorProvider(): iterable
    {
        yield 'ADDMY' => [
            'actor_field' => '_users_id_requester',
            'right'       => \CommonITILTask::ADDMY,
        ];
        yield 'ADD_AS_OBSERVER' => [
            'actor_field' => '_users_id_observer',
            'right'       => \CommonITILTask::ADD_AS_OBSERVER,
        ];
        yield 'ADD_AS_TECHNICIAN' => [
            'actor_field' => '_users_id_assign',
            'right'       => \CommonITILTask::ADD_AS_TECHNICIAN,
        ];
    }

    #[DataProvider('addAsUserActorProvider')]
    public function testAddAsUserActor(
        string $actor_field,
        int $right,
    ): void {
        global $DB;

        $profile_id = getItemByTypeName(\Profile::class, 'Super-Admin', true);
        $task_class = static::getTaskClass();

        $itil_class = $task_class::getItilObjectItemType();
        $itil_fkey = getForeignKeyFieldForItemType($itil_class);

        // Create ITIL items
        $this->login('tech', 'tech');
        $tech_item = $this->createItem(
            $itil_class,
            [
                'name' => 'ITIL item from the tech user',
                'content' => __FUNCTION__,
                'entities_id' => getItemByTypeName(\Entity::class, '_test_root_entity', true),
            ]
        );
        $my_item = $this->createItem(
            $itil_class,
            [
                'name' => 'My ITIL item',
                'content' => __FUNCTION__,
                'entities_id' => getItemByTypeName(\Entity::class, '_test_root_entity', true),
            ]
        );
        // the tech user may not set every actor (e.g. no ASSIGN right)
        $this->login();
        $this->updateItem($itil_class, $my_item->getID(), [$actor_field => getItemByTypeName(\User::class, TU_USER, true)]);

        $task_item = new $task_class();
        $task_input = [
            'state' => \Planning::TODO,
            'content' => __FUNCTION__,
        ];

        // Cannot add task without rights
        $DB->update(
            'glpi_profilerights',
            [
                'rights' => 0,
            ],
            [
                'profiles_id' => $profile_id,
                'name' => $task_class::$rightname,
            ]
        );
        $this->login();
        $task_item->fields = $task_input + [$itil_fkey => $my_item->getID()];
        $this->assertFalse($task_item->canCreateItem());

        // Can add task with the expected right
        $DB->update(
            'glpi_profilerights',
            [
                'rights' => $right,
            ],
            [
                'profiles_id' => $profile_id,
                'name' => $task_class::$rightname,
            ]
        );
        $this->login();
        $task_item->fields = $task_input + [$itil_fkey => $my_item->getID()];
        $this->assertTrue($task_item->canCreateItem());
        $task_item->fields = $task_input + [$itil_fkey => $tech_item->getID()];
        $this->assertFalse($task_item->canCreateItem());
    }

    public static function addAsGroupActorProvider(): iterable
    {
        yield 'ADD_AS_GROUP' => [
            'actor_field' => '_groups_id_requester',
            'right'       => \CommonITILTask::ADD_AS_GROUP + \CommonITILTask::ADDMY,
        ];
        yield 'ADD_AS_TECHNICIAN' => [
            'actor_field' => '_groups_id_assign',
            'right'       => \CommonITILTask::ADD_AS_TECHNICIAN,
        ];
    }

    #[DataProvider('addAsGroupActorProvider')]
    public function testAddAsGroupActor(
        string $actor_field,
        int $right,
    ): void {
        global $DB;

        $profile_id = getItemByTypeName(\Profile::class, 'Super-Admin', true);
        $task_class = static::getTaskClass();

        $itil_class = $task_class::getItilObjectItemType();
        $itil_fkey = getForeignKeyFieldForItemType($itil_class);

        // Create group
        $group = $this->createItem(
            \Group::class,
            [
                'name' => __FUNCTION__,
                'entities_id' => getItemByTypeName(\Entity::class, '_test_root_entity', true),
            ]
        );
        $this->createItem(
            \Group_User::class,
            [
                'groups_id' => $group->getID(),
                'users_id' => getItemByTypeName(\User::class, TU_USER, true),
            ]
        );

        // Create ITIL items
        $this->login('tech', 'tech');
        $tech_item = $this->createItem(
            $itil_class,
            [
                'name' => 'ITIL item from the tech user',
                'content' => __FUNCTION__,
                'entities_id' => getItemByTypeName(\Entity::class, '_test_root_entity', true),
            ]
        );
        $my_item = $this->createItem(
            $itil_class,
            [
                'name' => 'My ITIL item',
                'content' => __FUNCTION__,
                'entities_id' => getItemByTypeName(\Entity::class, '_test_root_entity', true),
            ]
        );
        // the tech user may not set every actor (e.g. no ASSIGN right)
        $this->login();
        $this->updateItem($itil_class, $my_item->getID(), [$actor_field => $group->getID()]);

        $task_item = new $task_class();
        $task_input = [
            'state' => \Planning::TODO,
            'content' => __FUNCTION__,
        ];

        // Cannot add task without rights
        $DB->update(
            'glpi_profilerights',
            [
                'rights' => 0,
            ],
            [
                'profiles_id' => $profile_id,
                'name' => $task_class::$rightname,
            ]
        );
        $this->login();
        $task_item->fields = $task_input + [$itil_fkey => $my_item->getID()];
        $this->assertFalse($task_item->canCreateItem());

        // Can add task with the expected right
        $DB->update(
            'glpi_profilerights',
            [
                'rights' => $right,
            ],
            [
                'profiles_id' => $profile_id,
                'name' => $task_class::$rightname,
            ]
        );
        $this->login();
        $task_item->fields = $task_input + [$itil_fkey => $my_item->getID()];
        $this->assertTrue($task_item->canCreateItem());
        $task_item->fields = $task_input + [$itil_fkey => $tech_item->getID()];
        $this->assertFalse($task_item->canCreateItem());
    }

    public function testUpdateMy()
    {
        global $DB;

        $profile_id = getItemByTypeName(\Profile::class, 'Super-Admin', true);

        $task_class = static::getTaskClass();

        $itil_class = $task_class::getItilObjectItemType();
        $itil_fkey = getForeignKeyFieldForItemType($itil_class);

        // Create ITIL items and tasks
        $this->login('tech', 'tech');
        $tech_item = $this->createItem(
            $itil_class,
            [
                'name' => 'ITIL item from the tech user',
                'content' => __FUNCTION__,
                'entities_id' => getItemByTypeName(\Entity::class, '_test_root_entity', true),
            ]
        );
        $tech_task = $this->createItem(
            $task_class,
            [
                'state' => \Planning::TODO,
                $itil_fkey => $tech_item->getID(),
                'content' => 'Task for the tech user',
            ]
        );
        $this->login();
        $my_item = $this->createItem(
            $itil_class,
            [
                'name' => 'My ITIL item',
                'content' => __FUNCTION__,
                'entities_id' => getItemByTypeName(\Entity::class, '_test_root_entity', true),
            ]
        );
        $my_task = $this->createItem(
            $task_class,
            [
                'state' => \Planning::TODO,
                $itil_fkey => $my_item->getID(),
                'content' => 'My task',
            ]
        );

        // Cannot update task from my ITIL items without rights
        $DB->update(
            'glpi_profilerights',
            [
                'rights' => 0,
            ],
            [
                'profiles_id' => $profile_id,
                'name' => $task_class::$rightname,
            ]
        );
        $this->login();
        $this->assertFalse($my_task->canUpdateItem());
        $this->assertFalse($tech_task->canUpdateItem());

        // Can update task from my ITIL items with the UPDATEMY right
        $DB->update(
            'glpi_profilerights',
            [
                'rights' => \CommonITILTask::UPDATEMY,
            ],
            [
                'profiles_id' => $profile_id,
                'name' => $task_class::$rightname,
            ]
        );
        $this->login();
        $this->assertTrue($my_task->canUpdateItem());
        $this->assertFalse($tech_task->canUpdateItem());
    }

    public function testCanChangeStateWhenAssigned(): void
    {
        global $DB;

        $task_class = static::getTaskClass();
        $itil_class = $task_class::getItilObjectItemType();
        $itil_fkey = getForeignKeyFieldForItemType($itil_class);

        $this->login();
        $my_group = $this->createItem(
            \Group::class,
            [
                'name' => __FUNCTION__ . ' - my group',
                'entities_id' => getItemByTypeName(\Entity::class, '_test_root_entity', true),
            ]
        );
        $this->createItem(
            \Group_User::class,
            [
                'groups_id' => $my_group->getID(),
                'users_id' => getItemByTypeName(\User::class, TU_USER, true),
            ]
        );
        $other_group = $this->createItem(
            \Group::class,
            [
                'name' => __FUNCTION__ . ' - other group',
                'entities_id' => getItemByTypeName(\Entity::class, '_test_root_entity', true),
            ]
        );

        $itil_item = $this->createItem(
            $itil_class,
            [
                'name' => 'ITIL item',
                'content' => __FUNCTION__,
                'entities_id' => getItemByTypeName(\Entity::class, '_test_root_entity', true),
            ]
        );
        $assigned_task = $this->createItem(
            $task_class,
            [
                'state' => \Planning::TODO,
                $itil_fkey => $itil_item->getID(),
                'content' => 'Task assigned to the current user',
                'users_id_tech' => getItemByTypeName(\User::class, TU_USER, true),
            ]
        );
        $other_task = $this->createItem(
            $task_class,
            [
                'state' => \Planning::TODO,
                $itil_fkey => $itil_item->getID(),
                'content' => 'Task assigned to another user',
                'users_id_tech' => getItemByTypeName(\User::class, 'tech', true),
            ]
        );
        $my_group_task = $this->createItem(
            $task_class,
            [
                'state' => \Planning::TODO,
                $itil_fkey => $itil_item->getID(),
                'content' => 'Task assigned to a group of the current user',
                'groups_id_tech' => $my_group->getID(),
            ]
        );
        $other_group_task = $this->createItem(
            $task_class,
            [
                'state' => \Planning::TODO,
                $itil_fkey => $itil_item->getID(),
                'content' => 'Task assigned to a group the current user does not belong to',
                'groups_id_tech' => $other_group->getID(),
            ]
        );
        // Tasks authored by another user
        $tasks = [$assigned_task, $other_task, $my_group_task, $other_group_task];
        $DB->update(
            $task_class::getTable(),
            ['users_id' => getItemByTypeName(\User::class, 'tech', true)],
            ['id' => array_map(static fn($task) => $task->getID(), $tasks)]
        );
        foreach ($tasks as $task) {
            $this->assertTrue($task->getFromDB($task->getID()));
        }

        // Only UPDATEMY right: cannot update tasks authored by someone else
        $DB->update(
            'glpi_profilerights',
            ['rights' => \CommonITILTask::UPDATEMY],
            [
                'profiles_id' => getItemByTypeName(\Profile::class, 'Super-Admin', true),
                'name' => $task_class::$rightname,
            ]
        );
        $this->login();

        $this->assertFalse($assigned_task->canUpdateItem());
        $this->assertTrue($assigned_task->canChangeState());

        $this->assertFalse($other_task->canUpdateItem());
        $this->assertFalse($other_task->canChangeState());

        $this->assertFalse($my_group_task->canUpdateItem());
        $this->assertTrue($my_group_task->canChangeState());

        $this->assertFalse($other_group_task->canUpdateItem());
        $this->assertFalse($other_group_task->canChangeState());

        // Cannot change state of a task whose parent is in the trashbin
        $this->assertTrue($itil_item->delete(['id' => $itil_item->getID()]));
        $this->assertFalse($assigned_task->canChangeState());

        // Cannot change state of a task whose parent is closed
        $this->assertTrue($itil_item->restore(['id' => $itil_item->getID()]));
        $this->assertTrue($assigned_task->canChangeState());
        $DB->update(
            $itil_class::getTable(),
            ['status' => \CommonITILObject::CLOSED],
            ['id' => $itil_item->getID()]
        );
        $this->assertFalse($assigned_task->canChangeState());
    }

    /**
     * Data provider for testIsParentAlreadyLoaded
     *
     * @return iterable
     */
    protected function testIsParentAlreadyLoadedProvider(): iterable
    {
        $this->login();
        $entity = getItemByTypeName(\Entity::class, '_test_root_entity', true);

        $task_class = static::getTaskClass();
        $itil_class = $task_class::getItilObjectItemType();

        // Obviously false, no data was loaded
        $task = new $task_class();
        yield [$task, false];

        // Create two ITIL items of the expected type and a task
        $parent_1 = $this->createItem($itil_class, [
            'entities_id' => $entity,
            'name'        => 'Test item 1',
            'content'     => '',
        ]);
        $parent_2 = $this->createItem($itil_class, [
            'entities_id' => $entity,
            'name'        => 'Test item 2',
            'content'     => '',
        ]);
        // Create an ITIL item of a different type, to test the itemtype check.
        // Avoid Ticket when possible, its plugin hooks are noisy in tests.
        $other_itil_class = $itil_class === \Problem::class ? \Change::class : \Problem::class;
        $parent_3 = $this->createItem($other_itil_class, [
            'entities_id' => $entity,
            'name'        => 'Test item 3',
            'content'     => '',
        ]);

        $itil_fkey = getForeignKeyFieldForItemType($itil_class);
        $task = $this->createItem($task_class, [
            $itil_fkey => $parent_1->getID(),
            'content'  => 'Test task',
        ]);

        // Correct parent
        $task->setParentItem($parent_1);
        yield [$task, true];

        // Invalid parent (wrong id)
        $task->setParentItem($parent_2);
        yield [$task, false];

        // Invalid parent (wrong itemtype)
        $task->setParentItem($parent_3);
        yield [$task, false];
    }

    /**
     * Tests for the isParentAlreadyLoaded method
     *
     * @return void
     */
    public function testIsParentAlreadyLoaded(): void
    {
        $provider = $this->testIsParentAlreadyLoadedProvider();
        foreach ($provider as $row) {
            [$task, $is_parent_loaded] = $row;
            $this->assertEquals(
                $is_parent_loaded,
                $this->callPrivateMethod($task, 'isParentAlreadyLoaded')
            );
        }
    }

    public function testShowMassiveActionAddTaskForm(): void
    {
        // Arrange: create a task

        // Act: render twig template using the showMassiveActionAddTaskForm method
        $this->login();
        $task_class = static::getTaskClass();
        $task = new $task_class();
        ob_start();
        $task->showMassiveActionAddTaskForm();
        $output = ob_get_clean();

        // Assert: make sure the template was renderer without fatal errors
        $this->assertNotEmpty($output);

    }

    public function testParentCannotBeChangedOnUpdate(): void
    {
        $this->login();

        $task_class = static::getTaskClass();
        $itil_class = $task_class::getItilObjectItemType();
        $itil_fkey  = getForeignKeyFieldForItemType($itil_class);

        $source = $this->createItem($itil_class, [
            'name'        => 'Source ITIL item',
            'content'     => __FUNCTION__,
            'entities_id' => getItemByTypeName(\Entity::class, '_test_root_entity', true),
        ]);
        $target = $this->createItem($itil_class, [
            'name'        => 'Target ITIL item',
            'content'     => __FUNCTION__,
            'entities_id' => getItemByTypeName(\Entity::class, '_test_child_1', true),
        ]);
        $task = $this->createItem($task_class, [
            $itil_fkey => $source->getID(),
            'state'    => \Planning::TODO,
            'content'  => 'Task content',
        ]);

        $task = $this->updateItem($task_class, $task->getID(), [
            $itil_fkey => $target->getID(),
            'content'  => 'Updated task content',
            'pending'  => 1,
        ], [$itil_fkey, 'pending']);

        // The update is applied, but the task stays on its parent
        $this->assertSame($source->getID(), $task->fields[$itil_fkey]);
        $this->assertSame('Updated task content', $task->fields['content']);
        $this->assertSame(0, countElementsInTable($task_class::getTable(), [$itil_fkey => $target->getID()]));

        // The other ITIL item is left untouched
        $this->assertTrue($target->getFromDB($target->getID()));
        $this->assertNotEquals(\CommonITILObject::WAITING, $target->fields['status']);

        // An explicit null does not detach the task from its parent
        $task = $this->updateItem($task_class, $task->getID(), [
            $itil_fkey => null,
            'content'  => 'Updated task content again',
        ], [$itil_fkey]);
        $this->assertSame($source->getID(), $task->fields[$itil_fkey]);
        $this->assertSame('Updated task content again', $task->fields['content']);
    }
}
