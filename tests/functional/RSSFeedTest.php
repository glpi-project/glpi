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

/* Test for inc/rssfeed.class.php */

class RSSFeedTest extends DbTestCase
{
    public function testChildGroupInheritsParentGroupVisibilityInListCriteria(): void
    {
        global $DB;

        $this->login();
        $parent_group = $this->createItem("Group", ['name' => 'RSS parent group']);
        $child_group = $this->createItem("Group", [
            'name' => 'RSS child group',
            'groups_id' => $parent_group->getID(),
        ]);

        $tech_user = getItemByTypeName("User", "tech", true);
        $this->createItem("Group_User", ['users_id' => $tech_user, 'groups_id' => $child_group->getID()]);

        $rssfeed = $this->createItem("RSSFeed", [
            'name'      => 'RSS feed visible to parent group',
            'url'       => 'https://glpi-project.org/feed',
            'users_id'  => \Session::getLoginUserID(),
            'is_active' => 1,
        ]);
        $this->createItem("Group_RSSFeed", [
            'rssfeeds_id'           => $rssfeed->getID(),
            'groups_id'             => $parent_group->getID(),
            'no_entity_restriction' => 1,
        ]);

        $this->login('tech', 'tech');
        $criteria = array_merge(\RSSFeed::getVisibilityCriteria(), [
            'SELECT' => 'name',
            'FROM'   => \RSSFeed::getTable(),
        ]);
        $names = array_column(iterator_to_array($DB->request($criteria)), 'name');
        $this->assertContains('RSS feed visible to parent group', $names);
    }

    public function testDuplicateVisibilityTargetIsRejected(): void
    {
        global $DB;

        $this->login();
        $rssfeed = $this->createItem('RSSFeed', [
            'name'      => 'RSS duplicate visibility test',
            'url'       => 'https://glpi-project.org/feed',
            'users_id'  => \Session::getLoginUserID(),
            'is_active' => 1,
        ]);
        $group_id   = $this->createItem('Group', ['name' => 'RSS dup group'])->getID();
        $profile_id = getItemByTypeName('Profile', 'Admin', true);
        $user_id    = getItemByTypeName('User', TU_USER, true);
        $sub_entity = $this->createItem('Entity', ['name' => 'RSS sub entity', 'entities_id' => 0])->getID();

        // Group: same entity rejected, different entity allowed, "NULL" (no restriction) duplicate rejected
        $this->assertGreaterThan(0, (int) (new \Group_RSSFeed())->add([
            'rssfeeds_id' => $rssfeed->getID(),
            'groups_id'   => $group_id,
            'entities_id' => 0,
        ]));
        $this->assertFalse((new \Group_RSSFeed())->add([
            'rssfeeds_id' => $rssfeed->getID(),
            'groups_id'   => $group_id,
            'entities_id' => 0,
        ]));
        $this->hasSessionMessages(ERROR, ['Relation already exists.']);

        $this->assertGreaterThan(0, (int) (new \Group_RSSFeed())->add([
            'rssfeeds_id' => $rssfeed->getID(),
            'groups_id'   => $group_id,
            'entities_id' => $sub_entity,
        ]));

        $this->assertGreaterThan(0, (int) (new \Group_RSSFeed())->add([
            'rssfeeds_id'           => $rssfeed->getID(),
            'groups_id'             => $group_id,
            'entities_id'           => 'NULL',
            'no_entity_restriction' => 1,
        ]));
        $this->assertFalse((new \Group_RSSFeed())->add([
            'rssfeeds_id'           => $rssfeed->getID(),
            'groups_id'             => $group_id,
            'entities_id'           => 'NULL',
            'no_entity_restriction' => 1,
        ]));
        $this->hasSessionMessages(ERROR, ['Relation already exists.']);

        // Profile
        $this->assertGreaterThan(0, (int) (new \Profile_RSSFeed())->add([
            'rssfeeds_id' => $rssfeed->getID(),
            'profiles_id' => $profile_id,
            'entities_id' => 0,
        ]));
        $this->assertFalse((new \Profile_RSSFeed())->add([
            'rssfeeds_id' => $rssfeed->getID(),
            'profiles_id' => $profile_id,
            'entities_id' => 0,
        ]));
        $this->hasSessionMessages(ERROR, ['Relation already exists.']);

        $this->assertGreaterThan(0, (int) (new \Profile_RSSFeed())->add([
            'rssfeeds_id' => $rssfeed->getID(),
            'profiles_id' => $profile_id,
            'entities_id' => $sub_entity,
        ]));

        $this->assertGreaterThan(0, (int) (new \Profile_RSSFeed())->add([
            'rssfeeds_id'           => $rssfeed->getID(),
            'profiles_id'           => $profile_id,
            'entities_id'           => 'NULL',
            'no_entity_restriction' => 1,
        ]));
        $this->assertFalse((new \Profile_RSSFeed())->add([
            'rssfeeds_id'           => $rssfeed->getID(),
            'profiles_id'           => $profile_id,
            'entities_id'           => 'NULL',
            'no_entity_restriction' => 1,
        ]));
        $this->hasSessionMessages(ERROR, ['Relation already exists.']);

        // Entity
        $this->assertGreaterThan(0, (int) (new \Entity_RSSFeed())->add([
            'rssfeeds_id' => $rssfeed->getID(),
            'entities_id' => 0,
        ]));
        $this->assertFalse((new \Entity_RSSFeed())->add([
            'rssfeeds_id' => $rssfeed->getID(),
            'entities_id' => 0,
        ]));
        $this->hasSessionMessages(ERROR, ['Relation already exists.']);

        // User
        $this->assertGreaterThan(0, (int) (new \RSSFeed_User())->add([
            'rssfeeds_id' => $rssfeed->getID(),
            'users_id'    => $user_id,
        ]));
        $this->assertFalse((new \RSSFeed_User())->add([
            'rssfeeds_id' => $rssfeed->getID(),
            'users_id'    => $user_id,
        ]));
        $this->hasSessionMessages(ERROR, ['Relation already exists.']);

        // Direct DB inserts must also be rejected by UNIQUE KEY unicity
        $db_duplicates = [
            \Group_RSSFeed::getTable() => [
                'rssfeeds_id' => $rssfeed->getID(),
                'groups_id'   => $group_id,
                'entities_id' => 0,
            ],
            \Profile_RSSFeed::getTable() => [
                'rssfeeds_id' => $rssfeed->getID(),
                'profiles_id' => $profile_id,
                'entities_id' => 0,
            ],
            \Entity_RSSFeed::getTable() => [
                'rssfeeds_id' => $rssfeed->getID(),
                'entities_id' => 0,
            ],
            \RSSFeed_User::getTable() => [
                'rssfeeds_id' => $rssfeed->getID(),
                'users_id'    => $user_id,
            ],
        ];
        foreach ($db_duplicates as $table => $row) {
            try {
                $DB->insert($table, $row);
                $this->fail(sprintf('Expected RuntimeException for duplicate row in %s', $table));
            } catch (\RuntimeException $e) {
                $this->assertMatchesRegularExpression(
                    "/Duplicate entry .+ for key '({$table}\.)?unicity' \(1062\)/",
                    $e->getMessage()
                );
            }
        }
    }

