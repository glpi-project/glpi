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
use Glpi\Exception\Http\BadRequestHttpException;
use Glpi\Tests\DbTestCase;
use Item_Kanban;
use ITILCategory;
use ITILFollowup;
use ITILSolution;
use PHPUnit\Framework\Attributes\TestWith;
use Project;
use ProjectState;
use Throwable;
use Ticket;

use function Safe\ob_end_clean;
use function Safe\ob_get_clean;
use function Safe\ob_start;

class KanbanAjaxTest extends DbTestCase
{
    private const STATE = [['column' => 1, 'visible' => true, 'folded' => false, 'cards' => []]];

    /**
     * @param array $kanban  `kanban` parameter, defaults to the project
     * @param array $request Values overriding the POST ones in `$_REQUEST` (e.g. GET values with a PG `request_order`)
     * @param bool  $as_get  Send the parameters as a GET request
     */
    private function callKanbanAjax(
        string $action,
        int|string $items_id,
        array $kanban = [],
        array $request = [],
        bool $as_get = false,
        string $itemtype = Project::class
    ): string {
        $_POST = [
            'action'    => $action,
            'itemtype'  => $itemtype,
            'items_id'  => $items_id,
            'kanban'    => $kanban ?: ['itemtype' => $itemtype, 'items_id' => $items_id],
            'column'    => 1,
            'position'  => 0,
            'state'     => [['column' => 1, 'visible' => true, 'folded' => true, 'cards' => []]],
            'last_load' => '',
        ];
        $_REQUEST = $request + $_POST;
        if ($as_get) {
            $_POST = [];
        }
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

    public function testCannotBypassRightsWithDifferentGetAndPostActions(): void
    {
        $project = $this->createProjectWithSharedState();

        // Rights would be checked for `list_columns`, while `save_column_state` would be processed
        $this->login('post-only', 'postonly');
        $this->expectException(BadRequestHttpException::class);
        $this->callKanbanAjax('save_column_state', $project->getID(), request: ['action' => 'list_columns']);
    }

    public function testClearColumnStateRequiresPost(): void
    {
        $project = $this->createProjectWithSharedState();

        try {
            $this->callKanbanAjax('clear_column_state', $project->getID(), as_get: true);
            $this->fail('A GET request should not clear the state.');
        } catch (BadRequestHttpException) {
            // expected
        }
        $this->assertEquals(self::STATE, Item_Kanban::loadStateForItem(Project::class, $project->getID()));
    }

    public function testItemsIdIsNormalizedBeforeRightsCheck(): void
    {
        $project = $this->createProjectWithSharedState();

        // `(int) '<id>e0'` is the project ID, but `getFromDB('<id>e0')` would load `<id>0`
        $this->callKanbanAjax('save_column_state', $project->getID() . 'e0');
        $this->assertTrue(Item_Kanban::loadStateForItem(Project::class, $project->getID())[0]['folded']);
    }

    #[TestWith([Ticket::class])]
    #[TestWith([Project::class])]
    public function testUserCanSaveOwnGlobalKanbanState(string $itemtype): void
    {
        // Global Kanbans (`items_id = 0`) store a per-user state, checked with `canView()`
        $this->login('tech', 'tech');
        $this->callKanbanAjax('save_column_state', 0, itemtype: $itemtype);

        $state = Item_Kanban::loadStateForItem($itemtype, 0);
        $this->assertIsArray($state);
        $this->assertTrue($state[0]['folded']);
    }

    public function testSharedStateCannotBeModifiedByNonManager(): void
    {
        $project = $this->createProjectWithSharedState();

        $this->login('tech', 'tech');
        $this->assertFalse(Item_Kanban::saveStateForItem(Project::class, $project->getID(), []));
        $this->assertFalse(Item_Kanban::clearStateForItem(Project::class, $project->getID()));
        $this->assertEquals(self::STATE, Item_Kanban::loadStateForItem(Project::class, $project->getID()));
    }

    private function callCreateColumn(array $post): void
    {
        $_POST = $post + ['action' => 'create_column', 'items_id' => 0, 'column_name' => __FUNCTION__];
        $_REQUEST = $_POST;
        ob_start();
        try {
            include GLPI_ROOT . '/ajax/kanban.php';
        } finally {
            ob_end_clean();
            $_POST = $_REQUEST = [];
        }
    }

    public function testCreateColumn(): void
    {
        $this->login();
        $this->callCreateColumn([
            'itemtype'     => Project::class,
            'column_field' => 'projectstates_id',
            'column_name'  => 'Kanban column',
            'params'       => ['color' => '#ff0000'],
        ]);
        $this->assertTrue((new ProjectState())->getFromDBByCrit(['name' => 'Kanban column', 'color' => '#ff0000']));
    }

    public function testCreateColumnRequiresDropdownRight(): void
    {
        $this->login('post-only', 'postonly');
        try {
            $this->callCreateColumn([
                'itemtype'     => Project::class,
                'column_field' => 'projectstates_id',
                'column_name'  => 'Kanban column',
            ]);
            $this->fail('Access should have been denied.');
        } catch (AccessDeniedHttpException) {
            // expected
        }
        $this->assertFalse((new ProjectState())->getFromDBByCrit(['name' => 'Kanban column']));
    }

    #[TestWith(['_test_child_1', true])]
    #[TestWith(['_test_root_entity', false])]
    public function testCreateColumnChecksRightsOnCreatedItem(string $entity, bool $allowed): void
    {
        // Only the child entity is active: the dropdown right is global, the entity check is per item
        $this->login();
        $this->setEntity('_test_child_1', false);
        $name = __FUNCTION__ . $entity;
        try {
            $this->callCreateColumn([
                'itemtype'     => Ticket::class,
                'column_field' => 'itilcategories_id',
                'column_name'  => $name,
                'params'       => ['entities_id' => getItemByTypeName('Entity', $entity, true)],
            ]);
            $this->assertTrue($allowed, 'Access should have been denied.');
        } catch (AccessDeniedHttpException) {
            $this->assertFalse($allowed, 'Access should have been granted.');
        }
        $this->assertSame($allowed, (new ITILCategory())->getFromDBByCrit(['name' => $name]));
    }

    #[TestWith([['itemtype' => Ticket::class, 'column_field' => 'itilfollowups_id']])]
    #[TestWith([['itemtype' => Ticket::class, 'column_field' => 'itilsolutions_id']])]
    #[TestWith([['itemtype' => Ticket::class, 'column_field' => 'users_id_recipient']])]
    #[TestWith([['column_field' => 'itilfollowups_id']])]
    #[TestWith([['itemtype' => Project::class, 'column_field' => 'projectstates_id', 'params' => 'invalid']])]
    public function testCreateColumnCannotCreateArbitraryItems(array $post): void
    {
        $this->login();
        $ticket = $this->createItem(Ticket::class, [
            'name'        => __FUNCTION__,
            'content'     => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $count = countElementsInTable(ITILFollowup::getTable()) + countElementsInTable(ITILSolution::getTable());

        $this->login('post-only', 'postonly');
        try {
            $this->callCreateColumn($post + [
                'params' => ['itemtype' => Ticket::class, 'items_id' => $ticket->getID(), 'content' => 'injected'],
            ]);
            $this->fail('The request should have been refused.');
        } catch (BadRequestHttpException) {
            // expected
        }
        $this->assertSame(
            $count,
            countElementsInTable(ITILFollowup::getTable()) + countElementsInTable(ITILSolution::getTable())
        );
    }
}
