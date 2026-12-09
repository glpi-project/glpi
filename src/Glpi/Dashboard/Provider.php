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

namespace Glpi\Dashboard;

use Agent;
use CommonDBTM;
use CommonDevice;
use CommonITILActor;
use CommonITILObject;
use CommonITILValidation;
use CommonTreeDropdown;
use Computer;
use Config;
use DBConnection;
use ExtraVisibilityCriteria;
use Glpi\Asset\Asset_PeripheralAsset;
use Glpi\Dashboard\Filters\{
    AbstractGroupFilter,
    DatesFilter,
    GroupRequesterFilter,
    GroupTechFilter,
    TicketStatusFilter,
    UserTechFilter,
};
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryFunction;
use Glpi\DBAL\QueryIdentifier;
use Glpi\DBAL\QuerySubQuery;
use Glpi\Debug\Profiler;
use Glpi\Search\Input\QueryBuilder;
use Group;
use Group_Ticket;
use InvalidArgumentException;
use Item_OperatingSystem;
use Location;
use Log;
use Monitor;
use OperatingSystem;
use OperatingSystemVersion;
use Profile_User;
use Safe\DateTimeImmutable;
use Safe\Exceptions\DatetimeException;
use Session;
use SLA;
use Stat;
use Ticket;
use Ticket_User;
use TicketTask;
use TicketValidation;
use Toolbox;
use User;

use function Safe\mktime;
use function Safe\preg_match;
use function Safe\strtotime;

/**
 * @phpstan-type ProviderParams array{label?: string, icon?: string, apply_filters?: array<string, mixed>}
 * @phpstan-type ProviderEntry array{number: int|string, label: int|string, url: string}
 * @phpstan-type ProviderNoData array{nodata: true}
 * @phpstan-type ProviderSeriesData array{labels: array<int|string>, series: list<array{name: string, data: list<int|float>}>, nodata?: bool}
 *
 * Provider class
 **/
class Provider
{
    /**
     * Retrieve the number of element for a given item
     *
     * @param CommonDBTM|null $item object to count
     *
     * @param array{apply_filters?: array<string, mixed>} $params default values for
     * - 'apply_filters' The IDs of filters to apply
     *
     * @return array{number: int, url: string, label: string, icon: string}
     * @todo $item should never be null
     */
    public static function bigNumberItem(?CommonDBTM $item = null, array $params = []): array
    {
        $DB = DBConnection::getReadConnection();

        if ($item === null) {
            throw new InvalidArgumentException("Item must be provided");
        }

        $default_params = [
            'apply_filters'  => [],
        ];
        $params = array_merge($default_params, $params);

        $i_table = $item::getTable();

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $where = $item::getSystemSQLCriteria();

        if (isset($item->fields['is_deleted'])) {
            $where['is_deleted'] = 0;
        }

        if (isset($item->fields['is_template'])) {
            $where['is_template'] = 0;
        }

        if ($item instanceof User) {
            $where += getEntitiesRestrictCriteria(Profile_User::getTable(), '', '', true);
            $request = [
                'SELECT' => ['COUNT DISTINCT' => $item::getTableField($item::getIndexName()) . ' as cpt'],
                'FROM'   => $i_table,
                'INNER JOIN' => [
                    Profile_User::getTable() => [
                        'FKEY' => [
                            Profile_User::getTable() => 'users_id',
                            User::getTable() => 'id',
                        ],
                    ],
                ],
                'WHERE'  => $where,
            ];
        } else {
            if ($item->isEntityAssign()) {
                $where += getEntitiesRestrictCriteria($item::getTable(), '', '', $item->maybeRecursive());
            }
            $request = [
                'SELECT'   => $item::getTableField($item::getIndexName()),
                'COUNT'    => 'cpt',
                'DISTINCT' => true,
                'FROM'     => $i_table,
                'WHERE'    => $where,
            ];
        }

        $criteria = array_merge_recursive(
            $request,
            self::getFiltersCriteria($i_table, $params['apply_filters']),
            $item instanceof Ticket ? Ticket::getCriteriaFromProfile() : []
        );

        // avoid costly DISTINCT if there isn't any JOIN (/3 perf gain)
        if (!isset($criteria['LEFT JOIN'])
            && !isset($criteria['JOIN'])
            && !isset($criteria['INNER JOIN'])
            && !isset($criteria['RIGHT JOIN'])) {
            unset($criteria['DISTINCT']);
        }

        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');
        $iterator = $DB->request($criteria);

        $result   = $iterator->current();
        $nb_items = $result['cpt'];

        $search_criteria = self::getSearchFiltersCriteria($i_table, $params['apply_filters'], true)['criteria'] ?? [];

        $search_url = $item::getSearchURL();
        $url = $search_url . (str_contains($search_url, '?') ? '&' : '?') . Toolbox::append_params([
            'criteria' => $search_criteria,
            'reset'    => 'reset',
        ]);

        return [
            'number' => $nb_items,
            'url'    => $url,
            'label'  => $item::getTypeName($nb_items),
            'icon'   => $item::getIcon(),
        ];
    }


    /**
     * @param array<int, mixed> $arguments
     * @return array<string, mixed>|void
     */
    public static function __callStatic(string $name = "", array $arguments = [])
    {
        if (str_contains($name, 'bigNumber')) {
            $itemtype = str_replace('bigNumber', '', $name);
            if (is_subclass_of($itemtype, 'CommonDBTM')) {
                $item = new $itemtype();
                $item->getEmpty();
                return static::bigNumberItem($item, $arguments[0] ?? []);
            }
        }

        if (
            str_contains($name, 'multipleNumber')
            && str_contains($name, 'By')
        ) {
            $tmp = str_replace('multipleNumber', '', $name);
            $tmp = explode('By', $tmp);

            if (count($tmp) === 2) {
                $itemtype    = $tmp[0];
                $fk_itemtype = $tmp[1];
                $item = getItemForItemtype($itemtype);
                $item_fk = getItemForItemtype($fk_itemtype);

                if ($item === false || $item_fk === false) {
                    throw new InvalidArgumentException("Invalid itemtype or fk_itemtype");
                }

                return static::nbItemByFk(
                    $item,
                    $item_fk,
                    $arguments[0] ?? []
                );
            }
        }

        if (str_contains($name, 'getArticleList')) {
            $itemtype = str_replace('getArticleList', '', $name);
            if (is_subclass_of($itemtype, 'CommonDBTM')) {
                $item = new $itemtype();
                $item->getEmpty();
                return static::articleListItem($item, $arguments[0] ?? []);
            }
        }
    }


    /**
     * Count number of tickets for a given case
     *
     * @param string $case:
     * - 'notold': not closed or solved tickets
     * - 'late': late tickets
     * - 'waiting_validation': tickets waiting validation for connected user
     * - 'incoming': ticket with incoming status
     * - 'waiting': ticket with waiting status
     * - 'assigned': ticket with assigned status
     * - 'planned': ticket with planned status
     * - 'solved': ticket with solved status
     * - 'closed': ticket with closed status
     * @param array{title?: string, icon?: string, apply_filters?: array<string, mixed>} $params default values for
     * - 'title' of the card
     * - 'icon' of the card
     * - 'apply_filters' values from dashboard filters
     *
     * @return array{number: int, url: string, label: string, icon: string}
     */
    public static function nbTicketsGeneric(
        string $case = "",
        array $params = []
    ): array {
        $DBread = DBConnection::getReadConnection();

        $default_params = [
            'label'                 => "",
            'icon'                  => Ticket::getIcon(),
            'apply_filters'         => [],
            'validation_check_user' => false,
        ];
        $params = array_merge($default_params, $params);

        $nb_tickets      = 0;
        $query_criteria  = [];
        $search_criteria = [];
        $skip = false;

        $notold = [
            'field'      => 12,
            'searchtype' => 'equals',
            'value'      => 'notold',
        ];

        $table = Ticket::getTable();
        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $query_criteria = [
            'SELECT'    => [
                'COUNT DISTINCT' => "$table.id AS cpt",
            ],
            'FROM'   => $table,
            'WHERE'  => [
                "$table.is_deleted" => 0,
            ] + getEntitiesRestrictCriteria($table),
        ];

        $query_criteria = array_merge_recursive(
            $query_criteria,
            Ticket::getCriteriaFromProfile(),
            self::getFiltersCriteria($table, $params['apply_filters'])
        );

        switch ($case) {
            case 'notold':
                $search_criteria = [$notold];
                $params['label']  = _x('status', 'Not solved');
                $query_criteria['WHERE'] += [
                    "$table.status" => Ticket::getNotSolvedStatusArray(),
                ];
                break;

            case 'late':
                $params['icon']  = "ti ti-clock";
                $params['label']  = __("Late tickets");
                $search_criteria = [
                    $notold,
                    [
                        'link'       => 'AND',
                        'criteria'   => [
                            [
                                'field'      => 82,
                                'searchtype' => 'equals',
                                'value'      => 1,
                            ], [
                                'link'       => 'OR',
                                'field'      => 182,
                                'searchtype' => 'equals',
                                'value'      => 1,
                            ], [
                                'link'       => 'OR',
                                'field'      => 159,
                                'searchtype' => 'equals',
                                'value'      => 1,
                            ], [
                                'link'       => 'OR',
                                'field'      => 187,
                                'searchtype' => 'equals',
                                'value'      => 1,
                            ],
                        ],
                    ],
                ];
                $query_criteria['WHERE']["$table.status"] = Ticket::getNotSolvedStatusArray();

                $ola_ttr_late_criteria = new QuerySubQuery(
                    [
                        'SELECT' => [Ticket::generateSLAOLAComputation('internal_time_to_resolve', 'glpi_items_olas')],
                        'FROM' => new QueryExpression('glpi_tickets', 'glpi_tickets_subquery'),
                        'LEFT JOIN' => [
                            'glpi_items_olas' => [
                                'ON' => [
                                    'glpi_tickets_subquery' => 'id',
                                    'glpi_items_olas' => 'items_id',
                                    [
                                        'AND' => [ 'glpi_items_olas.itemtype' => Ticket::class],
                                    ],
                                ],
                            ],
                        ],
                        'WHERE' => ['glpi_tickets_subquery.id' => new QueryExpression('glpi_tickets.id') ],
                    ]
                );

                $ola_tto_late_criteria = new QuerySubQuery(
                    [
                        'SELECT' => [Ticket::generateSLAOLAComputation('internal_time_to_own', 'glpi_items_olas')],
                        'FROM' => new QueryExpression('glpi_tickets', 'glpi_tickets_subquery'),
                        'LEFT JOIN' => [
                            'glpi_items_olas' => [
                                'ON' => [
                                    'glpi_tickets' => 'id',
                                    'glpi_items_olas' => 'items_id',
                                    ['AND' => [ 'glpi_items_olas.itemtype' => [Ticket::class]]],
                                ],
                            ],
                        ],
                        'WHERE' => ['glpi_tickets_subquery.id' => new QueryExpression('glpi_tickets.id')],
                    ]
                );

                $query_criteria['WHERE'][] = [
                    'OR' => [
                        CommonITILObject::generateSLAOLAComputation('time_to_resolve', 'glpi_tickets'),
                        $ola_ttr_late_criteria,
                        CommonITILObject::generateSLAOLAComputation('time_to_own', 'glpi_tickets'),
                        $ola_tto_late_criteria,
                    ],
                ];
                break;

            case 'waiting_validation':
                $params['icon']  = "ti ti-eye";
                $params['label'] = __("Tickets waiting for approval");
                $search_criteria = [
                    [
                        'field'      => 55,
                        'searchtype' => 'equals',
                        'value'      => CommonITILValidation::WAITING,
                    ],
                    $notold,
                ];

                if ($params['validation_check_user']) {
                    $search_criteria[] = [
                        'link'       => 'AND',
                        'criteria'   => [
                            [
                                'link'       => 'OR',
                                'field'      => 59,
                                'searchtype' => 'equals',
                                'value'      => 'myself',
                            ],
                            [
                                'link'       => 'OR',
                                'field'      => 196,
                                'searchtype' => 'equals',
                                'value'      => 'mygroups',
                            ],
                        ],
                    ];
                }

                $where = [
                    'NOT' => ['glpi_tickets.status' => [...Ticket::getSolvedStatusArray(), ...Ticket::getClosedStatusArray()]],
                    'glpi_ticketvalidations.status' => CommonITILValidation::WAITING,
                ];

                if ($params['validation_check_user']) {
                    $where[] = TicketValidation::getTargetCriteriaForUser((int) Session::getLoginUserID());
                }

                // Join glpi_ticketvalidations table if not already done
                if (!isset($query_criteria['LEFT JOIN']['glpi_ticketvalidations'])) {
                    $query_criteria['LEFT JOIN']['glpi_ticketvalidations'] = [
                        'ON' => [
                            'glpi_ticketvalidations' => 'tickets_id',
                            $table                   => 'id',
                        ],
                    ];
                }

                $query_criteria = array_merge_recursive($query_criteria, [
                    'WHERE' => $where,
                ]);
                break;

                // Statuses speciale cases (no break)
            case 'incoming':
                $status = Ticket::INCOMING;
                $params['icon']  = Ticket::getIcon();
                $params['label'] = __("Incoming tickets");
                $skip = true;
                //no break
            case 'waiting':
                if (!$skip) {
                    $status = Ticket::WAITING;
                    $params['icon']  = "ti ti-player-pause-filled";
                    $params['label'] = __("Pending tickets");
                    $skip = true;
                }
                //no break
            case 'assigned':
                if (!$skip) {
                    $status = Ticket::ASSIGNED;
                    $params['icon']  = "ti ti-users";
                    $params['label'] = __("Assigned tickets");
                    $skip = true;
                }
                //no break
            case 'planned':
                if (!$skip) {
                    $status = Ticket::PLANNED;
                    $params['icon']  = "ti ti-calendar";
                    $params['label'] = __("Planned tickets");
                    $skip = true;
                }
                //no break
            case 'solved':
                if (!$skip) {
                    $status = Ticket::SOLVED;
                    $params['icon']  = "ti ti-checkbox";
                    $params['label'] = __("Solved tickets");
                    $skip = true;
                }
                //no break
            case 'closed':
                if (!$skip) {
                    $status = Ticket::CLOSED;
                    $params['icon']  = "ti ti-archive";
                    $params['label'] = __("Closed tickets");
                    $skip = true;
                }
                //no break
            case 'status':
                if (!$skip) {
                    $status = Ticket::INCOMING;
                }
                $search_criteria = [
                    [
                        'field'      => 12,
                        'searchtype' => 'equals',
                        'value'      => $status,
                    ],
                ];
                $query_criteria = array_merge_recursive($query_criteria, [
                    'WHERE' => [
                        "$table.status" => $status,
                    ],
                ]);
                break;
        }

        $filter_criteria = self::getSearchFiltersCriteria($table, $params['apply_filters'], count($search_criteria) === 0);

        $search_criteria = array_merge(
            $search_criteria,
            $filter_criteria['criteria'] ?? [],
        );

        $url = Ticket::getSearchURL() . "?" . Toolbox::append_params([
            'criteria' => $search_criteria,
            'reset'    => 'reset',
        ]);

        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');
        $iterator   = $DBread->request($query_criteria);
        $result     = $iterator->current();
        $nb_tickets = $result['cpt'];

        return [
            'number'     => $nb_tickets,
            'url'        => $url,
            'label'      => $params['label'],
            'icon'       => $params['icon'],
            's_criteria' => $search_criteria,
            'itemtype'   => Ticket::class,
        ];
    }


    /**
     * Get the number of late tickets by SLA status and technician
     *
     * @param array{label?: string, icon?: string, apply_filters?: array<string, mixed>} $params
     * @return array{label: string, icon: string, data: array{nodata?: bool, labels: string[], series: list<array{name: string, data: list<int>}>}}
     */
    public static function nbTicketsByAgreementStatusAndTechnician(array $params = []): array
    {
        global $DB;

        $DBread = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => 'ti ti-stopwatch',
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $query_criteria  = [];

        $table = Ticket::getTable();
        $ticketUserTable = Ticket_User::getTable();
        $userTable = User::getTable();

        /** @var QueryExpression $ownExceeded */
        $ownExceeded = Ticket::generateSLAOLAComputation('time_to_own', $table);
        /** @var QueryExpression $resolveExceeded */
        $resolveExceeded = Ticket::generateSLAOLAComputation('time_to_resolve', $table);
        $slaState = QueryFunction::if(
            condition: [$ownExceeded, $resolveExceeded],
            true_expression: new QueryExpression('3'),
            false_expression: QueryFunction::if(
                condition: $resolveExceeded,
                true_expression: new QueryExpression('2'),
                false_expression: QueryFunction::if(
                    condition: $ownExceeded,
                    true_expression: new QueryExpression('1'),
                    false_expression: new QueryExpression('0')
                )
            ),
            alias: 'sla_state'
        );
        $config = Config::getConfigurationValues('core');
        if ($config['names_format'] == User::FIRSTNAME_BEFORE) {
            $first = "firstname";
            $second = "realname";
        } else {
            $first = "realname";
            $second = "firstname";
        }

        $query_criteria = [
            'COUNT' => 'cpt',
            'SELECT'    => [
                QueryFunction::concat([new QueryIdentifier("{$userTable}.{$first}"), new QueryExpression($DB::quoteValue(' ')), new QueryIdentifier("{$userTable}.{$second}")], 'username'),
                "$userTable.name",
                $slaState,
            ],
            'FROM'   => $table,
            'INNER JOIN' => [
                "$ticketUserTable as ul" => [
                    'FKEY' => [
                        'ul' => 'tickets_id',
                        $table => 'id',
                        [
                            'AND' => [
                                "ul.type" => Ticket_User::ASSIGN,
                            ],
                        ],
                    ],
                ],
                $userTable => [
                    'FKEY' => [
                        $userTable => 'id',
                        'ul' => 'users_id',
                    ],
                ],
            ],
            'WHERE'  => [
                "$table.is_deleted" => 0,
            ] + getEntitiesRestrictCriteria($table),
            'GROUPBY' => [
                'sla_state',
                "$userTable.id",
            ],
            'ORDER' => [
                'sla_state DESC',
                'cpt DESC',
                "$userTable.id",
            ],
        ];

        unset($params['apply_filters'][GroupTechFilter::getId()]);
        $query_filter = self::getFiltersCriteria($table, $params['apply_filters']);
        unset($query_filter['LEFT JOIN']["$ticketUserTable as ul"]);

        $query_criteria = array_merge_recursive(
            $query_criteria,
            Ticket::getCriteriaFromProfile(),
            $query_filter
        );

        $allLate = [];
        $resolveLate = [];
        $ownLate = [];
        $onTime = [];
        $names = [];
        $data = [];

        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');
        // Get data and sort by is_late status
        $iterator   = $DBread->request($query_criteria);
        foreach ($iterator as $row) {
            switch ($row['sla_state']) {
                case 3: // Own and resolve are both late
                    $allLate[$row['name']] = $row['cpt'];
                    break;
                case 2: // Resolve is late
                    $resolveLate[$row['name']] = $row['cpt'];
                    break;
                case 1: // own is late
                    $ownLate[$row['name']] = $row['cpt'];
                    break;
                case 0:
                    $onTime[$row['name']] = $row['cpt'];
            }
            $names[$row['name']] = $row['username'];
        }

        // set legend for each serie
        $data['series'][0]['name'] = __('Late own and resolve');
        $data['series'][1]['name'] = __('Late resolve');
        $data['series'][2]['name'] = __('Late own');
        $data['series'][3]['name'] = __('On time');
        $data['series'][0]['data'] = [];
        $data['series'][1]['data'] = [];
        $data['series'][2]['data'] = [];
        $data['series'][3]['data'] = [];
        // ensure thare are 2 values per user (late and in time)
        foreach ($names as $name => $username) {
            if (!isset($allLate[$name])) {
                $allLate[$name] = 0;
            }
            if (!isset($resolveLate[$name])) {
                $resolveLate[$name] = 0;
            }
            if (!isset($ownLate[$name])) {
                $ownLate[$name] = 0;
            }
            if (!isset($onTime[$name])) {
                $onTime[$name] = 0;
            }
            $label = $username ?? $name;
            $data['labels'][] = $label;
            $data['series'][0]['data'][] = $allLate[$name];
            $data['series'][1]['data'][] = $resolveLate[$name];
            $data['series'][2]['data'][] = $ownLate[$name];
            $data['series'][3]['data'][] = $onTime[$name];
        }

        if (count($data['series'][0]['data']) < 1) {
            $data['series'][0]['data'] = [];
            $data['series'][1]['data'] = [];
            $data['series'][2]['data'] = [];
            $data['series'][3]['data'] = [];
            $data['labels'] = [];
            $data['nodata'] = true;
        }

        return [
            'label' => __('Tickets by SLA status and by technician'),
            'data' => $data,
            'icon' => $params['icon'],
        ];
    }

