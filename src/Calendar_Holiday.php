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

use Glpi\Application\View\TemplateRenderer;
use Glpi\DBAL\QuerySubQuery;

class Calendar_Holiday extends CommonDBRelation
{
    public bool $auto_message_on_action = false;

    // From CommonDBRelation
    public static ?string $itemtype_1 = Calendar::class;
    public static ?string $items_id_1 = 'calendars_id';
    public static ?string $itemtype_2 = Holiday::class;
    public static ?string $items_id_2 = 'holidays_id';

    public static int $checkItem_2_Rights = self::DONT_CHECK_ITEM_RIGHTS;

    /**
     * @since 0.84
     **/
    public function getForbiddenStandardMassiveAction()
    {
        $forbidden   = parent::getForbiddenStandardMassiveAction();
        $forbidden[] = 'update';
        return $forbidden;
    }

    /**
     * Show holidays for a calendar
     *
     * @param Calendar $calendar object
     *
     * @return void|bool (HTML display) False if there is a rights error.
     */
    public static function showForCalendar(Calendar $calendar)
    {
        global $DB;

        $ID = $calendar->getID();
        if (!$calendar->can($ID, READ)) {
            return false;
        }

        $canedit = $calendar->can($ID, UPDATE);

        $rand    = mt_rand();

        $iterator = $DB->request([
            'SELECT' => [
                'glpi_calendars_holidays.id AS linkid',
                'glpi_holidays.*',
            ],
            'DISTINCT'        => true,
            'FROM'            => 'glpi_calendars_holidays',
            'LEFT JOIN'       => [
                'glpi_holidays'   => [
                    'ON' => [
                        'glpi_calendars_holidays'  => 'holidays_id',
                        'glpi_holidays'            => 'id',
                    ],
                ],
            ],
            'WHERE'           => [
                'glpi_calendars_holidays.calendars_id' => $ID,
            ],
            'ORDERBY'         => 'glpi_holidays.name',
        ]);

        $holidays = [];
        foreach ($iterator as $data) {
            $holidays[$data['id']] = $data;
        }

        if ($canedit) {
            TemplateRenderer::getInstance()->display('pages/setup/calendar_holiday.html.twig', [
                'calendar' => $calendar,
                'available' => self::getAvailableHolidaysForCalendar($calendar),
                'params' => [
                    'canedit' => true,
                ],
            ]);
        }

        $entries = [];
        foreach ($holidays as $data) {
            $entries[] = [
                'itemtype' => self::class,
                'id' => $data['linkid'],
                'name' => sprintf(
                    '<a href="%s">%s</a>',
                    htmlescape(Holiday::getFormURLWithID($data['id'])),
                    htmlescape($data['name'])
                ),
                'begin' => $data['begin_date'],
                'end' => $data['end_date'],
                'is_perpetual' => Dropdown::getYesNo($data['is_perpetual']),
            ];
        }

        TemplateRenderer::getInstance()->display('components/datatable.html.twig', [
            'is_tab' => true,
            'nofilter' => true,
            'columns' => [
                'name' => __('Name'),
                'begin' => __('Start'),
                'end' => __('End'),
                'is_perpetual' => __('Recurrent'),
            ],
            'formatters' => [
                'name' => 'raw_html',
                'begin' => 'date',
                'end' => 'date',
            ],
            'entries' => $entries,
            'total_number' => count($entries),
            'showmassiveactions' => $canedit,
            'massiveactionparams' => [
                'num_displayed' => min($_SESSION['glpilist_limit'], count($entries)),
                'container'     => 'mass' . self::class . $rand,
            ],
        ]);
    }

