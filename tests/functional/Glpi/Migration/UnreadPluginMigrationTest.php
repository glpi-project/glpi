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

namespace tests\units\Glpi\Migration;

use Entity;
use Glpi\DBAL\QueryExpression;
use Glpi\Message\MessageType;
use Glpi\Migration\PluginMigrationResult;
use Glpi\Migration\UnreadPluginMigration;
use Glpi\Tests\DbTestCase;
use Group;
use Group_User;
use ITILFollowup;
use Session;
use Ticket;
use TicketTask;
use UnreadItem;
use User;

class UnreadPluginMigrationTest extends DbTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::clearDb();
        self::createPluginTables();
    }

    public static function tearDownAfterClass(): void
    {
        self::clearDb();

        parent::tearDownAfterClass();
    }

    private static function createPluginTables(): void
    {
        global $DB;

        // Creates tables, therefore cannot be executed inside the test DB transaction
        $queries = $DB->getQueriesFromFile(sprintf('%s/tests/fixtures/unread-migration/unread-db.sql', GLPI_ROOT));
        foreach ($queries as $query) {
            $DB->doQuery($query);
        }
    }

    private static function clearDb(): void
    {
        global $DB;

        foreach (['glpi_plugin_unread_models_entityconfigs', 'glpi_plugin_unread_models_unreadmessages'] as $table) {
            if ($DB->tableExists($table, false)) {
                $DB->dropTable($table);
            }
        }

        $DB->clearSchemaCache();
    }

    /**
     * Runs a schema change outside of the test DB transaction. The transaction is rolled back, not committed,
     * so the test data never stays in the database: the tests load the data they need afterwards.
     */
    private function alterPluginTables(string $query): void
    {
        global $DB;

        $DB->rollBack();
        $DB->doQuery($query);
        $DB->clearSchemaCache();
        $DB->beginTransaction();
    }

    public function setUp(): void
    {
        parent::setUp();

        $this->loadTestData();
    }

    /**
     * Loaded inside the test DB transaction to not have to clean it manually
     */
    private function loadTestData(): void
    {
        global $DB;

        $DB->delete(UnreadItem::getTable(), [new QueryExpression('true')]);

        $queries = $DB->getQueriesFromFile(sprintf('%s/tests/fixtures/unread-migration/unread-data.sql', GLPI_ROOT));
        foreach ($queries as $query) {
            $DB->doQuery($query);
        }
    }

    public function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            // The schema changes are not reverted by the transaction rollback
            self::clearDb();
            self::createPluginTables();
        }
    }

    private function processMigration(): PluginMigrationResult
    {
        global $DB;

        $migration = new UnreadPluginMigration($DB);
        $result    = new PluginMigrationResult();
        $this->setPrivateProperty($migration, 'result', $result);

        $this->assertTrue($this->callPrivateMethod($migration, 'processMigration'));

        return $result;
    }

    /**
     * @param string[] $names
     *
     * @return array<string, array{mode: int, actor_types: mixed}>
     */
    private function getEntitiesConfig(array $names): array
    {
        $config = [];
        foreach ($names as $name) {
            $entity = getItemByTypeName(Entity::class, $name);
            $config[$name] = [
                'mode'        => (int) $entity->fields['unread_items_mode'],
                'actor_types' => importArrayFromDB($entity->fields['unread_items_actor_types']),
            ];
        }

        return $config;
    }

    /**
     * @return string[] One line per unread item: "users_id itemtype_parent:items_id_parent itemtype:items_id date flags is_read"
     */
    private function getUnreadItems(): array
    {
        $items = [];
        foreach (getAllDataFromTable(UnreadItem::getTable()) as $row) {
            $items[] = sprintf(
                '%d %s:%d %s:%d %s %d %d',
                $row['users_id'],
                $row['itemtype_parent'],
                $row['items_id_parent'],
                $row['itemtype'],
                $row['items_id'],
                $row['date'],
                $row['flags'],
                $row['is_read'],
            );
        }

        return $items;
    }

    public function testMigrateEntitiesConfig(): void
    {
        global $DB;

        // The update to GLPI 13 disables the feature on the root entity until the migration
        $DB->update(Entity::getTable(), ['unread_items_mode' => Entity::UNREAD_ITEMS_DISABLED], ['id' => 0]);

        $this->login();
        $parent_id = getItemByTypeName(Entity::class, '_test_child_1', true);
        $disabled = $this->createItem(Entity::class, ['name' => 'disabled', 'entities_id' => $parent_id]);
        $unknown  = $this->createItem(Entity::class, ['name' => 'unknown mode', 'entities_id' => $parent_id]);
        // the plugin does not validate the values on save: a fractional value must not become a requester
        $DB->insert('glpi_plugin_unread_models_entityconfigs', ['entities_id' => $disabled->getID(), 'mode' => 1, 'actor_types' => '["3","1.9",1.9]']);
        $DB->insert('glpi_plugin_unread_models_entityconfigs', ['entities_id' => $unknown->getID(), 'mode' => 99, 'actor_types' => '[1]']);
        $inherited_actor_types = $this->getEntitiesConfig(['_test_root_entity'])['_test_root_entity']['actor_types'];
        // The command runs without a user session
        $this->logOut();

        $result = $this->processMigration();

        // the deleted entity and the unknown mode are not counted
        $this->assertCount(6, $result->getReusedItemsIds()[Entity::class]);
        $this->assertSame(
            [
                'Root entity'       => ['mode' => Entity::UNREAD_ITEMS_PER_USER, 'actor_types' => [2, 3]],
                // inherited mode: the actor types of the parent are used, the stored ones are not changed
                '_test_root_entity' => ['mode' => Entity::CONFIG_PARENT, 'actor_types' => $inherited_actor_types],
                // the first of the two configurations
                '_test_child_1'     => ['mode' => Entity::UNREAD_ITEMS_GLOBAL, 'actor_types' => []],
                // single actor type of the 1.2.0 version
                '_test_child_2'     => ['mode' => Entity::UNREAD_ITEMS_PER_USER, 'actor_types' => [1]],
                // actor types inherited through _test_root_entity from the root entity
                '_test_child_3'     => ['mode' => Entity::UNREAD_ITEMS_PER_USER, 'actor_types' => [2, 3]],
                'disabled'          => ['mode' => Entity::UNREAD_ITEMS_DISABLED, 'actor_types' => [3]],
                'unknown mode'      => ['mode' => Entity::CONFIG_PARENT, 'actor_types' => []],
            ],
            $this->getEntitiesConfig(['Root entity', '_test_root_entity', '_test_child_1', '_test_child_2', '_test_child_3', 'disabled', 'unknown mode'])
        );
    }

    public function testMigrateEntitiesConfigWithoutActorTypes(): void
    {
        // Before the 1.2.0 version of the plugin, there was no actor types setting: all the actors were notified
        global $DB;

        $this->alterPluginTables('ALTER TABLE `glpi_plugin_unread_models_entityconfigs` DROP COLUMN `actor_types`');
        $DB->insert('glpi_plugin_unread_models_entityconfigs', ['entities_id' => 0, 'mode' => 3]);
        $DB->insert('glpi_plugin_unread_models_entityconfigs', [
            'entities_id' => getItemByTypeName(Entity::class, '_test_child_1', true),
            'mode'        => 2,
        ]);

        $this->processMigration();

        $config = $this->getEntitiesConfig(['Root entity', '_test_child_1']);
        $this->assertSame(['mode' => Entity::UNREAD_ITEMS_PER_USER, 'actor_types' => [1, 2, 3]], $config['Root entity']);
        $this->assertSame(['mode' => Entity::UNREAD_ITEMS_GLOBAL, 'actor_types' => [1, 2, 3]], $config['_test_child_1']);
    }

    public function testMigrateUnreadItems(): void
    {
        global $DB;

        // Items created by the core before the migration
        $core_item = [
            'users_id'        => 2,
            'itemtype_parent' => 'Ticket',
            'items_id_parent' => 101,
            'itemtype'        => 'ITILFollowup',
            'date'            => '2026-01-07 10:00:00',
        ];
        $DB->insert(UnreadItem::getTable(), $core_item + ['items_id' => 1101, 'is_read' => 0]);
        $DB->insert(UnreadItem::getTable(), $core_item + ['items_id' => 1102, 'is_read' => 1]);

        $result = $this->processMigration();

        $this->assertEqualsCanonicalizing(
            [
                '2 Ticket:101 ITILFollowup:1101 2026-01-07 10:00:00 0 0',
                '2 Ticket:101 ITILFollowup:1102 2026-01-07 10:00:00 0 1',
                '2 Ticket:100 ITILFollowup:1001 2026-01-02 10:00:00 0 0',
                '4 Ticket:100 ITILFollowup:1001 2026-01-02 10:00:00 0 0',
                '4 Ticket:100 TicketValidation:1002 2026-01-02 11:00:00 1 0',
                '4 Change:200 ChangeTask:2001 2026-01-03 10:00:00 0 0',
                // global mode: the item is shared by all the users
                '0 Problem:300 ITILSolution:3001 2026-01-04 10:00:00 0 0',
            ],
            $this->getUnreadItems()
        );

        $this->assertContains(
            ['type' => MessageType::Success, 'message' => '5 unread items migrated.'],
            $result->getMessages()
        );

        // The plugin data is not altered
        $this->assertSame(10, countElementsInTable('glpi_plugin_unread_models_unreadmessages'));
    }

    public function testMigrationCanBeExecutedAgain(): void
    {
        $this->processMigration();
        $items = $this->getUnreadItems();

        $this->processMigration();

        $this->assertEqualsCanonicalizing($items, $this->getUnreadItems());
    }

    public function testMigratedItemsFollowTheUserRights(): void
    {
        global $DB;

        $this->login();
        $entities_id = getItemByTypeName(Entity::class, '_test_root_entity', true);
        $post_only   = getItemByTypeName(User::class, 'post-only', true);
        $tech        = getItemByTypeName(User::class, 'tech', true);
        $normal      = getItemByTypeName(User::class, 'normal', true);

        $group = $this->createItem(Group::class, ['name' => __FUNCTION__, 'entities_id' => $entities_id]);
        $this->createItem(Group_User::class, ['groups_id' => $group->getID(), 'users_id' => $tech]);

        // Ticket of the post-only user, and a ticket of another user
        $own_ticket = $this->createItem(Ticket::class, [
            'name'        => __FUNCTION__ . ' own',
            'content'     => 'content',
            'entities_id' => $entities_id,
            '_actors'     => ['requester' => [['itemtype' => User::class, 'items_id' => $post_only]]],
        ]);
        $other_ticket = $this->createItem(Ticket::class, [
            'name'        => __FUNCTION__ . ' other',
            'content'     => 'content',
            'entities_id' => $entities_id,
            '_actors'     => ['requester' => [['itemtype' => User::class, 'items_id' => $normal]]],
        ]);

        $items = [
            $this->createItem(ITILFollowup::class, ['itemtype' => Ticket::class, 'items_id' => $own_ticket->getID(), 'content' => 'public', 'is_private' => 0]),
            $this->createItem(ITILFollowup::class, ['itemtype' => Ticket::class, 'items_id' => $own_ticket->getID(), 'content' => 'private', 'is_private' => 1]),
            $this->createItem(TicketTask::class, ['tickets_id' => $own_ticket->getID(), 'content' => 'public task', 'is_private' => 0]),
            // private task of a group of the technician, created by another user
            $this->createItem(TicketTask::class, [
                'tickets_id'     => $own_ticket->getID(),
                'content'        => 'private group task',
                'is_private'     => 1,
                'users_id'       => $normal,
                'users_id_tech'  => $normal,
                'groups_id_tech' => $group->getID(),
            ]),
            $this->createItem(ITILFollowup::class, ['itemtype' => Ticket::class, 'items_id' => $other_ticket->getID(), 'content' => 'other', 'is_private' => 0]),
        ];

        // Only the migrated items are kept
        $DB->delete(UnreadItem::getTable(), [new QueryExpression('true')]);
        $DB->delete('glpi_plugin_unread_models_unreadmessages', [new QueryExpression('true')]);
        foreach ([0, $post_only, $tech, $normal, getItemByTypeName(User::class, 'glpi', true)] as $users_id) {
            foreach ($items as $item) {
                $parent = $item instanceof TicketTask ? $item->fields['tickets_id'] : $item->fields['items_id'];
                $DB->insert('glpi_plugin_unread_models_unreadmessages', [
                    'users_id'        => $users_id,
                    'parent_itemtype' => Ticket::class,
                    'parent_items_id' => $parent,
                    'itemtype'        => $item::class,
                    'items_id'        => $item->getID(),
                    'date'            => '2026-01-02 10:00:00',
                    'flags'           => 0,
                    'is_read'         => 0,
                ]);
            }
        }

        $this->processMigration();

        foreach (['post-only' => 'postonly', 'tech' => 'tech', 'normal' => 'normal', 'glpi' => 'glpi'] as $login => $password) {
            $this->login($login, $password);

            // Expected: the rows of the user (and the shared ones in the central interface)
            // whose item is shown to them in the timeline of its ticket
            $recipients = [Session::getLoginUserID()];
            if (Session::getCurrentInterface() === 'central') {
                $recipients[] = 0;
            }
            $shown_items = [];
            foreach ([$own_ticket, $other_ticket] as $ticket) {
                if (!$ticket->can($ticket->getID(), READ)) {
                    continue;
                }
                foreach ($ticket->getTimelineItems(['with_logs' => false]) as $entry) {
                    $shown_items[] = $entry['type'] . ':' . $entry['item']['id'];
                }
            }
            $expected = [];
            foreach ($recipients as $users_id) {
                foreach ($items as $item) {
                    if (in_array($item::class . ':' . $item->getID(), $shown_items, true)) {
                        $expected[] = sprintf('%d %s:%d', $users_id, $item::class, $item->getID());
                    }
                }
            }

            $visible = [];
            foreach ($DB->request(UnreadItem::getVisibleCriteria()) as $row) {
                $visible[] = sprintf('%d %s:%d', $row['users_id'], $row['itemtype'], $row['items_id']);
            }

            $this->assertNotEmpty($expected, $login);
            $this->assertEqualsCanonicalizing($expected, $visible, $login);
        }

        // The rules are not trivial: the post-only user does not see everything
        $this->login('post-only', 'postonly');
        $visible = iterator_to_array($DB->request(UnreadItem::getVisibleCriteria()));
        $this->assertCount(2, $visible);
    }

    public function testPrerequisites(): void
    {
        global $DB;

        $migration = new UnreadPluginMigration($DB);
        $this->setPrivateProperty($migration, 'result', new PluginMigrationResult());
        $this->assertTrue($this->callPrivateMethod($migration, 'validatePrerequisites'));

        $this->alterPluginTables('ALTER TABLE `glpi_plugin_unread_models_unreadmessages` DROP COLUMN `is_read`');

        $result = new PluginMigrationResult();
        $this->setPrivateProperty($migration, 'result', $result);
        $this->assertFalse($this->callPrivateMethod($migration, 'validatePrerequisites'));
        $this->assertTrue($result->hasErrors());
    }
}
