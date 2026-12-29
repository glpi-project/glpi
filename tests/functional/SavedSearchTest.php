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

use Alert;
use CronTask;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Tests\DbTestCase;
use MassiveAction;
use SavedSearch;
use SavedSearch_Alert;
use Ticket;

use function Safe\ob_end_clean;
use function Safe\ob_get_clean;
use function Safe\ob_start;

/* Test for inc/savedsearch.class.php */

class SavedSearchTest extends DbTestCase
{
    public function testGetVisibilityCriteria()
    {
        $this->login();
        $this->setEntity('_test_root_entity', true);

        // No restrictions when having the config UPDATE right
        $this->assertEquals(
            ['WHERE' => []],
            SavedSearch::getVisibilityCriteria()
        );
        $_SESSION["glpiactiveprofile"]['config'] = $_SESSION["glpiactiveprofile"]['config'] & ~UPDATE;
        $this->assertNotEmpty(SavedSearch::getVisibilityCriteria()['WHERE']);
    }

    public function testAddVisibilityRestrict()
    {
        $test_root    = getItemByTypeName('Entity', '_test_root_entity', true);
        $test_child_1 = getItemByTypeName('Entity', '_test_child_1', true);
        $test_child_2 = getItemByTypeName('Entity', '_test_child_2', true);
        $test_child_3 = getItemByTypeName('Entity', '_test_child_3', true);

        //first, as a super-admin
        $this->login();
        $this->assertSame('', SavedSearch::addVisibilityRestrict());

        $this->login('normal', 'normal');
        $this->assertSame(
            "`glpi_savedsearches`.`is_private` = '1' AND `glpi_savedsearches`.`users_id` = '5' AND (true)",
            SavedSearch::addVisibilityRestrict()
        );

        //add public saved searches read right for normal profile
        global $DB;
        $DB->update(
            'glpi_profilerights',
            ['rights' => 1],
            [
                'profiles_id'  => 2,
                'name'         => 'bookmark_public',
            ]
        );

        //ACLs have changed: login again.
        $this->login('normal', 'normal');

        $this->assertSame(
            "((`glpi_savedsearches`.`is_private` = '1' AND `glpi_savedsearches`.`users_id` = '5') OR (`glpi_savedsearches`.`is_private` = '0')) AND (true)",
            SavedSearch::addVisibilityRestrict()
        );

        // Check entity restriction
        $this->setEntity('_test_root_entity', true);
        $this->assertSame(
            "((`glpi_savedsearches`.`is_private` = '1' AND `glpi_savedsearches`.`users_id` = '5') OR (`glpi_savedsearches`.`is_private` = '0')) AND ((`glpi_savedsearches`.`entities_id` IN ('$test_root', '$test_child_1', '$test_child_2', '$test_child_3') OR (`glpi_savedsearches`.`is_recursive` = '1' AND `glpi_savedsearches`.`entities_id` IN ('0'))))",
            SavedSearch::addVisibilityRestrict()
        );
    }

