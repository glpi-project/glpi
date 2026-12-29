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

namespace Glpi\Tests;

use Calendar;
use CalendarSegment;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

abstract class CommonITILRecurrentTest extends DbTestCase
{
    /**
     * @return class-string<\CommonITILRecurrent>
     */
    abstract protected function getChildClass();

    /**
     * Data provider for self::testComputeNextCreationDate().
     */
    protected function computeNextCreationDateProvider()
    {
        $ref_time = strtotime($_SESSION['glpi_currenttime']);
        $tomorrow = date('Y-m-d', strtotime('+1 day', $ref_time));

        $calendar    = new Calendar();
        $cal_holiday = new \Calendar_Holiday();
        $cal_segment = new CalendarSegment();
        $holiday     = new \Holiday();

        $start_of_previous_month = date('Y-m-01 00:00:00', strtotime('-1 month', $ref_time));
        $end_of_next_year        = date('Y-m-d 23:59:59', strtotime('last day of next year', $ref_time));

        // Create a calendar where every day except today is a working day.
        // Used to test cases with periodicity smaller than one day.
        $calendar_id = $calendar->add(['name' => $this->getChildClass() . ' testing calendar']);
        $this->assertGreaterThan(0, $calendar_id);

        for ($day = 0; $day <= 6; $day++) {
            if ($day == date('w', $ref_time)) {
                continue;
            }

            $cal_segment_id = $cal_segment->add(
                [
                    'calendars_id' => $calendar_id,
                    'day'          => $day,
                    'begin'        => '09:00:00',
                    'end'          => '19:00:00',
                ]
            );
            $this->assertGreaterThan(0, $cal_segment_id);
        }

        $data = [
            // Empty begin date
            [
                'begin_date'     => '',
                'end_date'       => $end_of_next_year,
                'periodicity'    => HOUR_TIMESTAMP,
                'create_before'  => 0,
                'calendars_id'   => 0,
                'expected_value' => 'NULL',
            ],
            // Invalid begin date
            [
                'begin_date'     => '',
                'end_date'       => $end_of_next_year,
                'periodicity'    => HOUR_TIMESTAMP,
                'create_before'  => 0,
                'calendars_id'   => 0,
                'expected_value' => 'NULL',
            ],
            // Empty periodicity
            [
                'begin_date'     => $start_of_previous_month,
                'end_date'       => $end_of_next_year,
                'periodicity'    => '',
                'create_before'  => 0,
                'calendars_id'   => 0,
                'expected_value' => 'NULL',
            ],
            // Invalid periodicity
            [
                'begin_date'     => $start_of_previous_month,
                'end_date'       => $end_of_next_year,
                'periodicity'    => '3WEEK',
                'create_before'  => 0,
                'calendars_id'   => 0,
                'expected_value' => 'NULL',
            ],
            // Invalid anticipated creation delay compared to periodicity
            [
                'begin_date'     => $start_of_previous_month,
                'end_date'       => $end_of_next_year,
                'periodicity'    => HOUR_TIMESTAMP,
                'create_before'  => HOUR_TIMESTAMP * 2,
                'calendars_id'   => 0,
                'expected_value' => 'NULL',
                'messages'       => ['Invalid frequency. It must be greater than the preliminary creation.'],
            ],
            // End date in past
            [
                'begin_date'     => '2018-03-26 15:00:00',
                'end_date'       => '2019-01-12 00:00:00',
                'periodicity'    => '1MONTH',
                'create_before'  => 0,
                'calendars_id'   => 0,
                'expected_value' => 'NULL',
            ],

            // Valid case: item created every hour with no anticipation and no calendar
            [
                'begin_date'     => $start_of_previous_month,
                'end_date'       => $end_of_next_year,
                'periodicity'    => HOUR_TIMESTAMP,
                'create_before'  => 0,
                'calendars_id'   => 0,
                'expected_value' => date('Y-m-d H:00:00', strtotime('+ 1 hour', $ref_time)),
            ],

            // Item created every hour with anticipation and no calendar
            [
                'begin_date'     => $start_of_previous_month,
                'end_date'       => $end_of_next_year,
                'periodicity'    => HOUR_TIMESTAMP,
                'create_before'  => HOUR_TIMESTAMP,
                'calendars_id'   => 0,
                'expected_value' => date('Y-m-d H:00:00', strtotime('+ 1 hour', $ref_time)),
            ],

            // Item created every hour with anticipation and with calendar, but no end date
            [
                'begin_date'     => $start_of_previous_month,
                'end_date'       => null,
                'periodicity'    => HOUR_TIMESTAMP,
                'create_before'  => HOUR_TIMESTAMP,
                'calendars_id'   => $calendar_id,
                'expected_value' => date('Y-m-d 08:00:00', strtotime('tomorrow', $ref_time)),
            ],

            // Item created every hour with no anticipation and with calendar and having a begin date in the future
            // As begin date is inside working hours, first occurence should be on begin date.
            [
                'begin_date'     => date('Y-m-d 09:00:00', strtotime('tomorrow', $ref_time)),
                'end_date'       => $end_of_next_year,
                'periodicity'    => HOUR_TIMESTAMP,
                'create_before'  => 0,
                'calendars_id'   => $calendar_id,
                'expected_value' => date('Y-m-d 09:00:00', strtotime('tomorrow', $ref_time)),
            ],

            // Item created every hour with anticipation and with calendar and having a begin date in the future
            // As begin date is outside working hours, first occurence should be on opening hour - anticipation.
            [
                'begin_date'     => date('Y-m-d 04:00:00', strtotime('tomorrow', $ref_time)),
                'end_date'       => $end_of_next_year,
                'periodicity'    => HOUR_TIMESTAMP,
                'create_before'  => HOUR_TIMESTAMP,
                'calendars_id'   => $calendar_id,
                'expected_value' => date('Y-m-d 08:00:00', strtotime('tomorrow', $ref_time)),
            ],
        ];

        // Create a calendar where every day are working days, from 9am to 7pm, but with today as a day off.
        // Used to test cases with periodicity periodicity of at least one day.
        $calendar_id = $calendar->add(['name' => $this->getChildClass() . ' testing calendar']);
        $this->assertGreaterThan(0, $calendar_id);

        $working_days = [1, 2, 3, 4, 5];
        foreach ($working_days as $day) {
            $cal_segment_id = $cal_segment->add(
                [
                    'calendars_id' => $calendar_id,
                    'day'          => $day,
                    'begin'        => '09:00:00',
                    'end'          => '19:00:00',
                ]
            );
            $this->assertGreaterThan(0, $cal_segment_id);
        }

        $holiday_id = $holiday->add(
            [
                'name'       => 'Today is a day off',
                'begin_date' => date('Y-m-d', $ref_time),
                'end_date'   => date('Y-m-d', $ref_time),
            ]
        );
        $this->assertGreaterThan(0, $holiday_id);

        $cal_holiday_id = $cal_holiday->add(
            [
                'calendars_id' => $calendar_id,
                'holidays_id'  => $holiday_id,
            ]
        );
        $this->assertGreaterThan(0, $cal_holiday_id);

        // Item created every day with no anticipation and no calendar, but no end date
        $data[] = [
            'begin_date'     => $start_of_previous_month,
            'end_date'       => null,
            'periodicity'    => DAY_TIMESTAMP,
            'create_before'  => 0,
            'calendars_id'   => 0,
            'expected_value' => date('Y-m-d 00:00:00', strtotime('+ 1 day', $ref_time)),
        ];

        // Item created every day with no anticipation and with calendar
        // Begin hour is outside working hours (today is a day off),
        // so creation will be done on next working day at opening hour.
        $data[] = [
            'begin_date'     => $start_of_previous_month,
            'end_date'       => $end_of_next_year,
            'periodicity'    => DAY_TIMESTAMP,
            'create_before'  => 0,
            'calendars_id'   => $calendar_id,
            'expected_value' => $this->getNextWorkingDayDate($working_days, $tomorrow, 'Y-m-d 09:00:00'),
        ];

        // Item created every day with anticipation and with calendar, but no end date
        // Begin hour is outside working hours (today is a day off),
        // so creation will be done on next day at opening hour - anticipation.
        $data[] = [
            'begin_date'     => $start_of_previous_month,
            'end_date'       => null,
            'periodicity'    => DAY_TIMESTAMP,
            'create_before'  => HOUR_TIMESTAMP * 2,
            'calendars_id'   => $calendar_id,
            'expected_value' => $this->getNextWorkingDayDate($working_days, $tomorrow, 'Y-m-d 07:00:00'),
        ];

        // Item created every day with no anticipation and with calendar and having a begin date in the future
        // As begin date is inside working hours, first occurence should be on begin date.
        $data[] = [
            'begin_date'     => date('Y-m-d 09:00:00', strtotime('tomorrow', $ref_time)),
            'end_date'       => $end_of_next_year,
            'periodicity'    => DAY_TIMESTAMP,
            'create_before'  => 0,
            'calendars_id'   => $calendar_id,
            'expected_value' => $this->getNextWorkingDayDate($working_days, $tomorrow, 'Y-m-d 09:00:00'),
        ];

        // Item created every day with anticipation and with calendar and having a begin date in the future
        // As begin date is outside working hours, first occurence should be on opening hour - anticipation.
        $data[] = [
            'begin_date'     => date('Y-m-d 04:00:00', strtotime('tomorrow', $ref_time)),
            'end_date'       => $end_of_next_year,
            'periodicity'    => DAY_TIMESTAMP,
            'create_before'  => HOUR_TIMESTAMP * 4,
            'calendars_id'   => $calendar_id,
            'expected_value' => $this->getNextWorkingDayDate($working_days, $tomorrow, 'Y-m-d 05:00:00'),
        ];

        // Item created every 7 days with no anticipation and with calendar.
        // We expect the item to be created every monday at 12:00.
        $data[] = [
            'begin_date'     => date('Y-m-d 12:00:00', strtotime('last monday', $ref_time)),
            'end_date'       => $end_of_next_year,
            'periodicity'    => DAY_TIMESTAMP * 7,
            'create_before'  => 0,
            'calendars_id'   => $calendar_id,
            'expected_value' => $this->getNextWorkingDayDate(
                $working_days,
                (int) date('w', $ref_time) === 1 && (int) date('G', $ref_time) < 12
                ? $tomorrow // postpone to tomorrow if we are on monday prior to 12:00, as today is a day off
                : date('Y-m-d', strtotime('next monday', $ref_time)),
                'Y-m-d 12:00:00'
            ),
        ];

        // Item created every 2 month with no anticipation and no calendar
        $data[] = [
            'begin_date'     => $start_of_previous_month,
            'end_date'       => $end_of_next_year,
            'periodicity'    => '2MONTH',
            'create_before'  => 0,
            'calendars_id'   => 0,
            'expected_value' => date('Y-m-01 00:00:00', strtotime($start_of_previous_month . ' + 2 month')),
        ];

        // Item created every 3 month with no anticipation and with calendar.
        // Next occurrence day will be on a day off, so creation will be done on next working day.
        $next_occurence_date = date('Y-m-d', strtotime($start_of_previous_month . ' + 3 month'));
        $week_off_begin = $next_occurence_date;
        $week_off_end   = date('Y-m-d', strtotime($week_off_begin . ' + 7 days'));
        $holiday_id = $holiday->add(
            [
                'name'       => 'Day off from ' . $week_off_begin . ' to ' . $week_off_end,
                'begin_date' => $week_off_begin,
                'end_date'   => $week_off_end,
            ]
        );
        $this->assertGreaterThan(0, $holiday_id);

        $cal_holiday_id = $cal_holiday->add(
            [
                'calendars_id' => $calendar_id,
                'holidays_id'  => $holiday_id,
            ]
        );
        $this->assertGreaterThan(0, $cal_holiday_id);

        $data[] = [
            'begin_date'     => $start_of_previous_month,
            'end_date'       => $end_of_next_year,
            'periodicity'    => '3MONTH',
            'create_before'  => 0,
            'calendars_id'   => $calendar_id,
            'expected_value' => $this->getNextWorkingDayDate(
                $working_days,
                $week_off_end . ' + 1 day', // next occurence will be on first working day after days off
                'Y-m-d 09:00:00'
            ),
        ];

        // Item created every year with no anticipation and no calendar
        $data[] = [
            'begin_date'     => $start_of_previous_month,
            'end_date'       => $end_of_next_year,
            'periodicity'    => '1YEAR',
            'create_before'  => 0,
            'calendars_id'   => 0,
            'expected_value' => date('Y-m-01 00:00:00', strtotime($start_of_previous_month . ' + 1 year')),
        ];

        // Item created every hour with anticipation and no calendar
        // Next time is "2 hours before tomorrow 00:00:00" ...
        $next_time = strtotime(date('Y-m-d 22:00:00', $ref_time)); // 2 hours anticipation
        if ($next_time < $ref_time) {
            // ... unless "2 hours before tomorrow 00:00:00" is already passed
            $next_time = strtotime('+ 1 day', $next_time);
        }
        $data[] = [
            'begin_date'     => $start_of_previous_month,
            'end_date'       => $end_of_next_year,
            'periodicity'    => DAY_TIMESTAMP,
            'create_before'  => HOUR_TIMESTAMP * 2,
            'calendars_id'   => 0,
            'expected_value' => date('Y-m-d H:i:s', $next_time),
        ];

        // Item created every month with anticipation and no calendar
        // Next time is "5 days before begin of next month" ...
        $next_time = strtotime('+ 2 month', strtotime($start_of_previous_month . ' - 5 days')); // 5 days anticipation
        if ($next_time < $ref_time) {
            // ... unless "5 days before begin of next month" is already passed
            $next_time = strtotime('+ 1 month', $next_time);
        }
        $data[] = [
            'begin_date'     => $start_of_previous_month,
            'end_date'       => $end_of_next_year,
            'periodicity'    => '1MONTH',
            'create_before'  => DAY_TIMESTAMP * 5,
            'calendars_id'   => 0,
            'expected_value' => date('Y-m-d H:i:s', $next_time),
        ];

        // Item created every year with anticipation and no calendar
        // Next time is "4 days before 'now + 1 year'" ...
        $next_time = strtotime('+ 1 year', strtotime($start_of_previous_month . ' - 4 days')); // 4 days anticipation
        if ($next_time < $ref_time) {
            // ... unless "4 days before 'now + 1 year'" is already passed
            $next_time = strtotime('+ 1 year', $next_time);
        }
        $data[] = [
            'begin_date'     => $start_of_previous_month,
            'end_date'       => $end_of_next_year,
            'periodicity'    => '1YEAR',
            'create_before'  => DAY_TIMESTAMP * 4,
            'calendars_id'   => 0,
            'expected_value' => date('Y-m-d H:i:s', $next_time),
        ];

        // Special case: calendar where monday to friday are full working days
        $calendar_id = $calendar->add(['name' => $this->getChildClass() . ' testing calendar 2']);
        $this->assertGreaterThan(0, $calendar_id);

        for ($day = 1; $day <= 5; $day++) {
            $cal_segment_id = $cal_segment->add(
                [
                    'calendars_id' => $calendar_id,
                    'day'          => $day,
                    'begin'        => '00:00:00',
                    'end'          => '24:00:00',
                ]
            );
            $this->assertGreaterThan(0, $cal_segment_id);
        }

        $next_time = strtotime('+1 hour', $ref_time);
        if (in_array(date('w', $next_time), ['0', '6'])) {
            $next_time = strtotime('next monday', $next_time);
        }

        $data[] = [
            'begin_date'     => $start_of_previous_month,
            'end_date'       => $end_of_next_year,
            'periodicity'    => HOUR_TIMESTAMP,
            'create_before'  => 0,
            'calendars_id'   => $calendar_id,
            'expected_value' => date('Y-m-d H:00:00', $next_time),
        ];

        // Create a calendar with 7 workings days
        $full_calendar_9_to_10 =  $this->createItem(Calendar::class, [
            'name' => $this->getChildClass() . ' full calendar 9 to 10',
        ]);
        for ($day = 0; $day <= 6; $day++) {
            $this->createItem(CalendarSegment::class, [
                'calendars_id' => $full_calendar_9_to_10->getID(),
                'day'          => $day,
                'begin'        => '09:00:00',
                'end'          => '10:00:00',
            ]);
        }

        // Daily ticket starting from the 27th of november
        // We are on the 28th at 8 AM, which is BEFORE the start of the working
        // day so the next creation date will be the 28th at 9 PM.
        $data[] = [
            'begin_date'     => "2023-11-27 08:00:00",
            'end_date'       => null,
            'periodicity'    => DAY_TIMESTAMP,
            'create_before'  => 0,
            'calendars_id'   => $full_calendar_9_to_10->getID(),
            'expected_value' => "2023-11-28 09:00:00",
            'messages'       => null,
            'current_date'   => "2023-11-28 08:00:00",
        ];

        // Daily ticket starting from the 27th of november
        // We are on the 28th at 8 AM, which is BEFORE the start of the working
        // day so the next creation date will be the 28th at 9 PM.
        $data[] = [
            'begin_date'     => "2023-11-27 12:00:00", // Note: date is outside of calendar
            'end_date'       => null,
            'periodicity'    => DAY_TIMESTAMP,
            'create_before'  => 0,
            'calendars_id'   => $full_calendar_9_to_10->getID(),
            'expected_value' => "2023-11-28 09:00:00",
            'messages'       => null,
            'current_date'   => "2023-11-28 08:00:00",
        ];

        // Daily ticket starting from the 27th of november
        // We are on the 28th at 11 AM, which is AFTER the start of the working
        // day so the next creation date will on the following day which is the 29th.
        $data[] = [
            'begin_date'     => "2023-11-27 12:00:00", // Note: date is outside of calendar
            'end_date'       => null,
            'periodicity'    => DAY_TIMESTAMP,
            'create_before'  => 0,
            'calendars_id'   => $full_calendar_9_to_10->getID(),
            'expected_value' => "2023-11-29 09:00:00",
            'messages'       => null,
            'current_date'   => "2023-11-28 11:00:00",
        ];

        return $data;
    }

