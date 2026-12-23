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

use Entity;
use Glpi\Tests\DbTestCase;
use Group;
use PHPUnit\Framework\Attributes\DataProvider;
use Profile;
use Session;
use Supplier;
use Throwable;
use User;

use function Safe\ob_end_clean;
use function Safe\ob_get_clean;
use function Safe\ob_start;

class ActorInformationAjaxTest extends DbTestCase
{
    private function callActorInformationAjax(string $actor_key, mixed $actor_id): string
    {
        $_REQUEST = [
            $actor_key    => $actor_id,
            'only_number' => 1,
        ];

        // isCommandLine() makes Session::canViewAllEntities() true under PHPUnit:
        // simulate a web request so that the entity restriction applies
        $GLOBALS['GLPI_IS_COMMAND_LINE'] = false;

        ob_start();
        try {
            include GLPI_ROOT . '/ajax/actorinformation.php';
            return ob_get_clean();
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        } finally {
            $_REQUEST = [];
            unset($GLOBALS['GLPI_IS_COMMAND_LINE']);
        }
    }

    private function createActor(string $itemtype, string $entity_name): int
    {
        $entities_id = getItemByTypeName(Entity::class, $entity_name, true);

        if ($itemtype === User::class) {
            return $this->createItem(User::class, [
                'name'          => __FUNCTION__ . '_' . $entity_name,
                '_profiles_id'  => getItemByTypeName(Profile::class, 'Self-Service', true),
                '_entities_id'  => $entities_id,
                '_is_recursive' => 0,
            ])->getID();
        }

        return $this->createItem($itemtype, [
            'name'         => __FUNCTION__ . '_' . $entity_name,
            'entities_id'  => $entities_id,
            'is_recursive' => 0,
        ])->getID();
    }

    public static function actorProvider(): iterable
    {
        yield [User::class, 'users_id_assign'];
        yield [Group::class, 'groups_id_assign'];
        yield [Supplier::class, 'suppliers_id_assign'];
    }

    #[DataProvider('actorProvider')]
    public function testActorFromVisibleEntity(string $itemtype, string $actor_key): void
    {
        $this->login();
        $actor_id = $this->createActor($itemtype, '_test_child_1');

        // Observer profile, restricted to a single entity
        $this->login('normal', 'normal');
        $this->setEntity('_test_child_1', false);

        $this->assertMatchesRegularExpression(
            '/^<a href="[^"]+">\d+<\/a>$/',
            $this->callActorInformationAjax($actor_key, $actor_id)
        );
    }

    #[DataProvider('actorProvider')]
    public function testActorFromNonVisibleEntity(string $itemtype, string $actor_key): void
    {
        $this->login();
        $actor_id = $this->createActor($itemtype, '_test_child_2');

        // Observer profile, restricted to a sibling entity
        $this->login('normal', 'normal');
        $this->setEntity('_test_child_1', false);

        $this->assertSame('', $this->callActorInformationAjax($actor_key, $actor_id));
    }

    public static function nonUserActorProvider(): iterable
    {
        yield [Group::class, 'groups_id_assign'];
        yield [Supplier::class, 'suppliers_id_assign'];
    }

    #[DataProvider('nonUserActorProvider')]
    public function testNonUserActorWithCurrentUserId(string $itemtype, string $actor_key): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $this->login();
        $actor_id = $this->createActor($itemtype, '_test_child_2');
        $user = $this->createItem(User::class, [
            'name'          => __FUNCTION__,
            'password'      => 'P4ssw0rd!',
            'password2'     => 'P4ssw0rd!',
            '_profiles_id'  => getItemByTypeName(Profile::class, 'Observer', true),
            '_entities_id'  => getItemByTypeName(Entity::class, '_test_child_1', true),
            '_is_recursive' => 0,
        ], ['password', 'password2']);

        // Give the actor and the user the same ID, using an ID that is free in both tables
        $shared_id = 1 + max(
            (int) $DB->request(['SELECT' => ['MAX' => 'id AS max_id'], 'FROM' => User::getTable()])->current()['max_id'],
            (int) $DB->request(['SELECT' => ['MAX' => 'id AS max_id'], 'FROM' => $itemtype::getTable()])->current()['max_id'],
        );
        $DB->update($itemtype::getTable(), ['id' => $shared_id], ['id' => $actor_id]);
        $DB->update(User::getTable(), ['id' => $shared_id], ['id' => $user->getID()]);
        $DB->update('glpi_profiles_users', ['users_id' => $shared_id], ['users_id' => $user->getID()]);

        $this->login(__FUNCTION__, 'P4ssw0rd!');
        $this->assertSame($shared_id, Session::getLoginUserID());

        $this->assertSame('', $this->callActorInformationAjax($actor_key, $shared_id));
    }

    public function testCurrentUserWithoutUserReadRight(): void
    {
        // Self-Service profile cannot read users, but can see its own counter
        $this->login('post-only', 'postonly');

        $this->assertMatchesRegularExpression(
            '/^<a href="[^"]+">\d+<\/a>$/',
            $this->callActorInformationAjax('users_id_requester', Session::getLoginUserID())
        );
    }

    #[DataProvider('actorProvider')]
    public function testInvalidActorId(string $itemtype, string $actor_key): void
    {
        // Super-Admin has the CREATE right, which must not be enough to get an answer for an empty id
        $this->login();

        foreach (['0', '', '-1', 'abc', '999999999'] as $actor_id) {
            $this->assertSame(
                '',
                $this->callActorInformationAjax($actor_key, $actor_id),
                sprintf('Unexpected output for %s=%s', $actor_key, var_export($actor_id, true))
            );
        }
    }
}
