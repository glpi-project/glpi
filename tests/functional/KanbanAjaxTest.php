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

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Tests\DbTestCase;
use Item_Kanban;
use PHPUnit\Framework\Attributes\TestWith;
use Project;
use Throwable;
use Ticket;

use function Safe\ob_end_clean;
use function Safe\ob_get_clean;
use function Safe\ob_start;

class KanbanAjaxTest extends DbTestCase
{
    private const STATE = [['column' => 1, 'visible' => true, 'folded' => false, 'cards' => []]];

    private function callKanbanAjax(string $action, int $items_id, array $kanban = []): string
    {
        $_POST = $_REQUEST = [
            'action'    => $action,
            'itemtype'  => Project::class,
            'items_id'  => $items_id,
            'kanban'    => $kanban ?: ['itemtype' => Project::class, 'items_id' => $items_id],
            'column'    => 1,
            'position'  => 0,
            'state'     => [],
            'last_load' => '',
        ];
        ob_start();
        try {
            include GLPI_ROOT . '/ajax/kanban.php';
            return ob_get_clean();
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        } finally {
            $_POST = $_REQUEST = [];
        }
    }

    /**
     * Create a project managed by TU_USER, with a shared Kanban state.
     */
    private function createProjectWithSharedState(): Project
    {
        $this->login();
        $project = $this->createItem(Project::class, [
            'name'        => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
            'users_id'    => getItemByTypeName('User', TU_USER, true),
        ]);
        $this->assertTrue(Item_Kanban::saveStateForItem(Project::class, $project->getID(), self::STATE));

        return $project;
    }

    #[TestWith(['post-only', 'postonly', 'load_column_state', false])]
    #[TestWith(['post-only', 'postonly', 'save_column_state', false])]
    #[TestWith(['tech', 'tech', 'load_column_state', true])]
    #[TestWith(['tech', 'tech', 'save_column_state', false])]
    #[TestWith(['tech', 'tech', 'clear_column_state', false])]
    #[TestWith(['tech', 'tech', 'collapse_column', false])]
    #[TestWith(['tech', 'tech', 'move_column', false])]
    #[TestWith([TU_USER, TU_PASS, 'collapse_column', true])]
    #[TestWith([TU_USER, TU_PASS, 'clear_column_state', true])]
    public function testColumnStateRights(string $login, string $password, string $action, bool $allowed): void
    {
        $project = $this->createProjectWithSharedState();

        $this->login($login, $password);
        try {
            $this->callKanbanAjax($action, $project->getID());
            $this->assertTrue($allowed, 'Access should have been denied.');
        } catch (AccessDeniedHttpException) {
            $this->assertFalse($allowed, 'Access should have been granted.');
        }

        $this->login();
        $state_changed = Item_Kanban::loadStateForItem(Project::class, $project->getID()) != self::STATE;
        $this->assertSame($allowed && !str_starts_with($action, 'load'), $state_changed);
    }

    #[TestWith(['load_column_state'])]
    #[TestWith(['save_column_state'])]
    #[TestWith(['clear_column_state'])]
    public function testCannotBypassRightsWithKanbanParameter(string $action): void
    {
        $project = $this->createProjectWithSharedState();

        // The rights must be checked on the `itemtype`/`items_id` parameters, not on an unrelated `kanban` one
        $this->login('post-only', 'postonly');
        $this->expectException(AccessDeniedHttpException::class);
        $this->callKanbanAjax($action, $project->getID(), ['itemtype' => Ticket::class, 'items_id' => 0]);
    }

    public function testSharedStateCannotBeModifiedByNonManager(): void
    {
        $project = $this->createProjectWithSharedState();

        $this->login('tech', 'tech');
        $this->assertFalse(Item_Kanban::saveStateForItem(Project::class, $project->getID(), []));
        $this->assertFalse(Item_Kanban::clearStateForItem(Project::class, $project->getID()));
        $this->assertEquals(self::STATE, Item_Kanban::loadStateForItem(Project::class, $project->getID()));
    }
}