    public function testComputeNextCreationDate()
    {
        $this->login();

        $default_time = "2025-01-27 15:57:00";
        $_SESSION['glpi_currenttime'] = $default_time;

        $provider = $this->computeNextCreationDateProvider();
        foreach ($provider as $i => $row) {
            // Reset to the default reference time, or use a case-specific date
            $_SESSION['glpi_currenttime'] = $row['current_date'] ?? $default_time;

            $child_class = $this->getChildClass();
            $recurrent = new $child_class();
            $value = $recurrent->computeNextCreationDate(
                $row['begin_date'],
                $row['end_date'],
                $row['periodicity'],
                $row['create_before'],
                $row['calendars_id']
            );

            $this->assertSame($row['expected_value'], $value, 'Test case #' . $i);
            if (($row['messages'] ?? null) === null) {
                $this->hasNoSessionMessage(ERROR);
            } else {
                $this->hasSessionMessages(ERROR, $row['messages']);
            }
        }
    }

    /**
     * Get next working day for reference date.
     *
     * @param array  $working_days    List of working days (0 for sunday, 6 for saturday).
     * @param string $reference_date  Reference date.
     * @param string $format          Date return format.
     *
     * @return string
     */
    private function getNextWorkingDayDate(array $working_days, $reference_date, $format)
    {
        $reference_date = date('Y-m-d H:i:s', strtotime($reference_date)); // normalize reference date
        $i = 0;
        do {
            $time = strtotime($reference_date . ' + ' . $i . ' days');
            $day = date('w', $time);
            $i++;
        } while (!in_array($day, $working_days));

        return date($format, $time);
    }