    /**
     * @param ProviderParams $params
     * @return array{label: string, icon: string, data: ProviderSeriesData}
     */
    public static function nbTicketsByAgreementStatusAndTechnicianGroup(
        array $params = []
    ): array {
        $DBread = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => 'ti ti-stopwatch',
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $query_criteria  = [];

        $table = Ticket::getTable();
        $ticketGroupTable = Group_Ticket::getTable();
        $groupTable = Group::getTable();

        $ownExceeded = Ticket::generateSLAOLAComputation('time_to_own', $table);
        $ownExceeded_values = $ownExceeded ? $ownExceeded->getParams() : [];

        $resolveExceeded = Ticket::generateSLAOLAComputation('time_to_resolve', $table);
        $resolveExceeded_values = $resolveExceeded ? $resolveExceeded->getParams() : [];
        $qexpr = new QueryExpression(
            "IF ($ownExceeded AND $resolveExceeded, 3, IF ($resolveExceeded, 2, IF ($ownExceeded, 1, 0)))",
            'sla_state',
            array_merge(
                $ownExceeded_values,
                $resolveExceeded_values,
                $resolveExceeded_values,
                $ownExceeded_values,
            )
        );

        $query_criteria = [
            'COUNT' => 'cpt',
            'SELECT'    => [
                "$groupTable.name",
                $qexpr,
            ],
            'FROM'   => $table,
            'INNER JOIN' => [
                "$ticketGroupTable as gl" => [
                    'FKEY' => [
                        'gl' => 'tickets_id',
                        $table => 'id',
                        [
                            'AND' => [
                                "gl.type" => Ticket_User::ASSIGN,
                            ],
                        ],
                    ],
                ],
                $groupTable => [
                    'FKEY' => [
                        $groupTable => 'id',
                        'gl' => 'groups_id',
                    ],
                ],
            ],
            'WHERE'  => [
                "$table.is_deleted" => 0,
            ] + getEntitiesRestrictCriteria($table),
            'GROUPBY' => [
                'sla_state',
                "$groupTable.id",
            ],
            'ORDER' => [
                'sla_state DESC',
                'cpt DESC',
                "$groupTable.id",
            ],
        ];

        unset($params['apply_filters'][UserTechFilter::getId()]);
        $query_filter = self::getFiltersCriteria($table, $params['apply_filters']);
        unset($query_filter['LEFT JOIN']["$ticketGroupTable as gl"]);

        $query_criteria = array_merge_recursive(
            $query_criteria,
            Ticket::getCriteriaFromProfile(),
            $query_filter
        );

        $allLate = [];
        $resolveLate = [];
        $ownLate = [];
        $onTime = [];
        $names = [];
        $data = [];

        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');
        // Get data and sort by is_late status
        $iterator   = $DBread->request($query_criteria);
        foreach ($iterator as $row) {
            switch ($row['sla_state']) {
                case 3: // Own and resolve are both late
                    $allLate[$row['name']] = $row['cpt'];
                    break;
                case 2: // Resolve is late
                    $resolveLate[$row['name']] = $row['cpt'];
                    break;
                case 1: // own is late
                    $ownLate[$row['name']] = $row['cpt'];
                    break;
                case 0:
                    $onTime[$row['name']] = $row['cpt'];
            }
            $names[$row['name']] = $row['name'];
        }

        // set legend for each serie
        $data['series'][0]['name'] = __('Late own and resolve');
        $data['series'][1]['name'] = __('Late resolve');
        $data['series'][2]['name'] = __('Late own');
        $data['series'][3]['name'] = __('On time');
        $data['series'][0]['data'] = [];
        $data['series'][1]['data'] = [];
        $data['series'][2]['data'] = [];
        $data['series'][3]['data'] = [];
        // ensure thare are 2 values per user (late and in time)
        foreach ($names as $name => $username) {
            if (!isset($allLate[$name])) {
                $allLate[$name] = 0;
            }
            if (!isset($resolveLate[$name])) {
                $resolveLate[$name] = 0;
            }
            if (!isset($ownLate[$name])) {
                $ownLate[$name] = 0;
            }
            if (!isset($onTime[$name])) {
                $onTime[$name] = 0;
            }
            $label = $username ?? $name;
            $data['labels'][] = $label;
            $data['series'][0]['data'][] = $allLate[$name];
            $data['series'][1]['data'][] = $resolveLate[$name];
            $data['series'][2]['data'][] = $ownLate[$name];
            $data['series'][3]['data'][] = $onTime[$name];
        }

        if (count($data['series'][0]['data']) < 1) {
            $data['series'][0]['data'] = [];
            $data['series'][1]['data'] = [];
            $data['series'][2]['data'] = [];
            $data['series'][3]['data'] = [];
            $data['labels'] = [];
            $data['nodata'] = true;
        }

        return [
            'label' => __('Tickets by SLA status and by technician group'),
            'data' => $data,
            'icon' => $params['icon'],
        ];
    }

