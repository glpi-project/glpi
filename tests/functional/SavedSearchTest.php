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

use Glpi\Tests\DbTestCase;
use MassiveAction;
use SavedSearch;
use Ticket;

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

    /**
     * Without the `bookmark_public` right, a user keeps full access to its own
     * private searches, and only to them.
     */
    public function testOwnerAccessToPrivateSearch(): void
    {
        $this->login();
        $entity_id = $this->getTestRootEntity(true);
        $normal_id = getItemByTypeName(\User::class, 'normal', true);
        $glpi_id   = getItemByTypeName(\User::class, 'glpi', true);

        $input = [
            'type'         => 1,
            'itemtype'     => 'Ticket',
            'is_private'   => 1,
            'entities_id'  => $entity_id,
            'url'          => 'front/ticket.php?itemtype=Ticket',
        ];
        $own   = $this->createItem(SavedSearch::class, ['name' => 'own', 'users_id' => $normal_id] + $input, ['url']);
        $other = $this->createItem(SavedSearch::class, ['name' => 'other', 'users_id' => $glpi_id] + $input, ['url']);

        $this->login('normal', 'normal');
        $_SESSION['glpiactiveprofile'][SavedSearch::$rightname] = 0;

        $own_input = ['users_id' => $normal_id] + $input;
        $this->assertTrue((new SavedSearch())->can(-1, CREATE, $own_input));
        $other_input = ['users_id' => $glpi_id] + $input;
        $this->assertFalse((new SavedSearch())->can(-1, CREATE, $other_input));

        foreach ([READ, UPDATE, DELETE, PURGE] as $right) {
            $this->assertTrue((new SavedSearch())->can($own->getID(), $right), "Owner right $right");
            $this->assertFalse((new SavedSearch())->can($other->getID(), $right), "Non-owner right $right");
        }
        $this->assertFalse((new SavedSearch())->can($own->getID(), READNOTE));
    }

    /**
     * ajax/savedsearch.php?action=create must not render another user's private
     * saved search, and showForm() must enforce READ even when called directly.
     */
    public function testAjaxCreateRestrictedToReadablePrivateSearch(): void
    {
        $normal_id = getItemByTypeName(\User::class, 'normal', true);
        $glpi_id   = getItemByTypeName(\User::class, 'glpi', true);
        $input = [
            'type'        => 1,
            'itemtype'    => 'Ticket',
            'is_private'  => 1,
            'entities_id' => $this->getTestRootEntity(true),
            'url'         => 'front/ticket.php?itemtype=Ticket',
        ];
        $private_other = $this->createItem(SavedSearch::class, ['name' => 'PrivateOtherAjaxProbe', 'users_id' => $glpi_id] + $input, ['url']);
        $private_own   = $this->createItem(SavedSearch::class, ['name' => 'PrivateOwnAjaxProbe', 'users_id' => $normal_id] + $input, ['url']);
        $name_other    = $private_other->fields['id'];

        $this->login('normal', 'normal');
        $_SESSION['glpiactiveprofile'][SavedSearch::$rightname] = 0;

        // Direct showForm() call on another user's private search must be denied.
        $denied = false;
        try {
            ob_start();
            (new SavedSearch())->showForm($private_other->getID(), ['ajax' => true]);
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) {
            $denied = true;
        } finally {
            ob_end_clean();
        }
        $this->assertTrue($denied, 'showForm() must deny READ on a private saved search owned by another user');

        // ajax/savedsearch.php?action=create with the other user's id must not render it.
        $_GET = $_REQUEST = [
            'action'   => 'create',
            'id'       => $private_other->getID(),
            'type'     => 1,
            'url'      => 'front/ticket.php?itemtype=Ticket',
            'itemtype' => 'Ticket',
        ];
        $html = '';
        try {
            $level = ob_get_level();
            ob_start();
            include GLPI_ROOT . '/ajax/savedsearch.php';
            $html = ob_get_clean();
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException) {
            while (ob_get_level() > $level) { ob_end_clean(); }
        } finally {
            $_GET = $_REQUEST = [];
        }
        $this->assertStringNotContainsString('PrivateOtherAjaxProbe', $html);

        // Owner can still open their own private search form.
        ob_start();
        try {
            $this->assertTrue((new SavedSearch())->showForm($private_own->getID(), ['ajax' => true]));
        } finally {
            ob_end_clean();
        }
    }
}