    protected function createItemProvider()
    {
        $target_class = $this->getChildClass()::getConcreteClass();

        $tech_id = getItemByTypeName(\User::class, 'tech', true);

        // Create a 7d/7 24h/24 calendar
        $calendar = $this->createItem(Calendar::class, ['name' => 'testCreateItem calendar']);
        for ($day = 0; $day <= 6; $day++) {
            $this->createItem(
                CalendarSegment::class,
                [
                    'calendars_id' => $calendar->getID(),
                    'day'          => $day,
                    'begin'        => '00:00:00',
                    'end'          => '24:00:00',
                ]
            );
        }

        // Status is computed to INCOMING as long as there is no predefined assignee
        yield [
            'predefined_fields' => [
                '1'  => 'Test', // 1=name
            ],
            'expected_fields'   => [
                'name'   => 'Test',
                'status' => \CommonITILObject::INCOMING,
            ],
        ];

        // Status is computed to ASSIGNED as long as there is a predefined assignee (except if ASSIGNED is not valid status)
        yield [
            'predefined_fields' => [
                '5'  => $tech_id,
            ],
            'expected_fields'   => [
                'status' => in_array(\CommonITILObject::ASSIGNED, array_keys($target_class::getAllStatusArray()))
                    ? \CommonITILObject::ASSIGNED
                    : \CommonITILObject::INCOMING,
            ],
        ];

        // Predefined status is preserved
        yield [
            'predefined_fields' => [
                '5'  => $tech_id,
                '12' => \CommonITILObject::INCOMING, // 12=status
            ],
            'expected_fields'   => [
                'status' => \CommonITILObject::INCOMING,
            ],
        ];
    }