    /**
     * Get the close times that can be linked to the given calendar:
     * close times visible from the calendar entity that are not already linked to it.
     *
     * @param Calendar $calendar
     *
     * @return array<string, array<int, string>> Close times names, indexed by entity complete name and close time ID
     */
    public static function getAvailableHolidaysForCalendar(Calendar $calendar): array
    {
        global $DB;

        $holidays_table = Holiday::getTable();
        $entities_table = Entity::getTable();

        $where = getEntitiesRestrictCriteria($holidays_table, '', $calendar->getEntityID(), true);
        $where[] = [
            'NOT' => [
                "$holidays_table.id" => new QuerySubQuery([
                    'SELECT' => Holiday::getForeignKeyField(),
                    'FROM'   => self::getTable(),
                    'WHERE'  => [Calendar::getForeignKeyField() => $calendar->getID()],
                ]),
            ],
        ];

        $iterator = $DB->request([
            'SELECT'    => [
                "$holidays_table.id",
                "$holidays_table.name",
                "$entities_table.completename AS entity_name",
            ],
            'FROM'      => $holidays_table,
            'LEFT JOIN' => [
                $entities_table => [
                    'ON' => [
                        $entities_table => 'id',
                        $holidays_table => Entity::getForeignKeyField(),
                    ],
                ],
            ],
            'WHERE'     => $where,
            'ORDER'     => ["$entities_table.completename", "$holidays_table.name"],
        ]);

        $available = [];
        foreach ($iterator as $data) {
            $available[(string) $data['entity_name']][(int) $data['id']] = (string) $data['name'];
        }

        return $available;
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$withtemplate) {
            $nb = 0;
            if ($item instanceof Calendar) {
                if ($_SESSION['glpishow_count_on_tabs']) {
                    $nb = countElementsInTable(self::getTable(), ['calendars_id' => $item->getID()]);
                }
                return self::createTabEntry(
                    _n('Close time', 'Close times', Session::getPluralNumber()),
                    $nb,
                    $item::class
                );
            }
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof Calendar) {
            self::showForCalendar($item);
        }
        return true;
    }

    public function post_addItem()
    {
        $this->invalidateCalendarCache($this->fields['calendars_id']);

        parent::post_addItem();
    }

    public function post_updateItem($history = true)
    {
        if (in_array('calendars_id', $this->updates)) {
            $this->invalidateCalendarCache($this->oldvalues['calendars_id']);
        }

        $this->invalidateCalendarCache($this->fields['calendars_id']);

        parent::post_updateItem($history);
    }

    public function post_deleteFromDB()
    {
        $this->invalidateCalendarCache($this->fields['calendars_id']);

        parent::post_deleteFromDB();
    }

    /**
     * Return holidays related to given calendar.
     *
     * @param int $calendars_id
     *
     * @return array
     */
    public function getHolidaysForCalendar(int $calendars_id): array
    {
        global $DB, $GLPI_CACHE;

        $cache_key = $this->getCalendarHolidaysCacheKey($calendars_id);
        if (($holidays = $GLPI_CACHE->get($cache_key)) === null) {
            $table = self::getTable();
            $holidays_iterator = $DB->request(
                [
                    'SELECT'     => ['begin_date', 'end_date', 'is_perpetual'],
                    'FROM'       => Holiday::getTable(),
                    'INNER JOIN' => [
                        $table => [
                            'FKEY'   => [
                                $table => Holiday::getForeignKeyField(),
                                Holiday::getTable()          => 'id',
                            ],
                        ],
                    ],
                    'WHERE'      => [
                        self::getTableField(Calendar::getForeignKeyField()) => $calendars_id,
                    ],
                ]
            );
            $holidays = iterator_to_array($holidays_iterator);
            $GLPI_CACHE->set($cache_key, $holidays);
        }

        return $holidays;
    }

    /**
     * Invalidate cache for given holiday.
     *
     * @param int $holidays_id
     *
     * @return bool
     */
    public function invalidateHolidayCache(int $holidays_id): bool
    {
        global $DB;

        $success = true;

        $iterator = $DB->request(
            [
                'SELECT'     => [Calendar::getForeignKeyField()],
                'FROM'       => self::getTable(),
                'WHERE'      => [
                    Holiday::getForeignKeyField() => $holidays_id,
                ],
            ]
        );
        foreach ($iterator as $link) {
            $success = $success && $this->invalidateCalendarCache($link[Calendar::getForeignKeyField()]);
        }

        return $success;
    }

    /**
     * Get cache key of cache entry containing holidays of given calendar.
     *
     * @param int $calendars_id
     *
     * @return string
     */
    private function getCalendarHolidaysCacheKey(int $calendars_id): string
    {
        return sprintf('calendar-%s-holidays', $calendars_id);
    }

    /**
     * Invalidate holidays cache of given calendar.
     *
     * @param int $calendars_id
     *
     * @return bool
     */
    private function invalidateCalendarCache(int $calendars_id): bool
    {
        global $GLPI_CACHE;
        return $GLPI_CACHE->delete($this->getCalendarHolidaysCacheKey($calendars_id));
    }
}
