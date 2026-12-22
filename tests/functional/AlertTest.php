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

use Glpi\DBAL\QueryExpression;
use Glpi\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/* Test for inc/alert.class.php */

class AlertTest extends DbTestCase
{
    public function testAddDelete()
    {
        $alert = new \Alert();
        $nb    = countElementsInTable($alert->getTable());
        $comp  = getItemByTypeName('Computer', '_test_pc01');
        $date  = '2016-09-01 12:34:56';

        // Add
        $id = $alert->add([
            'itemtype' => $comp->getType(),
            'items_id' => $comp->getID(),
            'type'     => \Alert::END,
            'date'     => $date,
        ]);
        $this->assertGreaterThan(0, $id);
        $this->assertGreaterThan($nb, countElementsInTable($alert->getTable()));

        // Getters
        $this->assertFalse(\Alert::alertExists($comp->getType(), $comp->getID(), \Alert::NOTICE));
        $this->assertSame($id, (int) \Alert::alertExists($comp->getType(), $comp->getID(), \Alert::END));
        $this->assertSame($date, \Alert::getAlertDate($comp->getType(), $comp->getID(), \Alert::END));

        // Display
        ob_start();
        \Alert::displayLastAlert($comp->getType(), $comp->getID());
        $output = ob_get_clean();
        $this->assertSame(sprintf('Alert sent on %s', \Html::convDateTime($date)), $output);

        // Delete
        $this->assertTrue($alert->clear($comp->getType(), $comp->getID(), \Alert::END));
        $this->assertSame(0, countElementsInTable($alert->getTable()));

        // Still true, nothing to delete but no error
        $this->assertTrue($alert->clear($comp->getType(), $comp->getID(), \Alert::END));
    }

    public static function getRepeatCriteriaProvider(): iterable
    {
        // Alert dates are given as a format and an offset from the test run time, providers being evaluated before the whole suite runs.
        foreach ([DAY_TIMESTAMP, new QueryExpression((string) DAY_TIMESTAMP)] as $repeat) {
            $label = $repeat instanceof QueryExpression ? 'expression' : 'int';
            yield "never alerted ($label)" => [null, 0, $repeat, true];
            yield "alerted two days ago ($label)" => ['Y-m-d H:i:s', -2 * DAY_TIMESTAMP, $repeat, true];
            // An automatic action run every day starts at the same minute, not necessarily at the same second.
            yield "alerted yesterday later in the same minute ($label)" => ['Y-m-d H:i:59', -DAY_TIMESTAMP, $repeat, true];
            yield "alerted yesterday two minutes later ($label)" => ['Y-m-d H:i:s', -DAY_TIMESTAMP + 2 * MINUTE_TIMESTAMP, $repeat, false];
            yield "alerted one hour ago ($label)" => ['Y-m-d H:i:s', -HOUR_TIMESTAMP, $repeat, false];
        }
    }

    #[DataProvider('getRepeatCriteriaProvider')]
    public function testGetRepeatCriteria(?string $alert_date_format, int $alert_date_offset, int|QueryExpression $repeat, bool $expected): void
    {
        global $DB;

        $computer = $this->createItem(\Computer::class, [
            'name'        => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        if ($alert_date_format !== null) {
            $this->createItem(\Alert::class, [
                'itemtype' => \Computer::class,
                'items_id' => $computer->getID(),
                'type'     => \Alert::END,
                'date'     => date($alert_date_format, time() + $alert_date_offset),
            ]);
        }

        $iterator = $DB->request([
            'SELECT'    => ['glpi_computers.id'],
            'FROM'      => \Computer::getTable(),
            'LEFT JOIN' => [
                'glpi_alerts' => [
                    'FKEY' => [
                        'glpi_alerts'    => 'items_id',
                        'glpi_computers' => 'id',
                        ['AND' => ['glpi_alerts.itemtype' => \Computer::class]],
                    ],
                ],
            ],
            'WHERE'     => [
                'glpi_computers.id' => $computer->getID(),
                \Alert::getRepeatCriteria($repeat),
            ],
        ]);
        $this->assertSame($expected ? 1 : 0, count($iterator));
    }
}
