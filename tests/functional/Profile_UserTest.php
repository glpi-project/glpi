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

use Glpi\DBAL\QueryExpression;
use Glpi\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Profile;
use Profile_User;
use User;

use function Safe\ob_get_clean;
use function Safe\ob_start;

/**
 * Tests for Profile_User class
 */
class Profile_UserTest extends DbTestCase
{
    /**
     * Tests for Profile_User->canPurgeItem()
     *
     * @return void
     */
    public function testCanPurgeItem(): void
    {
        // Default: only one super admin account
        $super_admin = getItemByTypeName('Profile', 'Super-Admin');
        $this->assertTrue($super_admin->isLastSuperAdminProfile());

        // Default: 3 super admin account authorizations
        $authorizations = (new Profile_User())->find([
            'profiles_id' => $super_admin->fields['id'],
        ]);
        $this->assertCount(3, $authorizations);
        $glpi_users_id = getItemByTypeName('User', 'glpi', true);
        $tu_users_id = getItemByTypeName('User', TU_USER, true);
        $jsmith_users_id = getItemByTypeName('User', 'jsmith123', true);

        $auth_array = array_column($authorizations, 'users_id');
        $this->assertContains($glpi_users_id, $auth_array);
        $this->assertContains($tu_users_id, $auth_array);
        $this->assertContains($jsmith_users_id, $auth_array);

        $authorizations_by_user_id = [];
        foreach ($authorizations as $authorization) {
            $authorizations_by_user_id[$authorization['users_id']] = $authorization['id'];
        }

        // Delete 2 authorizations
        $this->login('glpi', 'glpi');
        $this->assertTrue(Profile_User::getById($authorizations_by_user_id[$tu_users_id])->canPurgeItem());
        $this->assertTrue((new Profile_User())->delete(['id' => $authorizations_by_user_id[$tu_users_id]], 1));
        $this->assertTrue(Profile_User::getById($authorizations_by_user_id[$jsmith_users_id])->canPurgeItem());
        $this->assertTrue((new Profile_User())->delete(['id' => $authorizations_by_user_id[$jsmith_users_id]], 1));

        // Last user, can't be purged
        $this->assertFalse(Profile_User::getById($authorizations_by_user_id[$glpi_users_id])->canPurgeItem());
        // Can still be purged by calling delete, maybe it should not be possible ?
        $this->assertTrue((new Profile_User())->delete(['id' => $authorizations_by_user_id[$glpi_users_id]], 1));
    }

    public function testCannotPurgeAuthorizationWithMoreRights(): void
    {
        $this->login('tech', 'tech');

        // Super-Admin authorization: more rights than the current user
        $super_admin_auth = new Profile_User();
        $this->assertTrue($super_admin_auth->getFromDBByCrit([
            'users_id'    => getItemByTypeName('User', 'jsmith123', true),
            'profiles_id' => getItemByTypeName('Profile', 'Super-Admin', true),
        ]));
        $this->assertFalse($super_admin_auth->canPurgeItem());

        // Self-Service authorization: less rights than the current user
        $self_service_auth = new Profile_User();
        $this->assertTrue($self_service_auth->getFromDBByCrit([
            'users_id'    => getItemByTypeName('User', 'post-only', true),
            'profiles_id' => getItemByTypeName('Profile', 'Self-Service', true),
        ]));
        $this->assertTrue($self_service_auth->canPurgeItem());
    }