    public function testCreateItem()
    {
        // recurrent items are created by the cron, which sets actors without a user session
        $_SESSION['glpicronuserrunning'] = 'cron_phpunit';

        $provider = $this->createItemProvider();
        foreach ($provider as $row) {
            $predefined_fields = $row['predefined_fields'];
            $expected_fields = $row['expected_fields'];

            $child_class = $this->getChildClass();
            $template_class = $child_class::getTemplateClass();
            $predefined_fields_class = $child_class::getPredefinedFieldsClass();

            $calendar = getItemByTypeName(Calendar::class, 'testCreateItem calendar');

            // Create template and its predefined fields
            $template = $this->createItem(
                $template_class,
                [
                    'name' => __METHOD__,
                ]
            );
            foreach ($predefined_fields as $num => $value) {
                $this->createItem(
                    $predefined_fields_class,
                    [
                        $template->getForeignKeyField() => $template->getID(),
                        'num' => $num,
                        'value' => $value,
                    ]
                );
            }

            // Create item
            $instance = $this->createItem(
                $child_class,
                [
                    'name' => __METHOD__,
                    'begin_date' => date('Y-m-d H:i:s', strtotime('-7 days')),
                    'end_date' => null,
                    'periodicity' => 3600,
                    'create_before' => 0,
                    'calendars_id' => $calendar->getID(),
                    $template->getForeignKeyField() => $template->getID(),
                ]
            );
            $created_item = null;
            $this->assertTrue($instance->createItem([], $created_item));

            // Validates created item fields
            $this->assertInstanceOf(\CommonITILObject::class, $created_item);
            foreach ($expected_fields as $field_name => $field_value) {
                $this->assertArrayHasKey($field_name, $created_item->fields);
                $this->assertEquals($field_value, $created_item->fields[$field_name]);
            }
        }
    }