    public function testGetMine()
    {
        global $DB;

        $root_entity_id  = getItemByTypeName(\Entity::class, '_test_root_entity', true);
        $child_entity_id = getItemByTypeName(\Entity::class, '_test_child_1', true);

        // needs a user
        // let's use TU_USER
        $this->login();
        $tuuser_id =  getItemByTypeName(\User::class, TU_USER, true);
        $normal_id =  getItemByTypeName(\User::class, 'normal', true);

        // now add a bookmark on Ticket view
        $bk = new SavedSearch();
        $this->assertTrue(
            (bool) $bk->add([
                'name'         => 'public root recursive',
                'type'         => 1,
                'itemtype'     => 'Ticket',
                'users_id'     => $tuuser_id,
                'is_private'   => 0,
                'entities_id'  => $root_entity_id,
                'is_recursive' => 1,
                'url'          => 'front/ticket.php?itemtype=Ticket&sort=2&order=DESC&start=0&criteria[0][field]=5&criteria[0][searchtype]=equals&criteria[0][value]=' . $tuuser_id,
            ])
        );
        $this->assertTrue(
            (bool) $bk->add([
                'name'         => 'public root NOT recursive',
                'type'         => 1,
                'itemtype'     => 'Ticket',
                'users_id'     => $tuuser_id,
                'is_private'   => 0,
                'entities_id'  => $root_entity_id,
                'is_recursive' => 0,
                'url'          => 'front/ticket.php?itemtype=Ticket&sort=2&order=DESC&start=0&criteria[0][field]=5&criteria[0][searchtype]=equals&criteria[0][value]=' . $tuuser_id,
            ])
        );
        $this->assertTrue(
            (bool) $bk->add([
                'name'         => 'public child 1 recursive',
                'type'         => 1,
                'itemtype'     => 'Ticket',
                'users_id'     => $tuuser_id,
                'is_private'   => 0,
                'entities_id'  => $child_entity_id,
                'is_recursive' => 1,
                'url'          => 'front/ticket.php?itemtype=Ticket&sort=2&order=DESC&start=0&criteria[0][field]=5&criteria[0][searchtype]=equals&criteria[0][value]=' . $tuuser_id,
            ])
        );

        $this->assertTrue(
            (bool) $bk->add([
                'name'         => 'private TU_USER',
                'type'         => 1,
                'itemtype'     => 'Ticket',
                'users_id'     => $tuuser_id,
                'is_private'   => 1,
                'entities_id'  => 0,
                'is_recursive' => 1,
                'url'          => 'front/ticket.php?itemtype=Ticket&sort=2&order=DESC&start=0&criteria[0][field]=5&criteria[0][searchtype]=equals&criteria[0][value]=' . $tuuser_id,
            ])
        );

        $this->assertTrue(
            (bool) $bk->add([
                'name'         => 'private normal user',
                'type'         => 1,
                'itemtype'     => 'Ticket',
                'users_id'     => $normal_id,
                'is_private'   => 1,
                'entities_id'  => 0,
                'is_recursive' => 1,
                'url'          => 'front/ticket.php?itemtype=Ticket&sort=2&order=DESC&start=0&criteria[0][field]=5&criteria[0][searchtype]=equals&criteria[0][value]=' . $tuuser_id,
            ])
        );
        // With UPDATE 'config' right, we still shouldn't see other user's private searches
        $expected = [
            'public root recursive',
            'public root NOT recursive',
            'public child 1 recursive',
            'private TU_USER',
        ];
        $mine = $bk->getMine();
        $this->assertCount(count($expected), $mine);
        $this->assertEqualsCanonicalizing(
            $expected,
            array_column($mine, 'name')
        );
        $_SESSION["glpiactiveprofile"]['config'] = $_SESSION["glpiactiveprofile"]['config'] & ~UPDATE;
        $this->assertCount(count($expected), $mine);
        $this->assertEqualsCanonicalizing(
            $expected,
            array_column($mine, 'name')
        );

        // Normal user cannot see public saved searches by default
        $this->login('normal', 'normal');

        $mine = $bk->getMine();
        $this->assertCount(1, $mine);
        $this->assertEqualsCanonicalizing(
            ['private normal user'],
            array_column($mine, 'name')
        );

        //add public saved searches read right for normal profile
        $DB->update(
            'glpi_profilerights',
            ['rights' => 1],
            [
                'profiles_id'  => 2,
                'name'         => 'bookmark_public',
            ]
        );
        $this->login('normal', 'normal'); // ACLs have changed: login again.
        $expected = [
            'public root recursive',
            'public root NOT recursive',
            'public child 1 recursive',
            'private normal user',
        ];
        $mine = $bk->getMine('Ticket');
        $this->assertCount(count($expected), $mine);
        $this->assertEqualsCanonicalizing(
            $expected,
            array_column($mine, 'name')
        );

        // Check entity restrictions
        $this->setEntity('_test_root_entity', false);
        $expected = [
            'public root recursive',
            'public root NOT recursive',
            'private normal user',
        ];
        $mine = $bk->getMine('Ticket');
        $this->assertCount(count($expected), $mine);
        $this->assertEqualsCanonicalizing(
            $expected,
            array_column($mine, 'name')
        );

        $this->setEntity('_test_child_1', true);
        $expected = [
            'public root recursive',
            'public child 1 recursive',
            'private normal user',
        ];
        $mine = $bk->getMine('Ticket');
        $this->assertCount(count($expected), $mine);
        $this->assertEqualsCanonicalizing(
            $expected,
            array_column($mine, 'name')
        );

        $this->setEntity('_test_child_1', false);
        $expected = [
            'public root recursive',
            'public child 1 recursive',
            'private normal user',
        ];
        $mine = $bk->getMine('Ticket');
        $this->assertCount(count($expected), $mine);
        $this->assertEqualsCanonicalizing(
            $expected,
            array_column($mine, 'name')
        );
    }

