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

namespace Glpi\Api\HL\Controller;

use Appliance;
use Budget;
use Cable;
use Calendar;
use Certificate;
use Change;
use Change_Change;
use Change_Item;
use Change_Problem;
use Change_Ticket;
use ChangeCost;
use ChangeSatisfaction;
use ChangeTask;
use ChangeTemplate;
use ChangeValidation;
use Cluster;
use CommonDBTM;
use CommonITILActor;
use CommonITILObject;
use CommonITILTask;
use CommonITILValidation;
use Computer;
use Database;
use DatabaseInstance;
use DCRoom;
use Document_Item;
use Domain;
use DomainRecord;
use Enclosure;
use Entity;
use Glpi\Api\HL\Doc as Doc;
use Glpi\Api\HL\Doc\SchemaReference;
use Glpi\Api\HL\FileUpload\FileManager;
use Glpi\Api\HL\Middleware\ResultFormatterMiddleware;
use Glpi\Api\HL\ResourceAccessor;
use Glpi\Api\HL\RightConditionNotMetException;
use Glpi\Api\HL\Route;
use Glpi\Api\HL\RouteVersion;
use Glpi\Api\HL\Schemas;
use Glpi\Api\HL\Search;
use Glpi\Asset\Asset;
use Glpi\Http\JSONResponse;
use Glpi\Http\Request;
use Glpi\Http\Response;
use Glpi\Team\Team;
use GraphQL\Deferred;
use GraphQL\Type\Definition\ResolveInfo;
use Group;
use InvalidArgumentException;
use Item_DeviceSimcard;
use Item_Problem;
use Item_Ticket;
use ITILCategory;
use ITILFollowup;
use ITILFollowupTemplate;
use ITILReminder;
use ITILSolution;
use Line;
use Location;
use Monitor;
use NetworkEquipment;
use OLA;
use OlaLevel;
use PassiveDCEquipment;
use PDU;
use PendingReason;
use PendingReason_Item;
use Peripheral;
use Phone;
use Planning;
use PlanningEventCategory;
use PlanningExternalEvent;
use PlanningExternalEventTemplate;
use PlanningRecall;
use Printer;
use Problem;
use Problem_Problem;
use Problem_Ticket;
use ProblemCost;
use ProblemTask;
use ProblemTemplate;
use Profile;
use Rack;
use RecurrentChange;
use RequestType;
use RuntimeException;
use Safe\Exceptions\JsonException;
use Session;
use SLA;
use SlaLevel;
use Software;
use SoftwareLicense;
use SolutionTemplate;
use SolutionType;
use stdClass;
use TaskCategory;
use Ticket;
use Ticket_Ticket;
use TicketCost;
use TicketRecurrent;
use TicketSatisfaction;
use TicketTask;
use TicketTemplate;
use TicketValidation;
use User;

use function Safe\json_decode;

#[Route(path: '/Assistance', requirements: [
    'itemtype' => 'Ticket|Change|Problem',
    'id' => '\d+',
], tags: ['Assistance'])]
#[Doc\Route(
    parameters: [
        new Doc\Parameter(
            name: 'itemtype',
            schema: new Doc\Schema(type: Doc\Schema::TYPE_STRING, enum: [Ticket::class, Change::class, Problem::class]),
            location: Doc\Parameter::LOCATION_PATH,
        ),
        new Doc\Parameter(
            name: 'id',
            schema: new Doc\Schema(type: Doc\Schema::TYPE_INTEGER),
            location: Doc\Parameter::LOCATION_PATH,
        ),
    ]
)]
final class ITILController extends AbstractController
{
    use CRUDControllerTrait;

