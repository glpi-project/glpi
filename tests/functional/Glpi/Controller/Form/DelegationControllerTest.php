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

namespace tests\units\Glpi\Controller\Form;

use Glpi\Controller\Form\DelegationController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Tests\DbTestCase;
use Group;
use Group_User;
use Symfony\Component\HttpFoundation\Request;
use User;
use UserEmail;

final class DelegationControllerTest extends DbTestCase
{
    private function setupDelegation(): void
    {
        $group = $this->createItem(Group::class, [
            'name'        => 'Delegation group',
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->createItem(Group_User::class, [
            'groups_id'       => $group->getID(),
            'users_id'        => getItemByTypeName(User::class, 'post-only', true),
            'is_userdelegate' => 1,
        ]);
        $this->createItem(Group_User::class, [
            'groups_id' => $group->getID(),
            'users_id'  => getItemByTypeName(User::class, 'glpi', true),
        ]);
        $this->createItem(UserEmail::class, [
            'users_id'   => getItemByTypeName(User::class, 'glpi', true),
            'email'      => 'in-scope@example.com',
            'is_default' => 1,
        ]);
        $this->createItem(UserEmail::class, [
            'users_id'   => getItemByTypeName(User::class, 'tech', true),
            'email'      => 'out-of-scope@example.com',
            'is_default' => 1,
        ]);
    }

    private function render(int $users_id): string
    {
        $controller = new DelegationController();
        $request = Request::create('/Form/Delegation', 'GET', ['selected_user_id' => $users_id]);
        return (string) $controller($request)->getContent();
    }

    public function testCanRenderUserInDelegationScope(): void
    {
        $this->setupDelegation();
        $this->login('post-only', 'postonly');
        $this->setEntity('_test_root_entity', true);

        $html = $this->render(getItemByTypeName(User::class, 'glpi', true));
        $this->assertStringContainsString('in-scope@example.com', $html);
    }

    public function testCanRenderSelf(): void
    {
        $this->setupDelegation();
        $this->login('post-only', 'postonly');
        $this->setEntity('_test_root_entity', true);

        $html = $this->render(getItemByTypeName(User::class, 'post-only', true));
        $this->assertStringContainsString('This ticket is for', $html);
    }

    public function testCannotRenderUserOutsideDelegationScope(): void
    {
        $this->setupDelegation();
        $this->login('post-only', 'postonly');
        $this->setEntity('_test_root_entity', true);

        $this->expectException(AccessDeniedHttpException::class);
        $this->render(getItemByTypeName(User::class, 'tech', true));
    }

    public function testCannotRenderUserFromDelegateGroupOfSubEntity(): void
    {
        $this->setupDelegation();
        $this->login('post-only', 'postonly');
        // The delegate group is in a sub-entity of the active entity: delegation is not allowed on submit,
        // so the user must not be offered either
        $this->setEntity(0, true);

        $glpi_id = getItemByTypeName(User::class, 'glpi', true);
        $this->assertArrayNotHasKey($glpi_id, User::getUsersFromDelegatedGroups());
        $this->expectException(AccessDeniedHttpException::class);
        $this->render($glpi_id);
    }

    public function testCannotRenderAnyUserWithoutDelegation(): void
    {
        $this->setupDelegation();
        $this->login('normal', 'normal');

        $this->expectException(AccessDeniedHttpException::class);
        $this->render(getItemByTypeName(User::class, 'tech', true));
    }
}