    public function testAvailableMassiveActions(): void
    {
        // Act: get saved searches massive actions
        $this->login();
        $actions = MassiveAction::getAllMassiveActions(SavedSearch::class);

        // Assert: validate the available actions
        $this->assertEquals([
            'Delete permanently',
            'Add to transfer list',
            'Unset as default',
            'Change count method',
            'Change visibility',
            'Change entity',
        ], array_values($actions));
    }

    public function testCannotChangeVisibilityMA()
    {
        $this->login();
        $private_savedsearch = $this->createItem(SavedSearch::class, [
            'name' => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
            'users_id' => $_SESSION['glpiID'],
            'itemtype' => Ticket::class,
            'is_private' => 1,
            'type' => 1,
            'url' => '/front/ticket.php',
        ], ['url']);

        $ma = new MassiveAction([
            'is_private' => 0,
            'action' => 'change_visibility',
            'action_name' => 'change_visibility',
            'processor' => 'SavedSearch',
            'initial_item' => [
                'SavedSearch' => [$private_savedsearch->getID() => $private_savedsearch->getID()],
            ],
            'items' => [
                'SavedSearch' => [$private_savedsearch->getID() => $private_savedsearch->getID()],
            ],
        ], [
            '_single_item' => [
                'itemtype' => SavedSearch::class,
                'id' => 1,
            ],
        ], 'process', null);
        SavedSearch::processMassiveActionsForOneItemtype($ma, new SavedSearch(), [$private_savedsearch->getID()]);
        $this->assertEquals(0, $ma->results['noright']);
        $this->assertEquals(1, $ma->results['ok']);

        $_SESSION['glpiactiveprofile'][SavedSearch::$rightname] = 0;

        $actions = MassiveAction::getAllMassiveActions(SavedSearch::class);
        $this->assertNotContains('Change visibility', $actions);

        $ma = new MassiveAction([
            'is_private' => 0,
            'action' => 'change_visibility',
            'action_name' => 'change_visibility',
            'processor' => 'SavedSearch',
            'initial_item' => [
                'SavedSearch' => [$private_savedsearch->getID() => $private_savedsearch->getID()],
            ],
            'items' => [
                'SavedSearch' => [$private_savedsearch->getID() => $private_savedsearch->getID()],
            ],
        ], [
            '_single_item' => [
                'itemtype' => SavedSearch::class,
                'id' => 1,
            ],
        ], 'process', null);
        SavedSearch::processMassiveActionsForOneItemtype($ma, new SavedSearch(), [$private_savedsearch->getID()]);
        $this->assertEquals(1, $ma->results['noright']);
        $this->assertEquals(0, $ma->results['ok']);
    }