    public function testCannotPurgeAuthorizationOutsideAccessibleEntity(): void
    {
        $root_entity      = getItemByTypeName(\Entity::class, '_test_root_entity');
        $child_entity     = getItemByTypeName(\Entity::class, '_test_child_1');
        $post_only_id     = getItemByTypeName('User', 'post-only', true);
        $self_service_id  = getItemByTypeName('Profile', 'Self-Service', true);

        // Create the authorizations as a super-admin, so fixture setup isn't
        // itself affected by the entity/rights restrictions under test.
        $this->login('glpi', 'glpi');
        $outside_entity_auth = $this->createItem(Profile_User::class, [
            'users_id'     => $post_only_id,
            'profiles_id'  => $self_service_id,
            'entities_id'  => $root_entity->getID(),
            'is_recursive' => 0,
        ]);
        $inside_entity_auth = $this->createItem(Profile_User::class, [
            'users_id'     => $post_only_id,
            'profiles_id'  => $self_service_id,
            'entities_id'  => $child_entity->getID(),
            'is_recursive' => 0,
        ]);

        // tech must not be able to purge an authorization in another entity.
        $this->login('tech', 'tech');
        $this->setEntity($child_entity->getID(), false);

        $this->assertFalse($outside_entity_auth->canPurgeItem());
        $this->assertTrue($inside_entity_auth->canPurgeItem());
    }

    public function testCannotUpdateAuthorizationOutsideAccessibleScope(): void
    {
        $root_entity     = getItemByTypeName(\Entity::class, '_test_root_entity');
        $child_entity    = getItemByTypeName(\Entity::class, '_test_child_1');
        $post_only_id    = getItemByTypeName('User', 'post-only', true);
        $self_service_id = getItemByTypeName('Profile', 'Self-Service', true);
        $technician_id   = getItemByTypeName('Profile', 'Technician', true);

        // Delegated admin: non-recursive authorization on the child entity only.
        $this->login('glpi', 'glpi');
        $this->createItem(User::class, [
            'name'          => 'delegated_admin',
            'password'      => 'delegated_admin',
            'password2'     => 'delegated_admin',
            '_profiles_id'  => $technician_id,
            '_entities_id'  => $child_entity->getID(),
            '_is_recursive' => 0,
        ], ['password', 'password2']);
        $auth = $this->createItem(Profile_User::class, [
            'users_id'     => $post_only_id,
            'profiles_id'  => $self_service_id,
            'entities_id'  => $child_entity->getID(),
            'is_recursive' => 0,
        ]);

        $this->login('delegated_admin', 'delegated_admin');
        $this->setEntity($child_entity->getID(), false);

        // Entity out of scope
        $this->assertFalse($auth->update([
            'id'          => $auth->getID(),
            'entities_id' => $root_entity->getID(),
        ]));
        $this->assertTrue($auth->getFromDB($auth->getID()));
        $this->assertSame($child_entity->getID(), (int) $auth->fields['entities_id']);

        // Recursion without recursive access
        $this->assertFalse($auth->update([
            'id'           => $auth->getID(),
            'is_recursive' => 1,
        ]));
        $this->assertTrue($auth->getFromDB($auth->getID()));
        $this->assertSame(0, (int) $auth->fields['is_recursive']);

        // Allowed for a super-admin
        $this->login('glpi', 'glpi');
        $this->assertTrue($auth->update([
            'id'           => $auth->getID(),
            'is_recursive' => 1,
        ]));
        $this->assertTrue($auth->update([
            'id'          => $auth->getID(),
            'entities_id' => $root_entity->getID(),
        ]));
    }

