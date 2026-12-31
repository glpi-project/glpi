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

namespace tests\units\Glpi\Dashboard;

use Glpi\Dashboard\Dashboard;
use Glpi\Dashboard\Grid;
use Glpi\Dashboard\Item;
use Glpi\Dashboard\Right;
use Glpi\Tests\DbTestCase;

class GridTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->login();
        Grid::$all_dashboards = [];
        $this->clearDashboardSession();
        $this->clearDashboardConfig();
    }

    public function tearDown(): void
    {
        parent::tearDown();
        Grid::$all_dashboards = [];
        $this->clearDashboardSession();
        $this->clearDashboardConfig();
    }

    private function clearDashboardSession(): void
    {
        foreach (array_keys($_SESSION) as $key) {
            if (str_starts_with($key, 'glpidefault_dashboard_')) {
                $_SESSION[$key] = '';
            }
        }
        unset($_SESSION['last_dashboards']);
        unset($_REQUEST['_target']);
    }

    private function clearDashboardConfig(): void
    {
        global $CFG_GLPI;

        foreach ($CFG_GLPI as $key => $value) {
            if (str_starts_with($key, 'default_dashboard_')) {
                $CFG_GLPI[$key] = '';
            }
        }
    }

    private function clearAllDashboardsFromDB(): void
    {
        global $DB;

        $DB->delete(Right::getTable(), ['NOT' => ['id' => 0] ]);
        $DB->delete(Item::getTable(), ['NOT' => ['id' => 0] ]);
        $DB->delete(Dashboard::getTable(), ['NOT' => ['id' => 0] ]);
        Dashboard::$all_dashboards = [];
        Grid::$all_dashboards = [];
    }

    public function testGetDefaultDashboardForMenuStrictWithNoDefaultValue(): void
    {
        Grid::$all_dashboards = [
            'test_dashboard' => ['key' => 'test_dashboard', 'name' => 'Test', 'context' => 'core'],
        ];

        $result = Grid::getDefaultDashboardForMenu('central', true);
        $this->assertSame('', $result);
    }

    public function testGetDefaultDashboardForMenutWithSessionDefaultValue(): void
    {
        global $CFG_GLPI;

        $_SESSION['glpidefault_dashboard_central'] = 'test_dashboard';
        $CFG_GLPI['default_dashboard_central'] = 'test_dashboard2';

        $result = Grid::getDefaultDashboardForMenu('central', true);
        $this->assertSame('test_dashboard', $result);
    }

    public function testGetDefaultDashboardForMenuWithSessionDisabled(): void
    {
        global $CFG_GLPI;

        $_SESSION['glpidefault_dashboard_central'] = 'disabled';
        $CFG_GLPI['default_dashboard_central'] = 'test_dashboard';

        $result = Grid::getDefaultDashboardForMenu('central', true);
        $this->assertSame('', $result);
    }

    public function testGetDefaultDashboardForMenuUsesConfigValue(): void
    {
        global $CFG_GLPI;

        $CFG_GLPI['default_dashboard_central'] = 'test_dashboard';

        $result = Grid::getDefaultDashboardForMenu('central', true);
        $this->assertSame('test_dashboard', $result);
    }

    public function testGetDefaultDashboardForMenuNotStrictWithNoDefaultValue(): void
    {
        $this->clearAllDashboardsFromDB();

        $this->createItem(Dashboard::class, [
            'key'     => 'mini_tickets',
            'name'    => 'Mini Tickets',
            'context' => 'mini_core',
        ]);
        $this->createItem(Dashboard::class, [
            'key'     => 'test_dashboard',
            'name'    => 'Test Dashboard',
            'context' => 'core',
        ]);
        Dashboard::$all_dashboards = [];

        $result = Grid::getDefaultDashboardForMenu('central', false);
        $this->assertNotSame('mini_tickets', $result);
        $this->assertSame('test_dashboard', $result);

        $this->clearAllDashboardsFromDB();
        $this->createItem(Dashboard::class, [
            'key'     => 'mini_tickets',
            'name'    => 'Mini Tickets',
            'context' => 'mini_core',
        ]);
        Dashboard::$all_dashboards = [];

        $result = Grid::getDefaultDashboardForMenu('central', false);
        $this->assertSame('', $result);
    }

    public function testGetDefaultDashboardWithNoStrictForMenuMiniTicket(): void
    {
        $this->clearAllDashboardsFromDB();

        $this->createItem(Dashboard::class, [
            'key'     => 'mini_tickets',
            'name'    => 'Mini Tickets',
            'context' => 'mini_core',
        ]);
        Dashboard::$all_dashboards = [];

        $result = Grid::getDefaultDashboardForMenu('mini_ticket', false);
        $this->assertSame('mini_tickets', $result);
    }

    public function testGetGridItemsHtmlAutopositionsItemsOutOfGrid(): void
    {
        // mini dashboard grid (33 x 2) with positions stored for a larger grid
        $dashboard = $this->createItem(Dashboard::class, [
            'key'     => 'test_mini',
            'name'    => 'Test mini',
            'context' => 'mini_core',
        ]);
        Item::addForDashboard($dashboard->getID(), [
            ['gridstack_id' => 'below_grid', 'card_id' => 'bn_count_Ticket', 'x' => 22, 'y' => 4, 'width' => 4, 'height' => 2],
            ['gridstack_id' => 'in_grid', 'card_id' => 'bn_count_Ticket', 'x' => 29, 'y' => 0, 'width' => 4, 'height' => 2],
            ['gridstack_id' => 'too_high', 'card_id' => 'bn_count_Ticket', 'x' => 0, 'y' => 1, 'width' => 4, 'height' => 2],
            ['gridstack_id' => 'right_of_grid', 'card_id' => 'bn_count_Ticket', 'x' => 30, 'y' => 0, 'width' => 4, 'height' => 2],
        ]);

        $html = (new Grid('test_mini', 33, 2))->getGridItemsHtml(false);

        $this->assertMatchesRegularExpression('/gs-id="in_grid"[^>]*gs-x=\'29\' gs-y=\'0\'/', $html);
        foreach (['below_grid', 'too_high', 'right_of_grid'] as $gridstack_id) {
            $this->assertMatchesRegularExpression(
                '/gs-id="' . $gridstack_id . '"[^>]*gs-auto-position="true"/',
                $html
            );
            $this->assertDoesNotMatchRegularExpression('/gs-id="' . $gridstack_id . '"[^>]*gs-x=/', $html);
            // autopositioned items must be added after the positioned ones
            $this->assertGreaterThan(strpos($html, 'gs-id="in_grid"'), strpos($html, 'gs-id="' . $gridstack_id . '"'));
        }
    }

    public function testGetDefaultDashboardForMenuRestoresTheLastDashboardOfAControllerPage(): void
    {
        global $CFG_GLPI;

        $default_for_target = static function (string $target): string {
            $_REQUEST['_target'] = $target;
            return Grid::getDefaultDashboardForMenu('central');
        };

        // `/front/central.php` is served by a controller, there is no such file.
        $_SESSION['last_dashboards']['/front/central.php'] = 'assistance';
        $this->assertSame('assistance', $default_for_target($CFG_GLPI['root_doc'] . '/front/central.php'));
        $this->assertSame('assistance', $default_for_target($CFG_GLPI['root_doc'] . '/front/central.php?forcetab=Central$1'));

        // A private dashboard of another user is not restored.
        $this->createItem(Dashboard::class, [
            'key'      => 'private_of_another_user',
            'name'     => __FUNCTION__,
            'users_id' => getItemByTypeName(\User::class, 'tech', true),
        ]);
        $_SESSION['last_dashboards']['/front/central.php'] = 'private_of_another_user';
        $this->assertSame('central', $default_for_target($CFG_GLPI['root_doc'] . '/front/central.php'));
    }

    public function testCleanCardOptionsStripsServerSideSearchKeys(): void
    {
        $cleaned = Item::cleanCardOptions([
            'color'                => '#FFFFFF',
            'widgettype'           => 'searchShowList',
            'custom_plugin_option' => 'keep-me',
            'url'                  => '/front/contract.php',
            'data'                 => ['injected'],
            'itemtype'             => \Contract::class,
            's_criteria'           => [['field' => 1, 'searchtype' => 'contains', 'value' => 'Secret']],
        ]);

        $this->assertSame([
            'color'                => '#FFFFFF',
            'widgettype'           => 'searchShowList',
            'custom_plugin_option' => 'keep-me',
        ], $cleaned);
    }

    public function testGetCardHtmlRejectsItemtypeOverrideAndDisallowedWidgettype(): void
    {
        $this->login();
        $this->createItem(\Contract::class, [
            'name'        => 'Secret Grid Contract 11',
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->createItem(\Ticket::class, [
            'name'        => 'Allowed Grid Ticket 11',
            'content'     => 'Allowed Grid Ticket 11',
            'status'      => \CommonITILObject::INCOMING,
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $grid = new Grid('central');

        // Even as an authorized user who CAN view Contract, client-supplied itemtype/s_criteria
        // must be stripped so the card renders its server-defined Ticket provider, not Contract.
        $this->assertTrue(\Contract::canView());
        $html_admin_override = $grid->getCardHtml('table_count_tickets_incoming', [
            'args' => [
                'widgettype' => 'searchShowList',
                'itemtype'   => \Contract::class,
                's_criteria' => [],
                'limit'      => 20,
                'color'      => '#CCCCCC',
            ],
        ]);
        $this->assertStringNotContainsString('Secret Grid Contract 11', $html_admin_override);
        $this->assertStringNotContainsString('empty card!', $html_admin_override);
        $this->assertStringNotContainsString('Error rendering card!', $html_admin_override);
        $this->assertStringContainsString('Allowed Grid Ticket 11', $html_admin_override);

        // Disallowed widgettype on a card whose provider DOES return valid search args
        // (`bn_count_tickets_incoming` only allows `bigNumber`, not `searchShowList`).
        $html_permitted = $grid->getCardHtml('bn_count_tickets_incoming', [
            'args' => [
                'widgettype' => 'bigNumber',
                'color'      => '#CCCCCC',
            ],
        ]);
        $this->assertStringNotContainsString('empty card!', $html_permitted);

        $html_disallowed = $grid->getCardHtml('bn_count_tickets_incoming', [
            'args' => [
                'widgettype' => 'searchShowList',
                'color'      => '#CCCCCC',
            ],
        ]);
        $this->assertStringContainsString('empty card!', $html_disallowed);

        // Unauthorized user cannot read Contract via searchShowList card override either.
        $this->login('post-only', 'postonly');
        $this->assertFalse(\Contract::canView());

        $html_unauth = $grid->getCardHtml('table_count_tickets_incoming', [
            'args' => [
                'widgettype' => 'searchShowList',
                'itemtype'   => \Contract::class,
                's_criteria' => [],
                'limit'      => 20,
                'color'      => '#CCCCCC',
            ],
        ]);
        $this->assertStringNotContainsString('Secret Grid Contract 11', $html_unauth);
    }
}
