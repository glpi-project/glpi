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

/* Test for inc/reminder.class.php */

class ReminderTest extends DbTestCase
{
    public function testAddVisibilityRestrict()
    {
        $test_root       = getItemByTypeName('Entity', '_test_root_entity', true);
        $test_child_1    = getItemByTypeName('Entity', '_test_child_1', true);
        $test_child_2    = getItemByTypeName('Entity', '_test_child_2', true);
        $test_child_3    = getItemByTypeName('Entity', '_test_child_3', true);

        $all_entities = "'0', '$test_root', '$test_child_1', '$test_child_2', '$test_child_3'";

        //first, as a super-admin
        $this->login();
        $users_id = \Session::getLoginUserID();
        $expected = preg_replace('/\s+/', ' ', "(`glpi_reminders`.`users_id` = '$users_id'
               OR `glpi_reminders_users`.`users_id` = '$users_id'
               OR (`glpi_profiles_reminders`.`profiles_id` = '4'
                    AND (`glpi_profiles_reminders`.`no_entity_restriction` = '1'
                         OR ((`glpi_profiles_reminders`.`entities_id` IN ('$test_root', '$test_child_1', '$test_child_2', '$test_child_3')
                                   OR (`glpi_profiles_reminders`.`is_recursive` = '1'
                                        AND `glpi_profiles_reminders`.`entities_id` IN ('0'))))))
               OR ((`glpi_entities_reminders`.`entities_id` IN ('$test_root', '$test_child_1', '$test_child_2', '$test_child_3')
                         OR (`glpi_entities_reminders`.`is_recursive` = '1'
                              AND `glpi_entities_reminders`.`entities_id` IN ('0')))))");
        $this->assertSame(
            $expected,
            \Reminder::addVisibilityRestrict()
        );

        $this->login('normal', 'normal');
        // 'normal' user has access to all entities in the test DB, so glpishowallentities=1
        // and getEntitiesRestrictCriteria returns 'true' (no restriction needed) for the
        // profiles block. glpi_entities_reminders uses $complete_request=true so it still
        // returns the explicit IN list.
        $expected = preg_replace('/\s+/', ' ', "(`glpi_reminders`.`users_id` = '5'
               OR `glpi_reminders_users`.`users_id` = '5'
               OR (`glpi_profiles_reminders`.`profiles_id` = '2'
                    AND (`glpi_profiles_reminders`.`no_entity_restriction` = '1'
                         OR (true)))
               OR (`glpi_entities_reminders`.`entities_id` IN ($all_entities)))");
        $this->assertSame(
            $expected,
            trim(preg_replace('/\s+/', ' ', \Reminder::addVisibilityRestrict()))
        );

        // Both 'tech' and 'normal' users have access to all entities in the test DB,
        // so glpishowallentities=1 and the profiles/groups entity blocks get 'true'.
        $this->login('tech', 'tech');
        $expected = preg_replace('/\s+/', ' ', "(`glpi_reminders`.`users_id` = '4'
               OR `glpi_reminders_users`.`users_id` = '4'
               OR (`glpi_profiles_reminders`.`profiles_id` = '6'
                    AND (`glpi_profiles_reminders`.`no_entity_restriction` = '1'
                         OR (true)))
               OR (`glpi_entities_reminders`.`entities_id` IN ($all_entities)))");
        $this->assertSame(
            $expected,
            trim(preg_replace('/\s+/', ' ', \Reminder::addVisibilityRestrict()))
        );

        $bkp_groups = $_SESSION['glpigroups'];
        $_SESSION['glpigroups'] = [42, 1337];
        $str = \Reminder::addVisibilityRestrict();
        $_SESSION['glpigroups'] = $bkp_groups;
        $expected = preg_replace('/\s+/', ' ', "(`glpi_reminders`.`users_id` = '4'
               OR `glpi_reminders_users`.`users_id` = '4'
               OR (`glpi_groups_reminders`.`groups_id` IN ('42', '1337')
                    AND (`glpi_groups_reminders`.`no_entity_restriction` = '1'
                         OR (true)))
               OR (`glpi_profiles_reminders`.`profiles_id` = '6'
                    AND (`glpi_profiles_reminders`.`no_entity_restriction` = '1'
                         OR (true)))
               OR (`glpi_entities_reminders`.`entities_id` IN ($all_entities)))");
        $this->assertSame(
            $expected,
            trim(preg_replace('/\s+/', ' ', $str))
        );
    }

    public function testChildGroupInheritsParentGroupVisibilityInListCriteria(): void
    {
        global $DB;

        $this->login();
        $parent_group = $this->createItem("Group", ['name' => 'Reminder parent group']);
        $child_group = $this->createItem("Group", [
            'name' => 'Reminder child group',
            'groups_id' => $parent_group->getID(),
        ]);

        $tech_user = getItemByTypeName("User", "tech", true);
        $this->createItem("Group_User", ['users_id' => $tech_user, 'groups_id' => $child_group->getID()]);

        $reminder = $this->createItem("Reminder", [
            'name'     => 'Reminder visible to parent group',
            'text'     => 'Reminder visible to parent group',
            'users_id' => \Session::getLoginUserID(),
        ]);
        $this->createItem("Group_Reminder", [
            'reminders_id'          => $reminder->getID(),
            'groups_id'             => $parent_group->getID(),
            'no_entity_restriction' => 1,
        ]);

        $this->login('tech', 'tech');
        $criteria = array_merge(\Reminder::getVisibilityCriteria(), [
            'SELECT' => 'name',
            'FROM'   => \Reminder::getTable(),
        ]);
        $names = array_column(iterator_to_array($DB->request($criteria)), 'name');
        $this->assertContains('Reminder visible to parent group', $names);
    }