    public function testCreateNotifFallsBackToSavedSearchEntity()
    {
        $this->login();

        $entity_id = getItemByTypeName(\Entity::class, '_test_child_1', true);

        $savedsearch = $this->createItem(SavedSearch::class, [
            'name'         => __FUNCTION__,
            'entities_id'  => $entity_id,
            'is_recursive' => 1,
            'users_id'     => $_SESSION['glpiID'],
            'itemtype'     => Ticket::class,
            'is_private'   => 0,
            'type'         => 1,
            'url'          => '/front/ticket.php',
        ], ['url']);

        // Reproduce the reported condition: the user has no single default
        // entity, so the previous code would insert a null `entities_id`.
        $_SESSION['glpidefault_entity'] = null;

        $savedsearch->createNotif();

        $notif = new \Notification();
        // The notification must be created (previously the insert failed with a
        // null entities_id, yet a success message was still shown).
        $this->assertTrue(
            $notif->getFromDBByCrit(['event' => 'alert_' . $savedsearch->getID()])
        );
        // With no default entity, it falls back to the saved search entity.
        $this->assertEquals($entity_id, (int) $notif->fields['entities_id']);
    }

    public function testPrepareInputAdd()
    {
        $this->login();

        $saved_search = new SavedSearch();
        // URL and type must both be provided
        $this->assertFalse($saved_search->prepareInputForAdd([
            'type' => 1,
        ]));
        $this->assertFalse($saved_search->prepareInputForAdd([
            'url' => 'https://glpi-project.org?test=1',
        ]));
        $this->assertEquals([
            'type' => 1,
            'url' => 'https://glpi-project.org?test=1',
            'query' => 'test=1',
        ], $saved_search->prepareInputForAdd([
            'type' => 1,
            'url' => 'https://glpi-project.org?test=1',
        ]));
        $this->assertEquals([
            'type' => 1,
            'url' => 'https://glpi-project.org',
            'is_private' => 0,
            'query' => '',
        ], $saved_search->prepareInputForAdd([
            'type' => 1,
            'url' => 'https://glpi-project.org',
            'is_private' => 0,
        ]));

        // Remove permissions to only allow private saved searches
        $_SESSION['glpiactiveprofile'][SavedSearch::$rightname] = 0;

        $this->assertFalse($saved_search->prepareInputForAdd([
            'type' => 1,
            'url' => 'https://glpi-project.org',
            'is_private' => 0,
        ]));
        $this->assertEquals([
            'type' => 1,
            'url' => 'https://glpi-project.org',
            'is_private' => 1,
            'query' => '',
        ], $saved_search->prepareInputForAdd([
            'type' => 1,
            'url' => 'https://glpi-project.org',
            'is_private' => 1,
        ]));
        // is_private defaults to 1 in the DB
        $this->assertEquals([
            'type' => 1,
            'url' => 'https://glpi-project.org',
            'query' => '',
        ], $saved_search->prepareInputForAdd([
            'type' => 1,
            'url' => 'https://glpi-project.org',
        ]));
    }

    public function testPrepateInputUpdate()
    {
        $this->login();

        $saved_search = new SavedSearch();
        $saved_search->fields = [
            'id' => 999,
            'type' => 1,
            'url' => 'https://glpi-project.org',
            'is_private' => 1,
        ];
        $this->assertEquals([
            'is_private' => 0,
        ], $saved_search->prepareInputForUpdate([
            'is_private' => 0,
        ]));
        $this->assertEquals([
            'is_private' => 1,
        ], $saved_search->prepareInputForUpdate([
            'is_private' => 1,
        ]));

        // Remove permissions to only allow private saved searches
        $_SESSION['glpiactiveprofile'][SavedSearch::$rightname] = 0;

        $this->assertFalse($saved_search->prepareInputForUpdate([
            'is_private' => 0,
        ]));
        $this->assertEquals([
            'is_private' => 1,
        ], $saved_search->prepareInputForUpdate([
            'is_private' => 1,
        ]));
    }