    public function testCanUpdateAuthorizationInsideAccessibleScope(): void
    {
        global $DB;

        $root_entity     = getItemByTypeName(\Entity::class, '_test_root_entity');
        $child_entity    = getItemByTypeName(\Entity::class, '_test_child_1');
        $post_only_id    = getItemByTypeName('User', 'post-only', true);
        $self_service_id = getItemByTypeName('Profile', 'Self-Service', true);
        $technician_id   = getItemByTypeName('Profile', 'Technician', true);

        // Recursive on root, no user DELETE/PURGE right: not needed for a scope change.
        $DB->update('glpi_profilerights', ['rights' => READ | CREATE | UPDATE], [
            'profiles_id' => $technician_id,
            'name'        => 'user',
        ]);
        $this->login('glpi', 'glpi');
        $this->createItem(User::class, [
            'name'          => 'delegated_admin',
            'password'      => 'delegated_admin',
            'password2'     => 'delegated_admin',
            '_profiles_id'  => $technician_id,
            '_entities_id'  => $root_entity->getID(),
            '_is_recursive' => 1,
        ], ['password', 'password2']);
        $auth = $this->createItem(Profile_User::class, [
            'users_id'     => $post_only_id,
            'profiles_id'  => $self_service_id,
            'entities_id'  => $child_entity->getID(),
            'is_recursive' => 0,
        ]);

        $this->login('delegated_admin', 'delegated_admin');
        $this->setEntity($root_entity->getID(), true);

        $this->assertTrue($auth->update([
            'id'           => $auth->getID(),
            'is_recursive' => 1,
        ]));
        $this->assertTrue($auth->update([
            'id'          => $auth->getID(),
            'entities_id' => $root_entity->getID(),
        ]));
        $this->assertTrue($auth->getFromDB($auth->getID()));
        $this->assertSame($root_entity->getID(), (int) $auth->fields['entities_id']);
        $this->assertSame(1, (int) $auth->fields['is_recursive']);
    }

    public function testCanUpdateScopeOfLastSuperAdminAuthorization(): void
    {
        $this->login('glpi', 'glpi');
        $super_admin_id = getItemByTypeName('Profile', 'Super-Admin', true);

        // Leave glpi's as the last super-admin authorization.
        foreach (['jsmith123', TU_USER] as $name) {
            $other = new Profile_User();
            $this->assertTrue($other->getFromDBByCrit([
                'users_id'    => getItemByTypeName('User', $name, true),
                'profiles_id' => $super_admin_id,
            ]));
            $this->assertTrue($other->delete(['id' => $other->getID()], 1));
        }
        $auth = new Profile_User();
        $this->assertTrue($auth->getFromDBByCrit([
            'users_id'    => getItemByTypeName('User', 'glpi', true),
            'profiles_id' => $super_admin_id,
        ]));
        $this->assertFalse($auth->canPurgeItem());

        $is_recursive = (int) $auth->fields['is_recursive'];
        $this->assertTrue($auth->update([
            'id'           => $auth->getID(),
            'is_recursive' => $is_recursive ? 0 : 1,
        ]));
        $this->assertTrue($auth->update([
            'id'           => $auth->getID(),
            'is_recursive' => $is_recursive,
        ]));
    }