    public static function getRawKnownSchemas(): array
    {
        $schemas = [];

        $common_itiltemplate_properties = [
            'id' => [
                'type' => Doc\Schema::TYPE_INTEGER,
                'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                'readOnly' => true,
            ],
            'name' => ['type' => Doc\Schema::TYPE_STRING],
            'comment' => ['type' => Doc\Schema::TYPE_STRING],
            'entity' => self::getDropdownTypeSchema(class: Entity::class, full_schema: 'Entity'),
            'is_recursive' => ['type' => Doc\Schema::TYPE_BOOLEAN],
        ];
        $schemas['TicketTemplate'] = [
            'x-version-introduced' => '2.0',
            'x-itemtype' => TicketTemplate::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => $common_itiltemplate_properties,
        ];
        $schemas['ChangeTemplate'] = [
            'x-version-introduced' => '2.0',
            'x-itemtype' => ChangeTemplate::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => $common_itiltemplate_properties,
        ];
        $schemas['ProblemTemplate'] = [
            'x-version-introduced' => '2.0',
            'x-itemtype' => ProblemTemplate::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => $common_itiltemplate_properties,
        ];

        // U/I/P Values Description
        $uip_description = <<<EOT
            - 1: Very Low
            - 2: Low
            - 3: Medium
            - 4: High
            - 5: Very High
            EOT;

        $base_schema = [
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'name' => ['type' => Doc\Schema::TYPE_STRING],
                'content' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_HTML,
                    'x-supports-mentions' => true,
                ],
                'user_recipient' => self::getDropdownTypeSchema(class: User::class, field: 'users_id_recipient', full_schema: 'User', params: ['x-version-introduced' => '2.1.0']),
                'user_editor' => self::getDropdownTypeSchema(class: User::class, field: 'users_id_lastupdater', full_schema: 'User', params: ['x-version-introduced' => '2.1.0']),
                'is_deleted' => ['type' => Doc\Schema::TYPE_BOOLEAN],
                'category' => self::getDropdownTypeSchema(class: ITILCategory::class, full_schema: 'ITILCategory'),
                'location' => self::getDropdownTypeSchema(class: Location::class, full_schema: 'Location'),
                'urgency' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [1, 2, 3, 4, 5],
                    'description' => $uip_description,
                ],
                'impact' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [1, 2, 3, 4, 5],
                    'description' => $uip_description,
                ],
                'priority' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [1, 2, 3, 4, 5],
                    'description' => $uip_description,
                ],
                'actiontime' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'readOnly' => true,
                ],
                'begin_waiting_date' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_STRING,
                    'readOnly' => true,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                ],
                'waiting_duration' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'readOnly' => true,
                    'description' => 'Total waiting duration in seconds',
                ],
                'resolution_duration' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'readOnly' => true,
                    'x-field' => 'solve_delay_stat',
                    'description' => 'Total resolution duration in seconds',
                ],
                'close_duration' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'readOnly' => true,
                    'x-field' => 'close_delay_stat',
                    'description' => 'Total close duration in seconds',
                ],
                'resolution_date' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'time_to_resolve',
                ],
                'date_creation' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_DATE_TIME],
                'date_mod' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_DATE_TIME],
                'date' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_DATE_TIME],
                'date_solve' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'solvedate',
                ],
                'date_close' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'closedate',
                ],
            ],
        ];

        $schemas['TeamMember'] = [
            'x-version-introduced' => '2.0',
            'type' => Doc\Schema::TYPE_OBJECT,
            'description' => 'The valid types and roles depend on the type of the item they are being added to',
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'name' => ['type' => Doc\Schema::TYPE_STRING],
                'type' => ['type' => Doc\Schema::TYPE_STRING],
                'role' => ['type' => Doc\Schema::TYPE_STRING],
            ],
        ];

        $itil_types = [Ticket::class, Change::class, Problem::class];

        foreach ($itil_types as $itil_type) {
            $schemas[$itil_type] = $base_schema;
            $schemas[$itil_type]['x-version-introduced'] = '2.0';

            $schemas[$itil_type]['x-rights-conditions'] = [
                'read' => static function () use ($itil_type) {
                    if (Session::haveRight($itil_type::$rightname, CommonITILObject::READALL)) {
                        return true; // Can see all. No extra SQL conditions needed.
                    }

                    if ($itil_type !== Ticket::class) {
                        if (Session::haveRight($itil_type::$rightname, CommonITILObject::READMY)) {
                            $item = new $itil_type();
                            $group_table = $item->grouplinkclass::getTable();
                            $user_table = $item->userlinkclass::getTable();
                            $criteria = [
                                'LEFT JOIN' => [
                                    $user_table => [
                                        'ON' => [
                                            $user_table => $itil_type::getForeignKeyField(),
                                            '_' => 'id',
                                        ],
                                    ],
                                ],
                                'WHERE' => [
                                    'OR' => [
                                        '_.users_id_recipient' => Session::getLoginUserID(),
                                        $user_table . '.users_id' => Session::getLoginUserID(),
                                    ],
                                ],
                            ];

                            if (!empty($_SESSION['glpigroups'])) {
                                $criteria['LEFT JOIN'][$group_table] = [
                                    'ON' => [
                                        $group_table => $itil_type::getForeignKeyField(),
                                        '_' => 'id',
                                    ],
                                ];
                                $criteria['WHERE']['OR'][$group_table . '.groups_id'] = $_SESSION['glpigroups'];
                            }
                            return $criteria;
                        }
                    } else {
                        // Tickets have expanded permissions
                        $criteria = [
                            'LEFT JOIN' => [
                                'glpi_tickets_users' => [
                                    'ON' => [
                                        'glpi_tickets_users' => Ticket::getForeignKeyField(),
                                        '_' => 'id',
                                    ],
                                ],
                                'glpi_groups_tickets' => [
                                    'ON' => [
                                        'glpi_groups_tickets' => Ticket::getForeignKeyField(),
                                        '_' => 'id',
                                    ],
                                ],
                            ],
                            'WHERE' => ['OR' => []],
                        ];
                        if (Session::haveRight(Ticket::$rightname, CommonITILObject::READMY)) {
                            // Permission to see tickets as direct requester, observer or writer
                            $criteria['WHERE']['OR'][] = [
                                '_.users_id_recipient' => Session::getLoginUserID(),
                            ];
                            $criteria['WHERE']['OR'][] = [
                                'AND' => [
                                    'glpi_tickets_users' . '.users_id' => Session::getLoginUserID(),
                                    'glpi_tickets_users' . '.type' => [CommonITILActor::REQUESTER, CommonITILActor::OBSERVER],
                                ],
                            ];
                        }
                        if (!empty($_SESSION['glpigroups']) && Session::haveRight(Ticket::$rightname, Ticket::READGROUP)) {
                            // Permission to see tickets as requester or observer group member
                            $criteria['WHERE']['OR'][] = [
                                'AND' => [
                                    'glpi_groups_tickets.groups_id' => $_SESSION['glpigroups'],
                                    'glpi_groups_tickets.type' => [CommonITILActor::REQUESTER, CommonITILActor::OBSERVER],
                                ],
                            ];
                        }

                        if (Session::haveRight(Ticket::$rightname, Ticket::OWN) || Session::haveRight(Ticket::$rightname, Ticket::READASSIGN)) {
                            $criteria['WHERE']['OR'][] = [
                                'AND' => [
                                    'glpi_tickets_users' . '.users_id' => Session::getLoginUserID(),
                                    'glpi_tickets_users' . '.type' => CommonITILActor::ASSIGN,
                                ],
                            ];
                        }
                        if (Session::haveRight(Ticket::$rightname, Ticket::READASSIGN)) {
                            $criteria['WHERE']['OR'][] = [
                                'AND' => [
                                    'glpi_groups_tickets.groups_id' => $_SESSION['glpigroups'],
                                    'glpi_groups_tickets.type' => CommonITILActor::ASSIGN,
                                ],
                            ];
                        }
                        if (Session::haveRight(Ticket::$rightname, Ticket::READNEWTICKET)) {
                            $criteria['WHERE']['OR'][] = [
                                '_.status' => CommonITILObject::INCOMING,
                            ];
                        }

                        if (
                            Session::haveRightsOr(
                                'ticketvalidation',
                                [TicketValidation::VALIDATEINCIDENT,
                                    TicketValidation::VALIDATEREQUEST,
                                ]
                            )
                        ) {
                            $criteria['OR'][] = [
                                'AND' => [
                                    "glpi_ticketvalidations.itemtype_target" => User::class,
                                    "glpi_ticketvalidations.items_id_target" => Session::getLoginUserID(),
                                ],
                            ];
                            if (count($_SESSION['glpigroups'])) {
                                $criteria['OR'][] = [
                                    'AND' => [
                                        "glpi_ticketvalidations.itemtype_target" => Group::class,
                                        "glpi_ticketvalidations.items_id_target" => $_SESSION['glpigroups'],
                                    ],
                                ];
                            }
                        }
                        return empty($criteria['WHERE']['OR']) ? false : $criteria;
                    }
                    return false; // Cannot see anything.
                },
            ];

            if ($itil_type === Ticket::class) {
                $schemas[$itil_type]['properties']['type'] = [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [Ticket::INCIDENT_TYPE, Ticket::DEMAND_TYPE],
                    'description' => <<<EOT
                        The type of the ticket.
                        - 1: Incident
                        - 2: Request
                        EOT,
                ];
                $schemas[$itil_type]['properties']['external_id'] = [
                    'x-field' => 'externalid',
                    'type' => Doc\Schema::TYPE_STRING,
                ];
                $schemas[$itil_type]['properties']['request_type'] = self::getDropdownTypeSchema(class: RequestType::class, full_schema: 'RequestType');

                // SLA/OLA Properties
                $schemas[$itil_type]['properties']['take_into_account_date'] = [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'takeintoaccountdate',
                ];
                $schemas[$itil_type]['properties']['take_into_account_duration'] = [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'readOnly' => true,
                    'description' => 'Total take into account duration in seconds',
                    'x-field' => 'takeintoaccount_delay_stat',
                ];
                $schemas[$itil_type]['properties']['sla_ttr'] = self::getDropdownTypeSchema(class: SLA::class, field: 'slas_id_ttr', full_schema: 'SLA', params: ['x-version-introduced' => '2.1.0']);
                $schemas[$itil_type]['properties']['sla_tto'] = self::getDropdownTypeSchema(class: SLA::class, field: 'slas_id_tto', full_schema: 'SLA', params: ['x-version-introduced' => '2.1.0']);
                $schemas[$itil_type]['properties']['ola_ttr'] = self::getDropdownTypeSchema(class: OLA::class, field: 'olas_id_ttr', full_schema: 'OLA', params: ['x-version-introduced' => '2.1.0']);
                $schemas[$itil_type]['properties']['ola_tto'] = self::getDropdownTypeSchema(class: OLA::class, field: 'olas_id_tto', full_schema: 'OLA', params: ['x-version-introduced' => '2.1.0']);
                $schemas[$itil_type]['properties']['sla_level_ttr'] = self::getDropdownTypeSchema(class: SlaLevel::class, field: 'slalevels_id_ttr', full_schema: 'SLALevel', params: ['x-version-introduced' => '2.1.0']);
                $schemas[$itil_type]['properties']['ola_level_ttr'] = self::getDropdownTypeSchema(class: OlaLevel::class, field: 'olalevels_id_ttr', full_schema: 'OLALevel', params: ['x-version-introduced' => '2.1.0']);
                $schemas[$itil_type]['properties']['sla_waiting_duration'] = [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'readOnly' => true,
                    'description' => 'Total SLA waiting duration in seconds',
                ];
                $schemas[$itil_type]['properties']['ola_waiting_duration'] = [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'readOnly' => true,
                    'description' => 'Total OLA waiting duration in seconds',
                ];
                $schemas[$itil_type]['properties']['ola_ttr_begin_date'] = [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_STRING,
                    'readOnly' => true,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                ];
                $schemas[$itil_type]['properties']['ola_tto_begin_date'] = [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_STRING,
                    'readOnly' => true,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                ];
                $schemas[$itil_type]['properties']['internal_resolution_date'] = [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'internal_time_to_resolve',
                ];
                $schemas[$itil_type]['properties']['internal_take_into_account_date'] = [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'internal_time_to_own',
                ];
            }
            if ($itil_type === Ticket::class || $itil_type === Change::class) {
                $schemas[$itil_type]['properties']['global_validation'] = [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [
                        CommonITILValidation::NONE,
                        CommonITILValidation::WAITING,
                        CommonITILValidation::ACCEPTED,
                        CommonITILValidation::REFUSED,
                    ],
                    'description' => <<<EOT
                        The global status of the validation.
                        - 1: None
                        - 2: Waiting
                        - 3: Accepted
                        - 4: Refused
                        EOT,
                ];
            }
            $schemas[$itil_type]['x-itemtype'] = $itil_type;
            $status_description = '';
            foreach ($itil_type::getAllStatusArray() as $status => $status_name) {
                $status_description .= "- $status: $status_name\n";
            }
            $schemas[$itil_type]['properties']['status'] = [
                'type' => Doc\Schema::TYPE_OBJECT,
                'properties' => [
                    'id' => [
                        'x-field' => 'status',
                        'type' => Doc\Schema::TYPE_INTEGER,
                        'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                        'enum' => array_keys($itil_type::getAllStatusArray()),
                        'description' => $status_description,
                    ],
                    'name' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'x-mapped-from' => 'status.id',
                        // The x-mapper property indicates this property is calculated.
                        // The mapper callable gets the value of the x-mapped-from field (id in this case) and returns the name.
                        'x-mapper' => static fn($v) => $itil_type::getStatus($v),
                        'readOnly' => true,
                    ],
                ],
            ];
            $schemas[$itil_type]['properties']['entity'] = self::getDropdownTypeSchema(class: Entity::class, full_schema: 'Entity');
            // Add completename field
            $schemas[$itil_type]['properties']['entity']['properties']['completename'] = ['type' => Doc\Schema::TYPE_STRING];

            $schemas[$itil_type]['properties']['team'] = [
                'type' => Doc\Schema::TYPE_ARRAY,
                'items' => [
                    'x-mapped-from' => 'id',
                    'x-mapper' => function ($v) use ($itil_type) {
                        $item = $itil_type::getById($v);
                        if ($item) {
                            return self::getCleanTeam($item);
                        }
                        return [];
                    },
                    'type' => Doc\Schema::TYPE_OBJECT,
                    'properties' => $schemas['TeamMember']['properties'],
                    'x-full-schema' => 'TeamMember',
                ],
            ];

            $cost_type = match ($itil_type) {
                Ticket::class => TicketCost::class,
                Change::class => ChangeCost::class,
                Problem::class => ProblemCost::class,
            };
            $schemas[$itil_type]['properties']['costs'] = self::getChildrenTypeSchema(
                parent_class: $itil_type,
                class: $cost_type,
                name_field: null,
                full_schema: $cost_type,
                params: ['x-version-introduced' => '2.3.0']
            );

            $associated_item_type = match ($itil_type) {
                Ticket::class => Item_Ticket::class,
                Change::class => Change_Item::class,
                Problem::class => Item_Problem::class,
            };
            $schemas[$itil_type]['properties']['associated_items'] = self::getChildrenTypeSchema(
                parent_class: $itil_type,
                class: $associated_item_type,
                full_schema: 'Assistance_AssociatedItem',
                graphql_only: true,
                params: [
                    'x-version-introduced' => '2.4.0',
                    'x-graphql-resolver' => [self::class, 'graphQLResolveAssociatedItems'],
                ]
            );
        }

        $timeline_position_enum = [
            CommonITILObject::NO_TIMELINE,
            CommonITILObject::TIMELINE_NOTSET,
            CommonITILObject::TIMELINE_LEFT,
            CommonITILObject::TIMELINE_MIDLEFT,
            CommonITILObject::TIMELINE_MIDRIGHT,
            CommonITILObject::TIMELINE_RIGHT,
        ];
        $timeline_position_description = <<<EOT
            The position in the timeline.
            - 0: No timeline
            - 1: Not set
            - 2: Left
            - 3: Mid left
            - 4: Mid right
            - 5: Right
            EOT;

        $base_task_schema = [
            'type' => Doc\Schema::TYPE_OBJECT,
            'x-rights-conditions' => [ // Object-level extra permissions
                'read' => static function () {
                    if (!Session::haveRight(CommonITILTask::$rightname, CommonITILTask::SEEPRIVATE)) {
                        return [
                            'WHERE' => [
                                'OR' => [
                                    'is_private' => 0,
                                    'users_id' => Session::getLoginUserID(),
                                ],
                            ],
                        ];
                    }
                    return true; // Allow reading by default. No extra SQL conditions needed.
                },
            ],
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'uuid' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::PATTERN_UUIDV4,
                    'readOnly' => true,
                ],
                'content' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_HTML,
                    'x-supports-mentions' => true,
                ],
                'is_private' => ['type' => Doc\Schema::TYPE_BOOLEAN],
                'user' => self::getDropdownTypeSchema(class: User::class, full_schema: 'User'),
                'user_editor' => self::getDropdownTypeSchema(class: User::class, field: 'users_id_editor', full_schema: 'User'),
                'user_tech' => self::getDropdownTypeSchema(class: User::class, field: 'users_id_tech', full_schema: 'User', params: ['x-version-introduced' => '2.1.0']),
                'group_tech' => self::getDropdownTypeSchema(class: Group::class, field: 'groups_id_tech', full_schema: 'Group', params: ['x-version-introduced' => '2.1.0']),
                'date' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                ],
                'date_creation' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                ],
                'date_mod' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                ],
                'duration' => ['type' => Doc\Schema::TYPE_INTEGER, 'x-field' => 'actiontime'],
                'planned_begin' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'begin',
                ],
                'planned_end' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'end',
                ],
                'state' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [
                        Planning::INFO,
                        Planning::TODO,
                        Planning::DONE,
                    ],
                    'description' => <<<EOT
                        The state of the task.
                        - 0: Information
                        - 1: To do
                        - 2: Done
                        EOT,
                ],
                'category' => self::getDropdownTypeSchema(class: TaskCategory::class, full_schema: 'TaskCategory'),
                'timeline_position' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_NUMBER,
                    'enum' => $timeline_position_enum,
                    'description' => $timeline_position_description,
                ],
                'file' => [
                    'type' => Doc\Schema::TYPE_ARRAY,
                    'x-version-introduced' => '2.4.0',
                    'items' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'format' => Doc\Schema::FORMAT_STRING_BINARY,
                        'writeOnly' => true,
                        'x-input-field' => '_filename',
                        'x-file-upload-options' => self::getDefaultFileUploadOptions(FileManager::UPLOAD_AS_DOCUMENT),
                    ],
                ],
            ],
        ];

        $schemas['TicketTask'] = $base_task_schema;
        $schemas['TicketTask']['x-version-introduced'] = '2.0';
        $schemas['TicketTask']['x-itemtype'] = TicketTask::class;
        $schemas['TicketTask']['properties'][Ticket::getForeignKeyField()] = ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT64];
        $schemas['TicketTask']['properties']['source_item_id'] = [
            'x-version-introduced' => '2.1.0',
            'type' => Doc\Schema::TYPE_INTEGER,
            'format' => Doc\Schema::FORMAT_INTEGER_INT64,
            'x-field' => 'sourceitems_id',
        ];
        $schemas['TicketTask']['properties']['source_of_item_id'] = [
            'x-version-introduced' => '2.1.0',
            'type' => Doc\Schema::TYPE_INTEGER,
            'format' => Doc\Schema::FORMAT_INTEGER_INT64,
            'x-field' => 'sourceof_items_id',
        ];

        $schemas['ChangeTask'] = $base_task_schema;
        $schemas['ChangeTask']['x-version-introduced'] = '2.0';
        $schemas['ChangeTask']['x-itemtype'] = ChangeTask::class;
        $schemas['ChangeTask']['properties'][Change::getForeignKeyField()] = ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT64];

        $schemas['ProblemTask'] = $base_task_schema;
        $schemas['ProblemTask']['x-version-introduced'] = '2.0';
        $schemas['ProblemTask']['x-itemtype'] = ProblemTask::class;
        $schemas['ProblemTask']['properties'][Problem::getForeignKeyField()] = ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT64];

        $schemas['Followup'] = [
            'x-version-introduced' => '2.0',
            'x-itemtype' => ITILFollowup::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'x-rights-conditions' => [ // Object-level extra permissions
                'read' => static function () {
                    if (!Session::haveRight(ITILFollowup::$rightname, ITILFollowup::SEEPRIVATE)) {
                        return [
                            'WHERE' => [
                                'OR' => [
                                    'is_private' => 0,
                                    'users_id' => Session::getLoginUserID(),
                                ],
                            ],
                        ];
                    }
                    return true; // Allow reading by default. No extra SQL conditions needed.
                },
            ],
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'itemtype' => ['type' => Doc\Schema::TYPE_STRING,],
                'items_id' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT64],
                'content' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_HTML,
                    'x-supports-mentions' => true,
                    'x-supports-inline-images' => true,
                ],
                'is_private' => ['type' => Doc\Schema::TYPE_BOOLEAN],
                'user' => self::getDropdownTypeSchema(class: User::class, full_schema: 'User'),
                'user_editor' => self::getDropdownTypeSchema(class: User::class, field: 'users_id_editor', full_schema: 'User'),
                'request_type' => self::getDropdownTypeSchema(RequestType::class, full_schema: 'RequestType'),
                'date' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                ],
                'date_creation' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_DATE_TIME],
                'date_mod' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_DATE_TIME],
                'timeline_position' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_NUMBER,
                    'enum' => $timeline_position_enum,
                    'description' => $timeline_position_description,
                ],
                'source_item_id' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'x-field' => 'sourceitems_id',
                ],
                'source_of_item_id' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'x-field' => 'sourceof_items_id',
                ],
                'file' => [
                    'type' => Doc\Schema::TYPE_ARRAY,
                    'x-version-introduced' => '2.4.0',
                    'items' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'format' => Doc\Schema::FORMAT_STRING_BINARY,
                        'writeOnly' => true,
                        'x-input-field' => '_filename',
                        'x-file-upload-options' => self::getDefaultFileUploadOptions(FileManager::UPLOAD_AS_DOCUMENT),
                    ],
                ],
            ],
        ];

        $schemas['Solution'] = [
            'x-version-introduced' => '2.0',
            'type' => Doc\Schema::TYPE_OBJECT,
            'x-itemtype' => ITILSolution::class,
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'itemtype' => ['type' => Doc\Schema::TYPE_STRING],
                'items_id' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT64],
                'type' => self::getDropdownTypeSchema(class: SolutionType::class, full_schema: 'SolutionType', params: ['x-version-introduced' => '2.2.0']),
                'content' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_HTML,
                    'x-supports-mentions' => true,
                ],
                'user' => self::getDropdownTypeSchema(class: User::class, full_schema: 'User'),
                'user_editor' => self::getDropdownTypeSchema(class: User::class, field: 'users_id_editor', full_schema: 'User'),
                'approver' => self::getDropdownTypeSchema(class: User::class, field: 'users_id_approval', full_schema: 'User', params: ['x-version-introduced' => '2.1.0']),
                'status' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [
                        CommonITILValidation::NONE,
                        CommonITILValidation::WAITING,
                        CommonITILValidation::ACCEPTED,
                        CommonITILValidation::REFUSED,
                    ],
                    'description' => <<<EOT
                        The status of the solution.
                        - 1: None
                        - 2: Waiting
                        - 3: Accepted
                        - 4: Refused
                        EOT,
                ],
                'approval_followup' => self::getDropdownTypeSchema(
                    class: ITILFollowup::class,
                    name_field: null,
                    full_schema: 'Followup',
                    params: ['x-version-introduced' => '2.1.0']
                ),
                'date_creation' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                ],
                'date_mod' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                ],
                'date_approval' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                ],
                'file' => [
                    'type' => Doc\Schema::TYPE_ARRAY,
                    'x-version-introduced' => '2.4.0',
                    'items' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'format' => Doc\Schema::FORMAT_STRING_BINARY,
                        'writeOnly' => true,
                        'x-input-field' => '_filename',
                        'x-file-upload-options' => self::getDefaultFileUploadOptions(FileManager::UPLOAD_AS_DOCUMENT),
                    ],
                ],
            ],
        ];

        $base_validation_schema = [
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'requester' => self::getDropdownTypeSchema(class: User::class, full_schema: 'User'),
                'approver' => self::getDropdownTypeSchema(class: User::class, field: 'users_id_validate', full_schema: 'User'),
                'requested_approver_type' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'x-field' => 'itemtype_target',
                    'enum' => [User::getType(), Group::getType()],
                ],
                'requested_approver_id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'x-field' => 'items_id_target',
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                ],
                'submission_comment' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_HTML,
                    'x-field' => 'comment_submission',
                    'x-supports-mentions' => true,
                ],
                'approval_comment' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_HTML,
                    'x-field' => 'comment_validation',
                    'x-supports-mentions' => true,
                ],
                'status' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [
                        CommonITILValidation::NONE,
                        CommonITILValidation::WAITING,
                        CommonITILValidation::ACCEPTED,
                        CommonITILValidation::REFUSED,
                    ],
                    'description' => <<<EOT
                        The status of the validation.
                        - 1: None
                        - 2: Waiting
                        - 3: Accepted
                        - 4: Refused
                        EOT,
                ],
                'submission_date' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_DATE_TIME],
                'approval_date' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_DATE_TIME, 'x-field' => 'validation_date'],
                'timeline_position' => [
                    'x-version-introduced' => '2.1.0',
                    'type' => Doc\Schema::TYPE_NUMBER,
                    'enum' => $timeline_position_enum,
                    'description' => $timeline_position_description,
                ],
                'file' => [
                    'type' => Doc\Schema::TYPE_ARRAY,
                    'x-version-introduced' => '2.4.0',
                    'items' => [
                        'type' => Doc\Schema::TYPE_STRING,
                        'format' => Doc\Schema::FORMAT_STRING_BINARY,
                        'writeOnly' => true,
                        'x-input-field' => '_filename',
                        'x-file-upload-options' => self::getDefaultFileUploadOptions(FileManager::UPLOAD_AS_DOCUMENT),
                    ],
                ],
            ],
        ];

        $schemas['TicketValidation'] = $base_validation_schema;
        $schemas['TicketValidation']['x-version-introduced'] = '2.0';
        $schemas['TicketValidation']['x-itemtype'] = TicketValidation::class;
        $schemas['TicketValidation']['x-rights-conditions'] = [
            'read' => static fn() => Session::haveRightsOr(
                TicketValidation::$rightname,
                array_merge(
                    TicketValidation::getCreateRights(),
                    TicketValidation::getValidateRights(),
                    TicketValidation::getPurgeRights()
                )
            ),
        ];
        $schemas['TicketValidation']['properties'][Ticket::getForeignKeyField()] = ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT64];

        $schemas['ChangeValidation'] = $base_validation_schema;
        $schemas['ChangeValidation']['x-version-introduced'] = '2.0';
        $schemas['ChangeValidation']['x-itemtype'] = ChangeValidation::class;
        $schemas['ChangeValidation']['x-rights-conditions'] = [
            'read' => static fn() => Session::haveRightsOr(
                ChangeValidation::$rightname,
                array_merge(
                    ChangeValidation::getCreateRights(),
                    ChangeValidation::getValidateRights(),
                    ChangeValidation::getPurgeRights()
                )
            ),
        ];
        $schemas['ChangeValidation']['properties'][Change::getForeignKeyField()] = ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT64];

        $schemas['RecurringTicket'] = [
            'x-version-introduced' => '2.0',
            'x-itemtype' => TicketRecurrent::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'description' => 'Recurring ticket',
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'name' => ['type' => Doc\Schema::TYPE_STRING],
                'comment' => ['type' => Doc\Schema::TYPE_STRING],
                'entity' => self::getDropdownTypeSchema(class: Entity::class, full_schema: 'Entity'),
                'is_active' => ['type' => Doc\Schema::TYPE_BOOLEAN],
                'template' => self::getDropdownTypeSchema(class: TicketTemplate::class, full_schema: 'TicketTemplate'),
                'date_begin' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'begin_date',
                ],
                'date_end' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'end_date',
                ],
                'periodicity' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT32],
                'create_before' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT32],
                'date_next_creation' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'next_creation_date',
                ],
                'calendar' => self::getDropdownTypeSchema(class: Calendar::class, full_schema: 'Calendar'),
                'ticket_per_item' => ['type' => Doc\Schema::TYPE_BOOLEAN],
            ],
        ];

        $schemas['RecurringChange'] = [
            'x-version-introduced' => '2.0',
            'x-itemtype' => RecurrentChange::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'description' => 'Recurring change',
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'name' => ['type' => Doc\Schema::TYPE_STRING],
                'comment' => ['type' => Doc\Schema::TYPE_STRING],
                'entity' => self::getDropdownTypeSchema(class: Entity::class, full_schema: 'Entity'),
                'is_recursive' => ['type' => Doc\Schema::TYPE_BOOLEAN],
                'is_active' => ['type' => Doc\Schema::TYPE_BOOLEAN],
                'template' => self::getDropdownTypeSchema(class: ChangeTemplate::class, full_schema: 'ChangeTemplate'),
                'date_begin' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'begin_date',
                ],
                'date_end' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'end_date',
                ],
                'periodicity' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT32],
                'create_before' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT32],
                'date_next_creation' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'next_creation_date',
                ],
                'calendar' => self::getDropdownTypeSchema(class: Calendar::class, full_schema: 'Calendar'),
            ],
        ];

        $schemas['ExternalEventTemplate'] = [
            'x-version-introduced' => '2.0',
            'x-itemtype' => PlanningExternalEventTemplate::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'description' => PlanningExternalEventTemplate::getTypeName(1),
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'name' => ['type' => Doc\Schema::TYPE_STRING],
                'text' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_HTML],
                'comment' => ['type' => Doc\Schema::TYPE_STRING],
                'duration' => ['type' => Doc\Schema::TYPE_INTEGER],
                'before_time' => ['type' => Doc\Schema::TYPE_INTEGER],
                'rrule' => ['type' => Doc\Schema::TYPE_STRING],
                'category' => self::getDropdownTypeSchema(class: PlanningEventCategory::class, full_schema: 'EventCategory'),
                'state' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [Planning::INFO, Planning::TODO, Planning::DONE],
                    'description' => <<<EOT
                        The state of the event.
                        - 1: Information
                        - 2: To do
                        - 3: Done
                        EOT,
                ],
                'is_background' => ['x-field' => 'background', 'type' => Doc\Schema::TYPE_BOOLEAN],
                'date_creation' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_DATE_TIME],
                'date_mod' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_DATE_TIME],
            ],
        ];

        $schemas['ExternalEvent'] = [
            'x-version-introduced' => '2.0',
            'x-itemtype' => PlanningExternalEvent::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'description' => PlanningExternalEvent::getTypeName(1),
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'uuid' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'pattern' => Doc\Schema::PATTERN_UUIDV4,
                    'readOnly' => true,
                ],
                'name' => ['type' => Doc\Schema::TYPE_STRING],
                'text' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_HTML],
                'template' => self::getDropdownTypeSchema(class: PlanningExternalEventTemplate::class, full_schema: 'ExternalEventTemplate'),
                'category' => self::getDropdownTypeSchema(class: PlanningEventCategory::class, full_schema: 'EventCategory'),
                'entity' => self::getDropdownTypeSchema(class: Entity::class, full_schema: 'Entity'),
                'is_recursive' => ['type' => Doc\Schema::TYPE_BOOLEAN],
                'user' => self::getDropdownTypeSchema(class: User::class, full_schema: 'User'),
                'group' => self::getDropdownTypeSchema(class: Group::class, full_schema: 'Group'),
                'date' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_DATE_TIME],
                'date_begin' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'begin',
                ],
                'date_end' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'end',
                ],
                'rrule' => ['type' => Doc\Schema::TYPE_STRING],
                'state' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT64],
                'is_background' => [
                    'type' => Doc\Schema::TYPE_BOOLEAN,
                    'x-field' => 'background',
                ],
                'date_creation' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_DATE_TIME],
                'date_mod' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_DATE_TIME],
            ],
        ];

        $schemas['TicketSatisfaction'] = [
            'x-version-introduced' => '2.2',
            'x-itemtype' => TicketSatisfaction::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'ticket' => self::getDropdownTypeSchema(class: Ticket::class, full_schema: 'Ticket'),
                'type' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [1, 2],
                    'description' => <<<EOT
                        The type of satisfaction survey.
                        - 1: Internal
                        - 2: External
EOT,
                ],
                'date_begin' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                ],
                'date_answered' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                ],
                'rating' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'x-field' => 'satisfaction',
                    'description' => 'The rating given in the satisfaction survey. The maximum value depends on the entity configuration.',
                    'minimum' => 1,
                ],
                'rating_scaled_5' => [
                    'type' => Doc\Schema::TYPE_NUMBER,
                    'x-field' => 'satisfaction_scaled_to_5',
                    'description' => 'The rating scaled to a 5-point scale.',
                    'minimum' => 1,
                    'maximum' => 5,
                ],
                'comment' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'description' => 'The comment provided in the satisfaction survey. May be required depending on the given rating and the entity configuration.',
                ],
            ],
        ];

        $schemas['ChangeSatisfaction'] = [
            'x-version-introduced' => '2.2',
            'x-itemtype' => ChangeSatisfaction::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'change' => self::getDropdownTypeSchema(class: Change::class, full_schema: 'Change'),
                'type' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [1, 2],
                    'description' => <<<EOT
                        The type of satisfaction survey.
                        - 1: Internal
                        - 2: External
EOT,
                ],
                'date_begin' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                ],
                'date_answered' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                ],
                'rating' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'x-field' => 'satisfaction',
                    'description' => 'The rating given in the satisfaction survey. The maximum value depends on the entity configuration.',
                    'minimum' => 1,
                ],
                'rating_scaled_5' => [
                    'type' => Doc\Schema::TYPE_NUMBER,
                    'x-field' => 'satisfaction_scaled_to_5',
                    'description' => 'The rating scaled to a 5-point scale.',
                    'minimum' => 1,
                    'maximum' => 5,
                ],
                'comment' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'description' => 'The comment provided in the satisfaction survey. May be required depending on the given rating and the entity configuration.',
                ],
            ],
        ];

        $schemas['Change_Change'] = [
            'x-version-introduced' => '2.2',
            'x-itemtype' => Change_Change::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'change_1' => self::getDropdownTypeSchema(class: Change::class, field: 'changes_id_1', full_schema: 'Change'),
                'change_2' => self::getDropdownTypeSchema(class: Change::class, field: 'changes_id_2', full_schema: 'Change'),
                'link' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [1, 2, 3, 4],
                    'description' => <<<EOT
                        The type of link between the two changes.
                        - 1: Linked to
                        - 2: Duplicate of
                        - 3: Child of
                        - 4: Parent of
EOT,
                ],
            ],
        ];

        $schemas['Change_Ticket'] = [
            'x-version-introduced' => '2.2',
            'x-itemtype' => Change_Ticket::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'change' => self::getDropdownTypeSchema(class: Change::class, full_schema: 'Change'),
                'ticket' => self::getDropdownTypeSchema(class: Ticket::class, full_schema: 'Ticket'),
                'link' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [1, 2, 3, 4],
                    'description' => <<<EOT
                        The type of link between the change and the ticket.
                        - 1: Linked to
                        - 2: Duplicate of
                        - 3: Child of
                        - 4: Parent of
EOT,
                ],
            ],
        ];

        $schemas['Change_Problem'] = [
            'x-version-introduced' => '2.2',
            'x-itemtype' => Change_Problem::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'change' => self::getDropdownTypeSchema(class: Change::class, full_schema: 'Change'),
                'problem' => self::getDropdownTypeSchema(class: Problem::class, full_schema: 'Problem'),
                'link' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [1, 2, 3, 4],
                    'description' => <<<EOT
                        The type of link between the change and the ticket.
                        - 1: Linked to
                        - 2: Duplicate of
                        - 3: Child of
                        - 4: Parent of
EOT,
                ],
            ],
        ];

        $schemas['Problem_Ticket'] = [
            'x-version-introduced' => '2.2',
            'x-itemtype' => Problem_Ticket::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'problem' => self::getDropdownTypeSchema(class: Problem::class, full_schema: 'Problem'),
                'ticket' => self::getDropdownTypeSchema(class: Ticket::class, full_schema: 'Ticket'),
                'link' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [1, 2, 3, 4],
                    'description' => <<<EOT
                        The type of link between the change and the ticket.
                        - 1: Linked to
                        - 2: Duplicate of
                        - 3: Child of
                        - 4: Parent of
EOT,
                ],
            ],
        ];

        $schemas['Problem_Problem'] = [
            'x-version-introduced' => '2.2',
            'x-itemtype' => Problem_Problem::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'problem_1' => self::getDropdownTypeSchema(class: Problem::class, field: 'problems_id_1', full_schema: 'Problem'),
                'problem_2' => self::getDropdownTypeSchema(class: Problem::class, field: 'problems_id_2', full_schema: 'Problem'),
                'link' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [1, 2, 3, 4],
                    'description' => <<<EOT
                        The type of link between the two problems.
                        - 1: Linked to
                        - 2: Duplicate of
                        - 3: Child of
                        - 4: Parent of
EOT,
                ],
            ],
        ];

        $schemas['Ticket_Ticket'] = [
            'x-version-introduced' => '2.2',
            'x-itemtype' => Ticket_Ticket::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'ticket_1' => self::getDropdownTypeSchema(class: Ticket::class, field: 'tickets_id_1', full_schema: 'Ticket'),
                'ticket_2' => self::getDropdownTypeSchema(class: Ticket::class, field: 'tickets_id_2', full_schema: 'Ticket'),
                'link' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'enum' => [1, 2, 3, 4],
                    'description' => <<<EOT
                        The type of link between the two tickets.
                        - 1: Linked to
                        - 2: Duplicate of
                        - 3: Child of
                        - 4: Parent of
EOT,
                ],
            ],
        ];

        $schemas['Change_Item'] = [
            'x-version-introduced' => '2.2',
            'x-itemtype' => Change_Item::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'change' => self::getDropdownTypeSchema(class: Change::class, full_schema: 'Change'),
                'itemtype' => ['type' => Doc\Schema::TYPE_STRING],
                'items_id' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT64],
            ],
        ];

        $schemas['Problem_Item'] = [
            'x-version-introduced' => '2.2',
            'x-itemtype' => Item_Problem::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'problem' => self::getDropdownTypeSchema(class: Problem::class, full_schema: 'Problem'),
                'itemtype' => ['type' => Doc\Schema::TYPE_STRING],
                'items_id' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT64],
            ],
        ];

        $schemas['Ticket_Item'] = [
            'x-version-introduced' => '2.2',
            'x-itemtype' => Item_Ticket::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'ticket' => self::getDropdownTypeSchema(class: Ticket::class, full_schema: 'Ticket'),
                'itemtype' => ['type' => Doc\Schema::TYPE_STRING],
                'items_id' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT64],
            ],
        ];

        //FIXME Changes may be recursive and ChangeCost has an is_recursive field which is valid.
        // Problems may also be recursive but ProblemCost doesn't have an is_recursive field so there is a hack in the API Search engine to do entity restriction checks.
        // Tickets may not be recursive and TicketCost doesn't have an is_recursive field.
        // Shouldn't these be aligned? At the least, the ProblemCost schema needs fixed.
        $schemas['ChangeCost'] = [
            'x-version-introduced' => '2.3',
            'x-itemtype' => ChangeCost::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'change' => self::getDropdownTypeSchema(class: Change::class, full_schema: 'Change'),
                'name' => ['type' => Doc\Schema::TYPE_STRING, 'maxLength' => 255],
                'comment' => ['type' => Doc\Schema::TYPE_STRING],
                'date_begin' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'begin_date',
                ],
                'date_end' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'end_date',
                ],
                'duration' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT32, 'x-field' => 'actiontime'],
                'cost_time' => ['type' => Doc\Schema::TYPE_NUMBER, 'format' => Doc\Schema::FORMAT_NUMBER_FLOAT, 'minimum' => 0],
                'cost_fixed' => ['type' => Doc\Schema::TYPE_NUMBER, 'format' => Doc\Schema::FORMAT_NUMBER_FLOAT, 'minimum' => 0],
                'cost_material' => ['type' => Doc\Schema::TYPE_NUMBER, 'format' => Doc\Schema::FORMAT_NUMBER_FLOAT, 'minimum' => 0],
                'budget' => self::getDropdownTypeSchema(class: Budget::class, full_schema: 'Budget'),
                'entity' => self::getDropdownTypeSchema(class: Entity::class, full_schema: 'Entity'),
            ],
        ];

        $schemas['ProblemCost'] = [
            'x-version-introduced' => '2.3',
            'x-itemtype' => ProblemCost::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'problem' => self::getDropdownTypeSchema(class: Problem::class, full_schema: 'Problem'),
                'name' => ['type' => Doc\Schema::TYPE_STRING, 'maxLength' => 255],
                'comment' => ['type' => Doc\Schema::TYPE_STRING],
                'date_begin' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'begin_date',
                ],
                'date_end' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'end_date',
                ],
                'duration' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT32, 'x-field' => 'actiontime'],
                'cost_time' => ['type' => Doc\Schema::TYPE_NUMBER, 'format' => Doc\Schema::FORMAT_NUMBER_FLOAT, 'minimum' => 0],
                'cost_fixed' => ['type' => Doc\Schema::TYPE_NUMBER, 'format' => Doc\Schema::FORMAT_NUMBER_FLOAT, 'minimum' => 0],
                'cost_material' => ['type' => Doc\Schema::TYPE_NUMBER, 'format' => Doc\Schema::FORMAT_NUMBER_FLOAT, 'minimum' => 0],
                'budget' => self::getDropdownTypeSchema(class: Budget::class, full_schema: 'Budget'),
                'entity' => self::getDropdownTypeSchema(class: Entity::class, full_schema: 'Entity'),
            ],
        ];

        $schemas['TicketCost'] = [
            'x-version-introduced' => '2.3',
            'x-itemtype' => TicketCost::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'ticket' => self::getDropdownTypeSchema(class: Ticket::class, full_schema: 'Ticket'),
                'name' => ['type' => Doc\Schema::TYPE_STRING, 'maxLength' => 255],
                'comment' => ['type' => Doc\Schema::TYPE_STRING],
                'date_begin' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'begin_date',
                ],
                'date_end' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'end_date',
                ],
                'duration' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT32, 'x-field' => 'actiontime'],
                'cost_time' => ['type' => Doc\Schema::TYPE_NUMBER, 'format' => Doc\Schema::FORMAT_NUMBER_FLOAT, 'minimum' => 0],
                'cost_fixed' => ['type' => Doc\Schema::TYPE_NUMBER, 'format' => Doc\Schema::FORMAT_NUMBER_FLOAT, 'minimum' => 0],
                'cost_material' => ['type' => Doc\Schema::TYPE_NUMBER, 'format' => Doc\Schema::FORMAT_NUMBER_FLOAT, 'minimum' => 0],
                'budget' => self::getDropdownTypeSchema(class: Budget::class, full_schema: 'Budget'),
                'entity' => self::getDropdownTypeSchema(class: Entity::class, full_schema: 'Entity'),
            ],
        ];

        $schemas['PlanningReminder'] = [
            'x-version-introduced' => '2.3',
            'x-itemtype' => PlanningRecall::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'x-rights-conditions' => [ // Object-level extra permissions
                'read' => static fn() => [
                    'WHERE' => ['users_id' => Session::getLoginUserID()],
                ],
            ],
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'itemtype' => ['type' => Doc\Schema::TYPE_STRING, 'maxLength' => 255],
                'items_id' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT64],
                'user' => self::getDropdownTypeSchema(class: User::class, full_schema: 'User'),
                'date' => [
                    'type' => Doc\Schema::TYPE_STRING,
                    'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,
                    'x-field' => 'when',
                ],
                'before_time' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT32],
            ],
        ];

        $schemas['ITILReminder'] = [
            'x-version-introduced' => '2.3',
            'x-itemtype' => ITILReminder::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'itemtype' => ['type' => Doc\Schema::TYPE_STRING, 'maxLength' => 100],
                'items_id' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT64],
                'pending_reason' => self::getDropdownTypeSchema(class: PendingReason::class, full_schema: 'PendingReason'),
                'name' => ['type' => Doc\Schema::TYPE_STRING, 'maxLength' => 255],
                'content' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_HTML],
                'date_creation' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_DATE_TIME,],
                'date_mod' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_DATE_TIME],
            ],
        ];

        $schemas['PendingReason'] = [
            'x-version-introduced' => '2.3',
            'x-itemtype' => PendingReason::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'entity' => self::getDropdownTypeSchema(class: Entity::class, full_schema: 'Entity'),
                'is_recursive' => ['type' => Doc\Schema::TYPE_BOOLEAN],
                'is_default' => ['type' => Doc\Schema::TYPE_BOOLEAN],
                'name' => ['type' => Doc\Schema::TYPE_STRING, 'maxLength' => 255],
                'followup_frequency' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT32],
                'followups_before_resolution' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT32],
                'followup_template' => self::getDropdownTypeSchema(class: ITILFollowupTemplate::class, full_schema: 'FollowupTemplate'),
                'solution_template' => self::getDropdownTypeSchema(class: SolutionTemplate::class, full_schema: 'SolutionTemplate'),
                'calendar' => self::getDropdownTypeSchema(class: Calendar::class, full_schema: 'Calendar'),
                'comment' => ['type' => Doc\Schema::TYPE_STRING],
            ],
        ];

        $schemas['PendingReason_Item'] = [
            'x-version-introduced' => '2.3',
            'x-itemtype' => PendingReason_Item::class,
            'type' => Doc\Schema::TYPE_OBJECT,
            'properties' => [
                'id' => [
                    'type' => Doc\Schema::TYPE_INTEGER,
                    'format' => Doc\Schema::FORMAT_INTEGER_INT64,
                    'readOnly' => true,
                ],
                'itemtype' => ['type' => Doc\Schema::TYPE_STRING, 'maxLength' => 100],
                'items_id' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT64],
                'followup_frequency' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT32],
                'followups_before_resolution' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT32],
                'bump_count' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT32],
                'last_bump_date' => ['type' => Doc\Schema::TYPE_STRING, 'format' => Doc\Schema::FORMAT_STRING_DATE_TIME],
                'previous_status' => ['type' => Doc\Schema::TYPE_INTEGER, 'format' => Doc\Schema::FORMAT_INTEGER_INT32],
            ],
        ];

        $associable_types = self::getAssociatedItemSchemas(false, '2.4');

        $schemas['Assistance_AssociatedItem'] = [
            'type' => Doc\Schema::TYPE_OBJECT,
            'x-version-introduced' => '2.4',
            'properties' => [
                '_type' => ['type' => Doc\Schema::TYPE_STRING, 'enum' => $associable_types],
                'data' => [
                    'type' => Doc\Schema::TYPE_OBJECT,
                    'oneOf' => array_map(static fn($type) => ['$ref' => "#/components/schemas/{$type}"], $associable_types),
                ],
            ],
            'discriminator' => [
                'propertyName' => '_type',
                'mapping' => array_combine($associable_types, array_map(static fn($type) => "#/components/schemas/{$type}", $associable_types)),
            ],
        ];

        return $schemas;
    }

    /**
     * Get a list of schema names that may be associated with an assistance item.
     * If using the results in a context where it may be cached (such as in the schemas themselves), you should not restrict the list by the current user's profile, as that may change between requests.
     * @param bool $restrict_by_profile Whether to restrict the list of associable types to those allowed by the current user's profile.
     * @return string[] List of schema names that may be associated with an assistance item.
     */
    private static function getAssociatedItemSchemas(bool $restrict_by_profile, string $api_version): array
    {
        $associable_types = array_keys(Profile::getHelpdeskItemtypes());

        $associable_type_schema_map = [
            Computer::class => 'Computer',
            Monitor::class => 'Monitor',
            NetworkEquipment::class => 'NetworkEquipment',
            Peripheral::class => 'Peripheral',
            Phone::class => 'Phone',
            Printer::class => 'Printer',
            Software::class => 'Software',
            SoftwareLicense::class => 'License',
            Certificate::class => 'Certificate',
            Line::class => 'Line',
            DCRoom::class => 'DCRoom',
            Rack::class => 'Rack',
            Enclosure::class => 'Enclosure',
            Cluster::class => 'Cluster',
            PDU::class => 'PDU',
            Domain::class => 'Domain',
            DomainRecord::class => 'DomainRecord',
            Appliance::class => 'Appliance',
            Item_DeviceSimcard::class => 'SIMCardItem',
            PassiveDCEquipment::class => 'PassiveDCEquipment',
            DatabaseInstance::class => 'DatabaseInstance',
            Database::class => 'Database',
            Cable::class => 'Cable',
        ];

        if ($restrict_by_profile) {
            $profile_allowed = $_SESSION['glpiactiveprofile']['helpdesk_item_type'];
            $associable_types = array_filter($associable_types, static fn($type) => in_array($type, $profile_allowed, true));
        }

        // map associable types to their schema names and remove any that do not have a schema defined
        $schemas = array_values(array_filter(array_map(static function ($type) use ($associable_type_schema_map) {
            if (array_key_exists($type, $associable_type_schema_map)) {
                return $associable_type_schema_map[$type];
            }
            if (is_subclass_of($type, Asset::class)) {
                return 'CustomAsset_' . $type::getDefinition()->fields['system_name'];
            }
            return null;
        }, $associable_types)));
        sort($schemas, SORT_STRING);
        return $schemas;
    }

    /**
     * GraphQL resolver for the "associated_items" property of Tickets, Changes and Problems.
     * Link rows are loaded in a single query for all the ITIL objects in the result.
     * The linked items themselves are resolved by the default union resolver from the "_type" and "data" ID.
     * @param mixed $source
     * @param array<string, mixed> $args
     * @param stdClass $context
     * @param ResolveInfo $info
     * @return Deferred
     */
    public static function graphQLResolveAssociatedItems(mixed $source, array $args, stdClass $context, ResolveInfo $info): Deferred
    {
        global $DB;

        $link_type = match ($info->parentType->name) {
            'Ticket' => Item_Ticket::class,
            'Change' => Change_Item::class,
            'Problem' => Item_Problem::class,
            default => throw new RuntimeException("Associated items cannot be resolved for {$info->parentType->name}"),
        };
        $link_ids = array_map(
            'intval',
            array_filter(explode(chr(0x1D), (string) ($source[$info->fieldName . chr(0x1F) . 'id'] ?? '')), 'is_numeric')
        );

        $context->itil_associated_items ??= [];
        $context->itil_associated_items[$link_type] ??= ['pending' => [], 'loaded' => []];
        array_push($context->itil_associated_items[$link_type]['pending'], ...$link_ids);

        return new Deferred(static function () use ($DB, $context, $link_type, $link_ids) {
            $cache = &$context->itil_associated_items[$link_type];
            $pending = array_values(array_unique(array_diff($cache['pending'], array_keys($cache['loaded']))));
            $cache['pending'] = [];
            // Mark everything as loaded so that rows filtered out below are not queried again
            $cache['loaded'] += array_fill_keys($pending, null);
            $allowed_types = $_SESSION['glpiactiveprofile']['helpdesk_item_type'] ?? [];

            if ($pending !== [] && !empty($allowed_types)) {
                $schemas = Schemas::getInstance($context->api_version);
                $allowed_schemas = self::getAssociatedItemSchemas(true, $context->api_version);
                $iterator = $DB->request([
                    'SELECT' => ['id', 'itemtype', 'items_id'],
                    'FROM' => $link_type::getTable(),
                    'WHERE' => [
                        'id' => $pending,
                        'itemtype' => $allowed_types,
                    ],
                ]);
                $links_by_schema = [];
                foreach ($iterator as $row) {
                    $schema_name = $schemas->getSchemaNameForItemtype($row['itemtype']);
                    if (in_array($schema_name, $allowed_schemas, true)) {
                        $links_by_schema[$schema_name][$row['id']] = (int) $row['items_id'];
                    }
                }
                // Only expose links to items the user can read, so the "_type" of hidden items is not leaked
                foreach ($links_by_schema as $schema_name => $links) {
                    $schema = $schemas->getSchema($schema_name);
                    if ($schema === null) {
                        continue;
                    }
                    $readable_ids = self::getReadableItemIds($schema, array_values(array_unique($links)));
                    foreach ($links as $link_id => $items_id) {
                        if (in_array($items_id, $readable_ids, true)) {
                            $cache['loaded'][$link_id] = [
                                '_type' => $schema_name,
                                'data' . chr(0x1F) . 'id' => $items_id,
                            ];
                        }
                    }
                }
            }

            $results = [];
            foreach ($link_ids as $link_id) {
                if (isset($cache['loaded'][$link_id])) {
                    $results[] = $cache['loaded'][$link_id];
                }
            }
            return $results;
        });
    }

    /**
     * Filter a list of item IDs down to those the current user can read, using the same visibility and read restrictions as the schema itself.
     * @param array<string, mixed> $schema
     * @param int[] $ids
     * @return int[]
     */
    private static function getReadableItemIds(array $schema, array $ids): array
    {
        global $DB;

        if ($ids === []) {
            return [];
        }
        $itemtype = $schema['x-itemtype'] ?? null;
        if ($itemtype !== null && is_subclass_of($itemtype, CommonDBTM::class) && !$itemtype::canView()) {
            return [];
        }
        $table = $schema['x-table'] ?? ($itemtype !== null ? $itemtype::getTable() : null);
        if ($table === null) {
            return [];
        }

        $criteria = [
            'SELECT' => ['_.id'],
            'FROM' => "$table AS _",
            'WHERE' => [['_.id' => $ids]],
            'GROUPBY' => ['_.id'],
        ];
        $search = new Search($schema, []);
        try {
            $search->addVisibilityCriteria($criteria);
            $search->addReadRestrictCriteria($criteria);
        } catch (RightConditionNotMetException) {
            return [];
        }

        $readable_ids = [];
        foreach ($DB->request($criteria) as $row) {
            $readable_ids[] = (int) $row['id'];
        }
        return $readable_ids;
    }

    /**
     * @param class-string<CommonDBTM> $subtype
     * @return string
     */
    public static function getFriendlyNameForSubtype(string $subtype): string
    {
        return match (true) {
            is_subclass_of($subtype, CommonITILTask::class) => 'Task',
            $subtype === ITILFollowup::class => 'Followup',
            $subtype === Document_Item::class => 'Document',
            $subtype === ITILSolution::class => 'Solution',
            is_subclass_of($subtype, CommonITILValidation::class) => 'Validation',
            default => $subtype,
        };
    }

    #[Route(path: '/{itemtype}', methods: ['GET'], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\SearchRoute(
        schema_name: '{itemtype}',
        description: 'List or search Tickets, Changes or Problems'
    )]
    public function search(Request $request): Response
    {
        $itemtype = $request->getAttribute('itemtype');
        return ResourceAccessor::searchBySchema($this->getKnownSchema($itemtype, $this->getAPIVersion($request)), $request->getParameters());
    }

    #[Route(path: '/{itemtype}/{id}', methods: ['GET'], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\GetRoute(
        schema_name: '{itemtype}',
        description: 'Get an existing Ticket, Change or Problem'
    )]
    public function getItem(Request $request): Response
    {
        $itemtype = $request->getAttribute('itemtype');
        return ResourceAccessor::getOneBySchema($this->getKnownSchema($itemtype, $this->getAPIVersion($request)), $request->getAttributes(), $request->getParameters());
    }

    #[Route(path: '/{itemtype}', methods: ['POST'])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\CreateRoute(
        schema_name: '{itemtype}',
        description: 'Create a new new Ticket, Change or Problem'
    )]
    public function createItem(Request $request): Response
    {
        $itemtype = $request->getAttribute('itemtype');
        return ResourceAccessor::createBySchema($this->getKnownSchema($itemtype, $this->getAPIVersion($request)), $request->getParameters() + ['itemtype' => $itemtype], [self::class, 'getItem']);
    }

    #[Route(path: '/{itemtype}/{id}', methods: ['PATCH'])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\UpdateRoute(
        schema_name: '{itemtype}',
        description: 'Update an existing Ticket, Change or Problem'
    )]
    public function updateItem(Request $request): Response
    {
        $itemtype = $request->getAttribute('itemtype');
        return ResourceAccessor::updateBySchema($this->getKnownSchema($itemtype, $this->getAPIVersion($request)), $request->getAttributes(), $request->getParameters());
    }

    #[Route(path: '/{itemtype}/{id}', methods: ['DELETE'])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\DeleteRoute(
        schema_name: '{itemtype}',
        description: 'Delete a Ticket, Change or Problem'
    )]
    public function deleteItem(Request $request): Response
    {
        $itemtype = $request->getAttribute('itemtype');
        return ResourceAccessor::deleteBySchema($this->getKnownSchema($itemtype, $this->getAPIVersion($request)), $request->getAttributes(), $request->getParameters());
    }

    private function getRequiredTimelineItemFields(CommonITILObject $item, Request $request, string $subitem_type): array
    {
        $fields = [
            'itemtype' => $item::getType(),
            'items_id' => $item->getID(),
        ];
        if ($subitem_type === 'Task' || $subitem_type === 'Validation') {
            $fields = [
                $item::getForeignKeyField() => $item->getID(),
            ];
        }
        return $fields;
    }

    private function getTimelineItemScope(CommonITILObject $item, Request $request, string $subitem_type): string
    {
        $scope = [];
        foreach ($this->getRequiredTimelineItemFields($item, $request, $subitem_type) as $name => $value) {
            $scope[] = "{$name}=={$value}";
        }
        return implode(';', $scope);
    }

    /**
     * A single timeline item is requested when the scope (set by the `/Timeline/<type>/<id>` routes)
     * or a user filter targets a specific id. In that case an empty result must be a 404.
     */
    private function isSingleTimelineItemRequest(Request $request): bool
    {
        foreach (['filter', Search::MANDATORY_FILTER_PARAM] as $param) {
            if ($request->hasParameter($param) && str_contains((string) $request->getParameter($param), 'id==')) {
                return true;
            }
        }
        return false;
    }

    private function getKnownSubitemSchema(CommonITILObject $item, string $subitem_type, string $api_version): array
    {
        if ($subitem_type === 'Document') {
            $schema = (new ManagementController())->getKnownSchema('Document_Item', $api_version);
        } elseif ($subitem_type === 'Task') {
            $schema_name = $item::getTaskClass();
            if ($schema_name === null) {
                throw new RuntimeException(sprintf('Task sub item not found for `%s`.', $item::class));
            }
            $schema = $this->getKnownSchema($schema_name, $api_version);
        } elseif ($subitem_type === 'Validation') {
            $schema_name = $item::getValidationClassName();
            if ($schema_name === null) {
                throw new RuntimeException(sprintf('Validation sub item not found for `%s`.', $item::class));
            }
            $schema = $this->getKnownSchema($schema_name, $api_version);
        } else {
            $schema = $this->getKnownSchema($subitem_type, $api_version);
        }
        return $schema;
    }

    /**
     * Get the timeline items for a given item
     * @param CommonITILObject $item The item to get the timeline items for
     * @param Request $request The original request
     * @param array $subitem_types The subitem types to include or all if empty
     * @return array|null Array of results. Null may be returned if a specific subitem was requested but not found.
     */
    private function getITILTimelineItems(CommonITILObject $item, Request $request, array $subitem_types = []): ?array
    {
        if ($subitem_types === []) {
            $subitem_types = ['Followup', 'Task', 'Document', 'Solution'];
            if ($item::getValidationClassName() !== null) {
                $subitem_types[] = 'Validation';
            }
        }

        $user_filter = $request->hasParameter('filter') ? $request->getParameter('filter') : '';
        $request_scope = $request->hasParameter(Search::MANDATORY_FILTER_PARAM)
            ? $request->getParameter(Search::MANDATORY_FILTER_PARAM)
            : '';

        $results = [];
        foreach ($subitem_types as $subitem_type) {
            $scope = $this->getTimelineItemScope($item, $request, $subitem_type);
            if ($request_scope !== '') {
                $scope = $scope === '' ? $request_scope : $scope . ';' . $request_scope;
            }
            $schema = $this->getKnownSubitemSchema($item, $subitem_type, $this->getAPIVersion($request));

            /** @var class-string<CommonDBTM> $schema_itemtype */
            $schema_itemtype = $schema['x-itemtype'];
            if (!$schema_itemtype::canView()) {
                continue;
            }
            if (array_key_exists('is_private', $schema['properties']) && !Session::haveRight($schema_itemtype::$rightname, $schema_itemtype::SEEPRIVATE)) {
                $scope = $scope === '' ? 'is_private==0' : $scope . ';is_private==0';
            }

            // The scope (parent item, is_private, ...) is passed as a mandatory filter so a user
            // `filter` cannot escape it through operator precedence.
            $subitem_results = ResourceAccessor::searchBySchema($schema, [
                'filter' => $user_filter,
                Search::MANDATORY_FILTER_PARAM => $scope,
                'limit' => 1000,
            ]);
            $decoded_results = json_decode($subitem_results->getBody(), true);
            foreach ($decoded_results as $decoded_result) {
                $results[] = [
                    'type' => $subitem_type,
                    'item' => $decoded_result,
                ];
            }
        }
        $single_result = $this->isSingleTimelineItemRequest($request);
        if ($single_result && count($results) > 0) {
            $results = $results[0]['item'];
        } elseif ($single_result && count($results) === 0) {
            $results = null;
        }
        return $results;
    }

    #[Route(path: '/{itemtype}/{id}/Timeline', methods: ['GET'], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(
        description: 'Get all timeline items for a Ticket, Change or Problem'
    )]
    public function getTimeline(Request $request): Response
    {
        //TODO Route documentation needs a response schema
        /** @var CommonITILObject $item */
        $item = $request->getParameter('_item');
        $timeline = $this->getITILTimelineItems($item, $request);
        return new JSONResponse($timeline);
    }

    #[Route(path: '/{itemtype}/{id}/Timeline/{subitem_type}', methods: ['GET'], requirements: [
        'subitem_type' => 'Followup|Document|Solution',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(
        description: 'Get all timeline items of a specific type for a Ticket, Change or Problem',
        responses: [
            new Doc\Response(schema: new SchemaReference('{subitem_type}[]')),
        ]
    )]
    public function getTimelineItems(Request $request): Response
    {
        /** @var CommonITILObject $item */
        $item = $request->getParameter('_item');
        $friendly_subitem_type = $request->getAttribute('subitem_type');

        $timeline = $this->getITILTimelineItems($item, $request, [$friendly_subitem_type]);
        $single_result = $this->isSingleTimelineItemRequest($request);
        if ($single_result && $timeline === null) {
            return self::getNotFoundErrorResponse();
        }
        return new JSONResponse($timeline);
    }

    #[Route(path: '/{itemtype}/{id}/Timeline/Task', methods: ['GET'], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(
        description: 'Get all tasks for a Ticket, Change or Problem',
        responses: [
            new Doc\Response(schema: new SchemaReference('{itemtype}Task[]')),
        ]
    )]
    public function getTimelineTasks(Request $request): Response
    {
        /** @var CommonITILObject $item */
        $item = $request->getParameter('_item');

        $timeline = $this->getITILTimelineItems($item, $request, ['Task']);
        $single_result = $this->isSingleTimelineItemRequest($request);
        if ($single_result && $timeline === null) {
            return self::getNotFoundErrorResponse();
        }
        return new JSONResponse($timeline);
    }

    #[Route(path: '/{itemtype}/{id}/Timeline/Validation', methods: ['GET'], requirements: [
        'itemtype' => 'Ticket|Change',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(
        description: 'Get all validations for a Ticket or Change',
        responses: [
            new Doc\Response(schema: new SchemaReference('{itemtype}Validation[]')),
        ]
    )]
    public function getTimelineValidations(Request $request): Response
    {
        /** @var CommonITILObject $item */
        $item = $request->getParameter('_item');

        $timeline = $this->getITILTimelineItems($item, $request, ['Validation']);
        $single_result = $this->isSingleTimelineItemRequest($request);
        if ($single_result && $timeline === null) {
            return self::getNotFoundErrorResponse();
        }
        return new JSONResponse($timeline);
    }

    public function getSubitemType(CommonITILObject $parent_item, string $friendly_name): string
    {
        return match ($friendly_name) {
            'Followup' => 'ITILFollowup',
            'Task' => $parent_item::getTaskClass(),
            'Document' => 'Document_Item',
            'Solution' => 'ITILSolution',
            'Validation' => 'ITILValidation',
            'Log' => 'Log',
            default => $friendly_name,
        };
    }

    public function getSubitemFriendlyType(CommonITILObject $parent_item, string $itemtype): string
    {
        return match ($itemtype) {
            'ITILFollowup' => 'Followup',
            $parent_item::getTaskClass() => 'Task',
            'Document_Item' => 'Document',
            'ITILSolution' => 'Solution',
            'ITILValidation' => 'Validation',
            'Log' => 'Log',
            default => $itemtype,
        };
    }

    #[Route(path: '/{itemtype}/{id}/Timeline/{subitem_type}/{subitem_id}', methods: ['GET'], requirements: [
        'subitem_type' => 'Followup|Document|Solution',
        'subitem_id' => '\d+',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\GetRoute(
        schema_name: '{subitem_type}',
        description: 'Get an existing specific timeline item by type and ID for a Ticket, Change or Problem'
    )]
    public function getTimelineItem(Request $request): Response
    {
        // Reuse existing logic from the getTimelineItems route, restricting to the requested item.
        $this->restrictSearch($request, 'id==' . $request->getAttribute('subitem_id'));
        return $this->getTimelineItems($request);
    }

    #[Route(path: '/{itemtype}/{id}/Timeline/Task/{subitem_id}', methods: ['GET'], requirements: [
        'subitem_id' => '\d+',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\GetRoute(
        schema_name: '{itemtype}Task',
        description: 'Get an existing task for a Ticket, Change or Problem'
    )]
    public function getTimelineTask(Request $request): Response
    {
        // Reuse existing logic from the getTimelineItems route, restricting to the requested item.
        $this->restrictSearch($request, 'id==' . $request->getAttribute('subitem_id'));
        $request->setAttribute('subitem_type', 'Task');
        return $this->getTimelineItems($request);
    }

    #[Route(path: '/{itemtype}/{id}/Timeline/Validation/{subitem_id}', methods: ['GET'], requirements: [
        'itemtype' => 'Ticket|Change',
        'subitem_id' => '\d+',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\GetRoute(
        schema_name: '{itemtype}Validation',
        description: 'Get an existing validation for a Ticket or Change'
    )]
    public function getTimelineValidation(Request $request): Response
    {
        // Reuse existing logic from the getTimelineItems route, restricting to the requested item.
        $this->restrictSearch($request, 'id==' . $request->getAttribute('subitem_id'));
        $request->setAttribute('subitem_type', 'Validation');
        return $this->getTimelineItems($request);
    }

    #[Route(path: '/{itemtype}/{id}/Timeline/{subitem_type}', methods: ['POST'], requirements: [
        'subitem_type' => 'Followup|Document|Solution',
    ])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\CreateRoute(
        schema_name: '{subitem_type}',
        description: 'Create a new timeline item for a Ticket, Change or Problem'
    )]
    public function createTimelineItem(Request $request): Response
    {
        /** @var CommonITILObject $item */
        $item = $request->getParameter('_item');
        $subitem_type = $request->getAttribute('subitem_type');

        $parameters = $request->getParameters();
        $parameters = array_merge($parameters, $this->getRequiredTimelineItemFields($item, $request, $subitem_type));
        $schema = $this->getKnownSubitemSchema($item, $subitem_type, $this->getAPIVersion($request));
        return ResourceAccessor::createBySchema($schema, $parameters, [self::class, 'getTimelineItem'], [
            'mapped' => [
                'itemtype' => $item::getType(),
                'subitem_type' => $subitem_type,
                'id' => $item->getID(),
            ],
            'id' => 'subitem_id',
        ]);
    }

    #[Route(path: '/{itemtype}/{id}/Timeline/Task', methods: ['POST'])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\CreateRoute(
        schema_name: '{itemtype}Task',
        description: 'Create a new task for a Ticket, Change or Problem'
    )]
    public function createTimelineTask(Request $request): Response
    {
        /** @var CommonITILObject $item */
        $item = $request->getParameter('_item');

        $parameters = $request->getParameters();
        $parameters = array_merge($parameters, $this->getRequiredTimelineItemFields($item, $request, 'Task'));
        $schema = $this->getKnownSubitemSchema($item, 'Task', $this->getAPIVersion($request));
        return ResourceAccessor::createBySchema($schema, $parameters, [self::class, 'getTimelineTask'], [
            'mapped' => [
                'itemtype' => $item::getType(),
                'subitem_type' => 'Task',
                'id' => $item->getID(),
            ],
            'id' => 'subitem_id',
        ]);
    }

    #[Route(path: '/{itemtype}/{id}/Timeline/Validation', methods: ['POST'], requirements: [
        'itemtype' => 'Ticket|Change',
    ])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\CreateRoute(
        schema_name: '{itemtype}Validation',
        description: 'Create a new validation for a Ticket or Change',
    )]
    public function createTimelineValidation(Request $request): Response
    {
        /** @var CommonITILObject $item */
        $item = $request->getParameter('_item');

        $parameters = $request->getParameters();
        $parameters = array_merge($parameters, $this->getRequiredTimelineItemFields($item, $request, 'Validation'));
        $schema = $this->getKnownSubitemSchema($item, 'Validation', $this->getAPIVersion($request));
        return ResourceAccessor::createBySchema($schema, $parameters, [self::class, 'getTimelineValidation'], [
            'mapped' => [
                'itemtype' => $item::getType(),
                'subitem_type' => 'Validation',
                'id' => $item->getID(),
            ],
            'id' => 'subitem_id',
        ]);
    }

    #[Route(path: '/{itemtype}/{id}/Timeline/{subitem_type}/{subitem_id}', methods: ['PATCH'], requirements: [
        'subitem_type' => 'Followup|Document|Solution',
        'subitem_id' => '\d+',
    ])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\UpdateRoute(
        schema_name: '{subitem_type}',
        description: 'Update an existing timeline item by ID for a Ticket, Change or Problem'
    )]
    public function updateTimelineItem(Request $request): Response
    {
        /** @var CommonITILObject $item */
        $item = $request->getParameter('_item');
        $subitem_type = $request->getAttribute('subitem_type');

        $parameters = $request->getParameters();
        $required_fields = $this->getRequiredTimelineItemFields($item, $request, $subitem_type);
        // Required fields are used to link to the parent item. We cannot let them be changed
        foreach (array_keys($required_fields) as $field) {
            unset($parameters[$field]);
        }
        $attributes = $request->getAttributes();
        $attributes['id'] = $request->getAttribute('subitem_id');
        return ResourceAccessor::updateBySchema($this->getKnownSubitemSchema($item, $subitem_type, $this->getAPIVersion($request)), $attributes, $parameters);
    }

    #[Route(path: '/{itemtype}/{id}/Timeline/Task/{subitem_id}', methods: ['PATCH'], requirements: [
        'subitem_id' => '\d+',
    ])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\UpdateRoute(
        schema_name: '{itemtype}Task',
        description: 'Update an existing task for a Ticket, Change or Problem'
    )]
    public function updateTimelineTask(Request $request): Response
    {
        /** @var CommonITILObject $item */
        $item = $request->getParameter('_item');

        $parameters = $request->getParameters();
        $required_fields = $this->getRequiredTimelineItemFields($item, $request, 'Task');
        // Required fields are used to link to the parent item. We cannot let them be changed
        foreach (array_keys($required_fields) as $field) {
            unset($parameters[$field]);
        }
        $attributes = $request->getAttributes();
        $attributes['id'] = $request->getAttribute('subitem_id');
        return ResourceAccessor::updateBySchema($this->getKnownSubitemSchema($item, 'Task', $this->getAPIVersion($request)), $attributes, $parameters);
    }

    #[Route(path: '/{itemtype}/{id}/Timeline/Validation/{subitem_id}', methods: ['PATCH'], requirements: [
        'itemtype' => 'Ticket|Change',
        'subitem_id' => '\d+',
    ])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\UpdateRoute(
        schema_name: '{itemtype}Validation',
        description: 'Update an existing validation for a Ticket or Change'
    )]
    public function updateTimelineValidation(Request $request): Response
    {
        /** @var CommonITILObject $item */
        $item = $request->getParameter('_item');

        $parameters = $request->getParameters();
        $required_fields = $this->getRequiredTimelineItemFields($item, $request, 'Validation');
        // Required fields are used to link to the parent item. We cannot let them be changed
        foreach (array_keys($required_fields) as $field) {
            unset($parameters[$field]);
        }
        $attributes = $request->getAttributes();
        $attributes['id'] = $request->getAttribute('subitem_id');
        return ResourceAccessor::updateBySchema($this->getKnownSubitemSchema($item, 'Validation', $this->getAPIVersion($request)), $attributes, $parameters);
    }

    #[Route(path: '/{itemtype}/{id}/Timeline/{subitem_type}/{subitem_id}', methods: ['DELETE'], requirements: [
        'subitem_type' => 'Followup|Document|Solution',
        'subitem_id' => '\d+',
    ])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(
        description: 'Delete a timeline item by ID for a Ticket, Change or Problem'
    )]
    public function deleteTimelineItem(Request $request): Response
    {
        /** @var CommonITILObject $item */
        $item = $request->getParameter('_item');
        $subitem_type = $request->getAttribute('subitem_type');
        $attributes = $request->getAttributes();
        $attributes['id'] = $request->getAttribute('subitem_id');
        return ResourceAccessor::deleteBySchema($this->getKnownSubitemSchema($item, $subitem_type, $this->getAPIVersion($request)), $attributes, $request->getParameters());
    }

    #[Route(path: '/{itemtype}/{id}/Timeline/Task/{subitem_id}', methods: ['DELETE'], requirements: [
        'subitem_id' => '\d+',
    ])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(
        description: 'Delete a task for a Ticket, Change or Problem'
    )]
    public function deleteTimelineTask(Request $request): Response
    {
        /** @var CommonITILObject $item */
        $item = $request->getParameter('_item');
        $attributes = $request->getAttributes();
        $attributes['id'] = $request->getAttribute('subitem_id');
        return ResourceAccessor::deleteBySchema($this->getKnownSubitemSchema($item, 'Task', $this->getAPIVersion($request)), $attributes, $request->getParameters());
    }

    #[Route(path: '/{itemtype}/{id}/Timeline/Validation/{subitem_id}', methods: ['DELETE'], requirements: [
        'itemtype' => 'Ticket|Change',
        'subitem_id' => '\d+',
    ])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(
        description: 'Delete a validation for a Ticket or Change',
    )]
    public function deleteTimelineValidation(Request $request): Response
    {
        /** @var CommonITILObject $item */
        $item = $request->getParameter('_item');
        $attributes = $request->getAttributes();
        $attributes['id'] = $request->getAttribute('subitem_id');
        return ResourceAccessor::deleteBySchema($this->getKnownSubitemSchema($item, 'Validation', $this->getAPIVersion($request)), $attributes, $request->getParameters());
    }

    /**
     * @param CommonITILObject $item
     * @return array{role: string|int, name?: string, realname?: string, firstname?: string, display_name?: string, href: string, type: string}[]
     */
    private static function getCleanTeam(CommonITILObject $item): array
    {
        $team = $item->getTeam();
        $preserved_element_keys = ['role', 'name', 'realname', 'firstname', 'display_name'];
        foreach ($team as &$member) {
            /** @var class-string<CommonDBTM> $member_itemtype */
            $member_itemtype = $member['itemtype'];
            $member_items_id = $member['items_id'];
            // Only keep the allowed properties
            foreach ($member as $k => $v) {
                if (!in_array($k, $preserved_element_keys, true)) {
                    unset($member[$k]);
                }
            }
            // Add a link to the full resource represented by the team member (User, Group, etc)
            $member['id'] = $member_items_id;
            $member['href'] = $member_itemtype::getFormURLWithID($member_items_id);
            $member['type'] = $member_itemtype;
            // Replace role with non-localized textual representation
            try {
                $member['role'] = self::getRoleName($member['role']);
            } catch (InvalidArgumentException) {
                // Leave invalid role as-is
            }
        }
        return $team;
    }

    /**
     * Get the numeric role type given a textual representation or a numeric representation.
     *
     * Only valid roles are returned. If a role is given that is not valid, an exception is thrown instead of returning the
     * invalid role.
     * @param string|int $role The numeric or textual representation of the role
     * @return int The valid numeric role
     * @throws InvalidArgumentException If the textual or numeric role is not valid
     */
    private static function getRoleID(string|int $role): int
    {
        return match ($role) {
            Team::ROLE_REQUESTER, "requester" => Team::ROLE_REQUESTER,
            Team::ROLE_ASSIGNED, "assigned" => Team::ROLE_ASSIGNED,
            Team::ROLE_OBSERVER, "observer", "watcher" => Team::ROLE_OBSERVER,
            default => throw new InvalidArgumentException("Invalid role: $role"),
        };
    }

    /**
     * Get the textual role type given a numeric representation or a textual representation.
     *
     * Only valid roles are returned. If a role is given that is not valid, an exception is thrown instead of returning the
     * invalid role.
     * @param string|int $role The numeric or textual representation of the role
     * @return string The valid role in textual form
     * @throws InvalidArgumentException If the textual or numeric role is not valid
     */
    private static function getRoleName(string|int $role): string
    {
        return match ($role) {
            Team::ROLE_REQUESTER, "requester" => "requester",
            Team::ROLE_ASSIGNED, "assigned" => "assigned",
            Team::ROLE_OBSERVER, "observer", "watcher" => "observer",
            default => throw new InvalidArgumentException("Invalid role: $role"),
        };
    }

    #[Route(path: '/{itemtype}/{id}/TeamMember', methods: ['GET'], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(
        description: 'Get the team members for a specific Ticket, Change or Problem',
        responses: [
            new Doc\Response(schema: new SchemaReference('TeamMember[]')),
        ]
    )]
    public function getTeamMembers(Request $request): Response
    {
        /** @var CommonITILObject $item */
        $item = $request->getParameter('_item');

        if (!$item->can($item->getID(), READ)) {
            return self::getAccessDeniedErrorResponse();
        }

        $team = self::getCleanTeam($item);
        return new JSONResponse($team);
    }

    #[Route(path: '/{itemtype}/{id}/TeamMember/{role}', methods: ['GET'], requirements: [
        'role' => '\w+',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(
        description: 'Get the team members by role for specific Ticket, Change, Problem',
        parameters: [
            new Doc\Parameter(
                name: 'role',
                schema: new Doc\Schema(
                    type: Doc\Schema::TYPE_STRING,
                    enum: ['requester', 'assigned', 'observer']
                ),
                description: 'The role of the team member',
                location: Doc\Parameter::LOCATION_BODY
            ),
        ],
        responses: [
            new Doc\Response(schema: new SchemaReference('TeamMember[]')),
        ]
    )]
    public function getTeamMembersByRole(Request $request): Response
    {
        /** @var CommonITILObject $item */
        $item = $request->getParameter('_item');

        if (!$item->can($item->getID(), READ)) {
            return self::getAccessDeniedErrorResponse();
        }

        $role_id = self::getRoleName($request->getAttribute('role'));

        $team = self::getCleanTeam($item);
        $team = array_filter($team, static fn($v) => $v['role'] === $role_id, ARRAY_FILTER_USE_BOTH);
        return new JSONResponse($team);
    }

    #[Route(path: '/{itemtype}/{id}/TeamMember', methods: ['POST'])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(
        description: 'Add a team member to a specific Ticket, Change or Problem',
        parameters: [
            new Doc\Parameter(
                name: 'type',
                schema: new Doc\Schema(
                    type: Doc\Schema::TYPE_STRING,
                    enum: ['User', 'Group', 'Supplier']
                ),
                description: 'The type of team member. The applicable types of members will depend on the role.',
                location: Doc\Parameter::LOCATION_BODY
            ),
            new Doc\Parameter(
                name: 'id',
                schema: new Doc\Schema(type: Doc\Schema::TYPE_INTEGER),
                description: 'The ID of the team member',
                location: Doc\Parameter::LOCATION_BODY
            ),
            new Doc\Parameter(
                name: 'role',
                schema: new Doc\Schema(
                    type: Doc\Schema::TYPE_STRING,
                    enum: ['requester', 'assigned', 'observer']
                ),
                description: 'The role of the team member',
                location: Doc\Parameter::LOCATION_BODY
            ),
        ]
    )]
    public function addTeamMember(Request $request): Response
    {
        /** @var CommonITILObject $item */
        $item = $request->getParameter('_item');

        if (!$item->can($item->getID(), READ) || !$item->canAssign()) {
            return self::getAccessDeniedErrorResponse();
        }

        $member_itemtype = $request->getParameter('type');
        $member_items_id = $request->getParameter('id');
        $role_id = self::getRoleID($request->getParameter('role'));

        $result = $item->addTeamMember($member_itemtype, $member_items_id, [
            'role' => $role_id,
        ]);
        if ($result) {
            return new JSONResponse(null, 201);
        }
        return self::getInvalidParametersErrorResponse();
    }

    #[Route(path: '/{itemtype}/{id}/TeamMember', methods: ['DELETE'])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\Route(
        description: 'Remove a team member from a specific Ticket, Change or Problem',
        parameters: [
            new Doc\Parameter(
                name: 'type',
                schema: new Doc\Schema(
                    type: Doc\Schema::TYPE_STRING,
                    enum: ['User', 'Group', 'Supplier']
                ),
                description: 'The type of team member. The applicable types of members will depend on the role.',
                location: Doc\Parameter::LOCATION_BODY
            ),
            new Doc\Parameter(
                name: 'id',
                schema: new Doc\Schema(type: Doc\Schema::TYPE_INTEGER),
                description: 'The ID of the team member',
                location: Doc\Parameter::LOCATION_BODY
            ),
            new Doc\Parameter(
                name: 'role',
                schema: new Doc\Schema(
                    type: Doc\Schema::TYPE_STRING,
                    enum: ['requester', 'assigned', 'observer']
                ),
                description: 'The role of the team member',
                location: Doc\Parameter::LOCATION_BODY
            ),
        ]
    )]
    public function removeTeamMember(Request $request): Response
    {
        /** @var CommonITILObject $item */
        $item = $request->getParameter('_item');

        if (!$item->can($item->getID(), READ) || !$item->canAssign()) {
            return self::getAccessDeniedErrorResponse();
        }

        $member_itemtype = $request->getParameter('type');
        $member_items_id = $request->getParameter('id');
        $role_id = self::getRoleID($request->getParameter('role'));

        $result = $item->deleteTeamMember($member_itemtype, $member_items_id, [
            'role' => $role_id,
        ]);
        if ($result) {
            return new JSONResponse(null, 200);
        }
        return self::getInvalidParametersErrorResponse();
    }

    #[Route(path: '/RecurringTicket', methods: ['GET'], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\SearchRoute(schema_name: 'RecurringTicket')]
    public function searchRecurringTickets(Request $request): Response
    {
        return ResourceAccessor::searchBySchema($this->getKnownSchema('RecurringTicket', $this->getAPIVersion($request)), $request->getParameters());
    }

    #[Route(path: '/RecurringTicket/{id}', methods: ['GET'], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\GetRoute(schema_name: 'RecurringTicket')]
    public function getRecurringTicket(Request $request): Response
    {
        return ResourceAccessor::getOneBySchema($this->getKnownSchema('RecurringTicket', $this->getAPIVersion($request)), $request->getAttributes(), $request->getParameters());
    }

    #[Route(path: '/RecurringTicket', methods: ['POST'])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\CreateRoute(schema_name: 'RecurringTicket')]
    public function createRecurringTicket(Request $request): Response
    {
        return ResourceAccessor::createBySchema($this->getKnownSchema('RecurringTicket', $this->getAPIVersion($request)), $request->getParameters(), [self::class, 'getRecurringTicket']);
    }

    #[Route(path: '/RecurringTicket/{id}', methods: ['PATCH'])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\UpdateRoute(schema_name: 'RecurringTicket')]
    public function updateRecurringTicket(Request $request): Response
    {
        return ResourceAccessor::updateBySchema($this->getKnownSchema('RecurringTicket', $this->getAPIVersion($request)), $request->getAttributes(), $request->getParameters());
    }

    #[Route(path: '/RecurringTicket/{id}', methods: ['DELETE'])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\DeleteRoute(schema_name: 'RecurringTicket')]
    public function deleteRecurringTicket(Request $request): Response
    {
        return ResourceAccessor::deleteBySchema($this->getKnownSchema('RecurringTicket', $this->getAPIVersion($request)), $request->getAttributes(), $request->getParameters());
    }

    #[Route(path: '/RecurringChange', methods: ['GET'], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\SearchRoute(schema_name: 'RecurringChange')]
    public function searchRecurringChanges(Request $request): Response
    {
        return ResourceAccessor::searchBySchema($this->getKnownSchema('RecurringChange', $this->getAPIVersion($request)), $request->getParameters());
    }

    #[Route(path: '/RecurringChange/{id}', methods: ['GET'], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\GetRoute(schema_name: 'RecurringChange')]
    public function getRecurringChange(Request $request): Response
    {
        return ResourceAccessor::getOneBySchema($this->getKnownSchema('RecurringChange', $this->getAPIVersion($request)), $request->getAttributes(), $request->getParameters());
    }

    #[Route(path: '/RecurringChange', methods: ['POST'])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\CreateRoute(schema_name: 'RecurringChange')]
    public function createRecurringChange(Request $request): Response
    {
        return ResourceAccessor::createBySchema($this->getKnownSchema('RecurringChange', $this->getAPIVersion($request)), $request->getParameters(), [self::class, 'getRecurringChange']);
    }

    #[Route(path: '/RecurringChange/{id}', methods: ['PATCH'])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\UpdateRoute(schema_name: 'RecurringChange')]
    public function updateRecurringChange(Request $request): Response
    {
        return ResourceAccessor::updateBySchema($this->getKnownSchema('RecurringChange', $this->getAPIVersion($request)), $request->getAttributes(), $request->getParameters());
    }

    #[Route(path: '/RecurringChange/{id}', methods: ['DELETE'])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\DeleteRoute(schema_name: 'RecurringChange')]
    public function deleteRecurringChange(Request $request): Response
    {
        return ResourceAccessor::deleteBySchema($this->getKnownSchema('RecurringChange', $this->getAPIVersion($request)), $request->getAttributes(), $request->getParameters());
    }

    #[Route(path: '/ExternalEvent', methods: ['GET'], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\SearchRoute(schema_name: 'ExternalEvent')]
    public function searchExternalEvent(Request $request): Response
    {
        return ResourceAccessor::searchBySchema($this->getKnownSchema('ExternalEvent', $this->getAPIVersion($request)), $request->getParameters());
    }

    #[Route(path: '/ExternalEvent/{id}', methods: ['GET'], requirements: [
        'id' => '\d+',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\GetRoute(schema_name: 'ExternalEvent')]
    public function getExternalEvent(Request $request): Response
    {
        return ResourceAccessor::getOneBySchema($this->getKnownSchema('ExternalEvent', $this->getAPIVersion($request)), $request->getAttributes(), $request->getParameters());
    }

    #[Route(path: '/ExternalEvent', methods: ['POST'])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\CreateRoute(schema_name: 'ExternalEvent')]
    public function createExternalEvent(Request $request): Response
    {
        return ResourceAccessor::createBySchema($this->getKnownSchema('ExternalEvent', $this->getAPIVersion($request)), $request->getParameters(), [self::class, 'getExternalEvent']);
    }

    #[Route(path: '/ExternalEvent/{id}', methods: ['PATCH'], requirements: [
        'id' => '\d+',
    ])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\UpdateRoute(schema_name: 'ExternalEvent')]
    public function updateExternalEvent(Request $request): Response
    {
        return ResourceAccessor::updateBySchema($this->getKnownSchema('ExternalEvent', $this->getAPIVersion($request)), $request->getAttributes(), $request->getParameters());
    }

    #[Route(path: '/ExternalEvent/{id}', methods: ['DELETE'], requirements: [
        'id' => '\d+',
    ])]
    #[RouteVersion(introduced: '2.0')]
    #[Doc\DeleteRoute(schema_name: 'ExternalEvent')]
    public function deleteExternalEvent(Request $request): Response
    {
        return ResourceAccessor::deleteBySchema($this->getKnownSchema('ExternalEvent', $this->getAPIVersion($request)), $request->getAttributes(), $request->getParameters());
    }

    #[Route(path: '/{itemtype}/{id}/Cost', methods: ['GET'], requirements: [
        'itemtype' => 'Ticket|Change|Problem',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.3')]
    #[Doc\SearchRoute(schema_name: '{itemtype}Cost', description: 'Get the costs for a specific {itemtype}')]
    public function searchCosts(Request $request): Response
    {
        $itemtype = $request->getAttribute('itemtype');
        $schema = $this->getKnownSchema($itemtype . 'Cost', $this->getAPIVersion($request));
        $parent_prop = match ($itemtype) {
            'Ticket' => 'ticket',
            'Change' => 'change',
            'Problem' => 'problem',
            default => throw new RuntimeException(\sprintf('Unexpected type `%s`.', $itemtype)),
        };
        $this->restrictSearch($request, $parent_prop . '.id==' . $request->getAttribute('id'));
        return ResourceAccessor::searchBySchema($schema, $request->getParameters());
    }

    #[Route(path: '/{itemtype}/{id}/Cost', methods: ['POST'], requirements: [
        'itemtype' => 'Ticket|Change|Problem',
    ])]
    #[RouteVersion(introduced: '2.3')]
    #[Doc\CreateRoute(schema_name: '{itemtype}Cost', description: 'Create a new cost for a specific {itemtype}')]
    public function createCost(Request $request): Response
    {
        $itemtype = $request->getAttribute('itemtype');
        $parameters = $request->getParameters();
        $parent_prop = match ($itemtype) {
            'Ticket' => 'ticket',
            'Change' => 'change',
            'Problem' => 'problem',
            default => throw new RuntimeException(\sprintf('Unexpected type `%s`.', $itemtype)),
        };
        $parameters[$parent_prop] = $request->getAttribute('id');
        $schema = $this->getKnownSchema($request->getAttribute('itemtype') . 'Cost', $this->getAPIVersion($request));
        return ResourceAccessor::createBySchema($schema, $parameters, [self::class, 'getCost'], [
            'mapped' => [
                'itemtype' => $itemtype,
                'id' => $request->getAttribute('id'),
            ],
            'id' => 'cost_id',
        ]);
    }

    #[Route(path: '/{itemtype}/{id}/Cost/{cost_id}', methods: ['GET'], requirements: [
        'itemtype' => 'Ticket|Change|Problem',
        'cost_id' => '\d+',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.3')]
    #[Doc\GetRoute(schema_name: '{itemtype}Cost', description: 'Get a specific cost by ID for a specific {itemtype}')]
    public function getCost(Request $request): Response
    {
        $itemtype = $request->getAttribute('itemtype');
        $schema = $this->getKnownSchema($itemtype . 'Cost', $this->getAPIVersion($request));
        return ResourceAccessor::getOneBySchema($schema, ['id' => $request->getAttribute('cost_id')], $request->getParameters());
    }

    #[Route(path: '/{itemtype}/{id}/Cost/{cost_id}', methods: ['PATCH'], requirements: [
        'itemtype' => 'Ticket|Change|Problem',
        'cost_id' => '\d+',
    ])]
    #[RouteVersion(introduced: '2.3')]
    #[Doc\UpdateRoute(schema_name: '{itemtype}Cost', description: 'Update a specific cost by ID for a specific {itemtype}')]
    public function updateCost(Request $request): Response
    {
        $itemtype = $request->getAttribute('itemtype');
        $schema = $this->getKnownSchema($itemtype . 'Cost', $this->getAPIVersion($request));
        return ResourceAccessor::updateBySchema($schema, ['id' => $request->getAttribute('cost_id')], $request->getParameters());
    }

    #[Route(path: '/{itemtype}/{id}/Cost/{cost_id}', methods: ['DELETE'], requirements: [
        'itemtype' => 'Ticket|Change|Problem',
        'cost_id' => '\d+',
    ])]
    #[RouteVersion(introduced: '2.3')]
    #[Doc\DeleteRoute(schema_name: '{itemtype}Cost', description: 'Delete a specific cost by ID for a specific {itemtype}')]
    public function deleteCost(Request $request): Response
    {
        $itemtype = $request->getAttribute('itemtype');
        $schema = $this->getKnownSchema($itemtype . 'Cost', $this->getAPIVersion($request));
        return ResourceAccessor::deleteBySchema($schema, ['id' => $request->getAttribute('cost_id')], $request->getParameters());
    }

    #[Route(path: '/{assistance_itemtype}/{assistance_id}/KBArticle', methods: ['POST'], requirements: [
        'assistance_itemtype' => 'Ticket|Change|Problem',
        'assistance_id' => '\d+',
    ])]
    #[RouteVersion(introduced: '2.3')]
    #[Doc\CreateRoute(
        schema_name: 'KBArticle_Item',
        description: 'Assign a KB article to an item'
    )]
    public function createKBArticleItemLink(Request $request): Response
    {
        $request->setParameter('itemtype', $request->getAttribute('assistance_itemtype'));
        $request->setParameter('items_id', $request->getAttribute('assistance_id'));
        return ResourceAccessor::createBySchema(
            (new KnowbaseController())->getKnownSchema('KBArticle_Item', $this->getAPIVersion($request)),
            $request->getParameters(),
            [self::class, 'getKBArticleItemLink'],
            [
                'mapped' => [
                    'assistance_itemtype' => $request->getAttribute('assistance_itemtype'),
                    'assistance_id' => $request->getAttribute('assistance_id'),
                ],
            ],
        );
    }

    #[Route(path: '/{assistance_itemtype}/{assistance_id}/KBArticle', methods: ['GET'], requirements: [
        'assistance_itemtype' => 'Ticket|Change|Problem',
        'assistance_id' => '\d+',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.3')]
    #[Doc\SearchRoute(
        schema_name: 'KBArticle_Item',
        description: 'List or search KB article links'
    )]
    public function searchKBArticleItemLinks(Request $request): Response
    {
        $this->restrictSearch($request, 'itemtype==' . $request->getAttribute('assistance_itemtype') . ';items_id==' . $request->getAttribute('assistance_id'));
        return ResourceAccessor::searchBySchema((new KnowbaseController())->getKnownSchema('KBArticle_Item', $this->getAPIVersion($request)), $request->getParameters());
    }

    #[Route(path: '/{assistance_itemtype}/{assistance_id}/KBArticle/{id}', methods: ['GET'], requirements: [
        'assistance_itemtype' => 'Ticket|Change|Problem',
        'assistance_id' => '\d+',
        'id' => '\d+',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.3')]
    #[Doc\GetRoute(
        schema_name: 'KBArticle_Item',
        description: 'Get a specific KB article link'
    )]
    public function getKBArticleItemLink(Request $request): Response
    {
        $this->restrictSearch($request, 'itemtype==' . $request->getAttribute('assistance_itemtype') . ';items_id==' . $request->getAttribute('assistance_id'));
        return ResourceAccessor::getOneBySchema((new KnowbaseController())->getKnownSchema('KBArticle_Item', $this->getAPIVersion($request)), $request->getAttributes(), $request->getParameters());
    }

    #[Route(path: '/{assistance_itemtype}/{assistance_id}/KBArticle/{id}', methods: ['PATCH'], requirements: [
        'assistance_itemtype' => 'Ticket|Change|Problem',
        'assistance_id' => '\d+',
        'id' => '\d+',
    ])]
    #[RouteVersion(introduced: '2.3')]
    #[Doc\UpdateRoute(
        schema_name: 'KBArticle_Item',
        description: 'Update a specific KB article link'
    )]
    public function updateKBArticleItemLink(Request $request): Response
    {
        return ResourceAccessor::updateBySchema((new KnowbaseController())->getKnownSchema('KBArticle_Item', $this->getAPIVersion($request)), $request->getAttributes(), $request->getParameters());
    }

    #[Route(path: '/{assistance_itemtype}/{assistance_id}/KBArticle/{id}', methods: ['DELETE'], requirements: [
        'assistance_itemtype' => 'Ticket|Change|Problem',
        'assistance_id' => '\d+',
        'id' => '\d+',
    ])]
    #[RouteVersion(introduced: '2.3')]
    #[Doc\DeleteRoute(
        schema_name: 'KBArticle_Item',
        description: 'Delete a specific KB article link'
    )]
    public function deleteKBArticleItemLink(Request $request): Response
    {
        return ResourceAccessor::deleteBySchema((new KnowbaseController())->getKnownSchema('KBArticle_Item', $this->getAPIVersion($request)), $request->getAttributes(), $request->getParameters());
    }

    #[Route(path: '/PlanningReminder', methods: ['GET'], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.3')]
    #[Doc\SearchRoute(schema_name: 'PlanningReminder')]
    public function searchPlanningReminder(Request $request): Response
    {
        return ResourceAccessor::searchBySchema($this->getKnownSchema('PlanningReminder', $this->getAPIVersion($request)), $request->getParameters());
    }

    #[Route(path: '/PlanningReminder/{id}', methods: ['GET'], requirements: [
        'id' => '\d+',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.3')]
    #[Doc\GetRoute(schema_name: 'PlanningReminder')]
    public function getPlanningReminder(Request $request): Response
    {
        return ResourceAccessor::getOneBySchema($this->getKnownSchema('PlanningReminder', $this->getAPIVersion($request)), $request->getAttributes(), $request->getParameters());
    }

    #[Route(path: '/PendingReason', methods: ['GET'], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.3')]
    #[Doc\SearchRoute(schema_name: 'PendingReason')]
    public function searchPendingReason(Request $request): Response
    {
        return ResourceAccessor::searchBySchema($this->getKnownSchema('PendingReason', $this->getAPIVersion($request)), $request->getParameters());
    }

    #[Route(path: '/PendingReason/{id}', methods: ['GET'], requirements: [
        'id' => '\d+',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.3')]
    #[Doc\GetRoute(schema_name: 'PendingReason')]
    public function getPendingReason(Request $request): Response
    {
        return ResourceAccessor::getOneBySchema($this->getKnownSchema('PendingReason', $this->getAPIVersion($request)), $request->getAttributes(), $request->getParameters());
    }

    #[Route(path: '/PendingReason', methods: ['POST'])]
    #[RouteVersion(introduced: '2.3')]
    #[Doc\CreateRoute(schema_name: 'PendingReason')]
    public function createPendingReason(Request $request): Response
    {
        return ResourceAccessor::createBySchema($this->getKnownSchema('PendingReason', $this->getAPIVersion($request)), $request->getParameters(), [self::class, 'getPendingReason']);
    }

    #[Route(path: '/PendingReason/{id}', methods: ['PATCH'], requirements: [
        'id' => '\d+',
    ])]
    #[RouteVersion(introduced: '2.3')]
    #[Doc\UpdateRoute(schema_name: 'PendingReason')]
    public function updatePendingReason(Request $request): Response
    {
        return ResourceAccessor::updateBySchema($this->getKnownSchema('PendingReason', $this->getAPIVersion($request)), $request->getAttributes(), $request->getParameters());
    }

    #[Route(path: '/PendingReason/{id}', methods: ['DELETE'], requirements: [
        'id' => '\d+',
    ])]
    #[RouteVersion(introduced: '2.3')]
    #[Doc\DeleteRoute(schema_name: 'PendingReason')]
    public function deletePendingReason(Request $request): Response
    {
        return ResourceAccessor::deleteBySchema($this->getKnownSchema('PendingReason', $this->getAPIVersion($request)), $request->getAttributes(), $request->getParameters());
    }

    #[Route(path: '/{itemtype}/{id}/PendingReason', methods: ['GET'], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.3')]
    #[Doc\GetRoute(
        schema_name: 'PendingReason_Item',
        description: 'Get the pending reason for a specific Ticket, Change or Problem'
    )]
    public function getItemPendingReason(Request $request): Response
    {
        $itemtype = $request->getAttribute('itemtype');
        $schema = $this->getKnownSchema('PendingReason_Item', $this->getAPIVersion($request));
        $this->restrictSearch($request, 'itemtype==' . $itemtype);
        return ResourceAccessor::getOneBySchema($schema, ['items_id' => $request->getAttribute('id')], $request->getParameters(), 'items_id');
    }

    #[Route(path: '/{itemtype}/{id}/AssociatedItem', methods: ['PUT'], requirements: [
        'itemtype' => 'Ticket|Change|Problem',
    ])]
    #[RouteVersion(introduced: '2.4')]
    #[Doc\Route(methods: ['PUT'], parameters: [
        new Doc\Parameter(
            name: 'linked_itemtype',
            schema: new Doc\Schema(type: Doc\Schema::TYPE_STRING),
            description: 'The type of the associated item',
            location: Doc\Parameter::LOCATION_BODY
        ),
        new Doc\Parameter(
            name: 'linked_id',
            schema: new Doc\Schema(type: Doc\Schema::TYPE_INTEGER),
            description: 'The ID of the associated item',
            location: Doc\Parameter::LOCATION_BODY
        ),
    ])]
    public function linkAssociatedItemToITILItem(Request $request): Response
    {
        $allowed_types = $_SESSION['glpiactiveprofile']['helpdesk_item_type'];

        /** @var 'Ticket'|'Change'|'Problem' $itil_type */
        $itil_type = $request->getAttribute('itemtype');
        $itil_id = $request->getAttribute('id');
        $itil_fk = $itil_type::getForeignKeyField();
        $link_type = match ($itil_type) {
            Ticket::class => Item_Ticket::class,
            Change::class => Change_Item::class,
            Problem::class => Item_Problem::class,
        };
        $link_item = new $link_type();
        $linked_type = $request->getParameter('linked_itemtype');
        $linked_id = $request->getParameter('linked_id');

        if (!in_array($linked_type, $allowed_types, true)) {
            return self::getAccessDeniedErrorResponse();
        }

        $itil_item = new $itil_type();
        $linked_item = getItemForItemtype($linked_type);
        if (!$linked_item || !$linked_item->can($linked_id, READ) || !$itil_item->can($itil_id, UPDATE)) {
            return self::getAccessDeniedErrorResponse();
        }

        $input = [
            $itil_fk => $request->getAttribute('id'),
            'itemtype' => $linked_type,
            'items_id' => $linked_id,
        ];
        if (!$link_item->can(0, CREATE, $input)) {
            return self::getAccessDeniedErrorResponse();
        }

        if (
            countElementsInTable(
                $link_item::getTable(),
                [
                    'WHERE' => [
                        (string) $link_item::$items_id_1 => $input[(string) $link_item::$items_id_1],
                        (string) $link_item::$itemtype_2   => $input[(string) $link_item::$itemtype_2],
                        (string) $link_item::$items_id_2   => $input[(string) $link_item::$items_id_2],
                    ],
                    'LIMIT' => 1,
                ]
            ) > 0
        ) {
            return new JSONResponse(null, 204);
        }

        $result = $link_item->add($input);
        if ($result) {
            return new JSONResponse(null, 201);
        }
        return self::getInvalidParametersErrorResponse();
    }

    #[Route(path: '/{itemtype}/{id}/AssociatedItem', methods: ['GET'], requirements: [
        'itemtype' => 'Ticket|Change|Problem',
    ], middlewares: [ResultFormatterMiddleware::class])]
    #[RouteVersion(introduced: '2.4')]
    #[Doc\Route(
        methods: ['GET'],
        responses: [new Doc\Response(new SchemaReference('Assistance_AssociatedItem[]'))]
    )]
    public function listAssociatedItems(Request $request): Response
    {
        global $DB;

        $allowed_types = $_SESSION['glpiactiveprofile']['helpdesk_item_type'];

        /** @var 'Ticket'|'Change'|'Problem' $itil_type */
        $itil_type = $request->getAttribute('itemtype');
        $itil_id = $request->getAttribute('id');
        $itil_item = getItemForItemtype($itil_type);
        $link_type = match ($itil_type) {
            Ticket::class => Item_Ticket::class,
            Change::class => Change_Item::class,
            Problem::class => Item_Problem::class,
        };

        if (!$itil_item || empty($allowed_types) || !$itil_item->can($itil_id, READ)) {
            return self::getAccessDeniedErrorResponse();
        }

        $iterator = $DB->request([
            'SELECT' => ['itemtype', 'items_id'],
            'FROM' => $link_type::getTable(),
            'WHERE' => [
                $itil_type::getForeignKeyField() => $itil_id,
                'itemtype' => $allowed_types,
            ],
        ]);

        $itemtype_ids = [];
        foreach ($iterator as $row) {
            $itemtype_ids[$row['itemtype']][] = $row['items_id'];
        }

        $results = [];
        foreach ($itemtype_ids as $itemtype => $ids) {
            $schemas = Schemas::getInstance($this->getAPIVersion($request));
            $schema_name = $schemas->getSchemaNameForItemtype($itemtype);
            if ($schema_name === null) {
                continue;
            }
            $schema = $schemas->getSchema($schema_name);
            if ($schema === null) {
                continue;
            }
            $items_result = ResourceAccessor::searchBySchema($schema, [
                'filter' => 'id=in=(' . implode(',', $ids) . ')',
                'start' => 0,
                'limit' => count($ids),
            ]);
            if ($items_result->getStatusCode() !== 200) {
                continue;
            }
            try {
                $items = json_decode((string) $items_result->getBody(), true);
            } catch (JsonException $e) {
                continue;
            }
            foreach ($items as $item) {
                $results[] = [
                    '_type' => $schema_name,
                    'data' => $item,
                ];
            }
        }
        $result_count = count($results);
        $end = $result_count > 0 ? $result_count - 1 : 0;
        return new JSONResponse($results, 200, [
            'Content-Range' => '0-' . $end . '/' . $result_count,
        ]);
    }

    #[Route(path: '/{itemtype}/{id}/AssociatedItem/{linked_itemtype}/{linked_id}', methods: ['DELETE'], requirements: [
        'itemtype' => 'Ticket|Change|Problem',
        'linked_itemtype' => '\w+',
        'linked_id' => '\d+',
    ])]
    #[RouteVersion(introduced: '2.4')]
    #[Doc\Route(
        methods: ['DELETE'],
        parameters: [
            new Doc\Parameter(
                name: 'linked_itemtype',
                schema: new Doc\Schema(type: Doc\Schema::TYPE_STRING),
                location: Doc\Parameter::LOCATION_PATH
            ),
            new Doc\Parameter(
                name: 'linked_id',
                schema: new Doc\Schema(type: Doc\Schema::TYPE_INTEGER),
                location: Doc\Parameter::LOCATION_PATH
            ),
        ]
    )]
    public function deleteAssociatedItem(Request $request): Response
    {
        /** @var 'Ticket'|'Change'|'Problem' $itil_type */
        $itil_type = $request->getAttribute('itemtype');
        $itil_id = $request->getAttribute('id');
        $linked_type = $request->getAttribute('linked_itemtype');
        $linked_id = $request->getAttribute('linked_id');

        if (!in_array($linked_type, $_SESSION['glpiactiveprofile']['helpdesk_item_type'], true)) {
            return self::getAccessDeniedErrorResponse();
        }

        $link_type = match ($itil_type) {
            Ticket::class => Item_Ticket::class,
            Change::class => Change_Item::class,
            Problem::class => Item_Problem::class,
        };

        $itil_item = getItemForItemtype($itil_type);
        if (!$itil_item || !$itil_item->can($itil_id, READ) || !$itil_item->can($itil_id, UPDATE)) {
            return self::getAccessDeniedErrorResponse();
        }

        $link_item = new $link_type();
        $result = $link_item->deleteByCriteria([
            (string) $link_item::$items_id_1 => $itil_id,
            (string) $link_item::$itemtype_2 => $linked_type,
            (string) $link_item::$items_id_2 => $linked_id,
        ]);

        if ($result) {
            return new JSONResponse(null, 204);
        }
        return self::getInvalidParametersErrorResponse();
    }
}
