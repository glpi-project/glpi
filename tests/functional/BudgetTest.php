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

        // Add software infocom to ensure it is counted (it was historically excluded)
        $software = new \Software();
        $softwares_id = $software->add([
            'name'        => 'Test Software ' . $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->assertGreaterThan(0, $softwares_id);

        $infocoms_id3 = $infocom->add([
            'itemtype'    => 'Software',
            'items_id'    => $softwares_id,
            'budgets_id'  => $budgets_id,
            'buy_date'    => date('Y-m-d'),
            'value'       => 3000,
        ]);
        $this->assertGreaterThan(0, $infocoms_id3);

        // Now there should be 3 items
        $this->assertTrue($budget->getFromDB($budgets_id));
        $count = $this->callPrivateMethod(new Budget(), 'countForBudget', $budget);
        $this->assertEquals(3, $count);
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
}
