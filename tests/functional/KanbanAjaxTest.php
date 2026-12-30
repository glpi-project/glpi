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
use CommonITILActor;
use CommonITILObject;
use Entity;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Problem;
use Profile;
use Profile_User;
use Session;
use Throwable;
use Ticket;
use User;

use function Safe\ob_end_clean;
use function Safe\ob_get_clean;
use function Safe\ob_start;

class KanbanAjaxTest extends DbTestCase
{
    /**
     * @param array<string, mixed> $params
     */
    private function callKanbanAjax(array $params): string
    {
        $_POST    = $params;
        $_REQUEST = $params;

        ob_start();
        try {
            include GLPI_ROOT . '/ajax/kanban.php';
            return ob_get_clean();
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        } finally {
            $_POST    = [];
            $_REQUEST = [];
        }
    }

    /**
     * Log in with a new user whose only profile is given on `_test_child_1`, without recursion.
     */
    private function loginOnFirstChildEntity(string $profile): void
    {
        $this->login();
        $user = $this->createItem(User::class, [
            'name'          => $this->getUniqueString(),
            '_profiles_id'  => getItemByTypeName(Profile::class, $profile, true),
            '_entities_id'  => getItemByTypeName(Entity::class, '_test_child_1', true),
            '_is_recursive' => 0,
        ]);
        $this->assertSame(1, countElementsInTable(Profile_User::getTable(), ['users_id' => $user->getID()]));

        $this->login($user->fields['name']);
    }

    /**
     * @param class-string<CommonITILObject> $itemtype
     */
    private function createItilObject(string $itemtype, string $entity): CommonITILObject
    {
        $this->login();

        return $this->createItem($itemtype, [
            'name'        => $this->getUniqueString(),
            'content'     => 'content',
            'entities_id' => getItemByTypeName(Entity::class, $entity, true),
        ]);
    }

    private function countActor(CommonITILObject $item, int $users_id): int
    {
        return countElementsInTable($item->getActorObjectForItem(User::class)::getTable(), [
            $item::getForeignKeyField() => $item->getID(),
            'users_id'                  => $users_id,
        ]);
    }

    /**
     * @param class-string<CommonITILObject> $itemtype
     */
    #[TestWith([Ticket::class, 'Hotliner'])]
    #[TestWith([Ticket::class, 'Supervisor'])]
    #[TestWith([Change::class, 'Supervisor'])]
    #[TestWith([Problem::class, 'Supervisor'])]
    public function testCannotAddTeamMemberToItemOfAnotherEntity(string $itemtype, string $profile): void
    {
        $item = $this->createItilObject($itemtype, '_test_child_2');
        $this->loginOnFirstChildEntity($profile);
        $users_id = (int) Session::getLoginUserID();

        $denied = false;
        try {
            $this->callKanbanAjax([
                'action'              => 'add_teammember',
                'itemtype'            => $itemtype,
                'items_id'            => $item->getID(),
                'itemtype_teammember' => User::class,
                'items_id_teammember' => $users_id,
                'role'                => CommonITILActor::REQUESTER,
            ]);
        } catch (AccessDeniedHttpException) {
            $denied = true;
        }

        $this->assertSame(0, $this->countActor($item, $users_id));
        $this->assertTrue($denied);
    }

    /**
     * @param class-string<CommonITILObject> $itemtype
     */
    #[TestWith([Ticket::class, 'Hotliner'])]
    #[TestWith([Change::class, 'Supervisor'])]
    #[TestWith([Problem::class, 'Supervisor'])]
    public function testCannotLoadTeamMemberFormOfItemOfAnotherEntity(string $itemtype, string $profile): void
    {
        $item = $this->createItilObject($itemtype, '_test_child_2');
        $this->loginOnFirstChildEntity($profile);

        $this->expectException(AccessDeniedHttpException::class);
        $this->callKanbanAjax([
            'action'   => 'load_teammember_form',
            'itemtype' => $itemtype,
            'items_id' => $item->getID(),
        ]);
    }

    /**
     * @param class-string<CommonITILObject> $itemtype
     */
    #[TestWith([Ticket::class, 'Hotliner'])]
    #[TestWith([Ticket::class, 'Supervisor'])]
    #[TestWith([Change::class, 'Supervisor'])]
    #[TestWith([Problem::class, 'Supervisor'])]
    public function testCanAddTeamMemberToItemOfOwnEntity(string $itemtype, string $profile): void
    {
        $item = $this->createItilObject($itemtype, '_test_child_1');
        $this->loginOnFirstChildEntity($profile);
        $users_id = (int) Session::getLoginUserID();

        $this->callKanbanAjax([
            'action'              => 'add_teammember',
            'itemtype'            => $itemtype,
            'items_id'            => $item->getID(),
            'itemtype_teammember' => User::class,
            'items_id_teammember' => $users_id,
            'role'                => CommonITILActor::OBSERVER,
        ]);
        $this->assertSame(1, $this->countActor($item, $users_id));
    }

    public function testCanAddTeamMemberWithAssignRightOnly(): void
    {
        $this->login();
        $this->removeRightFromProfile('Hotliner', Ticket::$rightname, UPDATE);
        $item = $this->createItilObject(Ticket::class, '_test_child_1');
        $this->loginOnFirstChildEntity('Hotliner');
        $users_id = (int) Session::getLoginUserID();

        $this->callKanbanAjax([
            'action'              => 'add_teammember',
            'itemtype'            => Ticket::class,
            'items_id'            => $item->getID(),
            'itemtype_teammember' => User::class,
            'items_id_teammember' => $users_id,
            'role'                => CommonITILActor::OBSERVER,
        ]);

        $this->assertSame(1, $this->countActor($item, $users_id));
    }
}