    public function testPurgingEntityWithDuplicateGroupAndProfileTargets(): void
    {
        $this->login();
        $rssfeed = $this->createItem('RSSFeed', [
            'name'      => 'RSS entity purge test',
            'url'       => 'https://glpi-project.org/feed',
            'users_id'  => \Session::getLoginUserID(),
            'is_active' => 1,
        ]);
        $group_id   = $this->createItem('Group', ['name' => 'RSS purge group'])->getID();
        $profile_id = getItemByTypeName('Profile', 'Admin', true);
        $sub_entity = $this->createItem('Entity', ['name' => 'RSS purge sub entity', 'entities_id' => 0]);

        $this->createItem(\Group_RSSFeed::class, [
            'rssfeeds_id' => $rssfeed->getID(),
            'groups_id'   => $group_id,
            'entities_id' => 0,
        ]);
        $this->createItem(\Group_RSSFeed::class, [
            'rssfeeds_id' => $rssfeed->getID(),
            'groups_id'   => $group_id,
            'entities_id' => $sub_entity->getID(),
        ]);
        $this->createItem(\Group_RSSFeed::class, [
            'rssfeeds_id'           => $rssfeed->getID(),
            'groups_id'             => $group_id,
            'entities_id'           => 'NULL',
            'no_entity_restriction' => 1,
        ]);
        $this->createItem(\Profile_RSSFeed::class, [
            'rssfeeds_id' => $rssfeed->getID(),
            'profiles_id' => $profile_id,
            'entities_id' => 0,
        ]);
        $this->createItem(\Profile_RSSFeed::class, [
            'rssfeeds_id' => $rssfeed->getID(),
            'profiles_id' => $profile_id,
            'entities_id' => $sub_entity->getID(),
        ]);

        $this->assertTrue($sub_entity->delete(['id' => $sub_entity->getID()], true));

        $this->assertSame(0, countElementsInTable(\Group_RSSFeed::getTable(), [
            'rssfeeds_id' => $rssfeed->getID(),
            'entities_id' => $sub_entity->getID(),
        ]));
        $this->assertSame(1, countElementsInTable(\Group_RSSFeed::getTable(), [
            'rssfeeds_id' => $rssfeed->getID(),
            'groups_id'   => $group_id,
            'entities_id' => 0,
        ]));
        $this->assertSame(1, countElementsInTable(\Group_RSSFeed::getTable(), [
            'rssfeeds_id'           => $rssfeed->getID(),
            'groups_id'             => $group_id,
            'entities_id'           => null,
            'no_entity_restriction' => 1,
        ]));
        $this->assertSame(0, countElementsInTable(\Profile_RSSFeed::getTable(), [
            'rssfeeds_id' => $rssfeed->getID(),
            'entities_id' => $sub_entity->getID(),
        ]));
        $this->assertSame(1, countElementsInTable(\Profile_RSSFeed::getTable(), [
            'rssfeeds_id' => $rssfeed->getID(),
            'profiles_id' => $profile_id,
            'entities_id' => 0,
        ]));
    }
}