    public static function replaceDateVariablesProvider(): iterable
    {
        // 2025-10-15 is a Wednesday, in ISO week 42 and quarter 4
        yield 'basic variables' => [
            'text'     => '{YEAR}-{MONTH}-{DAY} {MONTH_NAME} {MONTH_SHORT} {WEEKDAY} W{WEEK} Q{QUARTER}',
            'date'     => '2025-10-15 12:00:00',
            'expected' => '2025-10-15 October Oct Wednesday W42 Q4',
        ];
        yield 'month offsets wrap without changing the year' => [
            'text'     => '{MONTH-1} {MONTH+1} {MONTH+2} {MONTH+3} {YEAR}',
            'date'     => '2025-10-15 12:00:00',
            'expected' => '09 11 12 01 2025',
        ];
        yield 'year and quarter offsets' => [
            'text'     => 'Planning Q{QUARTER+1} {YEAR+1}, review {YEAR-1}',
            'date'     => '2025-10-15 12:00:00',
            'expected' => 'Planning Q1 2026, review 2024',
        ];
        yield 'name offsets' => [
            'text'     => '{MONTH_NAME+1} {MONTH_SHORT-10} {WEEKDAY-3}',
            'date'     => '2025-10-15 12:00:00',
            'expected' => 'November Dec Sunday',
        ];
        yield 'day and week offsets' => [
            'text'     => '{DAY+20} {WEEK+12}',
            'date'     => '2025-10-15 12:00:00',
            'expected' => '04 02',
        ];
        yield 'ISO week year differs from calendar year' => [
            'text'     => '{WEEK} {YEAR_OF_WEEK} {YEAR}, {WEEK-1} {YEAR_OF_WEEK-1}',
            'date'     => '2025-12-29 12:00:00',
            'expected' => '01 2026 2025, 52 2025',
        ];
        yield 'ISO week 53 in the next calendar year' => [
            'text'     => '{WEEK} {YEAR_OF_WEEK} {YEAR}',
            'date'     => '2027-01-01 12:00:00',
            'expected' => '53 2026 2027',
        ];
        yield 'month offset from the last day of a month' => [
            'text'     => '{MONTH_NAME+1}',
            'date'     => '2025-01-31 12:00:00',
            'expected' => 'February',
        ];
        yield 'text without variable' => [
            'text'     => 'Monthly maintenance',
            'date'     => '2025-10-15 12:00:00',
            'expected' => 'Monthly maintenance',
        ];
        yield 'unknown variables are preserved' => [
            'text'     => '{FOO} {month} {YEAR*2} {YEAR+99999999999999999999} {YEAR}',
            'date'     => '2025-10-15 12:00:00',
            'expected' => '{FOO} {month} {YEAR*2} {YEAR+99999999999999999999} 2025',
        ];
    }

