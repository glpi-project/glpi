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

use Budget;
use Consumable;
use ConsumableItem;
use Glpi\Tests\DbTestCase;
use Infocom;

class BudgetTest extends DbTestCase
{
    public function testGetItemListCriteria(): void
    {
        global $DB;

        $this->login();

        $rc = new \ReflectionClass(Budget::class);
        $method = $rc->getMethod('getItemListCriteria');

        $budget = $this->createItem(Budget::class, [
            'name' => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $this->createItem(Infocom::class, [
            'itemtype' => Consumable::class,
            'items_id' => $this->createItem(Consumable::class, [
                'consumableitems_id' => getItemByTypeName(ConsumableItem::class, '_test_consumableitem01', true),
            ])->getID(),
            'budgets_id' => $budget->getID(),
            'value' => 42,
        ]);

        $query_union = $method->invoke($budget);
        // make sure the criteria can be run as a query without throwing an exception
        $it = $DB->request([
            'FROM' => $query_union,
        ]);
        $this->assertFalse($it->isFailed());
        $this->assertCount(1, $it);
    }

    /**
     * Test the counter functionality for budget items
     */
    public function testCountForBudget()
    {
        $this->login();

        // Create a budget
        $budget = new Budget();
        $budgets_id = $budget->add([
            'name'        => 'Test Budget ' . $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(true),
            'value'       => 10000,
        ]);
        $this->assertGreaterThan(0, $budgets_id);
        $this->assertTrue($budget->getFromDB($budgets_id));

        // Initially, there should be no items
        $count = $this->callPrivateMethod(new Budget(), 'countForBudget', $budget);
        $this->assertEquals(0, $count);

        // Create a computer
        $computer = new \Computer();
        $computers_id = $computer->add([
            'name'        => 'Test Computer ' . $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->assertGreaterThan(0, $computers_id);

        // Link the computer to the budget via Infocom
        $infocom = new Infocom();
        $infocoms_id = $infocom->add([
            'itemtype'    => 'Computer',
            'items_id'    => $computers_id,
            'budgets_id'  => $budgets_id,
            'buy_date'    => date('Y-m-d'),
            'value'       => 1000,
        ]);
        $this->assertGreaterThan(0, $infocoms_id);

        // Now there should be 1 item
        $this->assertTrue($budget->getFromDB($budgets_id));
        $count = $this->callPrivateMethod(new Budget(), 'countForBudget', $budget);
        $this->assertEquals(1, $count);

        // Add another computer
        $computer2 = new \Computer();
        $computers_id2 = $computer2->add([
            'name'        => 'Test Computer 2 ' . $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->assertGreaterThan(0, $computers_id2);

        $infocoms_id2 = $infocom->add([
            'itemtype'    => 'Computer',
            'items_id'    => $computers_id2,
            'budgets_id'  => $budgets_id,
            'buy_date'    => date('Y-m-d'),
            'value'       => 2000,
        ]);
        $this->assertGreaterThan(0, $infocoms_id2);

        // Now there should be 2 items
        $this->assertTrue($budget->getFromDB($budgets_id));
        $count = $this->callPrivateMethod(new Budget(), 'countForBudget', $budget);
        $this->assertEquals(2, $count);
    }

    /**
     * Test the tab name includes counter when enabled
     */
    public function testGetTabNameWithCounter()
    {
        $this->login();

        // Create a budget with items
        $budget = new Budget();
        $budgets_id = $budget->add([
            'name'        => 'Test Budget ' . $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(true),
            'value'       => 10000,
        ]);
        $this->assertGreaterThan(0, $budgets_id);
        $this->assertTrue($budget->getFromDB($budgets_id));

        // Add a computer
        $computer = new \Computer();
        $computers_id = $computer->add([
            'name'        => 'Test Computer ' . $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->assertGreaterThan(0, $computers_id);

        $infocom = new Infocom();
        $infocoms_id = $infocom->add([
            'itemtype'    => 'Computer',
            'items_id'    => $computers_id,
            'budgets_id'  => $budgets_id,
            'buy_date'    => date('Y-m-d'),
            'value'       => 1000,
        ]);
        $this->assertGreaterThan(0, $infocoms_id);

        // Enable counter display
        $_SESSION['glpishow_count_on_tabs'] = 1;

        $this->assertTrue($budget->getFromDB($budgets_id));
        $tabs = $budget->getTabNameForItem($budget);

        $this->assertIsArray($tabs);
        $this->assertArrayHasKey(2, $tabs);

        // The tab should contain a counter badge with value 1
        $tab_html = $tabs[2];
        $this->assertStringContainsString('badge', $tab_html);
        $this->assertStringContainsString('1', $tab_html);

        // Disable counter display
        $_SESSION['glpishow_count_on_tabs'] = 0;
        $tabs = $budget->getTabNameForItem($budget);

        $this->assertIsArray($tabs);
        $this->assertArrayHasKey(2, $tabs);

        // The tab should not contain a counter badge
        $tab_html = $tabs[2];
        // When count is 0, no badge is shown
        $this->assertStringNotContainsString('glpi-badge', $tab_html);
    }

    /**
     * Test counter with different item types (Contract with ContractCost)
     */
    public function testCountForBudgetWithContract()
    {
        $this->login();

        // Create a budget
        $budget = new Budget();
        $budgets_id = $budget->add([
            'name'        => 'Test Budget ' . $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(true),
            'value'       => 50000,
        ]);
        $this->assertGreaterThan(0, $budgets_id);
        $this->assertTrue($budget->getFromDB($budgets_id));

        // Create a contract
        $contract = new \Contract();
        $contracts_id = $contract->add([
            'name'        => 'Test Contract ' . $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->assertGreaterThan(0, $contracts_id);

        // Add contract cost linked to budget
        $contractCost = new \ContractCost();
        $cost_id = $contractCost->add([
            'contracts_id' => $contracts_id,
            'budgets_id'   => $budgets_id,
            'cost'         => 5000,
            'name'         => 'Test cost',
        ]);
        $this->assertGreaterThan(0, $cost_id);

        // Count should include the contract
        $this->assertTrue($budget->getFromDB($budgets_id));
        $count = $this->callPrivateMethod(new Budget(), 'countForBudget', $budget);
        $this->assertEquals(1, $count);
    }

    /**
     * Test counter with multiple costs for the same contract
     */
    public function testCountForBudgetDoesNotDuplicateSameContractWithMultipleCosts()
    {
        $this->login();

        $budget = new Budget();
        $budgets_id = $budget->add([
            'name'        => 'Test Budget ' . $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(true),
            'value'       => 1000,
        ]);
        $this->assertGreaterThan(0, $budgets_id);
        $this->assertTrue($budget->getFromDB($budgets_id));

        $contract = new \Contract();
        $contracts_id = $contract->add([
            'name'        => 'Test Contract ' . $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->assertGreaterThan(0, $contracts_id);

        $contractCost = new \ContractCost();
        $first_cost_id = $contractCost->add([
            'contracts_id' => $contracts_id,
            'budgets_id'   => $budgets_id,
            'cost'         => 5000,
            'name'         => 'First cost',
        ]);
        $this->assertGreaterThan(0, $first_cost_id);

        $second_cost_id = $contractCost->add([
            'contracts_id' => $contracts_id,
            'budgets_id'   => $budgets_id,
            'cost'         => 2500,
            'name'         => 'Second cost',
        ]);
        $this->assertGreaterThan(0, $second_cost_id);

        // Multiple cost rows on the same contract must still count as one budget item.
        $count = $this->callPrivateMethod(new Budget(), 'countForBudget', $budget);
        $this->assertEquals(1, $count);
    }

    /**
     * Test that counter respects permissions
     */
    public function testCountForBudgetWithoutPermissions()
    {
        $this->login();

        // Create a budget
        $budget = new Budget();
        $budgets_id = $budget->add([
            'name'        => 'Test Budget ' . $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(true),
            'value'       => 10000,
        ]);
        $this->assertGreaterThan(0, $budgets_id);

        // Add an item
        $computer = new \Computer();
        $computers_id = $computer->add([
            'name'        => 'Test Computer ' . $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->assertGreaterThan(0, $computers_id);

        $infocom = new Infocom();
        $infocoms_id = $infocom->add([
            'itemtype'    => 'Computer',
            'items_id'    => $computers_id,
            'budgets_id'  => $budgets_id,
            'buy_date'    => date('Y-m-d'),
            'value'       => 1000,
        ]);
        $this->assertGreaterThan(0, $infocoms_id);

        // Simulate a budget that can't be read
        $budget_no_read = new Budget();
        $budget_no_read->fields = ['id' => 999999]; // Non-existent budget

        $count = $this->callPrivateMethod(new Budget(), 'countForBudget', $budget_no_read);
        $this->assertEquals(0, $count);
    }

    /**
     * Items must be counted when the user can read the budget, even without any right on the item's itemtype.
     */
    public function testCountForBudgetWithoutItemtypeRights(): void
    {
        $this->login();

        $budget = new Budget();
        $budgets_id = $budget->add([
            'name'        => 'Test Budget ' . $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(true),
            'value'       => 10000,
        ]);
        $this->assertGreaterThan(0, $budgets_id);
        $this->assertTrue($budget->getFromDB($budgets_id));

        $computer = new \Computer();
        $computers_id = $computer->add([
            'name'        => 'Test Computer ' . $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->assertGreaterThan(0, $computers_id);

        $infocom = new Infocom();
        $this->assertGreaterThan(0, $infocom->add([
            'itemtype'    => 'Computer',
            'items_id'    => $computers_id,
            'budgets_id'  => $budgets_id,
            'buy_date'    => date('Y-m-d'),
            'value'       => 1000,
        ]));

        // User can read the budget but has no right on computers
        $_SESSION['glpiactiveprofile']['budget']   = READ;
        $_SESSION['glpiactiveprofile']['computer'] = 0;
        $this->assertTrue(Budget::canView());
        $this->assertFalse(\Computer::canView());

        $count = $this->callPrivateMethod(new Budget(), 'countForBudget', $budget);
        $this->assertEquals(1, $count);
    }

    /**
     * The total spent on a budget must not depend on the user's rights on the itemtypes, only on the budget READ right.
     */
    public function testGetItemListCriteriaTotalWithoutItemtypeRights(): void
    {
        global $DB;

        $this->login();

        $entities_id = $this->getTestRootEntity(true);
        $budget = $this->createItem(Budget::class, [
            'name'        => __FUNCTION__,
            'entities_id' => $entities_id,
            'value'       => 10000,
        ]);

        // Items from the infocom sources
        $computer = $this->createItem(\Computer::class, [
            'name'        => __FUNCTION__ . ' computer',
            'entities_id' => $entities_id,
        ]);
        $this->createItem(Infocom::class, [
            'itemtype'   => \Computer::class,
            'items_id'   => $computer->getID(),
            'budgets_id' => $budget->getID(),
            'value'      => 1000,
        ]);
        $monitor = $this->createItem(\Monitor::class, [
            'name'        => __FUNCTION__ . ' monitor',
            'entities_id' => $entities_id,
        ]);
        $this->createItem(Infocom::class, [
            'itemtype'   => \Monitor::class,
            'items_id'   => $monitor->getID(),
            'budgets_id' => $budget->getID(),
            'value'      => 500,
        ]);

        // Item from the other cost sources
        $contract = $this->createItem(\Contract::class, [
            'name'        => __FUNCTION__ . ' contract',
            'entities_id' => $entities_id,
        ]);
        $this->createItem(\ContractCost::class, [
            'contracts_id' => $contract->getID(),
            'budgets_id'   => $budget->getID(),
            'name'         => 'Cost',
            'cost'         => 250,
        ]);

        // User can read the budget but has no right on any of the related itemtypes
        $_SESSION['glpiactiveprofile']['budget']   = READ;
        $_SESSION['glpiactiveprofile']['computer'] = 0;
        $_SESSION['glpiactiveprofile']['monitor']  = 0;
        $_SESSION['glpiactiveprofile']['contract'] = 0;
        $this->assertTrue(Budget::canView());
        $this->assertFalse(\Computer::canView());
        $this->assertFalse(\Monitor::canView());
        $this->assertFalse(\Contract::canView());

        $rc = new \ReflectionClass(Budget::class);
        $query_union = $rc->getMethod('getItemListCriteria')->invoke($budget);

        $rows = iterator_to_array($DB->request(['FROM' => $query_union]), false);
        $this->assertCount(3, $rows);
        $this->assertEquals(1750, array_sum(array_column($rows, 'value')));
    }
}