    public function testCannotSaveSearchOnNotViewableItemtype(): void
    {
        $this->login('post-only', 'postonly');
        $postonly_id = getItemByTypeName(\User::class, 'post-only', true);

        $input = [
            'name'       => 'private search',
            'type'       => SavedSearch::SEARCH,
            'is_private' => 1,
            'users_id'   => $postonly_id,
            'url'        => 'front/user.php?criteria[0][field]=5&criteria[0][searchtype]=contains&criteria[0][value]=^a',
        ];

        // Self-Service profile has no right on users
        $saved_search = new SavedSearch();
        $this->assertFalse($saved_search->add($input + ['itemtype' => \User::class]));
        $this->assertFalse($saved_search->add($input + ['itemtype' => 'NotAnItemtype']));

        // Allowed on a viewable itemtype
        $saved_search = $this->createItem(SavedSearch::class, $input + ['itemtype' => Ticket::class], ['url']);

        // Cannot switch an existing saved search to a not viewable itemtype
        $this->assertFalse($saved_search->update([
            'id'       => $saved_search->getID(),
            'itemtype' => \User::class,
        ]));
        // An explicitly submitted empty itemtype is checked too, not replaced by the current one
        $this->assertFalse($saved_search->update([
            'id'       => $saved_search->getID(),
            'itemtype' => null,
        ]));
        $this->assertTrue($saved_search->getFromDB($saved_search->getID()));
        $this->assertSame(Ticket::class, $saved_search->fields['itemtype']);
    }

    public function testCannotChangeCriteriaOfSearchOnNotViewableItemtype(): void
    {
        $postonly_id = getItemByTypeName(\User::class, 'post-only', true);
        $url = 'front/user.php?criteria[0][field]=1&criteria[0][searchtype]=contains&criteria[0][value]=^' . TU_USER . '$';

        // Saved search created by an administrator for a user without right on users
        $this->login();
        $saved_search = $this->createItem(SavedSearch::class, [
            'name'       => 'private user search',
            'type'       => SavedSearch::SEARCH,
            'itemtype'   => \User::class,
            'is_private' => 1,
            'users_id'   => $postonly_id,
            'url'        => $url,
        ], ['url']);
        $query = $saved_search->fields['query'];

        $this->login('post-only', 'postonly');

        // Criteria cannot be changed, even without submitting the itemtype
        $this->assertFalse($saved_search->update([
            'id'   => $saved_search->getID(),
            'type' => SavedSearch::SEARCH,
            'url'  => 'front/user.php?criteria[0][field]=5&criteria[0][searchtype]=contains&criteria[0][value]=^a',
        ]));
        $this->assertFalse($saved_search->update([
            'id'    => $saved_search->getID(),
            'query' => 'criteria[0][field]=5&criteria[0][searchtype]=contains&criteria[0][value]=^a',
        ]));
        $this->assertTrue($saved_search->getFromDB($saved_search->getID()));
        $this->assertSame($query, $saved_search->fields['query']);

        // Other fields can still be changed
        $this->updateItem(SavedSearch::class, $saved_search->getID(), ['name' => 'renamed search']);
    }

    public function testSearchOnNotViewableItemtypeIsNotExecuted(): void
    {
        $postonly_id = getItemByTypeName(\User::class, 'post-only', true);

        // Saved search created by an administrator for a user without right on users
        // (or created before the user lost this right)
        $this->login();
        $saved_search = $this->createItem(SavedSearch::class, [
            'name'       => 'private user search',
            'type'       => SavedSearch::SEARCH,
            'itemtype'   => \User::class,
            'is_private' => 1,
            'users_id'   => $postonly_id,
            'do_count'   => SavedSearch::COUNT_YES,
            'url'        => 'front/user.php?criteria[0][field]=1&criteria[0][searchtype]=contains&criteria[0][value]=^' . TU_USER . '$',
        ], ['url']);
        $data = $saved_search->execute(true);
        $this->assertIsArray($data);
        $this->assertSame(1, $data['data']['totalcount']);

        $this->login('post-only', 'postonly');
        $this->assertTrue($saved_search->getFromDB($saved_search->getID()));
        $this->assertNull($saved_search->execute(true));

        // No count in the saved searches list
        $mine = (new SavedSearch())->getMine(\User::class);
        $this->assertArrayHasKey($saved_search->getID(), $mine);
        $this->assertFalse($mine[$saved_search->getID()]['_error']);
        $this->assertIsNotInt($mine[$saved_search->getID()]['count']);
    }