    #[DataProvider('replaceDateVariablesProvider')]
    public function testReplaceDateVariables(string $text, string $date, string $expected): void
    {
        $child_class = $this->getChildClass();

        $this->assertSame($expected, $child_class::replaceDateVariables($text, strtotime($date)));
    }

    public function testReplaceDateVariablesUsesSessionLanguage(): void
    {
        $child_class = $this->getChildClass();

        $_SESSION['glpilanguage'] = \Session::loadLanguage('fr_FR');

        $this->assertSame(
            'Octobre Oct. Mercredi',
            $child_class::replaceDateVariables('{MONTH_NAME} {MONTH_SHORT} {WEEKDAY}', strtotime('2025-10-15 12:00:00'))
        );
        // Short names must stay distinct when full names share their first letters (Juin, Juillet)
        $this->assertSame(
            'Juin Juil.',
            $child_class::replaceDateVariables('{MONTH_SHORT} {MONTH_SHORT+1}', strtotime('2025-06-15 12:00:00'))
        );
    }

    public function testCreateItemReplacesDateVariablesFromOccurrenceDate(): void
    {
        $child_class = $this->getChildClass();
        $template_class = $child_class::getTemplateClass();

        $template = $this->createItem($template_class, ['name' => __METHOD__]);
        $this->createItem(
            $child_class::getPredefinedFieldsClass(),
            [
                $template->getForeignKeyField() => $template->getID(),
                'num'   => 1, // 1=name
                'value' => 'Maintenance {DAY} {MONTH_NAME} {YEAR}',
            ]
        );

        // Item is generated 5 days before its occurrence date
        $instance = $this->createItem(
            $child_class,
            [
                'name'          => __METHOD__,
                'begin_date'    => '2030-03-15 10:00:00',
                'end_date'      => null,
                'periodicity'   => MONTH_TIMESTAMP,
                'create_before' => 5 * DAY_TIMESTAMP,
                'calendars_id'  => 0,
                $template->getForeignKeyField() => $template->getID(),
            ]
        );
        $this->assertSame('2030-03-10 10:00:00', $instance->fields['next_creation_date']);

        $created_item = null;
        $this->assertTrue($instance->createItem([], $created_item));
        $this->assertSame('Maintenance 15 March 2030', $created_item->fields['name']);
    }