    public function testGetListCriteriaIsValid(): void
    {
        global $DB;
        $this->login('post-only', 'postonly');
        $criteria = \Reminder::getListCriteria();
        $this->assertFalse($DB->request($criteria['public'])->isFailed(), 'Public criteria is not valid for post-only user');
        $this->assertFalse($DB->request($criteria['personal'])->isFailed(), 'Personal criteria is not valid for post-only user');

        $this->login();
        $criteria = \Reminder::getListCriteria();
        $this->assertFalse($DB->request($criteria['public'])->isFailed(), 'Public criteria is not valid for TU_USER user');
        $this->assertFalse($DB->request($criteria['personal'])->isFailed(), 'Personal criteria is not valid for TU_USER user');
    }

    public function testDuplicateVisibilityTargetIsRejected(): void
    {
        global $DB;

        $this->login();
        $reminder = $this->createItem('Reminder', [
            'name'     => 'Reminder duplicate visibility test',
            'text'     => 'Reminder duplicate visibility test',
            'users_id' => \Session::getLoginUserID(),
        ]);
        $group_id   = $this->createItem('Group', ['name' => 'Reminder dup group'])->getID();
        $profile_id = getItemByTypeName('Profile', 'Admin', true);
        $user_id    = getItemByTypeName('User', TU_USER, true);
        $sub_entity = $this->createItem('Entity', ['name' => 'Reminder sub entity', 'entities_id' => 0])->getID();

        // Group: same entity rejected, different entity allowed, "NULL" (no restriction) duplicate rejected
        $this->assertGreaterThan(0, (int) (new \Group_Reminder())->add([
            'reminders_id' => $reminder->getID(),
            'groups_id'    => $group_id,
            'entities_id'  => 0,
        ]));
        $this->assertFalse((new \Group_Reminder())->add([
            'reminders_id' => $reminder->getID(),
            'groups_id'    => $group_id,
            'entities_id'  => 0,
        ]));
        $this->hasSessionMessages(ERROR, ['Relation already exists.']);

        $this->assertGreaterThan(0, (int) (new \Group_Reminder())->add([
            'reminders_id' => $reminder->getID(),
            'groups_id'    => $group_id,
            'entities_id'  => $sub_entity,
        ]));

        $this->assertGreaterThan(0, (int) (new \Group_Reminder())->add([
            'reminders_id'          => $reminder->getID(),
            'groups_id'             => $group_id,
            'entities_id'           => 'NULL',
            'no_entity_restriction' => 1,
        ]));
        $this->assertFalse((new \Group_Reminder())->add([
            'reminders_id'          => $reminder->getID(),
            'groups_id'             => $group_id,
            'entities_id'           => 'NULL',
            'no_entity_restriction' => 1,
        ]));
        $this->hasSessionMessages(ERROR, ['Relation already exists.']);

        // Profile
        $this->assertGreaterThan(0, (int) (new \Profile_Reminder())->add([
            'reminders_id' => $reminder->getID(),
            'profiles_id'  => $profile_id,
            'entities_id'  => 0,
        ]));
        $this->assertFalse((new \Profile_Reminder())->add([
            'reminders_id' => $reminder->getID(),
            'profiles_id'  => $profile_id,
            'entities_id'  => 0,
        ]));
        $this->hasSessionMessages(ERROR, ['Relation already exists.']);

        $this->assertGreaterThan(0, (int) (new \Profile_Reminder())->add([
            'reminders_id' => $reminder->getID(),
            'profiles_id'  => $profile_id,
            'entities_id'  => $sub_entity,
        ]));

        $this->assertGreaterThan(0, (int) (new \Profile_Reminder())->add([
            'reminders_id'          => $reminder->getID(),
            'profiles_id'           => $profile_id,
            'entities_id'           => 'NULL',
            'no_entity_restriction' => 1,
        ]));
        $this->assertFalse((new \Profile_Reminder())->add([
            'reminders_id'          => $reminder->getID(),
            'profiles_id'           => $profile_id,
            'entities_id'           => 'NULL',
            'no_entity_restriction' => 1,
        ]));
        $this->hasSessionMessages(ERROR, ['Relation already exists.']);

        // Entity
        $this->assertGreaterThan(0, (int) (new \Entity_Reminder())->add([
            'reminders_id' => $reminder->getID(),
            'entities_id'  => 0,
        ]));
        $this->assertFalse((new \Entity_Reminder())->add([
            'reminders_id' => $reminder->getID(),
            'entities_id'  => 0,
        ]));
        $this->hasSessionMessages(ERROR, ['Relation already exists.']);

        // User
        $this->assertGreaterThan(0, (int) (new \Reminder_User())->add([
            'reminders_id' => $reminder->getID(),
            'users_id'     => $user_id,
        ]));
        $this->assertFalse((new \Reminder_User())->add([
            'reminders_id' => $reminder->getID(),
            'users_id'     => $user_id,
        ]));
        $this->hasSessionMessages(ERROR, ['Relation already exists.']);

        // Direct DB inserts must also be rejected by UNIQUE KEY unicity
        $db_duplicates = [
            \Group_Reminder::getTable() => [
                'reminders_id' => $reminder->getID(),
                'groups_id'    => $group_id,
                'entities_id'  => 0,
            ],
            \Profile_Reminder::getTable() => [
                'reminders_id' => $reminder->getID(),
                'profiles_id'  => $profile_id,
                'entities_id'  => 0,
            ],
            \Entity_Reminder::getTable() => [
                'reminders_id' => $reminder->getID(),
                'entities_id'  => 0,
            ],
            \Reminder_User::getTable() => [
                'reminders_id' => $reminder->getID(),
                'users_id'     => $user_id,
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
}