    public function testAlertIsNotRaisedWhenSearchIsNotExecuted(): void
    {
        $postonly_id = getItemByTypeName(\User::class, 'post-only', true);

        $this->login();
        $saved_search = $this->createItem(SavedSearch::class, [
            'name'       => 'private user search',
            'type'       => SavedSearch::SEARCH,
            'itemtype'   => \User::class,
            'is_private' => 1,
            'users_id'   => $postonly_id,
            'url'        => 'front/user.php?criteria[0][field]=1&criteria[0][searchtype]=contains&criteria[0][value]=^' . TU_USER . '$',
        ], ['url']);
        // "count < 5" would be true if a missing count was compared
        $alert = $this->createItem(SavedSearch_Alert::class, [
            'savedsearches_id' => $saved_search->getID(),
            'name'             => 'alert',
            'is_active'        => 1,
            'operator'         => SavedSearch_Alert::OP_LESS,
            'value'            => 5,
            'frequency'        => 60,
        ]);

        // In CLI, the cron runs the search with its owner rights
        $task = new CronTask();
        $this->assertTrue($task->getFromDBbyName(SavedSearch_Alert::class, 'savedsearchesalerts'));
        SavedSearch_Alert::cronSavedSearchesAlerts($task);

        $this->assertSame(0, countElementsInTable(Alert::getTable(), [
            'itemtype' => SavedSearch_Alert::class,
            'items_id' => $alert->getID(),
        ]));
    }

    public function testCountCronStillMeasuresNotViewableItemtype(): void
    {
        global $DB;

        $this->login();
        $saved_search = $this->createItem(SavedSearch::class, [
            'name'       => 'all assets',
            'type'       => SavedSearch::SEARCH,
            'itemtype'   => \AllAssets::class,
            'is_private' => 1,
            'users_id'   => getItemByTypeName(\User::class, 'post-only', true),
            'url'        => 'front/allassets.php?criteria[0][field]=1&criteria[0][searchtype]=contains&criteria[0][value]=',
        ], ['url']);
        $this->assertTrue($DB->update(
            SavedSearch::getTable(),
            ['last_execution_date' => '2000-01-01 00:00:00'],
            ['id' => $saved_search->getID()]
        ));

        // `AllAssets` is only viewable from the central interface
        $this->login('post-only', 'postonly');
        $this->assertTrue($saved_search->getFromDB($saved_search->getID()));
        $this->assertNull($saved_search->execute(true));

        // The count cron only measures the execution time: it refreshes it even if the itemtype is not viewable
        $_SESSION['glpicronuserrunning'] = 'cron_phpunit';
        $this->assertNull($saved_search->execute(true));
        $task = new CronTask();
        $this->assertTrue($task->getFromDBbyName(SavedSearch::class, 'countAll'));
        $task->fields['lastrun'] = $_SESSION['glpi_currenttime'];
        SavedSearch::croncountAll($task);
        unset($_SESSION['glpicronuserrunning']);

        $this->assertTrue($saved_search->getFromDB($saved_search->getID()));
        $this->assertNotNull($saved_search->fields['last_execution_time']);
        $this->assertNotSame('2000-01-01 00:00:00', $saved_search->fields['last_execution_date']);
    }

