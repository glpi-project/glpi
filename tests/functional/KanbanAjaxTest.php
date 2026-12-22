<?php

/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @copyright 2003-2014 by the INDEPNET Development Team.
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
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\BadRequestHttpException;
use Glpi\Tests\DbTestCase;
use ITILCategory;
use ITILFollowup;
use Project;
use ProjectState;
use Session;
use Throwable;
use Ticket;

use function Safe\ob_end_clean;
use function Safe\ob_start;

class KanbanAjaxTest extends DbTestCase
{
    /**
     * @param array<string, mixed> $params
     */
    private function callCreateColumn(string $column_field, string $column_name, array $params): void
    {
        $post = [
            'action'       => 'create_column',
            'itemtype'     => Project::class,
            'items_id'     => -1,
            'column_field' => $column_field,
            'column_name'  => $column_name,
            'params'       => $params,
        ];
        // ajax/kanban.php reads both $_POST and $_REQUEST
        $_POST = $post;
        $_REQUEST = $post;

        ob_start();
        try {
            include GLPI_ROOT . '/ajax/kanban.php';
        } finally {
            ob_end_clean();
            $_POST = [];
            $_REQUEST = [];
        }
    }

    public function testNonDropdownColumnFieldIsRefused(): void
    {
        // --- arrange ---
        $this->login('post-only', 'postonly');
        $ticket = getItemByTypeName(Ticket::class, '_ticket01');
        $content = 'Follow-up injected through kanban ' . __FUNCTION__;

        // --- act ---
        $exception = null;
        try {
            $this->callCreateColumn('itilfollowups_id', 'foo', [
                'itemtype' => Ticket::class,
                'items_id' => $ticket->getID(),
                'content'  => $content,
            ]);
        } catch (Throwable $e) {
            $exception = $e;
        }

        // --- assert ---
        $this->assertInstanceOf(BadRequestHttpException::class, $exception);
        $this->assertSame(0, countElementsInTable(ITILFollowup::getTable(), ['content' => ['LIKE', '%' . $content . '%']]));
    }

    public function testColumnCreationWithoutDropdownRightIsRefused(): void
    {
        // --- arrange ---
        $this->login('post-only', 'postonly');
        $column_name = 'State ' . __FUNCTION__;

        // --- act ---
        $exception = null;
        try {
            $this->callCreateColumn('projectstates_id', $column_name, ['color' => '#ff0000']);
        } catch (Throwable $e) {
            $exception = $e;
        }

        // --- assert ---
        $this->assertInstanceOf(AccessDeniedHttpException::class, $exception);
        $this->assertSame(0, countElementsInTable(ProjectState::getTable(), ['name' => $column_name]));
    }

    public function testColumnCreationWithDropdownReadOnlyRightIsRefused(): void
    {
        // --- arrange ---
        $this->login('post-only', 'postonly');
        $_SESSION['glpiactiveprofile']['dropdown'] = READ;
        $column_name = 'State ' . __FUNCTION__;
        assert(ProjectState::canView(), 'The user must be able to view project states, so that only the creation right is checked.');
        assert(!ProjectState::canCreate(), 'The user must not be allowed to create project states.');

        // --- act ---
        $exception = null;
        try {
            $this->callCreateColumn('projectstates_id', $column_name, ['color' => '#ff0000']);
        } catch (Throwable $e) {
            $exception = $e;
        }

        // --- assert ---
        $this->assertInstanceOf(AccessDeniedHttpException::class, $exception);
        $this->assertSame(0, countElementsInTable(ProjectState::getTable(), ['name' => $column_name]));
    }

    public function testColumnCreationInNonActiveEntityIsRefused(): void
    {
        // --- arrange ---
        $this->login();
        $this->setEntity('_test_child_1', false);
        $other_entity_id = getItemByTypeName(Entity::class, '_test_child_2', true);
        $column_name = 'Category ' . __FUNCTION__;
        assert(ITILCategory::canView() && ITILCategory::canCreate(), 'The user must hold the rights to view and create ITIL categories, so that only the entity check can deny the request.');
        assert(!Session::haveAccessToEntity($other_entity_id), 'The target entity must be outside the active entities of the user.');

        // --- act ---
        $exception = null;
        try {
            $this->callCreateColumn('itilcategories_id', $column_name, ['entities_id' => $other_entity_id]);
        } catch (Throwable $e) {
            $exception = $e;
        }

        // --- assert ---
        $this->assertInstanceOf(AccessDeniedHttpException::class, $exception);
        $this->assertSame(0, countElementsInTable(ITILCategory::getTable(), ['name' => $column_name]));
    }

    public function testColumnCreationInActiveEntityIsAllowed(): void
    {
        // --- arrange ---
        $this->login();
        $this->setEntity('_test_child_1', false);
        $entity_id = getItemByTypeName(Entity::class, '_test_child_1', true);
        $column_name = 'Category ' . __FUNCTION__;

        // --- act ---
        $this->callCreateColumn('itilcategories_id', $column_name, ['entities_id' => $entity_id]);

        // --- assert ---
        $category = new ITILCategory();
        $this->assertTrue($category->getFromDBByCrit(['name' => $column_name]));
        $this->assertSame($entity_id, $category->fields['entities_id']);
    }

    public function testAuthorizedUserCreatesProjectStateColumn(): void
    {
        // --- arrange ---
        $this->login();
        $column_name = 'State ' . __FUNCTION__;

        // --- act ---
        $this->callCreateColumn('projectstates_id', $column_name, ['color' => '#ff0000']);

        // --- assert ---
        $state = new ProjectState();
        $this->assertTrue($state->getFromDBByCrit(['name' => $column_name]));
        $this->assertSame('#ff0000', $state->fields['color']);
    }
}