    public function testPrepareInputForUpdateWithPartialData()
    {
        $this->login();

        $child_class = $this->getChildClass();
        $template_class = $child_class::getTemplateClass();

        // Create a template
        $template = $this->createItem($template_class, ['name' => 'Test template']);

        // Create a recurrent ticket with all required fields
        $recurrent = $this->createItem(
            $child_class,
            [
                'name' => 'Test recurrent item',
                $template->getForeignKeyField() => $template->getID(),
                'begin_date' => date('Y-m-d H:i:s', strtotime('-7 days')),
                'end_date' => date('Y-m-d H:i:s', strtotime('+1 month')),
                'periodicity' => HOUR_TIMESTAMP,
                'create_before' => 0,
                'calendars_id' => 0,
                'is_active' => 1,
            ]
        );

        // Store the original next_creation_date
        $original_date = $recurrent->fields['next_creation_date'];

        // Update with partial data (only name)
        $update_result = $recurrent->update([
            'id' => $recurrent->getID(),
            'name' => 'Updated name',
        ]);

        // Check that the update was successful
        $this->assertTrue($update_result);

        // Reload the recurrent ticket to get fresh data
        $recurrent->getFromDB($recurrent->getID());

        // Check that next_creation_date was computed correctly despite missing fields in the input
        $this->assertEquals($original_date, $recurrent->fields['next_creation_date']);

        // Now update with a new begin_date to see if next_creation_date changes
        $new_begin_date = date('Y-m-d H:i:s', strtotime('+1 day'));
        $update_result = $recurrent->update([
            'id' => $recurrent->getID(),
            'begin_date' => $new_begin_date,
        ]);

        // Check that the update was successful
        $this->assertTrue($update_result);

        // Reload the recurrent ticket
        $recurrent->getFromDB($recurrent->getID());

        // Verify that next_creation_date was recomputed
        $this->assertNotEquals($original_date, $recurrent->fields['next_creation_date']);

        // Compute the expected next_creation_date for comparison
        $expected_date = $recurrent->computeNextCreationDate(
            $new_begin_date,
            $recurrent->fields['end_date'],
            $recurrent->fields['periodicity'],
            $recurrent->fields['create_before'],
            $recurrent->fields['calendars_id']
        );

        // Verify it matches what was saved in the database
        $this->assertEquals($expected_date, $recurrent->fields['next_creation_date']);
    }