    public function testSearchIsNotExecutedInCronContextWithoutProfile(): void
    {
        $this->login();
        $saved_search = $this->createItem(SavedSearch::class, [
            'name'       => 'all assets',
            'type'       => SavedSearch::SEARCH,
            'itemtype'   => \AllAssets::class,
            'is_private' => 1,
            'users_id'   => getItemByTypeName(\User::class, TU_USER, true),
            'url'        => 'front/allassets.php?criteria[0][field]=1&criteria[0][searchtype]=contains&criteria[0][value]=',
        ], ['url']);

        $active_profile = $_SESSION['glpiactiveprofile'];
        unset($_SESSION['glpiactiveprofile']);

        // No user to check the right for: the search is not executed, cron task or not
        $this->assertNull($saved_search->execute(true));
        $_SESSION['glpicronuserrunning'] = 'cron_phpunit';
        $this->assertNull($saved_search->execute(true));

        unset($_SESSION['glpicronuserrunning']);
        $_SESSION['glpiactiveprofile'] = $active_profile;
    }

    public function testAlertsRunWithOwnerRightsInInternalCronMode(): void
    {
        $url = 'front/user.php?criteria[0][field]=1&criteria[0][searchtype]=contains&criteria[0][value]=^' . TU_USER . '$';

        $this->login();
        $alerts_ids = [];
        foreach ([TU_USER, 'post-only'] as $owner) {
            $saved_search = $this->createItem(SavedSearch::class, [
                'name'       => 'user search of ' . $owner,
                'type'       => SavedSearch::SEARCH,
                'itemtype'   => \User::class,
                'is_private' => 1,
                'users_id'   => getItemByTypeName(\User::class, $owner, true),
                'url'        => $url,
            ], ['url']);
            // 1 result: "count < 5" is true when the search is executed
            $alerts_ids[$owner] = $this->createItem(SavedSearch_Alert::class, [
                'savedsearches_id' => $saved_search->getID(),
                'name'             => 'alert of ' . $owner,
                'is_active'        => 1,
                'operator'         => SavedSearch_Alert::OP_LESS,
                'value'            => 5,
                'frequency'        => 60,
            ])->getID();
        }

        // Internal cron mode: run from the web endpoint, without user profile
        $GLOBALS['GLPI_IS_COMMAND_LINE'] = false;
        try {
            $task = new CronTask();
            $this->assertTrue($task->getFromDBbyName(SavedSearch_Alert::class, 'savedsearchesalerts'));
            SavedSearch_Alert::cronSavedSearchesAlerts($task);
        } finally {
            unset($GLOBALS['GLPI_IS_COMMAND_LINE']);
        }

        // The owner who can view users is alerted, the one who cannot is not
        $this->assertSame(1, countElementsInTable(Alert::getTable(), [
            'itemtype' => SavedSearch_Alert::class,
            'items_id' => $alerts_ids[TU_USER],
        ]));
        $this->assertSame(0, countElementsInTable(Alert::getTable(), [
            'itemtype' => SavedSearch_Alert::class,
            'items_id' => $alerts_ids['post-only'],
        ]));
    }

    public function testPrivateSearchFormRequiresReadRight(): void
    {
        $glpi_id = getItemByTypeName(\User::class, 'glpi', true);
        $root_entity_id = getItemByTypeName('Entity', '_test_root_entity', true);

        $this->login();
        $private_other = $this->createItem(SavedSearch::class, [
            'name' => 'private search of another user',
            'users_id' => $glpi_id,
            'is_private' => 1,
            'type' => SavedSearch::SEARCH,
            'itemtype' => Ticket::class,
            'entities_id' => $root_entity_id,
            'url' => 'front/ticket.php?itemtype=Ticket',
        ], ['url']);

        // Profiles without the `bookmark_public` right rely on the ownership of
        // their private searches only.
        $this->login('normal', 'normal');
        $_SESSION['glpiactiveprofile'][SavedSearch::$rightname] = 0;

        $this->expectException(AccessDeniedHttpException::class);
        try {
            ob_start();
            (new SavedSearch())->showForm($private_other->getID(), ['ajax' => true]);
        } finally {
            ob_end_clean();
        }
    }