    public function testLogOperationOnAddAndDelete(): void
    {
        global $DB;

        $user     = getItemByTypeName(User::class, 'glpi');
        $profile1 = getItemByTypeName(Profile::class, 'Self-Service');
        $profile2 = getItemByTypeName(Profile::class, 'Observer');
        $entity1  = getItemByTypeName(\Entity::class, '_test_root_entity');
        $entity2  = getItemByTypeName(\Entity::class, '_test_child_1');

        // Create items
        $DB->delete(\Log::getTable(), [new QueryExpression('true')]);

        $input1 = [
            'users_id'     => $user->getId(),
            'profiles_id'  => $profile1->getId(),
            'entities_id'  => $entity1->getId(),
            'is_dynamic'   => 0,
            'is_recursive' => 0,
        ];
        $input2 = [
            'users_id'     => $user->getId(),
            'profiles_id'  => $profile1->getId(),
            'entities_id'  => $entity2->getId(),
            'is_dynamic'   => 0,
            'is_recursive' => 1,
        ];
        $input3 = [
            'users_id'     => $user->getId(),
            'profiles_id'  => $profile2->getId(),
            'entities_id'  => $entity2->getId(),
            'is_dynamic'   => 1,
            'is_recursive' => 1,
        ];
        $this->createItems(Profile_User::class, [$input1, $input2, $input3]);

        // Check created log entries
        $expected_entries = [
            // Log entries for first profile
            [
                'itemtype'      => User::class,
                'items_id'      => $user->getId(),
                'itemtype_link' => Profile::class,
                'linked_action' => \Log::HISTORY_ADD_SUBITEM,
                'old_value'     => '',
                'new_value'     => sprintf(
                    '%s (%s), %s (%s)',
                    $entity1->fields['completename'],
                    $entity1->fields['id'],
                    $profile1->fields['name'],
                    $profile1->fields['id'],
                ),
            ],
            [
                'itemtype'      => Profile::class,
                'items_id'      => $profile1->getId(),
                'itemtype_link' => User::class,
                'linked_action' => \Log::HISTORY_ADD_SUBITEM,
                'old_value'     => '',
                'new_value'     => sprintf(
                    '%s (%s), %s (%s)',
                    $user->fields['name'],
                    $user->fields['id'],
                    $entity1->fields['completename'],
                    $entity1->fields['id'],
                ),
            ],
            [
                'itemtype'      => \Entity::class,
                'items_id'      => $entity1->getId(),
                'itemtype_link' => User::class,
                'linked_action' => \Log::HISTORY_ADD_SUBITEM,
                'old_value'     => '',
                'new_value'     => sprintf(
                    '%s (%s), %s (%s)',
                    $user->fields['name'],
                    $user->fields['id'],
                    $profile1->fields['name'],
                    $profile1->fields['id'],
                ),
            ],
            // Log entries for second profile
            [
                'itemtype'      => User::class,
                'items_id'      => $user->getId(),
                'itemtype_link' => Profile::class,
                'linked_action' => \Log::HISTORY_ADD_SUBITEM,
                'old_value'     => '',
                'new_value'     => sprintf(
                    '%s (%s), %s (%s) (R)',
                    $entity2->fields['completename'],
                    $entity2->fields['id'],
                    $profile1->fields['name'],
                    $profile1->fields['id'],
                ),
            ],
            [
                'itemtype'      => Profile::class,
                'items_id'      => $profile1->getId(),
                'itemtype_link' => User::class,
                'linked_action' => \Log::HISTORY_ADD_SUBITEM,
                'old_value'     => '',
                'new_value'     => sprintf(
                    '%s (%s), %s (%s) (R)',
                    $user->fields['name'],
                    $user->fields['id'],
                    $entity2->fields['completename'],
                    $entity2->fields['id'],
                ),
            ],
            [
                'itemtype'      => \Entity::class,
                'items_id'      => $entity2->getId(),
                'itemtype_link' => User::class,
                'linked_action' => \Log::HISTORY_ADD_SUBITEM,
                'old_value'     => '',
                'new_value'     => sprintf(
                    '%s (%s), %s (%s) (R)',
                    $user->fields['name'],
                    $user->fields['id'],
                    $profile1->fields['name'],
                    $profile1->fields['id'],
                ),
            ],
            // Log entries for third profile
            [
                'itemtype'      => User::class,
                'items_id'      => $user->getId(),
                'itemtype_link' => Profile::class,
                'linked_action' => \Log::HISTORY_ADD_SUBITEM,
                'old_value'     => '',
                'new_value'     => sprintf(
                    '%s (%s), %s (%s) (D, R)',
                    $entity2->fields['completename'],
                    $entity2->fields['id'],
                    $profile2->fields['name'],
                    $profile2->fields['id'],
                ),
            ],
            [
                'itemtype'      => Profile::class,
                'items_id'      => $profile2->getId(),
                'itemtype_link' => User::class,
                'linked_action' => \Log::HISTORY_ADD_SUBITEM,
                'old_value'     => '',
                'new_value'     => sprintf(
                    '%s (%s), %s (%s) (D, R)',
                    $user->fields['name'],
                    $user->fields['id'],
                    $entity2->fields['completename'],
                    $entity2->fields['id'],
                ),
            ],
            [
                'itemtype'      => \Entity::class,
                'items_id'      => $entity2->getId(),
                'itemtype_link' => User::class,
                'linked_action' => \Log::HISTORY_ADD_SUBITEM,
                'old_value'     => '',
                'new_value'     => sprintf(
                    '%s (%s), %s (%s) (D, R)',
                    $user->fields['name'],
                    $user->fields['id'],
                    $profile2->fields['name'],
                    $profile2->fields['id'],
                ),
            ],
        ];

        $this->assertEquals(count($expected_entries), countElementsInTable(\Log::getTable()));

        foreach ($expected_entries as $expected_entry) {
            $this->assertEquals(1, countElementsInTable(\Log::getTable(), $expected_entry));
        }

        // Delete items
        $DB->delete(\Log::getTable(), [new QueryExpression('true')]);

        $profile_user = new Profile_User();
        $this->assertTrue($profile_user->deleteByCriteria($input1));
        $this->assertTrue($profile_user->deleteByCriteria($input2));
        $this->assertTrue($profile_user->deleteByCriteria($input3));

        // Check created log entries
        $expected_entries = [
            // Log entries for first profile
            [
                'itemtype'      => User::class,
                'items_id'      => $user->getId(),
                'itemtype_link' => Profile::class,
                'linked_action' => \Log::HISTORY_DELETE_SUBITEM,
                'old_value'     => sprintf(
                    '%s (%s), %s (%s)',
                    $entity1->fields['completename'],
                    $entity1->fields['id'],
                    $profile1->fields['name'],
                    $profile1->fields['id'],
                ),
                'new_value'     => '',
            ],
            [
                'itemtype'      => Profile::class,
                'items_id'      => $profile1->getId(),
                'itemtype_link' => User::class,
                'linked_action' => \Log::HISTORY_DELETE_SUBITEM,
                'old_value'     => sprintf(
                    '%s (%s), %s (%s)',
                    $user->fields['name'],
                    $user->fields['id'],
                    $entity1->fields['completename'],
                    $entity1->fields['id'],
                ),
                'new_value'     => '',
            ],
            [
                'itemtype'      => \Entity::class,
                'items_id'      => $entity1->getId(),
                'itemtype_link' => User::class,
                'linked_action' => \Log::HISTORY_DELETE_SUBITEM,
                'old_value'     => sprintf(
                    '%s (%s), %s (%s)',
                    $user->fields['name'],
                    $user->fields['id'],
                    $profile1->fields['name'],
                    $profile1->fields['id'],
                ),
                'new_value'     => '',
            ],
            // Log entries for second profile
            [
                'itemtype'      => User::class,
                'items_id'      => $user->getId(),
                'itemtype_link' => Profile::class,
                'linked_action' => \Log::HISTORY_DELETE_SUBITEM,
                'old_value'     => sprintf(
                    '%s (%s), %s (%s) (R)',
                    $entity2->fields['completename'],
                    $entity2->fields['id'],
                    $profile1->fields['name'],
                    $profile1->fields['id'],
                ),
                'new_value'     => '',
            ],
            [
                'itemtype'      => Profile::class,
                'items_id'      => $profile1->getId(),
                'itemtype_link' => User::class,
                'linked_action' => \Log::HISTORY_DELETE_SUBITEM,
                'old_value'     => sprintf(
                    '%s (%s), %s (%s) (R)',
                    $user->fields['name'],
                    $user->fields['id'],
                    $entity2->fields['completename'],
                    $entity2->fields['id'],
                ),
                'new_value'     => '',
            ],
            [
                'itemtype'      => \Entity::class,
                'items_id'      => $entity2->getId(),
                'itemtype_link' => User::class,
                'linked_action' => \Log::HISTORY_DELETE_SUBITEM,
                'old_value'     => sprintf(
                    '%s (%s), %s (%s) (R)',
                    $user->fields['name'],
                    $user->fields['id'],
                    $profile1->fields['name'],
                    $profile1->fields['id'],
                ),
                'new_value'     => '',
            ],
            // Log entries for third profile
            [
                'itemtype'      => User::class,
                'items_id'      => $user->getId(),
                'itemtype_link' => Profile::class,
                'linked_action' => \Log::HISTORY_DELETE_SUBITEM,
                'old_value'     => sprintf(
                    '%s (%s), %s (%s) (D, R)',
                    $entity2->fields['completename'],
                    $entity2->fields['id'],
                    $profile2->fields['name'],
                    $profile2->fields['id'],
                ),
                'new_value'     => '',
            ],
            [
                'itemtype'      => Profile::class,
                'items_id'      => $profile2->getId(),
                'itemtype_link' => User::class,
                'linked_action' => \Log::HISTORY_DELETE_SUBITEM,
                'old_value'     => sprintf(
                    '%s (%s), %s (%s) (D, R)',
                    $user->fields['name'],
                    $user->fields['id'],
                    $entity2->fields['completename'],
                    $entity2->fields['id'],
                ),
                'new_value'     => '',
            ],
            [
                'itemtype'      => \Entity::class,
                'items_id'      => $entity2->getId(),
                'itemtype_link' => User::class,
                'linked_action' => \Log::HISTORY_DELETE_SUBITEM,
                'old_value'     => sprintf(
                    '%s (%s), %s (%s) (D, R)',
                    $user->fields['name'],
                    $user->fields['id'],
                    $profile2->fields['name'],
                    $profile2->fields['id'],
                ),
                'new_value'     => '',
            ],
        ];

        $this->assertEquals(count($expected_entries), countElementsInTable(\Log::getTable()));

        foreach ($expected_entries as $expected_entry) {
            $this->assertEquals(1, countElementsInTable(\Log::getTable(), $expected_entry));
        }
    }