    #[AllowMockObjectsWithoutExpectations()]
    public function testCronDoesNotWarnOnMissingTicketPerItemField(): void
    {
        global $DB;

        $this->login();

        $child_class = $this->getChildClass();
        $template_class = $child_class::getTemplateClass();

        $template = $this->createItem($template_class, [
            'name' => $this->getUniqueString(),
        ]);

        $recurrent = $this->createItem($child_class, [
            'name'                          => $this->getUniqueString(),
            $template->getForeignKeyField() => $template->getID(),
            'begin_date'                    => '2020-01-01 00:00:00',
            'end_date'                      => null,
            'periodicity'                   => HOUR_TIMESTAMP,
            'create_before'                 => 0,
            'calendars_id'                  => 0,
            'is_active'                     => 1,
            'entities_id'                   => $this->getTestRootEntity(true),
        ]);

        // Bypass prepareInputForUpdate to force next_creation_date in the past
        $DB->update($child_class::getTable(), ['next_creation_date' => '2020-01-01 00:00:00'], ['id' => $recurrent->getID()]);

        $task = $this->createMock(\CronTask::class);

        // GLPITestCase::tearDown() asserts no unexpected log entries — a PHP warning
        // "Undefined array key ticket_per_item" would fail here for RecurrentChange
        $result = \CommonITILRecurrentCron::cronRecurrentItems($task);

        $this->assertSame(1, $result);
    }

    public function testTemplateIsSetOnCreatedItem(): void
    {
        // recurrent items are created by the cron, which sets actors without a user session
        $_SESSION['glpicronuserrunning'] = 'cron_phpunit';

        // Arrange: create a template and a reccurent item
        $reccurent_class = $this->getChildClass();
        $template_class = $reccurent_class::getTemplateClass();
        $template = $this->createItem($template_class, [
            'name' => "My template",
        ]);

        $reccurent_itil = $this->createItem($reccurent_class, [
            'name'                          => 'Test recurrent item',
            $template->getForeignKeyField() => $template->getID(),
            'begin_date'                    => '2010-10-10 10:10:10',
            'end_date'                      => null,
            'periodicity'                   => HOUR_TIMESTAMP,
            'create_before'                 => 0,
            'calendars_id'                  => 0,
            'is_active'                     => 1,
        ]);

        // Act: trigger recurrent item creation
        $item = null;
        $reccurent_itil->createItem([], $item);

        // Assert: template should be linked
        $this->assertEquals(
            $template->getID(),
            $item->fields[$template::getForeignKeyField()],
        );
    }
}
