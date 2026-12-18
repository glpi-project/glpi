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

use Glpi\Tests\CommonITILRecurrentTest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

class TicketRecurrentTest extends CommonITILRecurrentTest
{
    protected function getChildClass()
    {
        return \TicketRecurrent::class;
    }

    #[AllowMockObjectsWithoutExpectations()]
    public function testTicketPerItemUsesTheSameOpeningDate(): void
    {
        global $DB;

        $this->login();

        $template = $this->createItem(\TicketTemplate::class, [
            'name' => $this->getUniqueString(),
        ]);
        $recurrent = $this->createItem(\TicketRecurrent::class, [
            'name'               => $this->getUniqueString(),
            'tickettemplates_id' => $template->getID(),
            'begin_date'         => '2020-01-01 00:00:00',
            'end_date'           => null,
            'periodicity'        => DAY_TIMESTAMP,
            'create_before'      => 0,
            'calendars_id'       => 0,
            'is_active'          => 1,
            'ticket_per_item'    => 1,
            'entities_id'        => $this->getTestRootEntity(true),
        ]);
        foreach ([1, 2] as $i) {
            $computer = $this->createItem(\Computer::class, [
                'name'        => $this->getUniqueString(),
                'entities_id' => $this->getTestRootEntity(true),
            ]);
            $this->createItem(\Item_TicketRecurrent::class, [
                'ticketrecurrents_id' => $recurrent->getID(),
                'itemtype'            => \Computer::class,
                'items_id'            => $computer->getID(),
            ]);
        }

        $DB->update(\TicketRecurrent::getTable(), ['next_creation_date' => '2020-01-01 00:00:00'], ['id' => $recurrent->getID()]);

        \CommonITILRecurrentCron::cronRecurrentItems($this->createMock(\CronTask::class));

        $dates = array_column(iterator_to_array($DB->request([
            'SELECT' => 'date',
            'FROM'   => \Ticket::getTable(),
            'WHERE'  => ['tickettemplates_id' => $template->getID()],
        ])), 'date');
        $this->assertSame(['2020-01-01 00:00:00', '2020-01-01 00:00:00'], $dates);
    }

    #[AllowMockObjectsWithoutExpectations()]
    public function testNextCreationDateMovesForwardWhenPhpClockIsBehind(): void
    {
        global $DB;

        $this->login();

        $template = $this->createItem(\TicketTemplate::class, [
            'name' => $this->getUniqueString(),
        ]);
        $recurrent = $this->createItem(\TicketRecurrent::class, [
            'name'               => $this->getUniqueString(),
            'tickettemplates_id' => $template->getID(),
            'begin_date'         => '2020-01-01 00:00:00',
            'end_date'           => null,
            'periodicity'        => DAY_TIMESTAMP,
            'create_before'      => 0,
            'calendars_id'       => 0,
            'is_active'          => 1,
            'entities_id'        => $this->getTestRootEntity(true),
        ]);

        // The database considers today's occurrence as due, but the PHP clock is one minute behind it.
        $due_date = date('Y-m-d 00:00:00');
        // Direct DB update: updateItem() would recompute the next creation date.
        $DB->update(\TicketRecurrent::getTable(), ['next_creation_date' => $due_date], ['id' => $recurrent->getID()]);
        $_SESSION['glpi_currenttime'] = date('Y-m-d H:i:s', strtotime($due_date) - MINUTE_TIMESTAMP);

        \CommonITILRecurrentCron::cronRecurrentItems($this->createMock(\CronTask::class));
        \CommonITILRecurrentCron::cronRecurrentItems($this->createMock(\CronTask::class));

        $this->assertSame(1, countElementsInTable(\Ticket::getTable(), ['tickettemplates_id' => $template->getID()]));
        $this->assertTrue($recurrent->getFromDB($recurrent->getID()));
        $this->assertGreaterThan($due_date, $recurrent->fields['next_creation_date']);
    }

    public function testNextCreationDateWithCalendarAndAnticipationIsAfterNow(): void
    {
        $this->login();

        $calendar = $this->createItem(\Calendar::class, [
            'name' => $this->getUniqueString(),
        ]);
        for ($day = 0; $day <= 6; $day++) {
            $this->createItem(\CalendarSegment::class, [
                'calendars_id' => $calendar->getID(),
                'day'          => $day,
                'begin'        => '09:00:00',
                'end'          => '17:00:00',
            ]);
        }

        // Daily at 18:00, outside working hours: the occurrence is moved to 09:00, so the item is created at 07:00.
        // Once today's 07:00 creation is done, the next one must be tomorrow, not today's 07:00 again.
        $recurrent = new \TicketRecurrent();
        $cases = [
            // Cron run a few seconds after the creation date
            ['now' => '2025-01-27 07:00:30', 'min_time' => null],
            // Cron run later, still before the occurrence
            ['now' => '2025-01-27 08:00:00', 'min_time' => null],
            // Cron run exactly at the creation date: createItem() requires a date after the current one
            ['now' => '2025-01-27 07:00:00', 'min_time' => strtotime('2025-01-27 07:00:00') + 1],
        ];
        foreach ($cases as $case) {
            $_SESSION['glpi_currenttime'] = $case['now'];
            $next_creation_date = $recurrent->computeNextCreationDate(
                '2020-01-01 18:00:00',
                null,
                DAY_TIMESTAMP,
                2 * HOUR_TIMESTAMP,
                $calendar->getID(),
                $case['min_time']
            );
            $this->assertGreaterThan($case['now'], $next_creation_date, "Current time: {$case['now']}");
            $this->assertSame('2025-01-28 07:00:00', $next_creation_date, "Current time: {$case['now']}");
        }
    }

    public function testNextCreationDateWithCalendarRespectsEndDate(): void
    {
        $this->login();

        $calendar = $this->createItem(\Calendar::class, [
            'name' => $this->getUniqueString(),
        ]);
        for ($day = 0; $day <= 6; $day++) {
            $this->createItem(\CalendarSegment::class, [
                'calendars_id' => $calendar->getID(),
                'day'          => $day,
                'begin'        => '09:00:00',
                'end'          => '17:00:00',
            ]);
        }

        // Daily at 18:00, moved by the calendar to the next day at 09:00.
        $_SESSION['glpi_currenttime'] = '2025-01-27 07:00:30';
        $recurrent = new \TicketRecurrent();

        // The moved occurrence (2025-01-28 09:00) is after the end date: no next creation
        $this->assertSame('NULL', $recurrent->computeNextCreationDate(
            '2020-01-01 18:00:00',
            '2025-01-28 08:00:00',
            DAY_TIMESTAMP,
            2 * HOUR_TIMESTAMP,
            $calendar->getID()
        ));

        // The moved occurrence is exactly at the end date: still created
        $this->assertSame('2025-01-28 07:00:00', $recurrent->computeNextCreationDate(
            '2020-01-01 18:00:00',
            '2025-01-28 09:00:00',
            DAY_TIMESTAMP,
            2 * HOUR_TIMESTAMP,
            $calendar->getID()
        ));
    }
}
