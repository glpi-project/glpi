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
use Profile;
use Session;
use Throwable;
use User;

use function Safe\json_decode;
use function Safe\ob_end_clean;
use function Safe\ob_get_clean;
use function Safe\ob_start;

class GetUserPictureAjaxTest extends DbTestCase
{
    /**
     * @param array<mixed> $users_ids
     * @return array<int|string, string>
     */
    private function callGetUserPictureAjax(array $users_ids): array
    {
        $_REQUEST = [
            'users_id'    => $users_ids,
            'allow_blank' => 1,
        ];

        // isCommandLine() makes Session::canViewAllEntities() true under PHPUnit:
        // simulate a web request so that the entity restriction applies
        $GLOBALS['GLPI_IS_COMMAND_LINE'] = false;

        ob_start();
        try {
            include GLPI_ROOT . '/ajax/getUserPicture.php';
            return json_decode(ob_get_clean(), true);
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        } finally {
            $_REQUEST = [];
            unset($GLOBALS['GLPI_IS_COMMAND_LINE']);
        }
    }

    private function createUser(string $entity_name): int
    {
        return $this->createItem(User::class, [
            'name'          => __FUNCTION__ . '_' . $entity_name,
            '_profiles_id'  => getItemByTypeName(Profile::class, 'Self-Service', true),
            '_entities_id'  => getItemByTypeName(Entity::class, $entity_name, true),
            '_is_recursive' => 0,
        ])->getID();
    }

    public function testOnlyVisibleUsersAreReturned(): void
    {
        $this->login();
        $visible_id = $this->createUser('_test_child_1');
        $hidden_id  = $this->createUser('_test_child_2');

        // Observer profile, restricted to a single entity
        $this->login('normal', 'normal');
        $this->setEntity('_test_child_1', false);

        // Visible user first, then hidden user: the visibility of the first user must not leak to the second one
        $result = $this->callGetUserPictureAjax([$visible_id, $hidden_id]);
        $this->assertSame([$visible_id], array_keys($result));
        $this->assertStringContainsString('title="createUser__test_child_1"', $result[$visible_id]);

        $result = $this->callGetUserPictureAjax([$hidden_id, $visible_id]);
        $this->assertSame([$visible_id], array_keys($result));
    }

    public function testNoUserReturnedWithoutUserReadRight(): void
    {
        // Self-Service profile cannot read users, but can get its own picture
        $this->login('post-only', 'postonly');
        $current_id = Session::getLoginUserID();

        $result = $this->callGetUserPictureAjax([
            $current_id,
            getItemByTypeName(User::class, 'glpi', true),
            getItemByTypeName(User::class, 'tech', true),
        ]);

        $this->assertSame([$current_id], array_keys($result));
    }

    public function testInvalidUserIds(): void
    {
        $this->login();

        $this->assertSame([], $this->callGetUserPictureAjax(['0', '', '-1', 'abc', '999999999']));
    }
}