    public function testTabOnProfilesCount()
    {
        // The tab counter for the Users tab of a profile should not count deleted users
        $this->login();
        $_SESSION['glpishow_count_on_tabs'] = 1;
        $profile = getItemByTypeName(Profile::class, 'Self-Service');
        $profile_user = new Profile_User();
        $this->assertStringContainsString('<span class="badge glpi-badge" data-testid="tab-count-badge">1</span>', $profile_user->getTabNameForItem($profile));
        $this->createItem(User::class, [
            'name' => __FUNCTION__ . '_deleted',
            '_profiles_id' => $profile->getId(),
            '_entities_id' => $this->getTestRootEntity(true),
            'is_deleted' => 1,
        ]);
        $this->assertStringContainsString('<span class="badge glpi-badge" data-testid="tab-count-badge">1</span>', $profile_user->getTabNameForItem($profile));
        $this->createItem(User::class, [
            'name' => __FUNCTION__ . '_not_deleted',
            '_profiles_id' => $profile->getId(),
            '_entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->assertStringContainsString('<span class="badge glpi-badge" data-testid="tab-count-badge">2</span>', $profile_user->getTabNameForItem($profile));

    }

    public function testDeleteProfileUserWhenIsTheDefaultProfile(): void
    {
        // When a Profile_User entry is deleted and it corresponds to the default profile of the user, the default profile should be set to 0
        $this->login();
        $profile = getItemByTypeName(Profile::class, 'Technician');
        $user = getItemByTypeName(User::class, 'glpi');

        // Set the profile for the user and add it as default profile
        $this->assertNotFalse((new Profile_User())->add([
            'users_id' => $user->getId(),
            'profiles_id' => $profile->getId(),
            'entities_id' => getItemByTypeName(\Entity::class, '_test_root_entity', true),
        ]));
        $user->update([
            'id' => $user->getId(),
            'profiles_id' => $profile->getId(),
        ]);

        $this->assertEquals($profile->getId(), $user->fields['profiles_id']);

        $profile_user = new Profile_User();
        $this->assertTrue($profile_user->deleteByCriteria([
            'users_id' => $user->getId(),
            'profiles_id' => $profile->getId(),
        ]));

        //Check that the Profile_User entry has been deleted
        $this->assertEquals(0, countElementsInTable($profile_user->getTable(), [
            'users_id' => $user->getId(),
            'profiles_id' => $profile->getId(),
        ]));

        //Check that the default profile of the user has been set to 0
        $user->getFromDB($user->getId());
        $this->assertEquals(0, $user->fields['profiles_id']);
    }

    public static function massiveActionTargetsLinkIdProvider(): iterable
    {
        yield 'users tab of a profile' => ['show_method' => 'showForProfile', 'target' => 'profile'];
        yield 'users tab of an entity' => ['show_method' => 'showForEntity', 'target' => 'entity'];
    }

    #[DataProvider('massiveActionTargetsLinkIdProvider')]
    public function testMassiveActionTargetsLinkId(string $show_method, string $target): void
    {
        // Massive action must target the Profile_User link id, not the user id
        $this->login();

        $profile = getItemByTypeName(Profile::class, 'Self-Service');
        $entity  = getItemByTypeName(\Entity::class, '_test_root_entity');

        $user = $this->createItem(User::class, [
            'name'         => $this->getUniqueString(),
            '_profiles_id' => $profile->getId(),
            '_entities_id' => $entity->getId(),
        ]);

        $links = (new Profile_User())->find([
            'users_id'    => $user->getId(),
            'profiles_id' => $profile->getId(),
            'entities_id' => $entity->getId(),
        ]);
        $this->assertCount(1, $links);
        $link_id = array_key_first($links);
        $this->assertNotEquals($user->getId(), $link_id);

        ob_start();
        Profile_User::$show_method($target === 'profile' ? $profile : $entity);
        $html = ob_get_clean();

        $this->assertStringContainsString(
            sprintf('name="item[Profile_User][%d]"', $link_id),
            $html
        );
        $this->assertStringNotContainsString(
            sprintf('name="item[Profile_User][%d]"', $user->getId()),
            $html
        );
    }

    public function testShowForUserColumnSorting(): void
    {
        // Sorting the habilitations tab by a column must build a valid
        // ORDER BY clause (no sql error) and actually sort the result
        $this->login();

        $entity     = getItemByTypeName(\Entity::class, '_test_root_entity');
        $admin      = getItemByTypeName(Profile::class, 'Admin');
        $technician = getItemByTypeName(Profile::class, 'Technician');

        $user = $this->createItem(User::class, [
            'name'         => $this->getUniqueString(),
            '_profiles_id' => $admin->getId(),
            '_entities_id' => $entity->getId(),
        ]);
        $this->createItem(Profile_User::class, [
            'users_id'    => $user->getId(),
            'profiles_id' => $technician->getId(),
            'entities_id' => $entity->getId(),
        ]);

        $admin_links = (new Profile_User())->find([
            'users_id'    => $user->getId(),
            'profiles_id' => $admin->getId(),
        ]);
        $tech_links = (new Profile_User())->find([
            'users_id'    => $user->getId(),
            'profiles_id' => $technician->getId(),
        ]);
        $admin_link_id = sprintf('name="item[Profile_User][%d]"', array_key_first($admin_links));
        $tech_link_id  = sprintf('name="item[Profile_User][%d]"', array_key_first($tech_links));

        // Ascending order by profile name: admin must come before technician
        $_GET['sort']  = 'profile';
        $_GET['order'] = 'ASC';
        ob_start();
        Profile_User::showForUser($user);
        $html_asc = ob_get_clean();

        // Descending order by profile name: technician must come before admin
        $_GET['order'] = 'DESC';
        ob_start();
        Profile_User::showForUser($user);
        $html_desc = ob_get_clean();

        unset($_GET['sort'], $_GET['order']);

        $this->assertLessThan(strpos($html_asc, $tech_link_id), strpos($html_asc, $admin_link_id));
        $this->assertLessThan(strpos($html_desc, $admin_link_id), strpos($html_desc, $tech_link_id));
    }
}