    /**
     * Count solved and closed tickets grouped by their SLA (time to resolve),
     * split between the tickets solved on time and the ones solved late.
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function ticketsBySla(array $params = []): array
    {
        $db = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => "ti ti-stopwatch",
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $no_data = [
            'data'  => [
                'labels' => [],
                'series' => [],
                'nodata' => true,
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];

        $visibility_criteria = self::getTicketVisibilityCriteria();
        if ($visibility_criteria === null) {
            return $no_data;
        }

        // A dashboard status filter would be merged into the IN() list, intersect it with solved statuses instead
        $solved_statuses  = array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray());
        $queried_statuses = $solved_statuses;
        $filtered_status  = (int) ($params['apply_filters'][TicketStatusFilter::getId()] ?? 0);
        unset($params['apply_filters'][TicketStatusFilter::getId()]);
        if ($filtered_status > 0) {
            $queried_statuses = array_values(array_intersect($solved_statuses, [$filtered_status]));
        }
        if (count($queried_statuses) === 0) {
            return $no_data;
        }

        $ticket_table = Ticket::getTable();
        $sla_table    = SLA::getTable();
        // Same computation as the "Time to resolve exceeded" search option
        $late_expression = Ticket::generateSLAOLAComputation('time_to_resolve', $ticket_table);
        if (!$late_expression instanceof QueryExpression) {
            return $no_data;
        }
        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $criteria = array_merge_recursive(
            [
                'SELECT'     => [
                    "$sla_table.id",
                    "$sla_table.name",
                    QueryFunction::if(
                        condition: $late_expression,
                        true_expression: new QueryExpression('1'),
                        false_expression: new QueryExpression('0'),
                        alias: 'is_late'
                    ),
                    'COUNT DISTINCT' => "$ticket_table.id AS cpt",
                ],
                'FROM'       => $ticket_table,
                'INNER JOIN' => [
                    $sla_table => [
                        'ON' => [
                            $sla_table    => 'id',
                            $ticket_table => 'slas_id_ttr',
                        ],
                    ],
                ],
                'WHERE'      => [
                    "$ticket_table.is_deleted" => 0,
                    "$ticket_table.status"     => $queried_statuses,
                ] + getEntitiesRestrictCriteria($ticket_table),
                'GROUPBY'    => ["$sla_table.id", "$sla_table.name", 'is_late'],
                'ORDER'      => ["$sla_table.name", "$sla_table.id"],
            ],
            $visibility_criteria,
            self::getFiltersCriteria($ticket_table, $params['apply_filters'])
        );

        $slas   = [];
        $counts = [];
        foreach ($db->request($criteria) as $result) {
            $sla_id                                   = (int) $result['id'];
            $slas[$sla_id]                            = $result['name'];
            $counts[$sla_id][(int) $result['is_late']] = (int) $result['cpt'];
        }
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

        if (count($slas) === 0) {
            return $no_data;
        }

        // The dates filter search is strict on its first day, while the count includes its first second:
        // the dates are searched below with the same bounds as the count
        $search_filters = $params['apply_filters'];
        $dates_value    = $search_filters[DatesFilter::getId()] ?? null;
        unset($search_filters[DatesFilter::getId()]);
        $search_criteria = self::getSearchFiltersCriteria($ticket_table, $search_filters)['criteria'] ?? [];
        // Some filters are searched with OR criteria (e.g. SLA time to own OR time to resolve),
        // they are grouped so they can't bypass the other criteria of the search
        if (count($search_criteria) > 0) {
            $search_criteria = [['link' => 'AND', 'criteria' => $search_criteria]];
        }
        if (is_array($dates_value) && count($dates_value) === 2) {
            try {
                $search_criteria[] = [
                    'link'       => 'AND',
                    'field'      => 15, // creation date
                    'searchtype' => 'morethan',
                    'value'      => (new DateTimeImmutable((string) $dates_value[0]))->setTime(0, 0)->modify('-1 second')->format('Y-m-d H:i:s'),
                ];
                $search_criteria[] = [
                    'link'       => 'AND',
                    'field'      => 15, // creation date
                    'searchtype' => 'lessthan',
                    'value'      => (new DateTimeImmutable((string) $dates_value[1]))->setTime(0, 0)->modify('+1 day')->format('Y-m-d H:i:s'),
                ];
            } catch (\Exception) {
                // keep the search without dates bounds if the filter values are not parsable dates
            }
        }
        $url       = Ticket::getSearchURL();
        $build_url = (static fn(int $sla_id, int $is_late): string => $url . (str_contains($url, '?') ? '&' : '?') . Toolbox::append_params([
            'criteria' => array_merge([
                [
                    'link'       => 'AND',
                    'field'      => 30, // SLA time to resolve
                    'searchtype' => 'equals',
                    'value'      => $sla_id,
                ], [
                    'link'       => 'AND',
                    'field'      => 82, // time to resolve exceeded
                    'searchtype' => 'equals',
                    'value'      => $is_late,
                ], [
                    'link'       => 'AND',
                    'field'      => 12, // status
                    'searchtype' => 'equals',
                    'value'      => $filtered_status > 0 ? $filtered_status : 'old',
                ],
            ], $search_criteria),
            'reset'    => 'reset',
        ]));

        // Both series are always returned, in a fixed order, so colors stay consistent
        $series = [];
        foreach ([0 => __('On time'), 1 => __('Late')] as $is_late => $serie_name) {
            $serie = ['name' => $serie_name, 'data' => []];
            foreach (array_keys($slas) as $sla_id) {
                $serie['data'][] = [
                    'value' => $counts[$sla_id][$is_late] ?? 0,
                    'url'   => $build_url($sla_id, $is_late),
                ];
            }
            $series[] = $serie;
        }

        return [
            'data'  => [
                'labels' => array_values($slas),
                'series' => $series,
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Count solved and closed tickets with a SLA (time to resolve) grouped by their category,
     * split between the tickets solved on time and the ones solved late.
     * Categories are sorted by ascending number of tickets: the widget limit keeps the last ones,
     * so the top categories are displayed.
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function ticketsBySlaAndCategory(array $params = []): array
    {
        $db = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => "ti ti-stopwatch",
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $no_data = [
            'data'  => [
                'labels' => [],
                'series' => [],
                'nodata' => true,
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];

        $visibility_criteria = self::getTicketVisibilityCriteria();
        if ($visibility_criteria === null) {
            return $no_data;
        }

        // A dashboard status filter would be merged into the IN() list, intersect it with solved statuses instead
        $solved_statuses  = array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray());
        $queried_statuses = $solved_statuses;
        $filtered_status  = (int) ($params['apply_filters'][TicketStatusFilter::getId()] ?? 0);
        unset($params['apply_filters'][TicketStatusFilter::getId()]);
        if ($filtered_status > 0) {
            $queried_statuses = array_values(array_intersect($solved_statuses, [$filtered_status]));
        }
        if (count($queried_statuses) === 0) {
            return $no_data;
        }

        $ticket_table   = Ticket::getTable();
        $category_table = \ITILCategory::getTable();
        // Same computation as the "Time to resolve exceeded" search option
        $late_expression = Ticket::generateSLAOLAComputation('time_to_resolve', $ticket_table);
        if (!$late_expression instanceof QueryExpression) {
            return $no_data;
        }
        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $criteria = array_merge_recursive(
            [
                'SELECT'    => [
                    "$category_table.id AS category_id",
                    "$category_table.completename AS category_name",
                    QueryFunction::if(
                        condition: $late_expression,
                        true_expression: new QueryExpression('1'),
                        false_expression: new QueryExpression('0'),
                        alias: 'is_late'
                    ),
                    'COUNT DISTINCT' => "$ticket_table.id AS cpt",
                ],
                'FROM'      => $ticket_table,
                'LEFT JOIN' => [
                    $category_table => [
                        'ON' => [
                            $category_table => 'id',
                            $ticket_table   => 'itilcategories_id',
                        ],
                    ],
                ],
                'WHERE'     => [
                    "$ticket_table.is_deleted"  => 0,
                    "$ticket_table.status"      => $queried_statuses,
                    "$ticket_table.slas_id_ttr" => ['>', 0],
                ] + getEntitiesRestrictCriteria($ticket_table),
                'GROUPBY'   => ["$category_table.id", "$category_table.completename", 'is_late'],
            ],
            $visibility_criteria,
            self::getFiltersCriteria($ticket_table, $params['apply_filters'])
        );

        $categories = [];
        $counts     = [];
        foreach ($db->request($criteria) as $result) {
            $category_id                                   = (int) ($result['category_id'] ?? 0);
            $categories[$category_id]                      = $result['category_name'] ?? __('None');
            $counts[$category_id][(int) $result['is_late']] = (int) $result['cpt'];
        }
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

        if (count($categories) === 0) {
            return $no_data;
        }

        // Ascending number of tickets, then descending name so the names are alphabetical from the top of a horizontal chart
        $category_ids = array_keys($categories);
        usort(
            $category_ids,
            static fn(int $a, int $b): int => (array_sum($counts[$a]) <=> array_sum($counts[$b]))
                ?: strcmp($categories[$b], $categories[$a])
        );

        // The dates filter search is strict on its first day, while the count includes its first second:
        // the dates are searched below with the same bounds as the count
        $search_filters = $params['apply_filters'];
        $dates_value    = $search_filters[DatesFilter::getId()] ?? null;
        unset($search_filters[DatesFilter::getId()]);
        $search_criteria = self::getSearchFiltersCriteria($ticket_table, $search_filters)['criteria'] ?? [];
        // Some filters are searched with OR criteria (e.g. SLA time to own OR time to resolve),
        // they are grouped so they can't bypass the other criteria of the search
        if (count($search_criteria) > 0) {
            $search_criteria = [['link' => 'AND', 'criteria' => $search_criteria]];
        }
        if (is_array($dates_value) && count($dates_value) === 2) {
            try {
                $search_criteria[] = [
                    'link'       => 'AND',
                    'field'      => 15, // creation date
                    'searchtype' => 'morethan',
                    'value'      => (new DateTimeImmutable((string) $dates_value[0]))->setTime(0, 0)->modify('-1 second')->format('Y-m-d H:i:s'),
                ];
                $search_criteria[] = [
                    'link'       => 'AND',
                    'field'      => 15, // creation date
                    'searchtype' => 'lessthan',
                    'value'      => (new DateTimeImmutable((string) $dates_value[1]))->setTime(0, 0)->modify('+1 day')->format('Y-m-d H:i:s'),
                ];
            } catch (\Exception) {
                // keep the search without dates bounds if the filter values are not parsable dates
            }
        }
        $url       = Ticket::getSearchURL();
        $build_url = (static fn(int $category_id, int $is_late): string => $url . (str_contains($url, '?') ? '&' : '?') . Toolbox::append_params([
            'criteria' => array_merge([
                [
                    'link'       => 'AND',
                    'field'      => 7, // category
                    'searchtype' => 'equals',
                    'value'      => $category_id,
                ], [
                    'link'       => 'AND',
                    'field'      => 30, // SLA time to resolve
                    'searchtype' => 'notequals',
                    'value'      => 0,
                ], [
                    'link'       => 'AND',
                    'field'      => 82, // time to resolve exceeded
                    'searchtype' => 'equals',
                    'value'      => $is_late,
                ], [
                    'link'       => 'AND',
                    'field'      => 12, // status
                    'searchtype' => 'equals',
                    'value'      => $filtered_status > 0 ? $filtered_status : 'old',
                ],
            ], $search_criteria),
            'reset'    => 'reset',
        ]));

        // Both series are always returned, in a fixed order, so colors stay consistent
        $series = [];
        foreach ([0 => __('On time'), 1 => __('Late')] as $is_late => $serie_name) {
            $serie = ['name' => $serie_name, 'data' => []];
            foreach ($category_ids as $category_id) {
                $serie['data'][] = [
                    'value' => $counts[$category_id][$is_late] ?? 0,
                    'url'   => $build_url($category_id, $is_late),
                ];
            }
            $series[] = $serie;
        }

        return [
            'data'  => [
                'labels' => array_map(static fn(int $category_id): string => $categories[$category_id], $category_ids),
                'series' => $series,
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }


    /**
     * Get multiple counts of computer by a specific foreign key
     *
     * @param CommonDBTM $item main item to count
     * @param CommonDBTM $fk_item groupby by this item (we will find the foreign key in the main item)
     * @param array{label?: string, icon?: string, searchoption_id?: int, limit?: int, join_key?: string, apply_filters?: array<string, mixed>} $params values for:
     * - 'title' of the card
     * - 'icon' of the card
     * - 'searchoption_id' id corresponding to FK search option
     * - 'limit' max data to return
     * - 'join_key' LEFT, INNER, etc JOIN
     * - 'apply_filters' values from dashboard filters
     *
     * @return array{label: string, icon: string, data: list<ProviderEntry>|ProviderNoData}
     *
     * @todo $item and $fk_item should never be null
     */
    public static function nbItemByFk(
        ?CommonDBTM $item = null,
        ?CommonDBTM $fk_item = null,
        array $params = []
    ): array {
        $DB = DBConnection::getReadConnection();

        if ($item === null) {
            throw new InvalidArgumentException("Item must be provided");
        }
        if ($fk_item === null) {
            throw new InvalidArgumentException("FK Item must be provided");
        }

        $c_table     = $item::getTable();
        $fk_table    = $fk_item::getTable();
        $fk_itemtype = $fk_item::class;

        // try to autodetect searchoption id
        $searchoptions = $item->rawSearchOptions();
        $found_so = array_filter($searchoptions, fn($searchoption): bool => isset($searchoption['table']) && $searchoption['table'] === $fk_table);
        $found_so = array_shift($found_so);
        $found_so_id = $found_so['id'] ?? 0;

        $default_params = [
            'label'           => "",
            'searchoption_id' => $found_so_id,
            'icon'            => $fk_item::getIcon() ?? $item::getIcon(),
            'limit'           => 50,
            'join_key'        => 'LEFT JOIN',
            'apply_filters'   => [],
        ];
        $params = array_merge($default_params, $params);

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $where = $item->getSystemSQLCriteria($c_table);

        if ($item->maybeDeleted()) {
            $where["$c_table.is_deleted"] = 0;
        }
        if ($item->maybeTemplate()) {
            $where["$c_table.is_template"] = 0;
        }

        $name = 'name';
        if ($fk_item instanceof CommonTreeDropdown) {
            $name = 'completename';
        }
        if ($fk_item instanceof CommonDevice) {
            $name = 'designation';
        }
        if ($item->isEntityAssign()) {
            $where += getEntitiesRestrictCriteria($c_table, '', '', $item->maybeRecursive());
        }

        $fk_field       = getForeignKeyFieldForItemType($fk_itemtype);
        $items_criteria = array_merge_recursive(
            count($where) ? ['WHERE' => $where] : [],
            self::getFiltersCriteria($c_table, $params['apply_filters']),
            $item instanceof Ticket ? Ticket::getCriteriaFromProfile() : []
        );
        $has_join = array_filter(array_keys($items_criteria), static fn($key): bool => str_contains((string) $key, 'JOIN')) !== [];

        if ($params['join_key'] === 'LEFT JOIN' && !$has_join) {
            // No join can repeat an item: count them per foreign key first, then join the names of the few groups left.
            $from = new QuerySubQuery(
                [
                    'SELECT'  => ["$c_table.$fk_field", 'COUNT' => "$c_table.id AS cpt"],
                    'FROM'    => $c_table,
                    'GROUPBY' => "$c_table.$fk_field",
                ] + $items_criteria,
                'counts'
            );
            $from_alias     = 'counts';
            $count          = ['SUM' => 'counts.cpt AS cpt'];
            $items_criteria = [];
        } else {
            $from = $from_alias = $c_table;
            $count = ['COUNT DISTINCT' => "$c_table.id AS cpt"];
        }

        $criteria = array_merge_recursive(
            [
                'SELECT'    => [
                    "$fk_table.$name AS fk_name",
                    "$fk_table.id AS fk_id",
                ] + $count,
                'FROM'      => $from,
                $params['join_key'] => [
                    $fk_table => [
                        'ON' => [
                            $fk_table   => 'id',
                            $from_alias => $fk_field,
                        ],
                    ],
                ],
                'GROUPBY'   => "$fk_table.id",
                'ORDERBY'   => "cpt DESC",
                'LIMIT'     => $params['limit'],
            ],
            $items_criteria
        );
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');
        $iterator = $DB->request($criteria);

        $search_criteria = self::getSearchFiltersCriteria($c_table, $params['apply_filters'])['criteria'] ?? [];

        $url = $item::getSearchURL();

        $data = [];
        foreach ($iterator as $result) {
            $result_criteria = $search_criteria;
            $result_criteria[] = [
                'field'      => $params['searchoption_id'],
                'searchtype' => 'equals',
                'value'      => $result['fk_id'] ?? 0,
            ];
            $data[] = [
                'number' => (int) $result['cpt'],
                'label'  => $result['fk_name'] ?? __("without"),
                'url'    => $url . (str_contains($url, '?') ? '&' : '?') . Toolbox::append_params([
                    'criteria' => $result_criteria,
                    'reset' => 'reset',
                ]),
            ];
        }

        if (count($data) === 0) {
            $data = [
                'nodata' => true,
            ];
        }

        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Count number of tickets grouped by their current status.
     *
     * @param ProviderParams $params
     *
     * @return array{label: string, icon: string, data: list<ProviderEntry>|ProviderNoData}
     */
    public static function ticketsByStatus(array $params = []): array
    {
        $DB = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => Ticket::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $visibility_criteria = self::getTicketVisibilityCriteria();
        if ($visibility_criteria === null) {
            return [
                'data'  => ['nodata' => true],
                'label' => $params['label'],
                'icon'  => $params['icon'],
            ];
        }

        $t_table  = Ticket::getTable();
        $statuses = Ticket::getAllStatusArray();

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $criteria = array_merge_recursive(
            [
                'SELECT'  => [
                    "$t_table.status AS status",
                    'COUNT DISTINCT' => "$t_table.id AS cpt",
                ],
                'FROM'    => $t_table,
                'WHERE'   => [
                    "$t_table.is_deleted" => 0,
                ] + getEntitiesRestrictCriteria($t_table),
                'GROUPBY' => "$t_table.status",
                'ORDERBY' => "$t_table.status ASC",
            ],
            $visibility_criteria,
            self::getFiltersCriteria($t_table, $params['apply_filters'])
        );
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');
        $iterator = $DB->request($criteria);

        $search_criteria = self::getSearchFiltersCriteria($t_table, $params['apply_filters'])['criteria'] ?? [];
        $url = Ticket::getSearchURL();

        $data = [];
        foreach ($iterator as $result) {
            $status = (int) $result['status'];

            $result_criteria = $search_criteria;
            $result_criteria[] = [
                'link'       => 'AND',
                'field'      => 12, // status
                'searchtype' => 'equals',
                'value'      => $status,
            ];

            $data[] = [
                'number' => $result['cpt'],
                'label'  => $statuses[$status] ?? $status,
                'url'    => $url . (str_contains($url, '?') ? '&' : '?') . Toolbox::append_params([
                    'criteria' => $result_criteria,
                    'reset'    => 'reset',
                ]),
            ];
        }

        if (count($data) === 0) {
            $data = [
                'nodata' => true,
            ];
        }

        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Count number of computers grouped by their operating system.
     *
     * @param ProviderParams $params
     *
     * @return array{label: string, icon: string, data: list<ProviderEntry>|ProviderNoData}
     */
    public static function computersByOperatingSystem(array $params = []): array
    {
        $DB = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => Computer::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $c_table   = Computer::getTable();
        $ios_table = Item_OperatingSystem::getTable();
        $os_table  = OperatingSystem::getTable();

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $criteria = array_merge_recursive(
            [
                'SELECT'    => [
                    "$os_table.name AS os_name",
                    "$os_table.id AS os_id",
                    'COUNT DISTINCT' => "$c_table.id AS cpt",
                ],
                'FROM'      => $c_table,
                'LEFT JOIN' => [
                    $ios_table => [
                        'ON' => [
                            $ios_table => 'items_id',
                            $c_table   => 'id',
                            [
                                'AND' => [
                                    "$ios_table.itemtype" => Computer::class,
                                ],
                            ],
                        ],
                    ],
                    $os_table => [
                        'ON' => [
                            $os_table  => 'id',
                            $ios_table => 'operatingsystems_id',
                        ],
                    ],
                ],
                'WHERE'     => [
                    "$c_table.is_deleted"  => 0,
                    "$c_table.is_template" => 0,
                ] + getEntitiesRestrictCriteria($c_table, '', '', true),
                'GROUPBY'   => "$os_table.id",
                'ORDERBY'   => "cpt DESC",
            ],
            self::getFiltersCriteria($c_table, $params['apply_filters'])
        );
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');
        $iterator = $DB->request($criteria);

        $search_criteria = self::getSearchFiltersCriteria($c_table, $params['apply_filters'])['criteria'] ?? [];
        $url = Computer::getSearchURL();

        $data = [];
        foreach ($iterator as $result) {
            $result_criteria = $search_criteria;
            $result_criteria[] = [
                'link'       => 'AND',
                'field'      => 45, // operating system name
                'searchtype' => 'equals',
                'value'      => $result['os_id'] ?? 0,
            ];

            $data[] = [
                'number' => $result['cpt'],
                'label'  => $result['os_name'] ?? __('without'),
                'url'    => $url . (str_contains($url, '?') ? '&' : '?') . Toolbox::append_params([
                    'criteria' => $result_criteria,
                    'reset'    => 'reset',
                ]),
            ];
        }

        if (count($data) === 0) {
            $data = [
                'nodata' => true,
            ];
        }

        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Count number of computers of an operating system family (Windows, Linux or macOS),
     * grouped by operating system and version, by operating system only, or by major version.
     *
     * @param string $family 'windows', 'linux' or 'macos', matched on the operating system name
     * @param string $group_by 'version', 'name' or 'major' (major version, e.g. "14" or "10.15" for macOS)
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function computersByOperatingSystemVersion(
        string $family = 'windows',
        string $group_by = 'version',
        array $params = []
    ): array {
        $db = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => Computer::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $no_data = [
            'data'  => [
                'nodata' => true,
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];

        $families_names = [
            'windows' => ['Windows'],
            'linux'   => ['Linux', 'Ubuntu', 'Debian', 'Fedora', 'openSUSE'],
            'macos'   => ['Mac OS', 'macOS'],
        ];
        if (!isset($families_names[$family]) || !in_array($group_by, ['version', 'name', 'major'], true) || !Computer::canView()) {
            return $no_data;
        }

        $c_table          = Computer::getTable();
        $ios_table        = Item_OperatingSystem::getTable();
        $os_table         = OperatingSystem::getTable();
        $os_version_table = OperatingSystemVersion::getTable();

        $family_where = [];
        foreach ($families_names[$family] as $name) {
            $family_where[] = ["$os_table.name" => ['LIKE', '%' . $name . '%']];
        }

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $criteria = array_merge_recursive(
            [
                'SELECT'     => [
                    "$os_table.id AS os_id",
                    "$os_table.name AS os_name",
                    "$os_version_table.id AS version_id",
                    "$os_version_table.name AS version_name",
                    'COUNT DISTINCT' => "$c_table.id AS cpt",
                ],
                'FROM'       => $c_table,
                'INNER JOIN' => [
                    $ios_table => [
                        'ON' => [
                            $ios_table => 'items_id',
                            $c_table   => 'id',
                            [
                                'AND' => [
                                    "$ios_table.itemtype" => Computer::class,
                                ],
                            ],
                        ],
                    ],
                    $os_table => [
                        'ON' => [
                            $os_table  => 'id',
                            $ios_table => 'operatingsystems_id',
                        ],
                    ],
                ],
                'LEFT JOIN'  => [
                    $os_version_table => [
                        'ON' => [
                            $os_version_table => 'id',
                            $ios_table        => 'operatingsystemversions_id',
                        ],
                    ],
                ],
                'WHERE'      => [
                    "$c_table.is_deleted"  => 0,
                    "$c_table.is_template" => 0,
                    ['OR' => $family_where],
                ] + getEntitiesRestrictCriteria($c_table, '', '', true),
                'GROUPBY'    => $group_by === 'name'
                    ? ["$os_table.id", "$os_table.name"]
                    : ["$os_table.id", "$os_table.name", "$os_version_table.id", "$os_version_table.name"],
            ],
            self::getFiltersCriteria($c_table, $params['apply_filters'])
        );
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

        // Each entry gets its count and the versions to search
        $entries = [];
        foreach ($db->request($criteria) as $result) {
            $os_id        = (int) $result['os_id'];
            $version_id   = (int) ($result['version_id'] ?? 0);
            $version_name = (string) ($result['version_name'] ?? '');
            switch ($group_by) {
                case 'name':
                    $key   = (string) $os_id;
                    $label = $result['os_name'];
                    break;
                case 'major':
                    // macOS 10.x major versions are "10.x", the next ones are "11", "12"...
                    $major = preg_match('/^\s*(10\.\d+|\d+)/', $version_name, $matches) ? $matches[1] : '';
                    $key   = $os_id . '-' . $major;
                    $label = $major !== '' ? sprintf('%s %s', $result['os_name'], $major) : sprintf(__('%1$s (%2$s)'), $result['os_name'], __('None'));
                    break;
                default:
                    $key   = $os_id . '-' . $version_id;
                    $label = $version_name !== '' ? sprintf('%s %s', $result['os_name'], $version_name) : sprintf(__('%1$s (%2$s)'), $result['os_name'], __('None'));
                    break;
            }
            $entries[$key] ??= [
                'label'       => $label,
                'number'      => 0,
                'os_id'       => $os_id,
                'version_ids' => [],
            ];
            $entries[$key]['number']       += (int) $result['cpt'];
            $entries[$key]['version_ids'][] = $version_id;
        }

        if (count($entries) === 0) {
            return $no_data;
        }

        usort(
            $entries,
            static fn(array $a, array $b): int => ($b['number'] <=> $a['number']) ?: strcmp($a['label'], $b['label'])
        );

        $search_criteria = self::getSearchFiltersCriteria($c_table, $params['apply_filters'])['criteria'] ?? [];
        // Some filters may be searched with OR criteria, they are grouped so they can't bypass the other criteria
        if (count($search_criteria) > 0) {
            $search_criteria = [['link' => 'AND', 'criteria' => $search_criteria]];
        }
        $url = Computer::getSearchURL();

        $data = [];
        foreach ($entries as $entry) {
            $entry_criteria = [
                [
                    'link'       => 'AND',
                    'field'      => 45, // operating system name
                    'searchtype' => 'equals',
                    'value'      => $entry['os_id'],
                ],
            ];
            if ($group_by !== 'name') {
                $versions_criteria = [];
                foreach (array_unique($entry['version_ids']) as $version_id) {
                    $versions_criteria[] = [
                        'link'       => 'OR',
                        'field'      => 46, // operating system version
                        'searchtype' => 'equals',
                        'value'      => $version_id,
                    ];
                }
                $entry_criteria[] = ['link' => 'AND', 'criteria' => $versions_criteria];
            }

            $data[] = [
                'number' => $entry['number'],
                'label'  => $entry['label'],
                'url'    => $url . (str_contains($url, '?') ? '&' : '?') . Toolbox::append_params([
                    'criteria' => array_merge($entry_criteria, $search_criteria),
                    'reset'    => 'reset',
                ]),
            ];
        }

        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Count number of tickets grouped by their category and their entity
     * @param ProviderParams $params
     * @return array{label: string, icon: string, data: ProviderSeriesData}
     */
    public static function ticketsByCategoryAndEntity(array $params = []): array
    {
        $DB = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => Ticket::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $visibility_criteria = self::getTicketVisibilityCriteria();
        if ($visibility_criteria === null) {
            return [
                'data'  => [
                    'labels' => [],
                    'series' => [],
                    'nodata' => true,
                ],
                'label' => $params['label'],
                'icon'  => $params['icon'],
            ];
        }

        $ticket_table   = Ticket::getTable();
        $entity_table   = \Entity::getTable();
        $category_table = \ITILCategory::getTable();

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $criteria = array_merge_recursive(
            [
                'SELECT'    => [
                    "$entity_table.id AS entity_id",
                    "$entity_table.completename AS entity_name",
                    "$category_table.id AS category_id",
                    "$category_table.completename AS category_name",
                    'COUNT DISTINCT' => "$ticket_table.id AS cpt",
                ],
                'FROM'      => $ticket_table,
                'LEFT JOIN' => [
                    $entity_table => [
                        'ON' => [
                            $ticket_table => 'entities_id',
                            $entity_table => 'id',
                        ],
                    ],
                    $category_table => [
                        'ON' => [
                            $ticket_table   => 'itilcategories_id',
                            $category_table => 'id',
                        ],
                    ],
                ],
                'WHERE'     => [
                    "$ticket_table.is_deleted" => 0,
                ] + getEntitiesRestrictCriteria($ticket_table),
                'GROUPBY'   => ["$entity_table.id", "$category_table.id"],
                'ORDERBY'   => ["$entity_table.completename", "$category_table.completename"],
            ],
            $visibility_criteria,
            self::getFiltersCriteria($ticket_table, $params['apply_filters'])
        );
        $iterator = $DB->request($criteria);
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

        $matrix         = [];
        $entity_names   = [];
        $category_names = [];
        foreach ($iterator as $result) {
            $entity_id   = $result['entity_id'] ?? 0;
            $category_id = $result['category_id'] ?? 0;

            $entity_names[$entity_id]         = $result['entity_name'] ?? __('Root entity');
            $category_names[$category_id]     = $result['category_name'] ?? __('None');
            $matrix[$entity_id][$category_id] = (int) $result['cpt'];
        }

        $data = [
            'labels' => array_values($entity_names),
            'series' => [],
        ];
        foreach ($category_names as $category_id => $category_name) {
            $series_data = [];
            foreach (array_keys($entity_names) as $entity_id) {
                $series_data[] = $matrix[$entity_id][$category_id] ?? 0;
            }
            $data['series'][] = [
                'name' => $category_name,
                'data' => $series_data,
            ];
        }

        if (count($data['labels']) === 0) {
            $data['nodata'] = true;
        }

        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Count number of tickets grouped by their category and their type restricted to either opened or closed tickets
     * @param string $case 'open' or 'close'
     * @param ProviderParams $params
     * @return array{label: string, icon: string, data: ProviderSeriesData}
     */
    public static function ticketsByCategoryAndType(string $case = 'open', array $params = []): array
    {
        $DB = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => Ticket::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $visibility_criteria = self::getTicketVisibilityCriteria();
        if ($visibility_criteria === null) {
            return [
                'data'  => [
                    'labels' => [],
                    'series' => [],
                    'nodata' => true,
                ],
                'label' => $params['label'],
                'icon'  => $params['icon'],
            ];
        }

        // Status is fixed by $case, a dashboard status filter would be merged into the IN() list
        unset($params['apply_filters'][TicketStatusFilter::getId()]);

        $statuses = $case === 'close'
            ? [...Ticket::getSolvedStatusArray(), ...Ticket::getClosedStatusArray()]
            : Ticket::getNotSolvedStatusArray();

        $ticket_table   = Ticket::getTable();
        $category_table = \ITILCategory::getTable();

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $criteria = array_merge_recursive(
            [
                'SELECT'    => [
                    "$category_table.id AS category_id",
                    "$category_table.completename AS category_name",
                    "$ticket_table.type AS ticket_type",
                    'COUNT DISTINCT' => "$ticket_table.id AS cpt",
                ],
                'FROM'      => $ticket_table,
                'LEFT JOIN' => [
                    $category_table => [
                        'ON' => [
                            $ticket_table   => 'itilcategories_id',
                            $category_table => 'id',
                        ],
                    ],
                ],
                'WHERE'     => [
                    "$ticket_table.is_deleted" => 0,
                    "$ticket_table.status"     => $statuses,
                ] + getEntitiesRestrictCriteria($ticket_table),
                'GROUPBY'   => ["$category_table.id", "$ticket_table.type"],
                'ORDERBY'   => "$category_table.completename",
            ],
            $visibility_criteria,
            self::getFiltersCriteria($ticket_table, $params['apply_filters'])
        );
        $iterator = $DB->request($criteria);
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

        $matrix         = [];
        $category_names = [];
        $types          = [];
        foreach ($iterator as $result) {
            $category_id = $result['category_id'] ?? 0;
            $type_id     = (int) $result['ticket_type'];

            $category_names[$category_id]   = $result['category_name'] ?? __('None');
            $matrix[$category_id][$type_id] = (int) $result['cpt'];
            $types[$type_id]                = $type_id > 0 ? Ticket::getTicketTypeName($type_id) : __('Undefined');
        }

        // Keep a stable series order (and therefore colors) across cards
        ksort($types);

        $data = [
            'labels' => array_values($category_names),
            'series' => [],
        ];
        foreach ($types as $type_id => $type_name) {
            $series_data = [];
            foreach (array_keys($category_names) as $category_id) {
                $series_data[] = $matrix[$category_id][$type_id] ?? 0;
            }
            $data['series'][] = [
                'name' => $type_name,
                'data' => $series_data,
            ];
        }

        if (count($data['labels']) === 0) {
            $data['nodata'] = true;
        }

        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Count number of tickets by category, as a tree of categories and sub-categories.
     * The number of a category includes the tickets of its sub-categories.
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function ticketsByCategoryTree(array $params = []): array
    {
        $db = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => \ITILCategory::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $no_data = [
            'data'  => ['nodata' => true],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];

        $visibility_criteria = self::getTicketVisibilityCriteria();
        if ($visibility_criteria === null) {
            return $no_data;
        }

        $ticket_table   = Ticket::getTable();
        $category_table = \ITILCategory::getTable();

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $criteria = array_merge_recursive(
            [
                'SELECT'  => [
                    "$ticket_table.itilcategories_id AS category_id",
                    'COUNT DISTINCT' => "$ticket_table.id AS cpt",
                ],
                'FROM'    => $ticket_table,
                'WHERE'   => [
                    "$ticket_table.is_deleted" => 0,
                ] + getEntitiesRestrictCriteria($ticket_table),
                'GROUPBY' => "$ticket_table.itilcategories_id",
            ],
            $visibility_criteria,
            self::getFiltersCriteria($ticket_table, $params['apply_filters'])
        );
        $iterator = $db->request($criteria);
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

        $own_counts = [];
        foreach ($iterator as $result) {
            $own_counts[(int) $result['category_id']] = (int) $result['cpt'];
        }
        if (count($own_counts) === 0) {
            return $no_data;
        }

        // Load the counted categories and all their ancestors in a single query
        $counted_ids  = array_values(array_filter(array_keys($own_counts)));
        $category_ids = $counted_ids;
        if (count($counted_ids) > 0) {
            $category_ids = array_unique(array_merge(
                $counted_ids,
                array_map('intval', array_keys(getAncestorsOf($category_table, $counted_ids)))
            ));
        }
        $categories = [];
        if (count($category_ids) > 0) {
            $category_iterator = $db->request([
                'SELECT' => ['id', 'name', 'itilcategories_id'],
                'FROM'   => $category_table,
                'WHERE'  => ['id' => array_values($category_ids)],
            ]);
            foreach ($category_iterator as $category) {
                $categories[(int) $category['id']] = $category;
            }
        }

        $search_criteria = self::getSearchFiltersCriteria($ticket_table, $params['apply_filters'])['criteria'] ?? [];
        $url             = Ticket::getSearchURL();
        $category_so     = 7; // Ticket category search option
        $build_url       = static function (string $searchtype, int $category_id) use ($search_criteria, $url, $category_so): string {
            $node_criteria   = $search_criteria;
            $node_criteria[] = [
                'link'       => 'AND',
                'field'      => $category_so,
                'searchtype' => $searchtype,
                'value'      => $category_id,
            ];

            return $url . (str_contains($url, '?') ? '&' : '?') . Toolbox::append_params([
                'criteria' => $node_criteria,
                'reset'    => 'reset',
            ]);
        };

        $children_ids = [];
        foreach ($categories as $category_id => $category) {
            $parent_id = (int) $category['itilcategories_id'];
            // A parent outside of the loaded categories (not visible or deleted) makes it a root node
            $children_ids[isset($categories[$parent_id]) ? $parent_id : 0][] = $category_id;
        }

        $build_nodes = static function (int $parent_id) use (&$build_nodes, $children_ids, $categories, $own_counts, $build_url): array {
            $nodes = [];
            foreach ($children_ids[$parent_id] ?? [] as $category_id) {
                $children = $build_nodes($category_id);
                $node     = [
                    'label'  => $categories[$category_id]['name'],
                    'number' => ($own_counts[$category_id] ?? 0) + array_sum(array_column($children, 'number')),
                    'url'    => $build_url('under', $category_id),
                ];
                if (count($children) > 0) {
                    $node['children'] = $children;
                }
                $nodes[] = $node;
            }
            usort($nodes, static fn(array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));

            return $nodes;
        };

        $data = $build_nodes(0);
        if (isset($own_counts[0])) {
            $data[] = [
                'label'  => __('None'),
                'number' => $own_counts[0],
                'url'    => $build_url('equals', 0),
            ];
        }

        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Count number of opened tickets grouped by their category and their status
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function openedTicketsByCategoryAndStatus(array $params = []): array
    {
        $db = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => Ticket::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $data = [
            'labels' => [],
            'series' => [],
        ];

        $visibility_criteria = self::getTicketVisibilityCriteria();
        if ($visibility_criteria === null) {
            return [
                'data'  => $data + ['nodata' => true],
                'label' => $params['label'],
                'icon'  => $params['icon'],
            ];
        }

        // A dashboard status filter would be merged into the IN() list, intersect it with opened statuses instead
        $opened_statuses  = Ticket::getNotSolvedStatusArray();
        $queried_statuses = $opened_statuses;
        $filtered_status  = (int) ($params['apply_filters'][TicketStatusFilter::getId()] ?? 0);
        unset($params['apply_filters'][TicketStatusFilter::getId()]);
        if ($filtered_status > 0) {
            $queried_statuses = array_values(array_intersect($opened_statuses, [$filtered_status]));
        }

        if (count($queried_statuses) > 0) {
            $ticket_table   = Ticket::getTable();
            $category_table = \ITILCategory::getTable();

            Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
            $criteria = array_merge_recursive(
                [
                    'SELECT'    => [
                        "$category_table.id AS category_id",
                        "$category_table.completename AS category_name",
                        "$ticket_table.status AS status",
                        'COUNT DISTINCT' => "$ticket_table.id AS cpt",
                    ],
                    'FROM'      => $ticket_table,
                    'LEFT JOIN' => [
                        $category_table => [
                            'ON' => [
                                $ticket_table   => 'itilcategories_id',
                                $category_table => 'id',
                            ],
                        ],
                    ],
                    'WHERE'     => [
                        "$ticket_table.is_deleted" => 0,
                        "$ticket_table.status"     => $queried_statuses,
                    ] + getEntitiesRestrictCriteria($ticket_table),
                    'GROUPBY'   => ["$category_table.id", "$ticket_table.status"],
                    'ORDERBY'   => "$category_table.completename",
                ],
                $visibility_criteria,
                self::getFiltersCriteria($ticket_table, $params['apply_filters'])
            );
            $iterator = $db->request($criteria);
            Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

            $matrix         = [];
            $category_names = [];
            foreach ($iterator as $result) {
                $category_id = $result['category_id'] ?? 0;

                $category_names[$category_id]                   = $result['category_name'] ?? __('None');
                $matrix[$category_id][(int) $result['status']] = (int) $result['cpt'];
            }

            $data['labels'] = array_values($category_names);
            // Keep one series per opened status, even filtered out, as the palette depends on the number of series
            foreach ($opened_statuses as $status) {
                $series_data = [];
                foreach (array_keys($category_names) as $category_id) {
                    $series_data[] = $matrix[$category_id][$status] ?? 0;
                }
                $data['series'][] = [
                    'name' => Ticket::getStatus($status),
                    'data' => $series_data,
                ];
            }
        }

        if (count($data['labels']) === 0) {
            $data['nodata'] = true;
        }

        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Count number of tickets grouped by the location of their requesters
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function ticketsByRequesterLocation(array $params = []): array
    {
        $db = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => Location::getIcon(),
            'limit'         => 50,
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $visibility_criteria = self::getTicketVisibilityCriteria();
        if ($visibility_criteria === null) {
            return [
                'data'  => ['nodata' => true],
                'label' => $params['label'],
                'icon'  => $params['icon'],
            ];
        }

        $ticket_table      = Ticket::getTable();
        $ticket_user_table = Ticket_User::getTable();
        $user_table        = User::getTable();
        $location_table    = Location::getTable();

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $criteria = array_merge_recursive(
            [
                'SELECT'    => [
                    "$location_table.id AS location_id",
                    "$location_table.completename AS location_name",
                    'COUNT DISTINCT' => "$ticket_table.id AS cpt",
                ],
                'FROM'      => $ticket_table,
                'LEFT JOIN' => [
                    "$ticket_user_table AS tu_requester" => [
                        'ON' => [
                            'tu_requester' => 'tickets_id',
                            $ticket_table  => 'id',
                            [
                                'AND' => [
                                    'tu_requester.type' => Ticket_User::REQUESTER,
                                ],
                            ],
                        ],
                    ],
                    "$user_table AS u_requester" => [
                        'ON' => [
                            'u_requester'  => 'id',
                            'tu_requester' => 'users_id',
                        ],
                    ],
                    $location_table => [
                        'ON' => [
                            $location_table => 'id',
                            'u_requester'   => 'locations_id',
                        ],
                    ],
                ],
                'WHERE'     => [
                    "$ticket_table.is_deleted" => 0,
                ] + getEntitiesRestrictCriteria($ticket_table),
                'GROUPBY'   => "$location_table.id",
                'ORDERBY'   => "cpt DESC",
                'LIMIT'     => $params['limit'],
            ],
            $visibility_criteria,
            self::getFiltersCriteria($ticket_table, $params['apply_filters'])
        );
        $iterator = $db->request($criteria);
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

        $data = [];
        foreach ($iterator as $result) {
            $data[] = [
                'number' => (int) $result['cpt'],
                'label'  => $result['location_name'] ?? __('None'),
                // Tickets search has no criterion on the requester's location
                'url'    => '',
            ];
        }

        if (count($data) === 0) {
            $data = [
                'nodata' => true,
            ];
        }

        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Count number of tickets grouped by their assigned technician and their status
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function ticketsByStatusAndTechnician(array $params = []): array
    {
        $db = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => User::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $data = [
            'labels' => [],
            'series' => [],
        ];

        $visibility_criteria = self::getTicketVisibilityCriteria();
        if ($visibility_criteria === null) {
            return [
                'data'  => $data + ['nodata' => true],
                'label' => $params['label'],
                'icon'  => $params['icon'],
            ];
        }

        $ticket_table      = Ticket::getTable();
        $ticket_user_table = Ticket_User::getTable();
        $user_table        = User::getTable();

        // A dashboard status filter would be merged into the IN() list, intersect it with all statuses instead
        $statuses         = array_keys(Ticket::getAllStatusArray());
        $queried_statuses = $statuses;
        $filtered_status  = (int) ($params['apply_filters'][TicketStatusFilter::getId()] ?? 0);
        unset($params['apply_filters'][TicketStatusFilter::getId()]);
        if ($filtered_status > 0) {
            $queried_statuses = array_values(array_intersect($statuses, [$filtered_status]));
        }

        // Restrict our own grouping to the technician selected by the "technician"
        // filter, not just which tickets are included (see extractActorFilterIds() doc).
        $filtered_user_ids = self::extractActorFilterIds(
            UserTechFilter::class,
            'ul_' . UserTechFilter::getId() . '.users_id',
            $ticket_table,
            $params['apply_filters']
        );

        if (count($queried_statuses) > 0) {
            Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
            $criteria = array_merge_recursive(
                [
                    'SELECT'     => [
                        "$user_table.id AS user_id",
                        "$user_table.name AS user_name",
                        "$user_table.realname AS user_realname",
                        "$user_table.firstname AS user_firstname",
                        "$ticket_table.status AS status",
                        'COUNT DISTINCT' => "$ticket_table.id AS cpt",
                    ],
                    'FROM'       => $ticket_table,
                    'INNER JOIN' => [
                        "$ticket_user_table AS tu_assign" => [
                            'ON' => [
                                'tu_assign'   => 'tickets_id',
                                $ticket_table => 'id',
                                [
                                    'AND' => [
                                        'tu_assign.type' => Ticket_User::ASSIGN,
                                    ],
                                ],
                            ],
                        ],
                        $user_table => [
                            'ON' => [
                                $user_table => 'id',
                                'tu_assign' => 'users_id',
                            ],
                        ],
                    ],
                    'WHERE'      => [
                        "$ticket_table.is_deleted" => 0,
                        "$ticket_table.status"     => $queried_statuses,
                    ] + ($filtered_user_ids !== null ? ["$user_table.id" => $filtered_user_ids] : [])
                      + getEntitiesRestrictCriteria($ticket_table),
                    'GROUPBY'    => ["$user_table.id", "$ticket_table.status"],
                ],
                $visibility_criteria,
                self::getFiltersCriteria($ticket_table, $params['apply_filters'])
            );
            $iterator = $db->request($criteria);
            Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

            $matrix     = [];
            $user_names = [];
            foreach ($iterator as $result) {
                $user_id = (int) $result['user_id'];

                $user_names[$user_id] = formatUserName(
                    $user_id,
                    $result['user_name'],
                    $result['user_realname'],
                    $result['user_firstname']
                );
                $matrix[$user_id][(int) $result['status']] = (int) $result['cpt'];
            }
            asort($user_names, SORT_NATURAL | SORT_FLAG_CASE);

            $data['labels'] = array_values($user_names);
            // Keep one series per status, even filtered out, as the palette depends on the number of series
            foreach ($statuses as $status) {
                $series_data = [];
                foreach (array_keys($user_names) as $user_id) {
                    $series_data[] = $matrix[$user_id][$status] ?? 0;
                }
                $data['series'][] = [
                    'name' => Ticket::getStatus($status),
                    'data' => $series_data,
                ];
            }
        }

        if (count($data['labels']) === 0) {
            $data['nodata'] = true;
        }

        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Count tickets in two slices: not solved yet (new, processing, pending) and solved or closed.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function ticketsOpenedAndClosed(array $params = []): array
    {
        $db = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => Ticket::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $visibility_criteria = self::getTicketVisibilityCriteria();
        if ($visibility_criteria === null) {
            return [
                'data'  => ['nodata' => true],
                'label' => $params['label'],
                'icon'  => $params['icon'],
            ];
        }

        $t_table = Ticket::getTable();
        $slices  = [
            'notold' => [
                'label'    => _x('status', 'Not solved'),
                'statuses' => Ticket::getNotSolvedStatusArray(),
            ],
            'old'    => [
                'label'    => _x('status', 'Solved + Closed'),
                'statuses' => array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray()),
            ],
        ];

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $criteria = array_merge_recursive(
            [
                'SELECT'  => [
                    "$t_table.status AS status",
                    'COUNT DISTINCT' => "$t_table.id AS cpt",
                ],
                'FROM'    => $t_table,
                'WHERE'   => [
                    "$t_table.is_deleted" => 0,
                ] + getEntitiesRestrictCriteria($t_table),
                'GROUPBY' => "$t_table.status",
            ],
            $visibility_criteria,
            self::getFiltersCriteria($t_table, $params['apply_filters'])
        );
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

        $counts = array_fill_keys(array_keys($slices), 0);
        foreach ($db->request($criteria) as $result) {
            foreach ($slices as $key => $slice) {
                if (in_array((int) $result['status'], $slice['statuses'], true)) {
                    $counts[$key] += (int) $result['cpt'];
                }
            }
        }

        if (array_sum($counts) === 0) {
            return [
                'data'  => ['nodata' => true],
                'label' => $params['label'],
                'icon'  => $params['icon'],
            ];
        }

        // The dates filter search is strict on its first day, while the count includes its first second:
        // the dates are searched below with the same bounds as the count
        $search_filters = $params['apply_filters'];
        $dates_value    = $search_filters[DatesFilter::getId()] ?? null;
        unset($search_filters[DatesFilter::getId()]);
        $search_criteria = self::getSearchFiltersCriteria($t_table, $search_filters)['criteria'] ?? [];
        // Some filters are searched with OR criteria (e.g. SLA time to own OR time to resolve),
        // they are grouped so they can't bypass the other criteria of the search
        if (count($search_criteria) > 0) {
            $search_criteria = [['link' => 'AND', 'criteria' => $search_criteria]];
        }
        if (is_array($dates_value) && count($dates_value) === 2) {
            try {
                $search_criteria[] = [
                    'link'       => 'AND',
                    'field'      => 15, // creation date
                    'searchtype' => 'morethan',
                    'value'      => (new DateTimeImmutable((string) $dates_value[0]))->setTime(0, 0)->modify('-1 second')->format('Y-m-d H:i:s'),
                ];
                $search_criteria[] = [
                    'link'       => 'AND',
                    'field'      => 15, // creation date
                    'searchtype' => 'lessthan',
                    'value'      => (new DateTimeImmutable((string) $dates_value[1]))->setTime(0, 0)->modify('+1 day')->format('Y-m-d H:i:s'),
                ];
            } catch (\Exception) {
                // keep the search without dates bounds if the filter values are not parsable dates
            }
        }
        $url = Ticket::getSearchURL();

        $data = [];
        foreach ($slices as $key => $slice) {
            $slice_criteria = $search_criteria;
            $slice_criteria[] = [
                'link'       => 'AND',
                'field'      => 12, // status
                'searchtype' => 'equals',
                'value'      => $key,
            ];

            $data[] = [
                'number' => $counts[$key],
                'label'  => $slice['label'],
                'url'    => $url . (str_contains($url, '?') ? '&' : '?') . Toolbox::append_params([
                    'criteria' => $slice_criteria,
                    'reset'    => 'reset',
                ]),
            ];
        }

        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Get the criteria restricting tickets to the ones the current user can see.
     *
     * Ticket::getCriteriaFromProfile() returns no restriction for a profile that only has
     * the UPDATE right, only the READNEWTICKET right (handled with READASSIGN only), or no right at all.
     *
     * @return array<string, mixed>|null criteria to merge into the query, null if no ticket is visible
     */
    private static function getTicketVisibilityCriteria(): ?array
    {
        if (Session::haveRight(Ticket::$rightname, Ticket::READALL)) {
            return [];
        }

        $criteria = Ticket::getCriteriaFromProfile();
        if (
            Session::haveRight(Ticket::$rightname, Ticket::READNEWTICKET)
            && !Session::haveRight(Ticket::$rightname, Ticket::READASSIGN)
        ) {
            $criteria['WHERE'][0]['OR'][] = [Ticket::getTable() . '.status' => Ticket::INCOMING];
        }

        return isset($criteria['WHERE']) ? $criteria : null;
    }

    /**
     * Count opened, solved and closed tickets per period, and the backlog
     * (tickets not solved yet) at the end of each period.
     * @param string $period 'day', 'week', 'month' or 'year'
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function ticketsBacklog(string $period = 'month', array $params = []): array
    {
        $db = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => Ticket::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        // SQL and PHP formats must produce the same period keys (ISO weeks start on monday)
        $periods_specs = [
            'day'   => ['sql' => '%Y-%m-%d', 'php' => 'Y-m-d',  'start' => 'today',             'step' => '+1 day',   'default_range' => '-29 days'],
            'week'  => ['sql' => '%x-W%v',   'php' => 'o-\WW',  'start' => 'monday this week',  'step' => '+1 week',  'default_range' => '-11 weeks'],
            'month' => ['sql' => '%Y-%m',    'php' => 'Y-m',    'start' => 'first day of this month', 'step' => '+1 month', 'default_range' => '-11 months'],
            'year'  => ['sql' => '%Y',       'php' => 'Y',      'start' => 'first day of january this year', 'step' => '+1 year', 'default_range' => '-4 years'],
        ];
        $spec = $periods_specs[$period] ?? $periods_specs['month'];
        // Avoid unreadable charts and heavy queries on a long range with a short period
        $max_periods = 366;

        $no_data = [
            'data'  => [
                'labels' => [],
                'series' => [],
                'nodata' => true,
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];

        $visibility_criteria = self::getTicketVisibilityCriteria();
        if ($visibility_criteria === null) {
            return $no_data;
        }

        // The dates filter defines the displayed range, it must not restrict the tickets counted in the backlog
        $range_end   = new DateTimeImmutable('today');
        $range_begin = $range_end->modify($spec['default_range']);
        $dates_value = $params['apply_filters'][DatesFilter::getId()] ?? null;
        unset($params['apply_filters'][DatesFilter::getId()]);
        if (is_array($dates_value) && count($dates_value) === 2) {
            try {
                $filter_begin = new DateTimeImmutable((string) $dates_value[0]);
                $filter_end   = new DateTimeImmutable((string) $dates_value[1]);
                [$range_begin, $range_end] = $filter_begin <= $filter_end
                    ? [$filter_begin, $filter_end]
                    : [$filter_end, $filter_begin];
            } catch (\Exception) {
                // keep default range if filter values are not parsable dates
            }
        }

        // Split the range into periods, aligned on the period start
        $periods      = [];
        $period_start = $range_begin->modify($spec['start'])->setTime(0, 0);
        $last_day     = $range_end->setTime(0, 0);
        while ($period_start <= $last_day) {
            $next_start = $period_start->modify($spec['step']);
            $periods[$period_start->format($spec['php'])] = [
                'start'        => $period_start->format('Y-m-d H:i:s'),
                'end'          => $next_start->format('Y-m-d H:i:s'),
                // The search "morethan" is strict, while the period includes its first second
                'search_start' => $period_start->modify('-1 second')->format('Y-m-d H:i:s'),
            ];
            $period_start = $next_start;
        }
        $periods = array_slice($periods, -$max_periods, null, true);
        if (count($periods) === 0) {
            return $no_data;
        }
        $begin = reset($periods)['start'];
        $end   = end($periods)['end'];

        $ticket_table = Ticket::getTable();
        $base_criteria = array_merge_recursive(
            [
                'FROM'  => $ticket_table,
                'WHERE' => [
                    "$ticket_table.is_deleted" => 0,
                ] + getEntitiesRestrictCriteria($ticket_table),
            ],
            $visibility_criteria,
            self::getFiltersCriteria($ticket_table, $params['apply_filters'])
        );

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $count_by_period = static function (string $field) use ($db, $base_criteria, $ticket_table, $spec, $begin, $end): array {
            $criteria = array_merge_recursive($base_criteria, [
                'SELECT'  => [
                    QueryFunction::dateFormat("$ticket_table.$field", $spec['sql'], 'period'),
                    'COUNT DISTINCT' => "$ticket_table.id AS cpt",
                ],
                'WHERE'   => [
                    ["$ticket_table.$field" => ['>=', $begin]],
                    ["$ticket_table.$field" => ['<', $end]],
                ],
                'GROUPBY' => 'period',
            ]);

            $counts = [];
            foreach ($db->request($criteria) as $result) {
                $counts[$result['period']] = (int) $result['cpt'];
            }
            return $counts;
        };
        $count_before = static function (string $field) use ($db, $base_criteria, $ticket_table, $begin): int {
            $criteria = array_merge_recursive($base_criteria, [
                'SELECT' => ['COUNT DISTINCT' => "$ticket_table.id AS cpt"],
                'WHERE'  => [
                    ["$ticket_table.$field" => ['<', $begin]],
                ],
            ]);
            return (int) ($db->request($criteria)->current()['cpt'] ?? 0);
        };

        $opened = $count_by_period('date');
        $solved = $count_by_period('solvedate');
        $closed = $count_by_period('closedate');
        // Solving a ticket fills its solve date (closing it too), reopening it empties the solve date,
        // so the tickets not solved yet are the created ones minus the solved ones
        $backlog = $count_before('date') - $count_before('solvedate');
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

        $search_criteria = self::getSearchFiltersCriteria($ticket_table, $params['apply_filters'])['criteria'] ?? [];
        $url             = Ticket::getSearchURL();
        $build_url       = (static fn(int $date_so, array $dates): string => $url . (str_contains($url, '?') ? '&' : '?') . Toolbox::append_params([
            'criteria' => array_merge([
                [
                    'link'       => 'AND',
                    'field'      => $date_so,
                    'searchtype' => 'morethan',
                    'value'      => $dates['search_start'],
                ], [
                    'link'       => 'AND',
                    'field'      => $date_so,
                    'searchtype' => 'lessthan',
                    'value'      => $dates['end'],
                ],
            ], $search_criteria),
            'reset'    => 'reset',
        ]));

        $series = [
            ['name' => _nx('ticket', 'Opened', 'Opened', Session::getPluralNumber()), 'data' => []],
            ['name' => _nx('ticket', 'Solved', 'Solved', Session::getPluralNumber()), 'data' => []],
            ['name' => __('Closed'), 'data' => []],
            ['name' => __('Backlog'), 'data' => []],
        ];
        foreach ($periods as $period_key => $dates) {
            $period_opened = $opened[$period_key] ?? 0;
            $period_solved = $solved[$period_key] ?? 0;
            $backlog += $period_opened - $period_solved;

            $series[0]['data'][] = ['value' => $period_opened, 'url' => $build_url(15, $dates)]; // creation date
            $series[1]['data'][] = ['value' => $period_solved, 'url' => $build_url(17, $dates)]; // solve date
            $series[2]['data'][] = ['value' => $closed[$period_key] ?? 0, 'url' => $build_url(16, $dates)]; // close date
            // Tickets search can't express "not solved at a given date"
            $series[3]['data'][] = ['value' => max(0, $backlog), 'url' => ''];
        }

        return [
            'data'  => [
                'labels' => array_map('strval', array_keys($periods)),
                'series' => $series,
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Count solved and closed tickets having a SLA (time to resolve) by their opening period,
     * split between the tickets solved on time and the ones solved late.
     * @param string $period 'day', 'week', 'month' or 'year'
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function ticketsBySlaEvolution(string $period = 'month', array $params = []): array
    {
        $db = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => "ti ti-stopwatch",
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        // SQL and PHP formats must produce the same period keys (ISO weeks start on monday)
        $periods_specs = [
            'day'   => ['sql' => '%Y-%m-%d', 'php' => 'Y-m-d',  'start' => 'today',             'step' => '+1 day', 'unit' => 'day',   'default_range' => '-29 days'],
            'week'  => ['sql' => '%x-W%v',   'php' => 'o-\WW',  'start' => 'monday this week',  'step' => '+1 week', 'unit' => 'week',  'default_range' => '-11 weeks'],
            'month' => ['sql' => '%Y-%m',    'php' => 'Y-m',    'start' => 'first day of this month', 'step' => '+1 month', 'unit' => 'month', 'default_range' => '-11 months'],
            'year'  => ['sql' => '%Y',       'php' => 'Y',      'start' => 'first day of january this year', 'step' => '+1 year', 'unit' => 'year', 'default_range' => '-4 years'],
        ];
        $spec = $periods_specs[$period] ?? $periods_specs['month'];
        // Avoid unreadable charts and heavy queries on a long range with a short period
        $max_periods = 366;

        $no_data = [
            'data'  => [
                'labels' => [],
                'series' => [],
                'nodata' => true,
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];

        $visibility_criteria = self::getTicketVisibilityCriteria();
        if ($visibility_criteria === null) {
            return $no_data;
        }

        // A dashboard status filter would be merged into the IN() list, intersect it with solved statuses instead
        $solved_statuses  = array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray());
        $queried_statuses = $solved_statuses;
        $filtered_status  = (int) ($params['apply_filters'][TicketStatusFilter::getId()] ?? 0);
        unset($params['apply_filters'][TicketStatusFilter::getId()]);
        if ($filtered_status > 0) {
            $queried_statuses = array_values(array_intersect($solved_statuses, [$filtered_status]));
        }
        if (count($queried_statuses) === 0) {
            return $no_data;
        }

        // The dates filter defines the displayed range, its periods are computed below
        $range_end   = new DateTimeImmutable('today');
        $range_begin = $range_end->modify($spec['default_range']);
        $dates_value = $params['apply_filters'][DatesFilter::getId()] ?? null;
        unset($params['apply_filters'][DatesFilter::getId()]);
        if (is_array($dates_value) && count($dates_value) === 2) {
            try {
                $filter_begin = new DateTimeImmutable((string) $dates_value[0]);
                $filter_end   = new DateTimeImmutable((string) $dates_value[1]);
                [$range_begin, $range_end] = $filter_begin <= $filter_end
                    ? [$filter_begin, $filter_end]
                    : [$filter_end, $filter_begin];
            } catch (\Exception) {
                // keep default range if filter values are not parsable dates
            }
        }

        // Split the range into periods, aligned on the period start
        $periods      = [];
        $period_start = $range_begin->modify($spec['start'])->setTime(0, 0);
        $last_day     = $range_end->setTime(0, 0);
        // Start at the first of the last periods, so a very long range doesn't build periods that would be dropped
        $first_start  = $last_day->modify($spec['start'])->setTime(0, 0)
            ->modify(sprintf('-%d %s', $max_periods - 1, $spec['unit']));
        if ($period_start < $first_start) {
            $period_start = $first_start;
        }
        while ($period_start <= $last_day) {
            $next_start = $period_start->modify($spec['step']);
            $periods[$period_start->format($spec['php'])] = [
                'start'        => $period_start->format('Y-m-d H:i:s'),
                'end'          => $next_start->format('Y-m-d H:i:s'),
                // The search "morethan" is strict, while the period includes its first second
                'search_start' => $period_start->modify('-1 second')->format('Y-m-d H:i:s'),
            ];
            $period_start = $next_start;
        }
        if (count($periods) === 0) {
            return $no_data;
        }

        $ticket_table = Ticket::getTable();
        // Same computation as the "Time to resolve exceeded" search option
        $late_expression = Ticket::generateSLAOLAComputation('time_to_resolve', $ticket_table);
        if (!$late_expression instanceof QueryExpression) {
            return $no_data;
        }
        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $criteria = array_merge_recursive(
            [
                'SELECT'  => [
                    QueryFunction::dateFormat("$ticket_table.date", $spec['sql'], 'period'),
                    QueryFunction::if(
                        condition: $late_expression,
                        true_expression: new QueryExpression('1'),
                        false_expression: new QueryExpression('0'),
                        alias: 'is_late'
                    ),
                    'COUNT DISTINCT' => "$ticket_table.id AS cpt",
                ],
                'FROM'    => $ticket_table,
                'WHERE'   => [
                    "$ticket_table.is_deleted"  => 0,
                    "$ticket_table.status"      => $queried_statuses,
                    "$ticket_table.slas_id_ttr" => ['>', 0],
                    ["$ticket_table.date" => ['>=', reset($periods)['start']]],
                    ["$ticket_table.date" => ['<', end($periods)['end']]],
                ] + getEntitiesRestrictCriteria($ticket_table),
                'GROUPBY' => ['period', 'is_late'],
            ],
            $visibility_criteria,
            self::getFiltersCriteria($ticket_table, $params['apply_filters'])
        );

        $counts = [];
        foreach ($db->request($criteria) as $result) {
            $counts[$result['period']][(int) $result['is_late']] = (int) $result['cpt'];
        }
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

        $search_criteria = self::getSearchFiltersCriteria($ticket_table, $params['apply_filters'])['criteria'] ?? [];
        // Some filters are searched with OR criteria (e.g. SLA time to own OR time to resolve),
        // they are grouped so they can't bypass the other criteria of the search
        if (count($search_criteria) > 0) {
            $search_criteria = [['link' => 'AND', 'criteria' => $search_criteria]];
        }
        $url       = Ticket::getSearchURL();
        $build_url = (static fn(int $is_late, array $dates): string => $url . (str_contains($url, '?') ? '&' : '?') . Toolbox::append_params([
            'criteria' => array_merge([
                [
                    'link'       => 'AND',
                    'field'      => 30, // SLA time to resolve
                    'searchtype' => 'notequals',
                    'value'      => 0,
                ], [
                    'link'       => 'AND',
                    'field'      => 82, // time to resolve exceeded
                    'searchtype' => 'equals',
                    'value'      => $is_late,
                ], [
                    'link'       => 'AND',
                    'field'      => 12, // status
                    'searchtype' => 'equals',
                    'value'      => $filtered_status > 0 ? $filtered_status : 'old',
                ], [
                    'link'       => 'AND',
                    'field'      => 15, // creation date
                    'searchtype' => 'morethan',
                    'value'      => $dates['search_start'],
                ], [
                    'link'       => 'AND',
                    'field'      => 15, // creation date
                    'searchtype' => 'lessthan',
                    'value'      => $dates['end'],
                ],
            ], $search_criteria),
            'reset'    => 'reset',
        ]));

        // Both series are always returned, in a fixed order, so colors stay consistent
        $series = [];
        foreach ([0 => __('On time'), 1 => __('Late')] as $is_late => $serie_name) {
            $serie = ['name' => $serie_name, 'data' => []];
            foreach ($periods as $period_key => $dates) {
                $serie['data'][] = [
                    'value' => $counts[$period_key][$is_late] ?? 0,
                    'url'   => $build_url($is_late, $dates),
                ];
            }
            $series[] = $serie;
        }

        return [
            'data'  => [
                'labels' => array_map('strval', array_keys($periods)),
                'series' => $series,
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * count number of opened and closed tickets grouped by their assigned group
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function ticketsByGroupAndStatus(array $params = []): array
    {
        return self::ticketsByActorGroupAndStatus(Group_Ticket::ASSIGN, GroupTechFilter::class, $params);
    }

    /**
     * count number of opened and closed tickets grouped by their requester group
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function ticketsByRequesterGroupAndStatus(array $params = []): array
    {
        return self::ticketsByActorGroupAndStatus(Group_Ticket::REQUESTER, GroupRequesterFilter::class, $params);
    }

    /**
     * count number of opened and closed tickets grouped by their group for the given actor type
     * @param int $actor_type Group_Ticket::ASSIGN or Group_Ticket::REQUESTER
     * @param class-string<AbstractGroupFilter> $group_filter dashboard filter on the same groups
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private static function ticketsByActorGroupAndStatus(int $actor_type, string $group_filter, array $params = []): array
    {
        $DB = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => Ticket::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $visibility_criteria = self::getTicketVisibilityCriteria();
        if ($visibility_criteria === null) {
            return [
                'data'  => [
                    'labels' => [],
                    'series' => [],
                    'nodata' => true,
                ],
                'label' => $params['label'],
                'icon'  => $params['icon'],
            ];
        }

        $ticket_table       = Ticket::getTable();
        $group_ticket_table = Group_Ticket::getTable();
        $group_table        = Group::getTable();

        $opened_statuses = implode(',', [Ticket::INCOMING, Ticket::ASSIGNED, Ticket::PLANNED, Ticket::WAITING]);
        $closed_statuses = implode(',', [Ticket::SOLVED, Ticket::CLOSED]);

        // Restrict our own grouping to the groups selected by the matching
        // group filter, not just which tickets are included (see
        // extractActorFilterIds() doc for why this is needed).
        $filtered_group_ids = self::extractActorFilterIds(
            $group_filter,
            'gl_' . $group_filter::getId() . '.groups_id',
            $ticket_table,
            $params['apply_filters']
        );

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $criteria = array_merge_recursive(
            [
                'SELECT'    => [
                    "$group_table.name AS group_name",
                    new QueryExpression("COUNT(DISTINCT CASE WHEN $ticket_table.status IN ($opened_statuses) THEN $ticket_table.id END) AS opened"),
                    new QueryExpression("COUNT(DISTINCT CASE WHEN $ticket_table.status IN ($closed_statuses) THEN $ticket_table.id END) AS closed"),
                ],
                'FROM'      => $ticket_table,
                'INNER JOIN' => [
                    $group_ticket_table => [
                        'ON' => [
                            $group_ticket_table => 'tickets_id',
                            $ticket_table        => 'id',
                            [
                                'AND' => [
                                    "$group_ticket_table.type" => $actor_type,
                                ],
                            ],
                        ],
                    ],
                    $group_table => [
                        'ON' => [
                            $group_table         => 'id',
                            $group_ticket_table  => 'groups_id',
                        ],
                    ],
                ],
                'WHERE'     => [
                    "$ticket_table.is_deleted" => 0,
                ] + ($filtered_group_ids !== null ? ["$group_table.id" => $filtered_group_ids] : [])
                  + getEntitiesRestrictCriteria($ticket_table),
                'GROUPBY'   => "$group_table.id",
                'ORDERBY'   => "$group_table.name",
            ],
            $visibility_criteria,
            self::getFiltersCriteria($ticket_table, $params['apply_filters'])
        );
        $iterator = $DB->request($criteria);
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

        $data = [
            'labels' => [],
            'series' => [
                ['name' => __('Opened'), 'data' => []],
                ['name' => __('Closed'), 'data' => []],
            ],
        ];
        foreach ($iterator as $result) {
            $data['labels'][] = $result['group_name'];
            $data['series'][0]['data'][] = (int) $result['opened'];
            $data['series'][1]['data'][] = (int) $result['closed'];
        }

        if (count($data['labels']) === 0) {
            $data['nodata'] = true;
        }

        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Count tickets grouped by their assigned group, with one serie per status.
     * A ticket assigned to several groups is counted in each of them,
     * tickets without any assigned group are counted in a "None" row.
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function ticketsByAssignedGroupAndStatuses(array $params = []): array
    {
        $db = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => Ticket::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $no_data = [
            'data'  => [
                'labels' => [],
                'series' => [],
                'nodata' => true,
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];

        $visibility_criteria = self::getTicketVisibilityCriteria();
        if ($visibility_criteria === null) {
            return $no_data;
        }

        $ticket_table       = Ticket::getTable();
        $group_ticket_table = Group_Ticket::getTable();
        $group_table        = Group::getTable();

        // Restrict our own grouping to the groups selected by the "technician
        // group" filter, not just which tickets are included (see
        // extractActorFilterIds() doc for why this is needed).
        $filtered_group_ids = self::extractActorFilterIds(
            GroupTechFilter::class,
            'gl_' . GroupTechFilter::getId() . '.groups_id',
            $ticket_table,
            $params['apply_filters']
        );

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $criteria = array_merge_recursive(
            [
                'SELECT'    => [
                    "$group_table.id AS group_id",
                    "$group_table.completename AS group_name",
                    "$ticket_table.status",
                    'COUNT DISTINCT' => "$ticket_table.id AS cpt",
                ],
                'FROM'      => $ticket_table,
                'LEFT JOIN' => [
                    $group_ticket_table => [
                        'ON' => [
                            $group_ticket_table => 'tickets_id',
                            $ticket_table        => 'id',
                            [
                                'AND' => [
                                    "$group_ticket_table.type" => Group_Ticket::ASSIGN,
                                ],
                            ],
                        ],
                    ],
                    $group_table => [
                        'ON' => [
                            $group_table         => 'id',
                            $group_ticket_table  => 'groups_id',
                        ],
                    ],
                ],
                'WHERE'     => [
                    "$ticket_table.is_deleted" => 0,
                ] + ($filtered_group_ids !== null ? ["$group_table.id" => $filtered_group_ids] : [])
                  + getEntitiesRestrictCriteria($ticket_table),
                'GROUPBY'   => ["$group_table.id", "$ticket_table.status"],
            ],
            $visibility_criteria,
            self::getFiltersCriteria($ticket_table, $params['apply_filters'])
        );

        $groups = [];
        $counts = [];
        foreach ($db->request($criteria) as $result) {
            $group_id = (int) $result['group_id'];
            $groups[$group_id] = $group_id === 0 ? __('None') : (string) $result['group_name'];
            $counts[$group_id][(int) $result['status']] = (int) $result['cpt'];
        }
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

        if (count($groups) === 0) {
            return $no_data;
        }

        // Groups sorted by name, then the tickets without any assigned group
        $none_label = $groups[0] ?? null;
        unset($groups[0]);
        asort($groups, SORT_NATURAL | SORT_FLAG_CASE);
        if ($none_label !== null) {
            $groups[0] = $none_label;
        }

        $search_criteria = self::getSearchFiltersCriteria($ticket_table, $params['apply_filters'])['criteria'] ?? [];
        $url             = Ticket::getSearchURL();
        $build_url       = (static fn(int $status, int $group_id): string => $url . (str_contains($url, '?') ? '&' : '?') . Toolbox::append_params([
            'criteria' => array_merge([
                [
                    'link'       => 'AND',
                    'field'      => 12, // status
                    'searchtype' => 'equals',
                    'value'      => $status,
                ], [
                    // The "empty" search type is ignored on actor fields, tickets without any assigned group
                    // are the ones not matching a group name that starts with anything
                    'link'       => 'AND',
                    'field'      => 8, // technician group
                    'searchtype' => $group_id === 0 ? 'notcontains' : 'equals',
                    'value'      => $group_id === 0 ? '^' : $group_id,
                ],
            ], $search_criteria),
            'reset'    => 'reset',
        ]));

        // One serie per status, in a fixed order, so colors stay consistent
        $series = [];
        foreach (Ticket::getAllStatusArray() as $status => $status_name) {
            $serie = ['name' => $status_name, 'data' => []];
            foreach (array_keys($groups) as $group_id) {
                $serie['data'][] = [
                    'value' => $counts[$group_id][$status] ?? 0,
                    'url'   => $build_url($status, $group_id),
                ];
            }
            $series[] = $serie;
        }

        return [
            'data'  => [
                'labels' => array_values($groups),
                'series' => $series,
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Get a list of article for an compatible item (with date,name,text fields)
     *
     * @param CommonDBTM $item the itemtype to list
     * @param array{icon?: string, apply_filters?: array<string, mixed>} $params default values for
     * - 'icon' of the card
     * - 'apply_filters' values from dashboard filters
     *
     * @return array{data: list<array{date: string, label: string, content: string, author: string, url: string}>|ProviderNoData, number: int, url: string, label: string, icon: string}
     * @todo $item should never be null
     */
    public static function articleListItem(?CommonDBTM $item = null, array $params = []): array
    {
        $DB = DBConnection::getReadConnection();

        if ($item === null) {
            throw new InvalidArgumentException("Item must be provided");
        }

        $default_params = [
            'icon'          => $item::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $i_table           = $item::getTable();
        $criteria = array_merge_recursive(
            [
                'SELECT' => "$i_table.*",
                'FROM'   => $i_table,
            ],
            self::getFiltersCriteria($i_table, $params['apply_filters']),
            $item instanceof ExtraVisibilityCriteria ? $item::getVisibilityCriteria() : []
        );
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

        $iterator = $DB->request($criteria);

        $data = [];
        foreach ($iterator as $line) {
            $data[] = [
                'date'    => $line['date'] ?? '',
                'label'   => $line['name'] ?? '',
                'content' => $line['text'] ?? '',
                'author'  => User::getFriendlyNameById($line['users_id'] ?? 0),
                'url'     => $item::getFormURLWithID($line['id']),
            ];
        }

        $nb_items = count($data);
        if ($nb_items === 0) {
            $data = [
                'nodata' => true,
            ];
        }

        return [
            'data'   => $data,
            'number' => $nb_items,
            'url'    => $item::getSearchURL(),
            'label'  => $item::getTypeName($nb_items),
            'icon'   => $item::getIcon(),
        ];
    }


    /**
     * get multiple count of ticket by month
     *
     * @param array{label?: string, icon?: string, apply_filters?: array<string, mixed>} $params
     *
     * @return array{label: string, icon: string, distributed: false, data: array{label: string, url: string, number: int}[]}
     */
    public static function ticketsOpened(array $params = []): array
    {
        $DB = DBConnection::getReadConnection();
        $default_params = [
            'label'         => "",
            'icon'          => Ticket::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $t_table = Ticket::getTable();
        $criteria = array_merge_recursive(
            [
                'SELECT' => [
                    'COUNT DISTINCT' => "$t_table.id as nb_tickets",
                    QueryFunction::dateFormat(new QueryIdentifier('date'), '%Y-%m', 'ticket_month'),
                ],
                'FROM'    => $t_table,
                'WHERE'    => [
                    "$t_table.is_deleted" => 0,
                ] + getEntitiesRestrictCriteria($t_table),
                'GROUPBY' => 'ticket_month',
                'ORDER'   => 'ticket_month ASC',
            ],
            Ticket::getCriteriaFromProfile(),
            self::getFiltersCriteria($t_table, $params['apply_filters'])
        );
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');
        $iterator = $DB->request($criteria);

        $s_criteria = [
            'criteria' => [
                [
                    'link'       => 'AND',
                    'field'      => 15,
                    'searchtype' => 'morethan',
                    'value'      => null,
                ], [
                    'link'       => 'AND',
                    'field'      => 15,
                    'searchtype' => 'lessthan',
                    'value'      => null,
                ],
            ],
            'reset' => 'reset',
        ];

        $data = [];
        foreach ($iterator as $result) {
            [$start_day, $end_day] = self::formatMonthyearDates($result['ticket_month']);

            $s_criteria['criteria'][0]['value'] = $start_day;
            $s_criteria['criteria'][1]['value'] = $end_day;

            $data[] = [
                'number' => $result['nb_tickets'],
                'label'  => $result['ticket_month'],
                'url'    => Ticket::getSearchURL() . "?" . Toolbox::append_params($s_criteria),
            ];
        }

        return [
            'data'        => $data,
            'distributed' => false,
            'label'       => $params['label'],
            'icon'        => $params['icon'],
        ];
    }


    /**
     * Get ticket evolution by opened, solved, closed, late series and months group
     *
     * @param array{label?: string, icon?: string, apply_filters?: array<string, mixed>} $params
     *
     * @return array{label: string, icon: string, data: array{labels: array<int|string>, series: list<array{name: string, search: array<string, mixed>, data?: array<mixed>}>}}
     */
    public static function getTicketsEvolution(array $params = []): array
    {
        $default_params = [
            'label'         => "",
            'icon'          => Ticket::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $year   = date("Y") - 15;
        $begin  = date("Y-m-d", mktime(1, 0, 0, (int) date("m"), (int) date("d"), (int) $year));
        $end    = date("Y-m-d");

        if (
            isset($params['apply_filters'][DatesFilter::getId()])
            && is_array($params['apply_filters'][DatesFilter::getId()])
            && count($params['apply_filters'][DatesFilter::getId()]) == 2
        ) {
            try {
                $filter_begin = strtotime($params['apply_filters'][DatesFilter::getId()][0]);
                $filter_end   = strtotime($params['apply_filters'][DatesFilter::getId()][1]);
                $begin = date("Y-m-d", $filter_begin);
                $end   = date("Y-m-d", $filter_end);
            } catch (DatetimeException) {
                // keep default range if filter values are not parsable dates
            }
            unset($params['apply_filters'][DatesFilter::getId()]);
        }

        $t_table   = Ticket::getTable();

        $base_search_criteria = self::getSearchFiltersCriteria($t_table, $params['apply_filters'])['criteria'] ?? [];

        $series = [

            'inter_total' => [
                'name'   => _nx('ticket', 'Opened', 'Opened', Session::getPluralNumber()),
                'search' => [
                    'criteria' => array_merge(
                        [
                            [
                                'link'       => 'AND',
                                'field'      => 15, // creation date
                                'searchtype' => 'morethan',
                                'value'      => null,
                            ], [
                                'link'       => 'AND',
                                'field'      => 15, // creation date
                                'searchtype' => 'lessthan',
                                'value'      => null,
                            ],
                        ],
                        $base_search_criteria
                    ),
                    'reset' => 'reset',
                ],
            ],
            'inter_solved' => [
                'name'   => _nx('ticket', 'Solved', 'Solved', Session::getPluralNumber()),
                'search' => [
                    'criteria' => array_merge(
                        [
                            [
                                'link'       => 'AND',
                                'field'      => 17, // solve date
                                'searchtype' => 'morethan',
                                'value'      => null,
                            ], [
                                'link'       => 'AND',
                                'field'      => 17, // solve date
                                'searchtype' => 'lessthan',
                                'value'      => null,
                            ],
                        ],
                        $base_search_criteria
                    ),
                    'reset' => 'reset',
                ],
            ],
            'inter_solved_late' => [
                'name'   => __('Late'),
                'search' => [
                    'criteria' => array_merge(
                        [
                            [
                                'link'       => 'AND',
                                'field'      => 17, // solve date
                                'searchtype' => 'morethan',
                                'value'      => null,
                            ], [
                                'link'       => 'AND',
                                'field'      => 17, // solve date
                                'searchtype' => 'lessthan',
                                'value'      => null,
                            ], [
                                'link'       => 'AND',
                                'field'      => 82, // time_to_resolve exceed solve date
                                'searchtype' => 'equals',
                                'value'      => 1,
                            ],
                        ],
                        $base_search_criteria
                    ),
                    'reset' => 'reset',
                ],
            ],
            'inter_closed' => [
                'name'   => __('Closed'),
                'search' => [
                    'criteria' => array_merge(
                        [
                            [
                                'link'       => 'AND',
                                'field'      => 16, // close date
                                'searchtype' => 'morethan',
                                'value'      => null,
                            ], [
                                'link'       => 'AND',
                                'field'      => 16, // close date
                                'searchtype' => 'lessthan',
                                'value'      => null,
                            ],
                        ],
                        $base_search_criteria
                    ),
                    'reset' => 'reset',
                ],
            ],
        ];

        $filters = array_merge_recursive(
            Ticket::getCriteriaFromProfile(),
            self::getFiltersCriteria($t_table, $params['apply_filters'])
        );

        $i = 0;
        $monthsyears = [];
        foreach ($series as $stat_type => &$serie) {
            $values = Stat::constructEntryValues(
                Ticket::class,
                $stat_type,
                $begin,
                $end,
                "",
                "",
                "",
                $filters
            );

            if ($i === 0) {
                $monthsyears = array_keys($values ?? []);
            }
            $values = array_values($values ?? []);

            foreach ($values as $index => $number) {
                $current_monthyear = $monthsyears[$index];
                [$start_day, $end_day] = self::formatMonthyearDates($current_monthyear);
                $serie['search']['criteria'][0]['value'] = $start_day;
                $serie['search']['criteria'][1]['value'] = $end_day;

                $serie['data'][$index] = [
                    'value' => $number,
                    'url'   => Ticket::getSearchURL() . "?" . Toolbox::append_params($serie['search']),
                ];
            }

            $i++;
        }

        return [
            'data'  => [
                'labels' => $monthsyears,
                'series' => array_values($series),
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }


    /**
     * get ticket by their curent status and their opening date
     *
     * @param array{label?: string, icon?: string, apply_filters?: array<string, mixed>} $params default values for
     * - 'title' of the card
     * - 'icon' of the card
     * - 'apply_filters' values from dashboard filters
     *
     * @return array{label: string, icon: string, data: array{labels: array<int|string>, series: array<int|string, array<string, mixed>>}}
     */
    public static function getTicketsStatus(array $params = []): array
    {
        $DB = DBConnection::getReadConnection();

        $default_params = [
            'label'          => "",
            'icon'           => Ticket::getIcon(),
            'apply_filters'  => [],
        ];
        $params = array_merge($default_params, $params);

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $statuses = Ticket::getAllStatusArray();
        $t_table  = Ticket::getTable();

        $sub_query = array_merge_recursive(
            [
                'DISTINCT' => true,
                'SELECT'   => ["$t_table.*"],
                'FROM'     => $t_table,
                'WHERE'    => [
                    "$t_table.is_deleted" => 0,
                ] + getEntitiesRestrictCriteria($t_table),
            ],
            // limit count for profiles with limited rights
            Ticket::getCriteriaFromProfile(),
            self::getFiltersCriteria($t_table, $params['apply_filters'])
        );

        // avoid costly DISTINCT if there isn't any JOIN (/3 perf gain)
        if (!isset($sub_query['LEFT JOIN'])
            && !isset($sub_query['JOIN'])
            && !isset($sub_query['INNER JOIN'])
            && !isset($sub_query['RIGHT JOIN'])) {
            unset($sub_query['DISTINCT']);
        }

        $criteria = [
            'SELECT'   => [
                QueryFunction::fromUnixtime(
                    expression: QueryFunction::unixTimestamp(new QueryIdentifier("{$t_table}_distinct.date")),
                    format: new QueryExpression($DB::quoteValue('%Y-%m')),
                    alias: 'period'
                ),
                QueryFunction::sum(
                    expression: QueryFunction::if(
                        condition: ["{$t_table}_distinct.status" => Ticket::INCOMING],
                        true_expression: new QueryExpression('1'),
                        false_expression: new QueryExpression('0')
                    ),
                    alias: _x('status', 'New')
                ),
                QueryFunction::sum(
                    expression: QueryFunction::if(
                        condition: ["{$t_table}_distinct.status" => Ticket::ASSIGNED],
                        true_expression: new QueryExpression('1'),
                        false_expression: new QueryExpression('0')
                    ),
                    alias: _x('status', 'Processing (assigned)')
                ),
                QueryFunction::sum(
                    expression: QueryFunction::if(
                        condition: ["{$t_table}_distinct.status" => Ticket::PLANNED],
                        true_expression: new QueryExpression('1'),
                        false_expression: new QueryExpression('0')
                    ),
                    alias: _x('status', 'Processing (planned)')
                ),
                QueryFunction::sum(
                    expression: QueryFunction::if(
                        condition: ["{$t_table}_distinct.status" => Ticket::WAITING],
                        true_expression: new QueryExpression('1'),
                        false_expression: new QueryExpression('0')
                    ),
                    alias: __('Pending')
                ),
                QueryFunction::sum(
                    expression: QueryFunction::if(
                        condition: ["{$t_table}_distinct.status" => Ticket::SOLVED],
                        true_expression: new QueryExpression('1'),
                        false_expression: new QueryExpression('0')
                    ),
                    alias: _x('status', 'Solved')
                ),
                QueryFunction::sum(
                    expression: QueryFunction::if(
                        condition: ["{$t_table}_distinct.status" => Ticket::CLOSED],
                        true_expression: new QueryExpression('1'),
                        false_expression: new QueryExpression('0')
                    ),
                    alias: _x('status', 'Closed')
                ),
            ],
            'FROM' => new QuerySubQuery($sub_query, "{$t_table}_distinct"),
            'ORDER'   => 'period ASC',
            'GROUP'    => ['period'],
        ];

        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');
        $iterator = $DB->request($criteria);

        $s_params = [
            'criteria' => array_merge(
                [
                    [
                        'link'       => 'AND',
                        'field'      => 12, // status
                        'searchtype' => 'equals',
                        'value'      => null,
                    ], [
                        'link'       => 'AND',
                        'field'      => 15, // creation date
                        'searchtype' => 'morethan',
                        'value'      => null,
                    ], [
                        'link'       => 'AND',
                        'field'      => 15, // creation date
                        'searchtype' => 'lessthan',
                        'value'      => null,
                    ],
                ],
                self::getSearchFiltersCriteria($t_table, $params['apply_filters'])['criteria'] ?? []
            ),
            'reset' => 'reset',
        ];

        $data = [
            'labels' => [],
            'series' => [],
        ];
        foreach ($iterator as $result) {
            [$start_day, $end_day] = self::formatMonthyearDates($result['period']);
            $s_params['criteria'][1]['value'] = $start_day;
            $s_params['criteria'][2]['value'] = $end_day;

            $data['labels'][] = $result['period'];
            $tmp = $result;
            unset($tmp['period'], $tmp['nb_tickets']);

            $i = 0;
            foreach ($tmp as $label2 => $value) {
                $status_key = array_search($label2, $statuses);
                $s_params['criteria'][0]['value'] = $status_key;

                $data['series'][$i]['name'] = $label2;
                $data['series'][$i]['data'][] = [
                    'value' => (int) $value,
                    'url'   => Ticket::getSearchURL() . "?" . Toolbox::append_params($s_params),
                ];
                $i++;
            }
        }

        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Count tickets by their opening period and their current status.
     * The status is the one of the ticket today, not the one it had at the end of the period.
     * @param string $period 'day', 'week', 'month' or 'year'
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function ticketsLifetime(string $period = 'month', array $params = []): array
    {
        $db = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => Ticket::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        // SQL and PHP formats must produce the same period keys (ISO weeks start on monday)
        $periods_specs = [
            'day'   => ['sql' => '%Y-%m-%d', 'php' => 'Y-m-d',  'start' => 'today',             'step' => '+1 day', 'unit' => 'day',   'default_range' => '-29 days'],
            'week'  => ['sql' => '%x-W%v',   'php' => 'o-\WW',  'start' => 'monday this week',  'step' => '+1 week', 'unit' => 'week',  'default_range' => '-11 weeks'],
            'month' => ['sql' => '%Y-%m',    'php' => 'Y-m',    'start' => 'first day of this month', 'step' => '+1 month', 'unit' => 'month', 'default_range' => '-11 months'],
            'year'  => ['sql' => '%Y',       'php' => 'Y',      'start' => 'first day of january this year', 'step' => '+1 year', 'unit' => 'year', 'default_range' => '-4 years'],
        ];
        $spec = $periods_specs[$period] ?? $periods_specs['month'];
        // Avoid unreadable charts and heavy queries on a long range with a short period
        $max_periods = 366;

        $no_data = [
            'data'  => [
                'labels' => [],
                'series' => [],
                'nodata' => true,
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];

        $visibility_criteria = self::getTicketVisibilityCriteria();
        if ($visibility_criteria === null) {
            return $no_data;
        }

        // The dates filter defines the displayed range, its periods are computed below
        $range_end   = new DateTimeImmutable('today');
        $range_begin = $range_end->modify($spec['default_range']);
        $dates_value = $params['apply_filters'][DatesFilter::getId()] ?? null;
        unset($params['apply_filters'][DatesFilter::getId()]);
        if (is_array($dates_value) && count($dates_value) === 2) {
            try {
                $filter_begin = new DateTimeImmutable((string) $dates_value[0]);
                $filter_end   = new DateTimeImmutable((string) $dates_value[1]);
                [$range_begin, $range_end] = $filter_begin <= $filter_end
                    ? [$filter_begin, $filter_end]
                    : [$filter_end, $filter_begin];
            } catch (\Exception) {
                // keep default range if filter values are not parsable dates
            }
        }

        // Split the range into periods, aligned on the period start
        $periods      = [];
        $period_start = $range_begin->modify($spec['start'])->setTime(0, 0);
        $last_day     = $range_end->setTime(0, 0);
        // Start at the first of the last periods, so a very long range doesn't build periods that would be dropped
        $first_start  = $last_day->modify($spec['start'])->setTime(0, 0)
            ->modify(sprintf('-%d %s', $max_periods - 1, $spec['unit']));
        if ($period_start < $first_start) {
            $period_start = $first_start;
        }
        while ($period_start <= $last_day) {
            $next_start = $period_start->modify($spec['step']);
            $periods[$period_start->format($spec['php'])] = [
                'start'        => $period_start->format('Y-m-d H:i:s'),
                'end'          => $next_start->format('Y-m-d H:i:s'),
                // The search "morethan" is strict, while the period includes its first second
                'search_start' => $period_start->modify('-1 second')->format('Y-m-d H:i:s'),
            ];
            $period_start = $next_start;
        }
        if (count($periods) === 0) {
            return $no_data;
        }

        $ticket_table = Ticket::getTable();
        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $criteria = array_merge_recursive(
            [
                'SELECT'  => [
                    QueryFunction::dateFormat("$ticket_table.date", $spec['sql'], 'period'),
                    "$ticket_table.status",
                    'COUNT DISTINCT' => "$ticket_table.id AS cpt",
                ],
                'FROM'    => $ticket_table,
                'WHERE'   => [
                    "$ticket_table.is_deleted" => 0,
                    ["$ticket_table.date" => ['>=', reset($periods)['start']]],
                    ["$ticket_table.date" => ['<', end($periods)['end']]],
                ] + getEntitiesRestrictCriteria($ticket_table),
                'GROUPBY' => ['period', "$ticket_table.status"],
            ],
            $visibility_criteria,
            self::getFiltersCriteria($ticket_table, $params['apply_filters'])
        );

        $counts = [];
        foreach ($db->request($criteria) as $result) {
            $counts[$result['period']][(int) $result['status']] = (int) $result['cpt'];
        }
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

        $search_criteria = self::getSearchFiltersCriteria($ticket_table, $params['apply_filters'])['criteria'] ?? [];
        $url             = Ticket::getSearchURL();
        $build_url       = (static fn(int $status, array $dates): string => $url . (str_contains($url, '?') ? '&' : '?') . Toolbox::append_params([
            'criteria' => array_merge([
                [
                    'link'       => 'AND',
                    'field'      => 12, // status
                    'searchtype' => 'equals',
                    'value'      => $status,
                ], [
                    'link'       => 'AND',
                    'field'      => 15, // creation date
                    'searchtype' => 'morethan',
                    'value'      => $dates['search_start'],
                ], [
                    'link'       => 'AND',
                    'field'      => 15, // creation date
                    'searchtype' => 'lessthan',
                    'value'      => $dates['end'],
                ],
            ], $search_criteria),
            'reset'    => 'reset',
        ]));

        // One serie per status, in a fixed order, so colors stay consistent
        $series = [];
        foreach (Ticket::getAllStatusArray() as $status => $status_name) {
            $serie = ['name' => $status_name, 'data' => []];
            foreach ($periods as $period_key => $dates) {
                $serie['data'][] = [
                    'value' => $counts[$period_key][$status] ?? 0,
                    'url'   => $build_url($status, $dates),
                ];
            }
            $series[] = $serie;
        }

        return [
            'data'  => [
                'labels' => array_map('strval', array_keys($periods)),
                'series' => $series,
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Compute, for the tickets opened in each period, the average ratio between
     * the total duration of their tasks and their solve delay (in percent).
     * Only solved tickets with at least one task visible by the current user are taken into account.
     * @param string $period 'day', 'week', 'month' or 'year'
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function ticketsActionTimeVsSolveDelay(string $period = 'month', array $params = []): array
    {
        $db = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => "ti ti-stopwatch",
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        // SQL and PHP formats must produce the same period keys (ISO weeks start on monday)
        $periods_specs = [
            'day'   => ['sql' => '%Y-%m-%d', 'php' => 'Y-m-d',  'start' => 'today',             'step' => '+1 day', 'unit' => 'day',   'default_range' => '-29 days'],
            'week'  => ['sql' => '%x-W%v',   'php' => 'o-\WW',  'start' => 'monday this week',  'step' => '+1 week', 'unit' => 'week',  'default_range' => '-11 weeks'],
            'month' => ['sql' => '%Y-%m',    'php' => 'Y-m',    'start' => 'first day of this month', 'step' => '+1 month', 'unit' => 'month', 'default_range' => '-11 months'],
            'year'  => ['sql' => '%Y',       'php' => 'Y',      'start' => 'first day of january this year', 'step' => '+1 year', 'unit' => 'year', 'default_range' => '-4 years'],
        ];
        $spec = $periods_specs[$period] ?? $periods_specs['month'];
        // Avoid unreadable charts and heavy queries on a long range with a short period
        $max_periods = 366;

        $no_data = [
            'data'  => [
                'labels' => [],
                'series' => [],
                'nodata' => true,
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];

        $visibility_criteria = self::getTicketVisibilityCriteria();
        if ($visibility_criteria === null) {
            return $no_data;
        }

        // The dates filter defines the displayed range, its periods are computed below
        $range_end   = new DateTimeImmutable('today');
        $range_begin = $range_end->modify($spec['default_range']);
        $dates_value = $params['apply_filters'][DatesFilter::getId()] ?? null;
        unset($params['apply_filters'][DatesFilter::getId()]);
        if (is_array($dates_value) && count($dates_value) === 2) {
            try {
                $filter_begin = new DateTimeImmutable((string) $dates_value[0]);
                $filter_end   = new DateTimeImmutable((string) $dates_value[1]);
                [$range_begin, $range_end] = $filter_begin <= $filter_end
                    ? [$filter_begin, $filter_end]
                    : [$filter_end, $filter_begin];
            } catch (\Exception) {
                // keep default range if filter values are not parsable dates
            }
        }

        // Split the range into periods, aligned on the period start
        $periods      = [];
        $period_start = $range_begin->modify($spec['start'])->setTime(0, 0);
        $last_day     = $range_end->setTime(0, 0);
        // Start at the first of the last periods, so a very long range doesn't build periods that would be dropped
        $first_start  = $last_day->modify($spec['start'])->setTime(0, 0)
            ->modify(sprintf('-%d %s', $max_periods - 1, $spec['unit']));
        if ($period_start < $first_start) {
            $period_start = $first_start;
        }
        while ($period_start <= $last_day) {
            $next_start = $period_start->modify($spec['step']);
            $periods[$period_start->format($spec['php'])] = [
                'start' => $period_start->format('Y-m-d H:i:s'),
                'end'   => $next_start->format('Y-m-d H:i:s'),
            ];
            $period_start = $next_start;
        }
        if (count($periods) === 0) {
            return $no_data;
        }

        $ticket_table = Ticket::getTable();
        $task_table   = TicketTask::getTable();
        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        // Only the tasks the current user can see are summed, with the same rules as CommonITILTask::canViewItem()
        $task_where = ["$task_table.tickets_id" => new QueryIdentifier("$ticket_table.id")];
        if (!Session::haveRight(TicketTask::$rightname, TicketTask::SEEPRIVATE)) {
            $visible_tasks = [
                "$task_table.users_id"      => Session::getLoginUserID(),
                "$task_table.users_id_tech" => Session::getLoginUserID(),
            ];
            if (Session::haveRight(TicketTask::$rightname, TicketTask::SEEPUBLIC)) {
                $visible_tasks["$task_table.is_private"] = 0;
            }
            if (count($_SESSION['glpigroups'] ?? []) > 0) {
                $visible_tasks["$task_table.groups_id_tech"] = $_SESSION['glpigroups'];
            }
            $task_where[] = ['OR' => $visible_tasks];
        }

        // Tasks are summed in a subquery, so that the joins added by the visibility and the filters can't count them several times
        $tickets_criteria = array_merge_recursive(
            [
                'DISTINCT' => true,
                'SELECT'   => [
                    "$ticket_table.id",
                    "$ticket_table.solve_delay_stat",
                    QueryFunction::dateFormat("$ticket_table.date", $spec['sql'], 'period'),
                    new QuerySubQuery([
                        'SELECT' => QueryFunction::sum("$task_table.actiontime"),
                        'FROM'   => $task_table,
                        'WHERE'  => $task_where,
                    ], 'actiontime'),
                ],
                'FROM'     => $ticket_table,
                'WHERE'    => [
                    "$ticket_table.is_deleted"       => 0,
                    "$ticket_table.solve_delay_stat" => ['>', 0],
                    ["$ticket_table.date" => ['>=', reset($periods)['start']]],
                    ["$ticket_table.date" => ['<', end($periods)['end']]],
                ] + getEntitiesRestrictCriteria($ticket_table),
            ],
            $visibility_criteria,
            self::getFiltersCriteria($ticket_table, $params['apply_filters'])
        );

        // Tickets without any task have a NULL action time, ignored by the average
        $criteria = [
            'SELECT'  => [
                'ticket_times.period',
                QueryFunction::round(
                    QueryFunction::avg(new QueryExpression('`ticket_times`.`actiontime` * 100 / `ticket_times`.`solve_delay_stat`')),
                    1,
                    'time_percent'
                ),
            ],
            'FROM'    => new QuerySubQuery($tickets_criteria, 'ticket_times'),
            'GROUPBY' => ['ticket_times.period'],
        ];

        $percents = [];
        foreach ($db->request($criteria) as $result) {
            if ($result['time_percent'] !== null) {
                $percents[$result['period']] = (float) $result['time_percent'];
            }
        }
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

        $serie = [
            'name' => __("Tasks duration / solve delay (%)"),
            'data' => [],
        ];
        foreach (array_keys($periods) as $period_key) {
            $serie['data'][] = $percents[$period_key] ?? 0.0;
        }

        return [
            'data'  => [
                'labels' => array_map('strval', array_keys($periods)),
                'series' => [$serie],
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }


    /**
     * Get numbers of tickets grouped by actors
     *
     * @param string $case cound be:
     * - user_requester
     * - group_requester
     * - user_observer
     * - group_observer
     * - user_assign
     * - group_assign
     * @param ProviderParams $params default values for
     * - 'title' of the card
     * - 'icon' of the card
     * - 'apply_filters' values from dashboard filters
     *
     * @return array{label: string, icon: string|null, data: list<array{number: mixed, label: mixed, url: string}>}
     */
    public static function nbTicketsActor(
        string $case = "",
        array $params = []
    ): array {
        $DBread = DBConnection::getReadConnection();
        $default_params = [
            'label'         => "",
            'icon'          => null,
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $t_table  = Ticket::getTable();
        $li_table = Ticket_User::getTable();
        $ug_table = User::getTable();
        $n_fields = [
            "$ug_table.firstname as first",
            "$ug_table.realname as second",
            "$ug_table.name as username",
        ];

        $where = [
            "$t_table.is_deleted" => 0,
        ];

        $case_array = explode('_', $case);
        if ($case_array[0] == 'user') {
            $where["$ug_table.is_deleted"]  = 0;
            $params['icon'] ??= User::getIcon();
        } elseif ($case_array[0] == 'group') {
            $li_table = Group_Ticket::getTable();
            $ug_table = Group::getTable();
            $n_fields = [
                "$ug_table.completename as name",
            ];
            $params['icon'] ??= Group::getIcon();
        }

        $type = 0;
        $soption = 0;
        switch ($case) {
            case "user_requester":
                $type     = CommonITILActor::REQUESTER;
                $soption  = 4;
                break;
            case "group_requester":
                $type     = CommonITILActor::REQUESTER;
                $soption  = 71;
                break;
            case "user_observer":
                $type     = CommonITILActor::OBSERVER;
                $soption  = 66;
                break;
            case "group_observer":
                $type     = CommonITILActor::OBSERVER;
                $soption  = 65;
                break;
            case "user_assign":
                $type     = CommonITILActor::ASSIGN;
                $soption  = 5;
                break;
            case "group_assign":
                $type     = CommonITILActor::ASSIGN;
                $soption  = 8;
                break;
        }

        $criteria = array_merge_recursive(
            [
                'SELECT' => array_merge([
                    'COUNT DISTINCT' => "$t_table.id AS nb_tickets",
                    "$ug_table.id as actor_id",
                ], $n_fields),
                'FROM' => $t_table,
                'INNER JOIN' => [
                    $li_table => [
                        'ON' => [
                            $li_table => getForeignKeyFieldForItemType(Ticket::class),
                            $t_table  => 'id',
                            [
                                'AND' => [
                                    "$li_table.type" => $type,
                                ],
                            ],
                        ],
                    ],
                    $ug_table => [
                        'ON' => [
                            $li_table => getForeignKeyFieldForTable($ug_table),
                            $ug_table  => 'id',
                        ],
                    ],
                ],
                'GROUPBY' => "$ug_table.id",
                'ORDER'   => 'nb_tickets DESC',
                'WHERE'   => $where + getEntitiesRestrictCriteria($t_table),
            ],
            Ticket::getCriteriaFromProfile(),
            self::getFiltersCriteria($t_table, $params['apply_filters'])
        );
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');
        $iterator = $DBread->request($criteria);

        $s_params = [
            'criteria' => array_merge(
                [
                    [
                        'link'       => 'AND',
                        'field'      => $soption,
                        'searchtype' => 'equals',
                        'value'      => null,
                    ],
                ],
                self::getSearchFiltersCriteria($t_table, $params['apply_filters'])['criteria'] ?? []
            ),
            'reset' => 'reset',
        ];
        $is_group = ($ug_table === Group::getTable());
        $data = [];
        foreach ($iterator as $result) {
            $s_params['criteria'][0]['value'] = $result['actor_id'];
            $data[] = [
                'number' => $result['nb_tickets'],
                'label'  => $is_group
                    ? ($result['name'] ?? '')
                    : formatUserName($result['actor_id'], $result['username'] ?? '', $result['second'] ?? '', $result['first'] ?? ''),
                'url'    => Ticket::getSearchURL() . "?" . Toolbox::append_params($s_params),
            ];
        }
        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }


    /**
     * get average stats (takeintoaccoutn, solve/close delay, waiting) of ticket by month
     *
     * @param ProviderParams $params default values for
     * - 'title' of the card
     * - 'icon' of the card
     * - 'apply_filters' values from dashboard filters
     *
     * @return array{label: string, icon: string, data: ProviderSeriesData}
     */
    public static function averageTicketTimes(array $params = [])
    {
        $DBread = DBConnection::getReadConnection();
        $default_params = [
            'label'         => "",
            'icon'          => "ti ti-stopwatch",
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $t_table  = Ticket::getTable();
        $criteria = array_merge_recursive(
            [
                'SELECT' => [
                    QueryFunction::dateFormat(new QueryIdentifier('date'), '%Y-%m', 'period'),
                    QueryFunction::avg(new QueryIdentifier('takeintoaccount_delay_stat'), 'avg_takeintoaccount_delay_stat'),
                    QueryFunction::avg(new QueryIdentifier('waiting_duration'), 'avg_waiting_duration'),
                    QueryFunction::avg(new QueryIdentifier('solve_delay_stat'), 'avg_solve_delay_stat'),
                    QueryFunction::avg(new QueryIdentifier('close_delay_stat'), 'close_delay_stat'),
                ],
                'FROM' => $t_table,
                'WHERE' => [
                    'is_deleted' => 0,
                ] + getEntitiesRestrictCriteria($t_table),
                'ORDER' => 'period ASC',
                'GROUP' => ['period'],
            ],
            Ticket::getCriteriaFromProfile(),
            self::getFiltersCriteria($t_table, $params['apply_filters'])
        );
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');
        $iterator = $DBread->request($criteria);

        $data = [
            'labels' => [],
            'series' => [
                [
                    'name' => __("Time to own"),
                    'data' => [],
                ], [
                    'name' => __("Waiting time"),
                    'data' => [],
                ], [
                    'name' => __("Time to resolve"),
                    'data' => [],
                ], [
                    'name' => __("Time to close"),
                    'data' => [],
                ],
            ],
        ];
        foreach ($iterator as $r) {
            $data['labels'][] = $r['period'];
            $tmp = $r;
            unset($tmp['period']);

            $data['series'][0]['data'][] = round($r['avg_takeintoaccount_delay_stat'] / HOUR_TIMESTAMP, 1);
            $data['series'][1]['data'][] = round($r['avg_waiting_duration'] / HOUR_TIMESTAMP, 1);
            $data['series'][2]['data'][] = round($r['avg_solve_delay_stat'] / HOUR_TIMESTAMP, 1);
            $data['series'][3]['data'][] = round($r['close_delay_stat'] / HOUR_TIMESTAMP, 1);
        }

        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }


    /**
     * get multiple count of ticket by status and month
     *
     * @param ProviderParams $params default values for
     * - 'title' of the card
     * - 'icon' of the card
     * - 'apply_filters' values from dashboard filters
     *
     * @return array{label: string, icon: string, data: list<array{number: int, label: string, url: string, color: string}>}
     */
    public static function getTicketSummary(array $params = [])
    {
        $default_params = [
            'label'         => "",
            'icon'          => "",
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $incoming   = self::nbTicketsGeneric('incoming', $params);
        $assigned   = self::nbTicketsGeneric('assigned', $params);
        $waiting    = self::nbTicketsGeneric('waiting', $params);
        $tovalidate = self::nbTicketsGeneric('waiting_validation', $params);
        $closed     = self::nbTicketsGeneric('closed', $params);
        $solved     = self::nbTicketsGeneric('solved', $params);

        return [
            'data'  => [
                [
                    'number' => $incoming['number'],
                    'label'  => __("New"),
                    'url'    => $incoming['url'],
                    'color'  => '#3bc519',
                ], [
                    'number' => $assigned['number'],
                    'label'  => __("Assigned"),
                    'url'    => $assigned['url'],
                    'color'  => '#f1cd29',
                ], [
                    'number' => $waiting['number'],
                    'label'  => __("Pending"),
                    'url'    => $waiting['url'],
                    'color'  => '#f1a129',
                ], [
                    'number' => $tovalidate['number'],
                    'label'  => __("To approve"),
                    'url'    => $tovalidate['url'],
                    'color'  => '#266ae9',
                ], [
                    'number' => $solved['number'],
                    'label'  => __("Solved"),
                    'url'    => $solved['url'],
                    'color'  => '#edc949',
                ], [
                    'number' => $closed['number'],
                    'label'  => __("Closed"),
                    'url'    => $closed['url'],
                    'color'  => '#555555',
                ],
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Count number of computers grouped by their age (based on the warranty
     * start date declared on their financial and administrative information)
     * @param ProviderParams $params
     * @return array{label: string, icon: string, data: list<ProviderEntry>|ProviderNoData}
     */
    public static function computersByAge(array $params = []): array
    {
        $DB = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => Computer::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $c_table = Computer::getTable();
        $i_table = \Infocom::getTable();

        $brackets = [
            'lt1'       => __('< 1 year'),
            'from1to3'  => __('1-3 years'),
            'from3to5'  => __('3-5 years'),
            'gt5'       => __('> 5 years'),
            'undefined' => __('Undefined'),
        ];

        $bracket_case = "CASE
            WHEN $i_table.warranty_date IS NULL THEN 'undefined'
            WHEN $i_table.warranty_date > CURDATE() - INTERVAL 1 YEAR THEN 'lt1'
            WHEN $i_table.warranty_date > CURDATE() - INTERVAL 3 YEAR THEN 'from1to3'
            WHEN $i_table.warranty_date > CURDATE() - INTERVAL 5 YEAR THEN 'from3to5'
            ELSE 'gt5'
        END";

        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $criteria = array_merge_recursive(
            [
                'SELECT'    => [
                    new QueryExpression("$bracket_case AS age_bracket"),
                    'COUNT DISTINCT' => "$c_table.id AS cpt",
                ],
                'FROM'      => $c_table,
                'LEFT JOIN' => [
                    $i_table => [
                        'ON' => [
                            $i_table => 'items_id',
                            $c_table => 'id',
                            [
                                'AND' => [
                                    "$i_table.itemtype" => Computer::class,
                                ],
                            ],
                        ],
                    ],
                ],
                'WHERE'     => [
                    "$c_table.is_deleted"  => 0,
                    "$c_table.is_template" => 0,
                ] + getEntitiesRestrictCriteria($c_table, '', '', true),
                'GROUPBY'   => 'age_bracket',
            ],
            self::getFiltersCriteria($c_table, $params['apply_filters'])
        );
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');
        $iterator = $DB->request($criteria);

        $search_criteria = self::getSearchFiltersCriteria($c_table, $params['apply_filters'])['criteria'] ?? [];
        $url = Computer::getSearchURL();

        $data = [];
        foreach ($iterator as $result) {
            $bracket = $result['age_bracket'];

            $data[] = [
                'number' => $result['cpt'],
                'label'  => $brackets[$bracket] ?? $bracket,
                'url'    => $url . (str_contains($url, '?') ? '&' : '?') . Toolbox::append_params([
                    'criteria' => $search_criteria,
                    'reset'    => 'reset',
                ]),
            ];
        }

        if (count($data) === 0) {
            $data = [
                'nodata' => true,
            ];
        }

        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Count computers grouped by their number of connected monitors.
     * Only the monitors the user can see are counted (not deleted, not templates, in the active entities),
     * computers without any monitor are counted in the "0 monitor" entry.
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function computersByMonitorsNumber(array $params = []): array
    {
        $db = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => Monitor::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $no_data = [
            'data'  => [
                'nodata' => true,
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];

        if (!Computer::canView() || !Monitor::canView()) {
            return $no_data;
        }

        $c_table          = Computer::getTable();
        $monitor_table    = Monitor::getTable();
        $connection_table = Asset_PeripheralAsset::getTable();
        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        // Monitors are counted in a subquery, so that the joins added by the filters can't count them several times
        $computers_criteria = array_merge_recursive(
            [
                'DISTINCT' => true,
                'SELECT'   => [
                    "$c_table.id",
                    new QuerySubQuery([
                        'COUNT'      => 'cpt',
                        'FROM'       => $connection_table,
                        'INNER JOIN' => [
                            $monitor_table => [
                                'ON' => [
                                    $monitor_table    => 'id',
                                    $connection_table => 'items_id_peripheral',
                                ],
                            ],
                        ],
                        'WHERE'      => [
                            "$connection_table.itemtype_asset"      => Computer::class,
                            "$connection_table.items_id_asset"      => new QueryIdentifier("$c_table.id"),
                            "$connection_table.itemtype_peripheral" => Monitor::class,
                            "$connection_table.is_deleted"          => 0,
                            "$monitor_table.is_deleted"             => 0,
                            "$monitor_table.is_template"            => 0,
                        ] + getEntitiesRestrictCriteria($monitor_table, '', '', true),
                    ], 'nb_monitors'),
                ],
                'FROM'     => $c_table,
                'WHERE'    => [
                    "$c_table.is_deleted"  => 0,
                    "$c_table.is_template" => 0,
                ] + getEntitiesRestrictCriteria($c_table, '', '', true),
            ],
            self::getFiltersCriteria($c_table, $params['apply_filters'])
        );

        $criteria = [
            'SELECT'  => ['computer_monitors.nb_monitors'],
            'COUNT'   => 'cpt',
            'FROM'    => new QuerySubQuery($computers_criteria, 'computer_monitors'),
            'GROUPBY' => ['computer_monitors.nb_monitors'],
        ];

        $counts = [];
        foreach ($db->request($criteria) as $result) {
            $counts[(int) $result['nb_monitors']] = (int) $result['cpt'];
        }
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

        if (count($counts) === 0) {
            return $no_data;
        }

        // Fill the missing numbers of monitors, so the bars stay in order without gaps
        $data = [];
        for ($nb_monitors = 0; $nb_monitors <= max(array_keys($counts)); $nb_monitors++) {
            $data[] = [
                'number' => $counts[$nb_monitors] ?? 0,
                'label'  => sprintf(_n('%d monitor', '%d monitors', $nb_monitors), $nb_monitors),
                'url'    => '',
            ];
        }

        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Count tickets grouped by the number of times their assigned group changed.
     * The changes are read from the ticket history: each assigned group added after the first one
     * is a change. Tickets that never had an assigned group are not counted.
     * As it is built from the history, the right to read the history is required.
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function ticketsByAssignedGroupChanges(array $params = []): array
    {
        $db = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => Group::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $no_data = [
            'data'  => [
                'nodata' => true,
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];

        $visibility_criteria = self::getTicketVisibilityCriteria();
        if ($visibility_criteria === null || !Log::canView()) {
            return $no_data;
        }

        $ticket_table = Ticket::getTable();
        $log_table    = Log::getTable();
        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        // Group additions are counted in a subquery, so that the joins added by the visibility and the filters can't count them several times
        $tickets_criteria = array_merge_recursive(
            [
                'DISTINCT' => true,
                'SELECT'   => [
                    "$ticket_table.id",
                    new QuerySubQuery([
                        'COUNT'  => 'cpt',
                        'FROM'   => $log_table,
                        'WHERE'  => [
                            "$log_table.itemtype"         => Ticket::class,
                            "$log_table.items_id"         => new QueryIdentifier("$ticket_table.id"),
                            "$log_table.itemtype_link"    => Group::class,
                            "$log_table.linked_action"    => Log::HISTORY_ADD_RELATION,
                            // Assigned group, see CommonITILActor::getForceLogOption(): requester and observer groups have their own option
                            "$log_table.id_search_option" => 8,
                        ],
                    ], 'nb_added_groups'),
                ],
                'FROM'     => $ticket_table,
                'WHERE'    => [
                    "$ticket_table.is_deleted" => 0,
                ] + getEntitiesRestrictCriteria($ticket_table),
            ],
            $visibility_criteria,
            self::getFiltersCriteria($ticket_table, $params['apply_filters'])
        );

        $criteria = [
            'SELECT'  => ['ticket_groups.nb_added_groups'],
            'COUNT'   => 'cpt',
            'FROM'    => new QuerySubQuery($tickets_criteria, 'ticket_groups'),
            'WHERE'   => ['ticket_groups.nb_added_groups' => ['>', 0]],
            'GROUPBY' => ['ticket_groups.nb_added_groups'],
        ];

        $counts = [];
        foreach ($db->request($criteria) as $result) {
            $counts[(int) $result['nb_added_groups'] - 1] = (int) $result['cpt'];
        }
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

        if (count($counts) === 0) {
            return $no_data;
        }

        // Fill the missing numbers of changes, so the bars stay in order without gaps
        $data = [];
        for ($nb_changes = 0; $nb_changes <= max(array_keys($counts)); $nb_changes++) {
            $data[] = [
                'number' => $counts[$nb_changes] ?? 0,
                'label'  => sprintf(_n('%d change', '%d changes', $nb_changes), $nb_changes),
                'url'    => '',
            ];
        }

        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * Count computers grouped by the version of their inventory agent.
     * Computers without agent are not counted.
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function computersByAgentVersion(array $params = []): array
    {
        $db = DBConnection::getReadConnection();

        $default_params = [
            'label'         => "",
            'icon'          => Agent::getIcon(),
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $no_data = [
            'data'  => [
                'nodata' => true,
            ],
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];

        if (!Computer::canView() || !Agent::canView()) {
            return $no_data;
        }

        $c_table     = Computer::getTable();
        $agent_table = Agent::getTable();
        Profiler::getInstance()->start(__METHOD__ . ' build SQL criteria');
        $criteria = array_merge_recursive(
            [
                'SELECT'     => [
                    "$agent_table.version",
                    'COUNT DISTINCT' => "$c_table.id AS cpt",
                ],
                'FROM'       => $c_table,
                'INNER JOIN' => [
                    $agent_table => [
                        'ON' => [
                            $agent_table => 'items_id',
                            $c_table     => 'id',
                            [
                                'AND' => [
                                    "$agent_table.itemtype" => Computer::class,
                                ],
                            ],
                        ],
                    ],
                ],
                'WHERE'      => [
                    "$c_table.is_deleted"  => 0,
                    "$c_table.is_template" => 0,
                ] + getEntitiesRestrictCriteria($c_table, '', '', true),
                'GROUPBY'    => ["$agent_table.version"],
            ],
            self::getFiltersCriteria($c_table, $params['apply_filters'])
        );

        $counts = [];
        foreach ($db->request($criteria) as $result) {
            $version          = (string) ($result['version'] ?? '');
            $counts[$version] = ($counts[$version] ?? 0) + (int) $result['cpt'];
        }
        Profiler::getInstance()->stop(__METHOD__ . ' build SQL criteria');

        if (count($counts) === 0) {
            return $no_data;
        }

        // Biggest counts first, then the most recent versions first
        $versions = array_keys($counts);
        usort(
            $versions,
            static fn(int|string $a, int|string $b): int => ($counts[$b] <=> $counts[$a]) ?: version_compare((string) $b, (string) $a)
        );

        $search_criteria = self::getSearchFiltersCriteria($c_table, $params['apply_filters'])['criteria'] ?? [];
        // Some filters may be searched with OR criteria, they are grouped so they can't bypass the other criteria
        if (count($search_criteria) > 0) {
            $search_criteria = [['link' => 'AND', 'criteria' => $search_criteria]];
        }
        $url = Computer::getSearchURL();

        $data = [];
        foreach ($versions as $version) {
            $version = (string) $version;
            $data[] = [
                'number' => $counts[$version],
                'label'  => $version !== '' ? $version : __('None'),
                'url'    => $url . (str_contains($url, '?') ? '&' : '?') . Toolbox::append_params([
                    'criteria' => array_merge([
                        [
                            'link'       => 'AND',
                            'field'      => 903, // agent version
                            'searchtype' => 'contains',
                            'value'      => '^' . $version . '$',
                        ],
                    ], $search_criteria),
                    'reset'    => 'reset',
                ]),
            ];
        }

        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $params['icon'],
        ];
    }

    /**
     * @return array{0: string, 1: string} start (inclusive) and end (exclusive) dates of the month
     */
    public static function formatMonthyearDates(string $monthyear): array
    {
        $rawdate = explode('-', $monthyear);
        $year    = (int) $rawdate[0];
        $month   = (int) $rawdate[1];
        $monthtime = mktime(0, 0, 0, $month, 1, $year);

        $start_day = date("Y-m-d H:i:s", strtotime("first day of this month", $monthtime));
        $end_day   = date("Y-m-d H:i:s", strtotime("first day of next month", $monthtime));

        return [$start_day, $end_day];
    }

    /**
     * Get search criteria based on given filters.
     *
     * @param string $table                     Related itemtype table.
     * @param array<string, mixed> $apply_filters Dashboard filters.
     * @param bool $default_criteria_on_empty   Return default criteria if filters are not producing any criteria.
     *
     * @return array{criteria: array<int, array<string, mixed>>} An array containing a `criteria` key that contains search criteria.
     *
     * @FIXME Remove `criteria` key encapsulation. It cannot be done in 10.0 as some plugins are relying on current signature.
     */
    final public static function getSearchFiltersCriteria(string $table = "", array $apply_filters = [], bool $default_criteria_on_empty = false)
    {
        $s_criteria = [];
        Profiler::getInstance()->start(__METHOD__);
        $filters = Filter::getRegisteredFilterClasses();

        foreach ($filters as $filter) {
            if (!$filter::canBeApplied($table) || !array_key_exists($filter::getId(), $apply_filters)) {
                continue;
            }
            $filter_criteria = $filter::getSearchCriteria($table, $apply_filters[$filter::getId()]);
            array_push($s_criteria, ...$filter_criteria);
        }

        $itemtype = getItemTypeForTable($table);
        if ($itemtype !== null && is_a($itemtype, CommonDBTM::class, true) && $default_criteria_on_empty === true && count($s_criteria) === 0) {
            $s_criteria = QueryBuilder::getDefaultCriteria($itemtype);
        }

        Profiler::getInstance()->stop(__METHOD__);
        return ['criteria' => $s_criteria];
    }

    /**
     * Extracts an actor filter's resolved ids (e.g. selected group ids) so a
     * provider can restrict its own GROUP BY, not just gate ticket inclusion.
     * Also unsets the filter from $apply_filters to avoid a redundant join later.
     *
     * @param array<string, mixed> $apply_filters
     *
     * @return int[]|null
     */
    private static function extractActorFilterIds(
        string $filter_class,
        string $where_key,
        string $table,
        array &$apply_filters
    ): ?array {
        $value = $apply_filters[$filter_class::getId()] ?? null;
        unset($apply_filters[$filter_class::getId()]);

        $ids = $value !== null ? ($filter_class::getCriteria($table, $value)['WHERE'][$where_key] ?? null) : null;

        return $ids === null ? null : (array) $ids;
    }

    /**
     * @param string $table
     * @param array<string, mixed> $apply_filters
     *
     * @return array<string, mixed>
     */
    public static function getFiltersCriteria(string $table = "", array $apply_filters = [])
    {
        $where = [];
        $join  = [];

        $filters = Filter::getRegisteredFilterClasses();

        foreach ($filters as $filter) {
            if (!$filter::canBeApplied($table) || !array_key_exists($filter::getId(), $apply_filters)) {
                continue;
            }
            $filter_criteria = $filter::getCriteria($table, $apply_filters[$filter::getId()]);
            if (isset($filter_criteria['WHERE'])) {
                $where = array_merge($where, $filter_criteria['WHERE']);
            }
            if (isset($filter_criteria['JOIN'])) {
                $join = array_merge($join, $filter_criteria['JOIN']);
            }
        }

        $criteria = [];
        if (count($where)) {
            $criteria['WHERE'] = $where;
        }
        if (count($join)) {
            $criteria['LEFT JOIN'] = $join;
        }

        return $criteria;
    }
}