    public function testAjaxCreateRequiresReadAndUpdateToEditSearch(): void
    {
        $glpi_id = getItemByTypeName(\User::class, 'glpi', true);
        $entity_a_id = getItemByTypeName('Entity', '_test_child_1', true);
        $entity_b_id = getItemByTypeName('Entity', '_test_child_2', true);

        $this->login();
        $private_other = $this->createItem(SavedSearch::class, [
            'name' => 'private search of another user',
            'users_id' => $glpi_id,
            'is_private' => 1,
            'type' => SavedSearch::SEARCH,
            'itemtype' => Ticket::class,
            'entities_id' => $entity_a_id,
            'url' => 'front/ticket.php?itemtype=Ticket',
        ], ['url']);
        // Public search updatable by the `bookmark_public` right, but located in
        // an entity that is not active for the current session.
        $public_other_entity = $this->createItem(SavedSearch::class, [
            'name' => 'public search of another entity',
            'users_id' => $glpi_id,
            'is_private' => 0,
            'type' => SavedSearch::SEARCH,
            'itemtype' => Ticket::class,
            'entities_id' => $entity_b_id,
            'url' => 'front/ticket.php?itemtype=Ticket',
        ], ['url']);

        $this->login('normal', 'normal');
        $_SESSION['glpiactiveprofile'][SavedSearch::$rightname] = READ | UPDATE;
        $this->setEntity($entity_a_id, false);

        foreach ([$private_other, $public_other_entity] as $unreadable_search) {
            $this->assertCreationForm($unreadable_search);
        }

        $this->setEntity($entity_b_id, false);
        $_SESSION['glpiactiveprofile'][SavedSearch::$rightname] = READ;
        $this->assertTrue($public_other_entity->can($public_other_entity->getID(), READ));
        $this->assertFalse($public_other_entity->can($public_other_entity->getID(), UPDATE));
        $this->assertCreationForm($public_other_entity);
    }

    private function assertCreationForm(SavedSearch $search): void
    {
        $html = $this->renderAjaxForm($search);
        $this->assertStringNotContainsString($search->fields['name'], $html);
        $this->assertStringContainsString('name="add"', $html);
        $this->assertStringNotContainsString('name="id"', $html);
    }

    public function testOwnerCanStillOpenOwnPrivateSearchForm(): void
    {
        $normal_id = getItemByTypeName(\User::class, 'normal', true);
        $root_entity_id = getItemByTypeName('Entity', '_test_root_entity', true);

        $this->login();
        $private_own = $this->createItem(SavedSearch::class, [
            'name' => 'private search of the current user',
            'users_id' => $normal_id,
            'is_private' => 1,
            'type' => SavedSearch::SEARCH,
            'itemtype' => Ticket::class,
            'entities_id' => $root_entity_id,
            'url' => 'front/ticket.php?itemtype=Ticket',
        ], ['url']);

        $this->login('normal', 'normal');
        $_SESSION['glpiactiveprofile'][SavedSearch::$rightname] = 0;

        $html = $this->renderAjaxForm($private_own);
        $this->assertStringContainsString($private_own->fields['name'], $html);
        $this->assertStringContainsString('name="id"', $html);
    }

    private function renderAjaxForm(SavedSearch $search): string
    {
        $get = $_GET;
        $request = $_REQUEST;
        $_GET = $_REQUEST = [
            'action' => 'create',
            'id' => $search->getID(),
            'type' => SavedSearch::SEARCH,
            'url' => 'front/ticket.php?itemtype=Ticket',
            'itemtype' => Ticket::class,
        ];
        $level = ob_get_level();
        ob_start();
        try {
            include GLPI_ROOT . '/ajax/savedsearch.php';
            return ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            $_GET = $get;
            $_REQUEST = $request;
        }
    }
}
