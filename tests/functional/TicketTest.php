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

use Calendar;
use CalendarSegment;
use Change;
use CommonITILActor;
use CommonITILObject;
use CommonITILSatisfaction;
use CommonITILValidation;
use Computer;
use Contract;
use CronTask;
use Entity;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Search\SearchOption;
use Glpi\Team\Team;
use Glpi\Tests\DbTestCase;
use Glpi\Tests\Glpi\ITILTrait;
use Glpi\Tests\Glpi\SLMTrait;
use Glpi\Tests\Glpi\ValidationStepTrait;
use Group;
use Group_Ticket;
use Group_User;
use ITILCategory;
use ITILFollowup;
use ITILReminder;
use ITILSolution;
use Laminas\Mail\Storage\Message as MailMessage;
use MailCollector;
use PHPUnit\Framework\Attributes\DataProvider;
use Profile;
use Profile_User;
use ProfileRight;
use Psr\Log\LogLevel;
use Rule;
use Search;
use Session;
use SLA;
use SLM;
use Supplier;
use Supplier_Ticket;
use Symfony\Component\DomCrawler\Crawler;
use Ticket;
use Ticket_Contract;
use Ticket_User;
use TicketSatisfaction;
use TicketTask;
use TicketTemplate;
use TicketTemplateMandatoryField;
use TicketValidation;
use User;
use UserEmail;

use function Safe\copy;
use function Safe\file_get_contents;
use function Safe\json_encode;
use function Safe\ob_end_clean;
use function Safe\ob_get_clean;
use function Safe\ob_start;
use function Safe\strtotime;

/* Test for inc/ticket.class.php */

class TicketTest extends DbTestCase
{
    use ValidationStepTrait;
    use ITILTrait;
    use SLMTrait;

    public static function addActorsProvider(): iterable
    {
        $default_use_notifications = 1;

        $admin_user_id    = getItemByTypeName(User::class, 'glpi', true);
        $tech_user_id     = getItemByTypeName(User::class, 'tech', true);
        $normal_user_id   = getItemByTypeName(User::class, 'normal', true);
        $postonly_user_id = getItemByTypeName(User::class, 'post-only', true);

        $group_1_id = getItemByTypeName(Group::class, '_test_group_1', true);
        $group_2_id = getItemByTypeName(Group::class, '_test_group_2', true);

        $supplier_id = getItemByTypeName(Supplier::class, '_suplier01_name', true);

        $actor_types = ['requester', 'assign', 'observer'];

        foreach ($actor_types as $actor_type) {
            $actor_type_value = constant(CommonITILActor::class . '::' . strtoupper($actor_type));

            // single user
            $expected_actors = [
                [
                    'type'              => $actor_type_value,
                    'itemtype'          => User::class,
                    'items_id'          => $tech_user_id,
                    'use_notification'  => $default_use_notifications,
                    'alternative_email' => '',
                ],
            ];
            // using historical keys
            yield [
                'actors_input'   => [
                    "_users_id_{$actor_type}" => "$tech_user_id",
                ],
                'expected_actors' => $expected_actors,
            ];
            // using _actors key
            yield [
                'actors_input'   => [
                    '_actors' => [
                        $actor_type => [
                            [
                                'itemtype'          => User::class,
                                'items_id'          => $tech_user_id,
                                'use_notification'  => $default_use_notifications,
                                'alternative_email' => '',
                            ],
                        ],
                    ],
                ],
                'expected_actors' => $expected_actors,
            ];

            // single email actor
            $expected_actors = [
                [
                    'type'              => $actor_type_value,
                    'itemtype'          => User::class,
                    'items_id'          => 0,
                    'use_notification'  => 1,
                    'alternative_email' => 'unknownuser@localhost.local',
                ],
            ];
            // using historical keys
            yield [
                'actors_input'   => [
                    "_users_id_{$actor_type}"       => '0',
                    "_users_id_{$actor_type}_notif" => [
                        'use_notification'   => '1',
                        'alternative_email'  => 'unknownuser@localhost.local',
                    ],
                ],
                'expected_actors' => $expected_actors,
            ];
            // using _actors key
            yield [
                'actors_input'   => [
                    '_actors' => [
                        $actor_type => [
                            [
                                'itemtype'          => User::class,
                                'items_id'          => 0,
                                'use_notification'  => 1,
                                'alternative_email' => 'unknownuser@localhost.local',
                            ],
                        ],
                    ],
                ],
                'expected_actors' => $expected_actors,
            ];

            // single group
            $expected_actors = [
                [
                    'type'     => $actor_type_value,
                    'itemtype' => Group::class,
                    'items_id' => $group_1_id,
                ],
            ];
            // using historical keys
            yield [
                'actors_input'   => [
                    "_groups_id_{$actor_type}" => "$group_1_id",
                ],
                'expected_actors' => $expected_actors,
            ];
            // using _actors key
            yield [
                'actors_input'   => [
                    '_actors' => [
                        $actor_type => [
                            [
                                'itemtype' => Group::class,
                                'items_id' => $group_1_id,
                            ],
                        ],
                    ],
                ],
                'expected_actors' => $expected_actors,
            ];

            // multiple actors
            $expected_actors = [
                [
                    'type'              => $actor_type_value,
                    'itemtype'          => User::class,
                    'items_id'          => $tech_user_id,
                    'use_notification'  => 1,
                    'alternative_email' => 'alt-email@localhost.local',
                ],
                [
                    'type'              => $actor_type_value,
                    'itemtype'          => User::class,
                    'items_id'          => $admin_user_id,
                    'use_notification'  => 0,
                    'alternative_email' => '',
                ],
                [
                    'type'              => $actor_type_value,
                    'itemtype'          => User::class,
                    'items_id'          => 0,
                    'use_notification'  => 1,
                    'alternative_email' => 'unknownuser1@localhost.local',
                ],
                [
                    'type'              => $actor_type_value,
                    'itemtype'          => User::class,
                    'items_id'          => 0,
                    'use_notification'  => 1,
                    'alternative_email' => 'unknownuser2@localhost.local',
                ],
                [
                    'type'              => $actor_type_value,
                    'itemtype'          => Group::class,
                    'items_id'          => $group_1_id,
                ],
                [
                    'type'              => $actor_type_value,
                    'itemtype'          => Group::class,
                    'items_id'          => $group_2_id,
                ],
            ];
            // using historical keys
            yield [
                'actors_input'   => [
                    "_users_id_{$actor_type}"       => ["$tech_user_id", "$admin_user_id", '0', '0'],
                    "_users_id_{$actor_type}_notif" => [
                        'use_notification'   => ['1', '0', '1', '1'],
                        'alternative_email'  => ['alt-email@localhost.local', '', 'unknownuser1@localhost.local', 'unknownuser2@localhost.local'],
                    ],
                    "_groups_id_{$actor_type}"      => ["$group_1_id", "$group_2_id"],
                ],
                'expected_actors' => $expected_actors,
            ];
            // using _actors key
            yield [
                'actors_input'   => [
                    '_actors' => [
                        $actor_type => [
                            [
                                'itemtype'          => User::class,
                                'items_id'          => $tech_user_id,
                                'use_notification'  => 1,
                                'alternative_email' => 'alt-email@localhost.local',
                            ],
                            [
                                'itemtype'          => User::class,
                                'items_id'          => $admin_user_id,
                                'use_notification'  => 0,
                                'alternative_email' => '',
                            ],
                            [
                                'itemtype'          => User::class,
                                'items_id'          => 0,
                                'use_notification'  => 1,
                                'alternative_email' => 'unknownuser1@localhost.local',
                            ],
                            [
                                'itemtype'          => User::class,
                                'items_id'          => 0,
                                'use_notification'  => 1,
                                'alternative_email' => 'unknownuser2@localhost.local',
                            ],
                            [
                                'itemtype'          => Group::class,
                                'items_id'          => $group_1_id,
                            ],
                            [
                                'itemtype'          => Group::class,
                                'items_id'          => $group_2_id,
                            ],
                        ],
                    ],
                ],
                'expected_actors' => $expected_actors,
            ];
            // using mix between historical keys and _actors key
            yield [
                'actors_input'   => [
                    "_users_id_{$actor_type}"       => ["$tech_user_id"],
                    "_users_id_{$actor_type}_notif" => [
                        'use_notification'   => ['1'],
                        'alternative_email'  => ['alt-email@localhost.local'],
                    ],
                    '_actors' => [
                        $actor_type => [
                            [
                                'itemtype'          => User::class,
                                'items_id'          => $admin_user_id,
                                'use_notification'  => 0,
                                'alternative_email' => '',
                            ],
                            [
                                'itemtype'          => User::class,
                                'items_id'          => 0,
                                'use_notification'  => 1,
                                'alternative_email' => 'unknownuser1@localhost.local',
                            ],
                            [
                                'itemtype'          => User::class,
                                'items_id'          => 0,
                                'use_notification'  => 1,
                                'alternative_email' => 'unknownuser2@localhost.local',
                            ],
                            [
                                'itemtype'          => Group::class,
                                'items_id'          => $group_1_id,
                            ],
                            [
                                'itemtype'          => Group::class,
                                'items_id'          => $group_2_id,
                            ],
                        ],
                    ],
                ],
                'expected_actors' => $expected_actors,
            ];
        }

        // complete mix
        $expected_actors = [
            [
                'type'              => CommonITILActor::REQUESTER,
                'itemtype'          => User::class,
                'items_id'          => $postonly_user_id,
                'use_notification'  => $default_use_notifications,
                'alternative_email' => '',
            ],
            [
                'type'              => CommonITILActor::REQUESTER,
                'itemtype'          => User::class,
                'items_id'          => $normal_user_id,
                'use_notification'  => $default_use_notifications,
                'alternative_email' => '',
            ],
            [
                'type'              => CommonITILActor::OBSERVER,
                'itemtype'          => User::class,
                'items_id'          => $normal_user_id,
                'use_notification'  => 0,
                'alternative_email' => '',
            ],
            [
                'type'              => CommonITILActor::OBSERVER,
                'itemtype'          => User::class,
                'items_id'          => 0,
                'use_notification'  => 1,
                'alternative_email' => 'obs1@localhost.local',
            ],
            [
                'type'              => CommonITILActor::OBSERVER,
                'itemtype'          => User::class,
                'items_id'          => 0,
                'use_notification'  => 1,
                'alternative_email' => 'obs1@localhost.local',
            ],
            [
                'type'              => CommonITILActor::OBSERVER,
                'itemtype'          => Group::class,
                'items_id'          => $group_1_id,
            ],
            [
                'type'              => CommonITILActor::ASSIGN,
                'itemtype'          => User::class,
                'items_id'          => $tech_user_id,
                'use_notification'  => 1,
                'alternative_email' => 'alternativeemail@localhost.local',
            ],
            [
                'type'              => CommonITILActor::ASSIGN,
                'itemtype'          => Group::class,
                'items_id'          => $group_2_id,
            ],
            [
                'type'              => CommonITILActor::ASSIGN,
                'itemtype'          => Supplier::class,
                'items_id'          => $supplier_id,
            ],
        ];
        // using historical keys
        yield [
            'actors_input'   => [
                '_users_id_requester'       => ["$postonly_user_id", "$normal_user_id"],
                '_users_id_observer'        => ["$normal_user_id", '0', '0'],
                '_users_id_observer_notif'  => [
                    'use_notification'   => ['0', '1', '1'],
                    'alternative_email'  => ['', 'obs1@localhost.local', 'obs2@localhost.local'],
                ],
                '_groups_id_observer'       => ["$group_1_id"],
                '_users_id_assign'          => ["$tech_user_id"],
                '_users_id_assign_notif'    => [
                    'use_notification'   => ['1'],
                    'alternative_email'  => ['alternativeemail@localhost.local'],
                ],
                '_groups_id_assign'         => ["$group_2_id"],
                '_suppliers_id_assign'      => ["$supplier_id"],
            ],
            'expected_actors' => $expected_actors,
        ];
        // using _actors key
        yield [
            'actors_input'   => [
                '_actors' => [
                    'requester' => [
                        [
                            'itemtype'          => User::class,
                            'items_id'          => $postonly_user_id,
                            'use_notification'  => $default_use_notifications,
                            'alternative_email' => '',
                        ],
                        [
                            'itemtype'          => User::class,
                            'items_id'          => $normal_user_id,
                            'use_notification'  => $default_use_notifications,
                            'alternative_email' => '',
                        ],
                    ],
                    'observer' => [
                        [
                            'itemtype'          => User::class,
                            'items_id'          => $normal_user_id,
                            'use_notification'  => 0,
                            'alternative_email' => '',
                        ],
                        [
                            'itemtype'          => User::class,
                            'items_id'          => 0,
                            'use_notification'  => 1,
                            'alternative_email' => 'obs1@localhost.local',
                        ],
                        [
                            'itemtype'          => User::class,
                            'items_id'          => 0,
                            'use_notification'  => 1,
                            'alternative_email' => 'obs2@localhost.local',
                        ],
                        [
                            'itemtype'          => Group::class,
                            'items_id'          => $group_1_id,
                        ],
                    ],
                    'assign' => [
                        [
                            'itemtype'          => User::class,
                            'items_id'          => $tech_user_id,
                            'use_notification'  => 1,
                            'alternative_email' => 'alternativeemail@localhost.local',
                        ],
                        [
                            'itemtype'          => Group::class,
                            'items_id'          => $group_2_id,
                        ],
                        [
                            'itemtype'          => Supplier::class,
                            'items_id'          => $supplier_id,
                        ],
                    ],
                ],
            ],
            'expected_actors' => $expected_actors,
        ];
        // using mix between historical keys and _actors key
        yield [
            'actors_input'   => [
                '_users_id_requester'        => ["$postonly_user_id", "$normal_user_id"],
                '_users_id_observer'        => ['0'],
                '_users_id_observer_notif'  => [
                    'use_notification'   => ['1'],
                    'alternative_email'  => ['obs2@localhost.local'],
                ],
                '_actors' => [
                    'requester' => [
                        // Duplicates actor defined in "_users_id_requester", should not be a problem
                        [
                            'itemtype'          => User::class,
                            'items_id'          => $postonly_user_id,
                            'use_notification'  => $default_use_notifications,
                            'alternative_email' => '',
                        ],
                    ],
                    'observer' => [
                        [
                            'itemtype'          => User::class,
                            'items_id'          => $normal_user_id,
                            'use_notification'  => 0,
                            'alternative_email' => '',
                        ],
                        [
                            'itemtype'          => User::class,
                            'items_id'          => 0,
                            'use_notification'  => 1,
                            'alternative_email' => 'obs1@localhost.local',
                        ],
                        [
                            'itemtype'          => Group::class,
                            'items_id'          => $group_1_id,
                        ],
                    ],
                    'assign' => [
                        [
                            'itemtype'          => User::class,
                            'items_id'          => $tech_user_id,
                            'use_notification'  => 1,
                            'alternative_email' => 'alternativeemail@localhost.local',
                        ],
                        [
                            'itemtype'          => Group::class,
                            'items_id'          => $group_2_id,
                        ],
                        [
                            'itemtype'          => Supplier::class,
                            'items_id'          => $supplier_id,
                        ],
                    ],
                ],
            ],
            'expected_actors' => $expected_actors,
        ];
    }

    #[DataProvider('addActorsProvider')]
    public function testCreateTicketWithActors(array $actors_input, array $expected_actors): void
    {
        $this->login();

        $ticket = new Ticket();
        $ticket_id = $ticket->add(
            [
                'name'        => 'ticket title',
                'content'     => 'a description',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ] + $actors_input
        );
        $this->assertGreaterThan(0, $ticket_id);

        $this->checkActors($ticket, $expected_actors);
    }

    public function testSearchOptions()
    {
        $this->login();

        $last_followup_date = '2016-01-01 00:00:00';
        $last_task_date = '2017-01-01 00:00:00';
        $last_solution_date = '2018-01-01 00:00:00';

        $ticket = new Ticket();
        $ticket_id = $ticket->add(
            [
                'name'        => 'ticket title',
                'content'     => 'a description',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ]
        );

        $followup = new ITILFollowup();
        $followup->add([
            'itemtype'  => $ticket::getType(),
            'items_id' => $ticket_id,
            'content'    => 'followup content',
            'date'       => '2015-01-01 00:00:00',
        ]);

        $followup->add([
            'itemtype'  => $ticket::getType(),
            'items_id' => $ticket_id,
            'content'    => 'followup content',
            'date'       => '2015-02-01 00:00:00',
        ]);

        $task = new TicketTask();
        $this->assertGreaterThan(
            0,
            (int) $task->add([
                'tickets_id'   => $ticket_id,
                'content'      => 'A simple Task',
                'date'         => '2015-01-01 00:00:00',
            ])
        );

        $this->assertGreaterThan(
            0,
            (int) $task->add([
                'tickets_id'   => $ticket_id,
                'content'      => 'A simple Task',
                'date'         => $last_task_date,
            ])
        );

        $this->assertGreaterThan(
            0,
            (int) $task->add([
                'tickets_id'   => $ticket_id,
                'content'      => 'A simple Task',
                'date'         => '2016-01-01 00:00:00',
            ])
        );

        $solution = new ITILSolution();
        $this->assertGreaterThan(
            0,
            (int) $solution->add([
                'itemtype'  => $ticket::getType(),
                'items_id' => $ticket_id,
                'content'    => 'solution content',
                'date_creation' => '2017-01-01 00:00:00',
                'status' => 2,
            ])
        );

        $this->assertGreaterThan(
            0,
            (int) $followup->add([
                'itemtype'  => $ticket::getType(),
                'items_id'  => $ticket_id,
                'add_reopen'   => '1',
                'content'      => 'This is required',
                'date'         => $last_followup_date,
            ])
        );

        $this->assertGreaterThan(
            0,
            (int) $solution->add([
                'itemtype'  => $ticket::getType(),
                'items_id' => $ticket_id,
                'content'    => 'solution content',
                'date_creation' => $last_solution_date,
            ])
        );

        $criteria = [
            [
                'link' => 'AND',
                'field' => 2,
                'searchtype' => 'contains',
                'value' => $ticket_id,
            ],
        ];
        $data   = Search::getDatas($ticket->getType(), ["criteria" => $criteria], [72,73,74]);
        $this->assertSame(1, $data['data']['totalcount']);
        $ticket_with_so = $data['data']['rows'][0]['raw'];
        $this->assertEquals($ticket_id, $ticket_with_so['id']);
        $this->assertTrue(array_key_exists('ITEM_Ticket_72', $ticket_with_so));
        $this->assertEquals($last_followup_date, $ticket_with_so['ITEM_Ticket_72']);
        $this->assertTrue(array_key_exists('ITEM_Ticket_73', $ticket_with_so));
        $this->assertEquals($last_task_date, $ticket_with_so['ITEM_Ticket_73']);
        $this->assertTrue(array_key_exists('ITEM_Ticket_74', $ticket_with_so));
        $this->assertEquals($last_solution_date, $ticket_with_so['ITEM_Ticket_74']);
    }


    public static function updateActorsProvider(): iterable
    {
        foreach (self::addActorsProvider() as $params) {
            yield [
                'add_actors_input'       => [],
                'add_expected_actors'    => [],
                'update_actors_input'    => $params['actors_input'],
                'update_expected_actors' => $params['expected_actors'],
            ];

            // Update without an actor input should not change actors
            yield [
                'add_actors_input'       => $params['actors_input'],
                'add_expected_actors'    => $params['expected_actors'],
                'update_actors_input'    => [],
                'update_expected_actors' => $params['expected_actors'],
            ];
        }

        $postonly_user_id = getItemByTypeName(User::class, 'post-only', true);

        $actor_types = ['requester', 'assign', 'observer'];
        foreach ($actor_types as $actor_type) {
            $actor_type_value = constant(CommonITILActor::class . '::' . strtoupper($actor_type));
            $user_id = $actor_type === 'assign' ? getItemByTypeName(User::class, 'tech', true) : $postonly_user_id;

            // single email actor updated
            yield [
                'add_actors_input'       => [
                    '_actors' => [
                        $actor_type => [
                            [
                                'itemtype'          => User::class,
                                'items_id'          => 0,
                                'use_notification'  => 1,
                                'alternative_email' => 'extern1@localhost.local',
                            ],
                        ],
                    ],
                ],
                'add_expected_actors'    => [
                    [
                        'type'              => $actor_type_value,
                        'itemtype'          => User::class,
                        'items_id'          => 0,
                        'use_notification'  => 1,
                        'alternative_email' => 'extern1@localhost.local',
                    ],
                ],
                'update_actors_input'    => [
                    '_actors' => [
                        $actor_type => [
                            [
                                'itemtype'          => User::class,
                                'items_id'          => 0,
                                'use_notification'  => 0,
                                'alternative_email' => 'extern1@localhost.local',
                            ],
                        ],
                    ],
                ],
                'update_expected_actors' => [
                    [
                        'type'              => $actor_type_value,
                        'itemtype'          => User::class,
                        'items_id'          => 0,
                        'use_notification'  => 0,
                        'alternative_email' => 'extern1@localhost.local',
                    ],
                ],
            ];

            // single email actor replaced
            yield [
                'add_actors_input'       => [
                    '_actors' => [
                        $actor_type => [
                            [
                                'itemtype'          => User::class,
                                'items_id'          => 0,
                                'use_notification'  => 1,
                                'alternative_email' => 'extern1@localhost.local',
                            ],
                        ],
                    ],
                ],
                'add_expected_actors'    => [
                    [
                        'type'              => $actor_type_value,
                        'itemtype'          => User::class,
                        'items_id'          => 0,
                        'use_notification'  => 1,
                        'alternative_email' => 'extern1@localhost.local',
                    ],
                ],
                'update_actors_input'    => [
                    '_actors' => [
                        $actor_type => [
                            [
                                'itemtype'          => User::class,
                                'items_id'          => 0,
                                'use_notification'  => 0,
                                'alternative_email' => 'extern2@localhost.local',
                            ],
                        ],
                    ],
                ],
                'update_expected_actors' => [
                    [
                        'type'              => $actor_type_value,
                        'itemtype'          => User::class,
                        'items_id'          => 0,
                        'use_notification'  => 0,
                        'alternative_email' => 'extern2@localhost.local',
                    ],
                ],
            ];

            // single email actor removed
            yield [
                'add_actors_input'       => [
                    '_actors' => [
                        $actor_type => [
                            [
                                'itemtype'          => User::class,
                                'items_id'          => 0,
                                'use_notification'  => 1,
                                'alternative_email' => 'extern1@localhost.local',
                            ],
                        ],
                    ],
                ],
                'add_expected_actors'    => [
                    [
                        'type'              => $actor_type_value,
                        'itemtype'          => User::class,
                        'items_id'          => 0,
                        'use_notification'  => 1,
                        'alternative_email' => 'extern1@localhost.local',
                    ],
                ],
                'update_actors_input'    => [
                    '_actors' => [
                        $actor_type => [
                        ],
                    ],
                ],
                'update_expected_actors' => [],
            ];

            // add multiple actors, including multiple email actors, add an update for one of them (in mixed order)
            // to validate that the expected email actor is updated
            // also remove an email actor
            yield [
                'add_actors_input'       => [
                    '_actors' => [
                        $actor_type => [
                            [
                                'itemtype'          => User::class,
                                'items_id'          => 0,
                                'use_notification'  => 1,
                                'alternative_email' => 'extern1@localhost.local',
                            ],
                            [
                                'itemtype'          => User::class,
                                'items_id'          => $user_id,
                                'use_notification'  => 1,
                                'alternative_email' => '',
                            ],
                            [
                                'itemtype'          => User::class,
                                'items_id'          => 0,
                                'use_notification'  => 1,
                                'alternative_email' => 'extern2@localhost.local',
                            ],
                            [
                                'itemtype'          => User::class,
                                'items_id'          => 0,
                                'use_notification'  => 1,
                                'alternative_email' => 'extern3@localhost.local',
                            ],
                        ],
                    ],
                ],
                'add_expected_actors'    => [
                    [
                        'type'              => $actor_type_value,
                        'itemtype'          => User::class,
                        'items_id'          => 0,
                        'use_notification'  => 1,
                        'alternative_email' => 'extern1@localhost.local',
                    ],
                    [
                        'type'              => $actor_type_value,
                        'itemtype'          => User::class,
                        'items_id'          => $user_id,
                        'use_notification'  => 1,
                        'alternative_email' => '',
                    ],
                    [
                        'type'              => $actor_type_value,
                        'itemtype'          => User::class,
                        'items_id'          => 0,
                        'use_notification'  => 1,
                        'alternative_email' => 'extern2@localhost.local',
                    ],
                    [
                        'type'              => $actor_type_value,
                        'itemtype'          => User::class,
                        'items_id'          => 0,
                        'use_notification'  => 1,
                        'alternative_email' => 'extern3@localhost.local',
                    ],
                ],
                'update_actors_input'    => [
                    '_actors' => [
                        $actor_type => [
                            [
                                'itemtype'          => User::class,
                                'items_id'          => $user_id,
                                'use_notification'  => 1,
                                'alternative_email' => '',
                            ],
                            [
                                'itemtype'          => User::class,
                                'items_id'          => 0,
                                'use_notification'  => 0,
                                'alternative_email' => 'extern2@localhost.local',
                            ],
                            [
                                'itemtype'          => User::class,
                                'items_id'          => 0,
                                'use_notification'  => 1,
                                'alternative_email' => 'extern1@localhost.local',
                            ],
                        ],
                    ],
                ],
                'update_expected_actors' => [
                    [
                        'type'              => $actor_type_value,
                        'itemtype'          => User::class,
                        'items_id'          => 0,
                        'use_notification'  => 1,
                        'alternative_email' => 'extern1@localhost.local',
                    ],
                    [
                        'type'              => $actor_type_value,
                        'itemtype'          => User::class,
                        'items_id'          => $user_id,
                        'use_notification'  => 1,
                        'alternative_email' => '',
                    ],
                    [
                        'type'              => $actor_type_value,
                        'itemtype'          => User::class,
                        'items_id'          => 0,
                        'use_notification'  => 0,
                        'alternative_email' => 'extern2@localhost.local',
                    ],
                ],
            ];
        }
    }

    #[DataProvider('updateActorsProvider')]
    public function testUpdateTicketWithActors(
        array $add_actors_input,
        array $add_expected_actors,
        array $update_actors_input,
        array $update_expected_actors
    ): void {
        $this->login();

        $ticket = new Ticket();
        $ticket_id = $ticket->add(
            [
                'name'        => 'ticket title',
                'content'     => 'a description',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ] + $add_actors_input
        );
        $this->assertGreaterThan(0, $ticket_id);

        $this->checkActors($ticket, $add_expected_actors);

        $this->assertTrue($ticket->update(['id' => $ticket_id] + $update_actors_input));

        $this->checkActors($ticket, $update_expected_actors);
    }

    /**
     * Check that ticket actors are matching expected actors.
     *
     * @param Ticket $ticket
     * @param array $expected_actors
     *
     * @return void
     */
    private function checkActors(Ticket $ticket, array $expected_actors): void
    {
        foreach ([Ticket_User::class, Group_Ticket::class, Supplier_Ticket::class] as $link_class) {
            $link_obj = new $link_class();

            $expected_actors_for_itemtype = array_filter(
                $expected_actors,
                function (array $actor) use ($link_obj) {
                    return $actor['itemtype'] === getItemtypeForForeignKeyField($link_obj->getActorForeignKey());
                }
            );

            foreach ($expected_actors_for_itemtype as $actor) {
                $actor[$link_obj->getActorForeignKey()] = $actor['items_id'];
                unset($actor['itemtype'], $actor['items_id']);
                $this->assertTrue(
                    $link_obj->getFromDBByCrit(['tickets_id' => $ticket->getID()] + $actor),
                    sprintf('Actor not found: %s', json_encode($actor))
                );
            }
            $this->assertEquals(
                count($expected_actors_for_itemtype),
                $link_obj->countForItem($ticket)
            );
        }
    }

    public function testTasksFromTemplate()
    {
        // 1- create a task category
        $taskcat    = new \TaskCategory();
        $taskcat_id = $taskcat->add([
            'name' => 'my task cat',
        ]);
        $this->assertFalse($taskcat->isNewItem());

        // 2- create some task templates
        $tasktemplate = new \TaskTemplate();
        $ttA_id          = $tasktemplate->add([
            'name'              => 'my task template A',
            'content'           => '<p>my task template A</p>',
            'taskcategories_id' => $taskcat_id,
            'actiontime'        => 60,
            'is_private'        => true,
            'users_id_tech'     => 2,
            'groups_id_tech'    => 0,
            'state'             => \Planning::INFO,
        ]);
        $this->assertFalse($tasktemplate->isNewItem());
        $ttB_id          = $tasktemplate->add([
            'name'              => 'my task template B',
            'content'           => '<p>my task template B</p>',
            'taskcategories_id' => $taskcat_id,
            'actiontime'        => 120,
            'is_private'        => false,
            'users_id_tech'     => 2,
            'groups_id_tech'    => 0,
            'state'             => \Planning::TODO,
        ]);
        $this->assertFalse($tasktemplate->isNewItem());

        // 3 - create a ticket template with the task templates in predefined fields
        $itiltemplate    = new TicketTemplate();
        $itiltemplate_id = $itiltemplate->add([
            'name' => 'my ticket template',
        ]);
        $this->assertFalse($itiltemplate->isNewItem());
        $ttp = new \TicketTemplatePredefinedField();
        $ttp->add([
            'tickettemplates_id' => $itiltemplate_id,
            'num'                => '175',
            'value'              => $ttA_id,
        ]);
        $this->assertFalse($ttp->isNewItem());
        $ttp->add([
            'tickettemplates_id' => $itiltemplate_id,
            'num'                => '176',
            'value'              => $ttB_id,
        ]);
        $this->assertFalse($ttp->isNewItem());

        // 4 - create a ticket category using the ticket template
        $itilcat    = new ITILCategory();
        $itilcat_id = $itilcat->add([
            'name'                        => 'my itil category',
            'ticketltemplates_id_incident' => $itiltemplate_id,
            'tickettemplates_id_demand'   => $itiltemplate_id,
            'is_incident'                 => true,
            'is_request'                  => true,
        ]);
        $this->assertFalse($itilcat->isNewItem());

        // 5 - create a ticket using the ticket category
        $ticket     = new Ticket();
        $tickets_id = $ticket->add([
            'name'                => 'test task template',
            'content'             => 'test task template',
            'itilcategories_id'   => $itilcat_id,
            '_tickettemplates_id' => $itiltemplate_id,
            '_tasktemplates_id'   => [$ttA_id, $ttB_id],
        ]);
        $this->assertFalse($ticket->isNewItem());

        // 6 - check creation of the tasks
        $tickettask = new TicketTask();
        $found_tasks = $tickettask->find(['tickets_id' => $tickets_id], "id ASC");

        // 6.1 -> check first task
        $taskA = array_shift($found_tasks);
        $this->assertEquals('<p>my task template A</p>', $taskA['content']);
        $this->assertEquals($taskcat_id, $taskA['taskcategories_id']);
        $this->assertEquals(60, $taskA['actiontime']);
        $this->assertEquals(1, $taskA['is_private']);
        $this->assertEquals(2, $taskA['users_id_tech']);
        $this->assertEquals(0, $taskA['groups_id_tech']);
        $this->assertEquals(\Planning::INFO, $taskA['state']);

        // 6.2 -> check second task
        $taskB = array_shift($found_tasks);
        $this->assertSame('<p>my task template B</p>', $taskB['content']);
        $this->assertEquals($taskcat_id, $taskB['taskcategories_id']);
        $this->assertEquals(120, $taskB['actiontime']);
        $this->assertEquals(0, $taskB['is_private']);
        $this->assertEquals(2, $taskB['users_id_tech']);
        $this->assertEquals(0, $taskB['groups_id_tech']);
        $this->assertEquals(\Planning::TODO, $taskB['state']);
    }

    public function testAcls()
    {
        $ticket = new Ticket();
        //to fix an undefined index
        $_SESSION["glpiactiveprofile"]["interface"] = '';
        $this->assertFalse((bool) $ticket->canAdminActors());
        $this->assertFalse((bool) $ticket->canAssign());
        $this->assertFalse((bool) $ticket->canAssignToMe());
        $this->assertFalse((bool) $ticket->canUpdate());
        $this->assertFalse((bool) $ticket->canView());
        $this->assertFalse((bool) $ticket->canViewItem());
        $this->assertFalse((bool) $ticket->canSolve());
        $this->assertFalse((bool) $ticket->canApprove());
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'content', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'name', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'priority', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'type', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'location', 'qwerty'));
        $this->assertFalse((bool) $ticket->canCreateItem());
        $this->assertFalse((bool) $ticket->canUpdateItem());
        $this->assertFalse((bool) $ticket->canRequesterUpdateItem());
        $this->assertFalse((bool) $ticket->canDelete());
        $this->assertFalse((bool) $ticket->canDeleteItem());
        $this->assertFalse((bool) $ticket->canAddItem('Document'));
        $this->assertFalse((bool) $ticket->canAddItem('Ticket_Cost'));
        $this->assertFalse((bool) $ticket->canAddFollowups());
        $this->assertFalse((bool) $ticket->canUserAddFollowups(Session::getLoginUserID()));

        $this->login();
        $this->setEntity('Root entity', true);
        $ticket = new Ticket();
        $this->assertTrue((bool) $ticket->canAdminActors()); //=> get 2
        $this->assertTrue((bool) $ticket->canAssign()); //=> get 8192
        $this->assertTrue((bool) $ticket->canAssignToMe());
        $this->assertTrue((bool) $ticket->canUpdate());
        $this->assertTrue((bool) $ticket->canView());
        $this->assertTrue((bool) $ticket->canViewItem());
        $this->assertTrue((bool) $ticket->canSolve());
        $this->assertFalse((bool) $ticket->canApprove());
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'content', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'name', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'priority', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'type', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'location', 'qwerty'));
        $this->assertTrue((bool) $ticket->canCreateItem());
        $this->assertTrue((bool) $ticket->canUpdateItem());
        $this->assertFalse((bool) $ticket->canRequesterUpdateItem());
        $this->assertTrue((bool) $ticket->canDelete());
        $this->assertTrue((bool) $ticket->canDeleteItem());
        $this->assertTrue((bool) $ticket->canAddItem('Document'));
        $this->assertTrue((bool) $ticket->canAddItem('Ticket_Cost'));
        $this->assertTrue((bool) $ticket->canAddFollowups());
        $this->assertTrue((bool) $ticket->canUserAddFollowups(Session::getLoginUserID()));

        $ticket = getItemByTypeName('Ticket', '_ticket01');
        $this->assertTrue((bool) $ticket->canAdminActors()); //=> get 2
        $this->assertTrue((bool) $ticket->canAssign()); //=> get 8192
        $this->assertTrue((bool) $ticket->canAssignToMe());
        $this->assertTrue((bool) $ticket->canUpdate());
        $this->assertTrue((bool) $ticket->canView());
        $this->assertTrue((bool) $ticket->canViewItem());
        $this->assertTrue((bool) $ticket->canSolve());
        $this->assertTrue((bool) $ticket->canApprove());
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'content', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'name', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'priority', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'type', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'location', 'qwerty'));
        $this->assertTrue((bool) $ticket->canCreateItem());
        $this->assertTrue((bool) $ticket->canUpdateItem());
        $this->assertFalse((bool) $ticket->canRequesterUpdateItem());
        $this->assertTrue((bool) $ticket->canDelete());
        $this->assertTrue((bool) $ticket->canDeleteItem());
        $this->assertTrue((bool) $ticket->canAddItem('Document'));
        $this->assertTrue((bool) $ticket->canAddItem('Ticket_Cost'));
        $this->assertTrue((bool) $ticket->canAddFollowups());
        $this->assertTrue((bool) $ticket->canUserAddFollowups(Session::getLoginUserID()));
    }

    public function testPostOnlyAcls()
    {
        $auth = new \Auth();
        $this->assertTrue((bool) $auth->login('post-only', 'postonly', true));

        $ticket = new Ticket();
        $this->assertFalse((bool) $ticket->canAdminActors());
        $this->assertFalse((bool) $ticket->canAssign());
        $this->assertFalse((bool) $ticket->canAssignToMe());
        $this->assertTrue((bool) $ticket->canUpdate());
        $this->assertTrue((bool) $ticket->canView());
        $this->assertFalse((bool) $ticket->canViewItem());
        $this->assertFalse((bool) $ticket->canSolve());
        $this->assertFalse((bool) $ticket->canApprove());
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'content', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'name', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'priority', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'type', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'location', 'qwerty'));
        $this->assertTrue((bool) $ticket->canCreateItem());
        $this->assertFalse((bool) $ticket->canUpdateItem());
        $this->assertFalse((bool) $ticket->canRequesterUpdateItem());
        $this->assertTrue((bool) $ticket->canDelete());
        $this->assertFalse((bool) $ticket->canDeleteItem());
        $this->assertFalse((bool) $ticket->canAddItem('Document'));
        $this->assertFalse((bool) $ticket->canAddItem('Ticket_Cost'));
        $this->assertFalse((bool) $ticket->canAddFollowups());
        $this->assertFalse((bool) $ticket->canUserAddFollowups(Session::getLoginUserID()));

        $this->assertGreaterThan(
            0,
            (int) $ticket->add([
                'name'    => '',
                'content' => 'A ticket to check ACLS',
                '_users_id_requester' => getItemByTypeName('User', 'post-only', true),
            ])
        );

        //reload ticket from DB
        $this->assertTrue((bool) $ticket->getFromDB($ticket->getID()));
        $this->assertFalse((bool) $ticket->canAdminActors());
        $this->assertFalse((bool) $ticket->canAssign());
        $this->assertFalse((bool) $ticket->canAssignToMe());
        $this->assertTrue((bool) $ticket->canUpdate());
        $this->assertTrue((bool) $ticket->canView());
        $this->assertTrue((bool) $ticket->canViewItem());
        $this->assertFalse((bool) $ticket->canSolve());
        $this->assertTrue((bool) $ticket->canApprove());
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'content', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'name', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'priority', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'type', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'location', 'qwerty'));
        $this->assertTrue((bool) $ticket->canCreateItem());
        $this->assertTrue((bool) $ticket->canUpdateItem());
        $this->assertTrue((bool) $ticket->canRequesterUpdateItem());
        $this->assertTrue((bool) $ticket->canDelete());
        $this->assertTrue((bool) $ticket->canDeleteItem());
        $this->assertTrue((bool) $ticket->canAddItem('Document'));
        $this->assertTrue((bool) $ticket->canAddItem('Ticket_Cost'));
        $this->assertTrue((bool) $ticket->canAddFollowups());
        $this->assertTrue((bool) $ticket->canUserAddFollowups(Session::getLoginUserID()));

        $uid = getItemByTypeName('User', TU_USER, true);
        //add a followup to the ticket
        $fup = new ITILFollowup();
        $this->assertGreaterThan(
            0,
            (int) $fup->add([
                'itemtype'  => 'Ticket',
                'items_id'   => $ticket->getID(),
                'users_id'     => $uid,
                'content'      => 'A simple followup',
            ])
        );

        $this->assertTrue((bool) $ticket->getFromDB($ticket->getID()));
        $this->assertFalse((bool) $ticket->canAdminActors());
        $this->assertFalse((bool) $ticket->canAssign());
        $this->assertFalse((bool) $ticket->canAssignToMe());
        $this->assertTrue((bool) $ticket->canUpdate());
        $this->assertTrue((bool) $ticket->canView());
        $this->assertTrue((bool) $ticket->canViewItem());
        $this->assertFalse((bool) $ticket->canSolve());
        $this->assertTrue((bool) $ticket->canApprove());
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'content', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'name', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'priority', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'type', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'location', 'qwerty'));
        $this->assertTrue((bool) $ticket->canCreateItem());
        $this->assertFalse((bool) $ticket->canUpdateItem());
        $this->assertFalse((bool) $ticket->canRequesterUpdateItem());
        $this->assertTrue((bool) $ticket->canDelete());
        $this->assertFalse((bool) $ticket->canDeleteItem());
        $this->assertTrue((bool) $ticket->canAddItem('Document'));
        $this->assertFalse((bool) $ticket->canAddItem('Ticket_Cost'));
        $this->assertTrue((bool) $ticket->canAddFollowups());
        $this->assertTrue((bool) $ticket->canUserAddFollowups(Session::getLoginUserID()));
    }

    public function testTechAcls()
    {
        $auth = new \Auth();
        $this->assertTrue((bool) $auth->login('tech', 'tech', true));

        $ticket = new Ticket();
        $this->assertTrue((bool) $ticket->canAdminActors());
        $this->assertFalse((bool) $ticket->canAssign());
        $this->assertTrue((bool) $ticket->canAssignToMe());
        $this->assertTrue((bool) $ticket->canUpdate());
        $this->assertTrue((bool) $ticket->canView());
        $this->assertTrue((bool) $ticket->canViewItem());
        $this->assertTrue((bool) $ticket->canSolve());
        $this->assertFalse((bool) $ticket->canApprove());
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'content', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'name', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'priority', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'type', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'location', 'qwerty'));
        $this->assertTrue((bool) $ticket->canCreateItem());
        $this->assertTrue((bool) $ticket->canUpdateItem());
        $this->assertFalse((bool) $ticket->canRequesterUpdateItem());
        $this->assertFalse((bool) $ticket->canDelete());
        $this->assertFalse((bool) $ticket->canDeleteItem());
        $this->assertTrue((bool) $ticket->canAddItem('Document'));
        $this->assertTrue((bool) $ticket->canAddItem('Ticket_Cost'));
        $this->assertTrue((bool) $ticket->canAddFollowups());
        $this->assertTrue((bool) $ticket->canUserAddFollowups(Session::getLoginUserID()));

        $this->assertGreaterThan(
            0,
            (int) $ticket->add([
                'name'    => '',
                'content' => 'A ticket to check ACLS',
                '_users_id_assign' => getItemByTypeName("User", 'tech', true),
            ])
        );

        //reload ticket from DB
        $this->assertTrue((bool) $ticket->getFromDB($ticket->getID()));
        $this->assertTrue((bool) $ticket->canAdminActors());
        $this->assertFalse((bool) $ticket->canAssign());
        $this->assertFalse((bool) $ticket->canAssignToMe());
        $this->assertTrue((bool) $ticket->canUpdate());
        $this->assertTrue((bool) $ticket->canView());
        $this->assertTrue((bool) $ticket->canViewItem());
        $this->assertTrue((bool) $ticket->canSolve());
        $this->assertTrue((bool) $ticket->canApprove());
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'content', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'name', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'priority', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'type', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'location', 'qwerty'));
        $this->assertTrue((bool) $ticket->canCreateItem());
        $this->assertTrue((bool) $ticket->canUpdateItem());
        $this->assertTrue((bool) $ticket->canRequesterUpdateItem());
        $this->assertFalse((bool) $ticket->canDelete());
        $this->assertFalse((bool) $ticket->canDeleteItem());
        $this->assertTrue((bool) $ticket->canAddItem('Document'));
        $this->assertTrue((bool) $ticket->canAddItem('Ticket_Cost'));
        $this->assertTrue((bool) $ticket->canAddFollowups());
        $this->assertTrue((bool) $ticket->canUserAddFollowups(Session::getLoginUserID()));

        $uid = getItemByTypeName('User', TU_USER, true);
        //add a followup to the ticket
        $fup = new ITILFollowup();
        $this->assertGreaterThan(
            0,
            (int) $fup->add([
                'itemtype'  => 'Ticket',
                'items_id'   => $ticket->getID(),
                'users_id'     => $uid,
                'content'      => 'A simple followup',
            ])
        );

        $this->assertTrue((bool) $ticket->getFromDB($ticket->getID()));
        $this->assertTrue((bool) $ticket->canAdminActors());
        $this->assertFalse((bool) $ticket->canAssign());
        $this->assertFalse((bool) $ticket->canAssignToMe());
        $this->assertTrue((bool) $ticket->canUpdate());
        $this->assertTrue((bool) $ticket->canView());
        $this->assertTrue((bool) $ticket->canViewItem());
        $this->assertTrue((bool) $ticket->canSolve());
        $this->assertTrue((bool) $ticket->canApprove());
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'content', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'name', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'priority', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'type', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'location', 'qwerty'));
        $this->assertTrue((bool) $ticket->canCreateItem());
        $this->assertTrue((bool) $ticket->canUpdateItem());
        $this->assertFalse((bool) $ticket->canRequesterUpdateItem());
        $this->assertFalse((bool) $ticket->canDelete());
        $this->assertFalse((bool) $ticket->canDeleteItem());
        $this->assertTrue((bool) $ticket->canAddItem('Document'));
        $this->assertTrue((bool) $ticket->canAddItem('Ticket_Cost'));
        $this->assertTrue((bool) $ticket->canAddFollowups());
        $this->assertTrue((bool) $ticket->canUserAddFollowups(Session::getLoginUserID()));

        //drop update ticket right from tech profile
        global $DB;
        $DB->update(
            'glpi_profilerights',
            ['rights' => 168965],
            [
                'profiles_id'  => 6,
                'name'         => 'ticket',
            ]
        );
        //ACLs have changed: login again.
        $this->assertTrue((bool) $auth->login('tech', 'tech', true));

        //reset rights. Done here so ACLs are reset even if tests fails.
        $DB->update(
            'glpi_profilerights',
            ['rights' => 168967],
            [
                'profiles_id'  => 6,
                'name'         => 'ticket',
            ]
        );

        $this->assertTrue((bool) $ticket->getFromDB($ticket->getID()));
        $this->assertFalse((bool) $ticket->canAdminActors());
        $this->assertFalse((bool) $ticket->canAssign());
        $this->assertFalse((bool) $ticket->canAssignToMe());
        $this->assertTrue((bool) $ticket->canUpdate());
        $this->assertTrue((bool) $ticket->canView());
        $this->assertTrue((bool) $ticket->canViewItem());
        $this->assertTrue((bool) $ticket->canSolve());
        $this->assertTrue((bool) $ticket->canApprove());
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'content', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'name', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'priority', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'type', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'location', 'qwerty'));
        $this->assertTrue((bool) $ticket->canCreateItem());
        $this->assertTrue((bool) $ticket->canUpdateItem());
        $this->assertFalse((bool) $ticket->canRequesterUpdateItem());
        $this->assertFalse((bool) $ticket->canDelete());
        $this->assertFalse((bool) $ticket->canDeleteItem());
        $this->assertTrue((bool) $ticket->canAddItem('Document'));
        $this->assertFalse((bool) $ticket->canAddItem('Ticket_Cost'));
        $this->assertTrue((bool) $ticket->canAddFollowups());
        $this->assertTrue((bool) $ticket->canUserAddFollowups(Session::getLoginUserID()));

        $ticket = new Ticket();
        $this->assertGreaterThan(
            0,
            (int) $ticket->add([
                'name'    => '',
                'content' => 'Another ticket to check ACLS',
                '_users_id_assign' => getItemByTypeName("User", 'tech', true),
            ])
        );
        $this->assertTrue((bool) $ticket->getFromDB($ticket->getID()));
        $this->assertFalse((bool) $ticket->canAdminActors());
        $this->assertFalse((bool) $ticket->canAssign());
        $this->assertFalse((bool) $ticket->canAssignToMe());
        $this->assertTrue((bool) $ticket->canUpdate());
        $this->assertTrue((bool) $ticket->canView());
        $this->assertTrue((bool) $ticket->canViewItem());
        $this->assertTrue((bool) $ticket->canSolve());
        $this->assertTrue((bool) $ticket->canApprove());
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'content', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'name', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'priority', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'type', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'location', 'qwerty'));
        $this->assertTrue((bool) $ticket->canCreateItem());
        $this->assertTrue((bool) $ticket->canUpdateItem());
        $this->assertTrue((bool) $ticket->canRequesterUpdateItem());
        $this->assertFalse((bool) $ticket->canDelete());
        $this->assertFalse((bool) $ticket->canDeleteItem());
        $this->assertTrue((bool) $ticket->canAddItem('Document'));
        $this->assertTrue((bool) $ticket->canAddItem('Ticket_Cost'));
        $this->assertTrue((bool) $ticket->canAddFollowups());
        $this->assertTrue((bool) $ticket->canUserAddFollowups(Session::getLoginUserID()));
    }

    public function testNotOwnerAcls()
    {
        $this->login();

        $ticket = new Ticket();
        $this->assertGreaterThan(
            0,
            (int) $ticket->add([
                'name'    => '',
                'content' => 'A ticket to check ACLS',
                '_users_id_assign' => getItemByTypeName("User", TU_USER, true),
            ])
        );

        $auth = new \Auth();
        $this->assertTrue((bool) $auth->login('tech', 'tech', true));

        //reload ticket from DB
        $this->assertTrue((bool) $ticket->getFromDB($ticket->getID()));
        $this->assertTrue((bool) $ticket->canAdminActors());
        $this->assertFalse((bool) $ticket->canAssign());
        $this->assertFalse((bool) $ticket->canAssignToMe());
        $this->assertTrue((bool) $ticket->canUpdate());
        $this->assertTrue((bool) $ticket->canView());
        $this->assertTrue((bool) $ticket->canViewItem());
        $this->assertTrue((bool) $ticket->canSolve());
        $this->assertFalse((bool) $ticket->canApprove());
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'content', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'name', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'priority', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'type', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'location', 'qwerty'));
        $this->assertTrue((bool) $ticket->canCreateItem());
        $this->assertTrue((bool) $ticket->canUpdateItem());
        $this->assertFalse((bool) $ticket->canRequesterUpdateItem());
        $this->assertFalse((bool) $ticket->canDelete());
        $this->assertFalse((bool) $ticket->canDeleteItem());
        $this->assertTrue((bool) $ticket->canAddItem('Document'));
        $this->assertTrue((bool) $ticket->canAddItem('Ticket_Cost'));
        $this->assertTrue((bool) $ticket->canAddFollowups());
        $this->assertTrue((bool) $ticket->canUserAddFollowups(Session::getLoginUserID()));

        //drop update ticket right from tech profile
        global $DB;
        $this->assertTrue(
            $DB->update(
                'glpi_profilerights',
                ['rights' => 168965],
                [
                    'profiles_id'  => 6,
                    'name'         => 'ticket',
                ]
            )
        );
        //ACLs have changed: login again.
        $this->assertTrue((bool) $auth->login('tech', 'tech', true));

        //reset rights. Done here so ACLs are reset even if tests fails.
        $this->assertTrue(
            $DB->update(
                'glpi_profilerights',
                ['rights' => 168967],
                [
                    'profiles_id'  => 6,
                    'name'         => 'ticket',
                ]
            )
        );

        $this->assertTrue((bool) $ticket->getFromDB($ticket->getID()));
        $this->assertFalse((bool) $ticket->canAdminActors());
        $this->assertFalse((bool) $ticket->canAssign());
        $this->assertFalse((bool) $ticket->canAssignToMe());
        $this->assertTrue((bool) $ticket->canUpdate());
        $this->assertTrue((bool) $ticket->canView());
        $this->assertTrue((bool) $ticket->canViewItem());
        $this->assertFalse((bool) $ticket->canSolve());
        $this->assertFalse((bool) $ticket->canApprove());
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'content', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'name', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'priority', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'type', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'location', 'qwerty'));
        $this->assertTrue((bool) $ticket->canCreateItem());
        $this->assertFalse((bool) $ticket->canUpdateItem());
        $this->assertFalse((bool) $ticket->canRequesterUpdateItem());
        $this->assertFalse((bool) $ticket->canDelete());
        $this->assertFalse((bool) $ticket->canDeleteItem());
        $this->assertTrue((bool) $ticket->canAddItem('Document'));
        $this->assertFalse((bool) $ticket->canAddItem('Ticket_Cost'));
        $this->assertTrue((bool) $ticket->canAddFollowups());
        $this->assertTrue((bool) $ticket->canUserAddFollowups(Session::getLoginUserID()));

        // post only tests
        $this->assertTrue((bool) $auth->login('post-only', 'postonly', true));
        $this->assertTrue((bool) $ticket->getFromDB($ticket->getID()));
        $this->assertFalse((bool) $ticket->canAdminActors());
        $this->assertFalse((bool) $ticket->canAssign());
        $this->assertFalse((bool) $ticket->canAssignToMe());
        $this->assertTrue((bool) $ticket->canUpdate());
        $this->assertTrue((bool) $ticket->canView());
        $this->assertFalse((bool) $ticket->canViewItem());
        $this->assertFalse((bool) $ticket->canSolve());
        $this->assertFalse((bool) $ticket->canApprove());
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'content', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'name', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'priority', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'type', 'qwerty'));
        $this->assertTrue((bool) $ticket->canMassiveAction('update', 'location', 'qwerty'));
        $this->assertTrue((bool) $ticket->canCreateItem());
        $this->assertFalse((bool) $ticket->canUpdateItem());
        $this->assertFalse((bool) $ticket->canRequesterUpdateItem());
        $this->assertTrue((bool) $ticket->canDelete());
        $this->assertFalse((bool) $ticket->canDeleteItem());
        $this->assertFalse((bool) $ticket->canAddItem('Document'));
        $this->assertFalse((bool) $ticket->canAddItem('Ticket_Cost'));
        $this->assertFalse((bool) $ticket->canAddFollowups());
        $this->assertFalse((bool) $ticket->canUserAddFollowups(Session::getLoginUserID()));
    }

    /**
     * Checks showForm() output
     *
     * @param Ticket $ticket   Ticket instance
     * @param bool $name     Name is editable
     * @param bool $textarea Content is editable
     * @param bool $priority Priority can be changed
     * @param bool $save     Save button is present
     * @param bool $assign   Can assign
     *
     * @return void
     */
    private function checkFormOutput(
        Ticket $ticket,
        $name = true,
        $textarea = true,
        $priority = true,
        $save = true,
        $assign = true,
        $openDate = true,
        $timeOwnResolve = true,
        $type = true,
        $status = true,
        $urgency = true,
        $impact = true,
        $category = true,
        $requestSource = true,
        $location = true,
        $itil_form = true,
        $cancel_ticket = false,
    ) {
        ob_start();
        $ticket->showForm($ticket->getID());
        $output = ob_get_contents();
        ob_end_clean();
        $crawler = new Crawler($output);

        $backtrace = debug_backtrace(0, 1);
        $caller = "File: {$backtrace[0]['file']} Function: {$backtrace[0]['function']}:{$backtrace[0]['line']}";
        // Opening date, editable
        $matches = iterator_to_array($crawler->filter("#itil-data input[name=date]:not([disabled])"));
        $this->assertCount(($openDate === true ? 1 : 0), $matches, "RW Opening date $caller");

        // Time to own, editable
        $matches = iterator_to_array($crawler->filter("#itil-data input[name=time_to_own]:not([disabled])"));
        $this->assertCount(($timeOwnResolve === true ? 1 : 0), $matches, "Time to own editable $caller");

        // Time to resolve, editable
        $matches = iterator_to_array($crawler->filter("#itil-data input[name=time_to_resolve]:not([disabled])"));
        $this->assertCount(($timeOwnResolve === true ? 1 : 0), $matches, "Time to resolve $caller");

        //Type
        $matches = iterator_to_array($crawler->filter("#itil-data select[name=type]:not([disabled])"));
        $this->assertCount(($type === true ? 1 : 0), $matches, "Type $caller");

        //Status
        $matches = iterator_to_array($crawler->filter("#itil-data select[name=status]:not([disabled])"));
        $this->assertCount(($status === true ? 1 : 0), $matches, "Status $caller");

        //Urgency
        $matches = iterator_to_array($crawler->filter("#itil-data select[name=urgency]:not([disabled])"));
        $this->assertCount(($urgency === true ? 1 : 0), $matches, "Urgency $caller");

        //Impact
        $matches = iterator_to_array($crawler->filter("#itil-data select[name=impact]:not([disabled])"));
        $this->assertCount(($impact === true ? 1 : 0), $matches, "Impact $caller");

        //Category
        $matches = iterator_to_array($crawler->filter("#itil-data select[name=itilcategories_id]:not([disabled])"));
        $this->assertCount(($category === true ? 1 : 0), $matches, "Category $caller");

        //Request source file_put_contents('/tmp/out.html', $output)
        $matches = iterator_to_array($crawler->filter("#itil-data select[name=requesttypes_id]:not([disabled])"));
        $this->assertCount(($requestSource === true ? 1 : 0), $matches, "Request source $caller");

        //Location
        $matches = iterator_to_array($crawler->filter("#itil-data select[name=locations_id]:not([disabled])"));
        $this->assertCount(($location === true ? 1 : 0), $matches, "Location $caller");

        //Priority, editable
        $matches = iterator_to_array($crawler->filter("#itil-data select[name=priority]:not([disabled])"));
        $this->assertCount(($priority === true ? 1 : 0), $matches, "RW priority $caller");

        //Save button
        $matches = iterator_to_array($crawler->filter("#itil-footer button[type=submit][name=update]:not([disabled])"));
        $this->assertCount(($save === true ? 1 : 0), $matches, ($save === true ? 'Save button missing' : 'Save button present') . ' ' . $caller);

        // Check that the itil form exist
        $matches = iterator_to_array($crawler->filter("#itil-form"));
        $this->assertCount(
            ($itil_form === true ? 1 : 0),
            $matches,
            ($itil_form === true ? 'ITIL form' : 'ITIL form present') . ' ' . $caller
        );

        // Cancel ticket button
        $matches = iterator_to_array($crawler->filter("button:contains('Cancel ticket')"));
        $this->assertCount(
            ($cancel_ticket === true ? 1 : 0),
            $matches,
            'Cancel ticket ' . ($cancel_ticket === true ? 'missing' : 'present')
        );


        //Assign to
        /*preg_match(
          '|.*<select name=\'_itil_assign\[_type\]\'[^>]*>.*|',
          $output,
          $matches
        );
        $this->assertCount(($assign === true ? 1 : 0), $matches);*/
    }

    public function testForm()
    {
        $this->login();
        $this->setEntity('Root entity', true);
        $ticket = getItemByTypeName('Ticket', '_ticket01');

        $this->checkFormOutput($ticket);
    }

    public static function showFormFieldsWithoutUpdateRightProvider(): iterable
    {
        yield 'requester without UPDATE right' => ['normal', 'normal', true];
        yield 'technician with UPDATE right' => ['tech', 'tech', false];
    }

    #[DataProvider('showFormFieldsWithoutUpdateRightProvider')]
    public function testShowFormFieldsWithoutUpdateRight(string $login, string $password, bool $readonly): void
    {
        $this->login();
        $ticket = $this->createItem(Ticket::class, [
            'name'                => __FUNCTION__,
            'content'             => __FUNCTION__,
            'entities_id'         => $this->getTestRootEntity(only_id: true),
            'externalid'          => 'ext-' . $login,
            '_users_id_requester' => getItemByTypeName(User::class, $login, true),
        ]);

        $this->login($login, $password);
        $this->assertTrue($ticket->can($ticket->getID(), UPDATE));

        ob_start();
        $ticket->showForm($ticket->getID());
        $crawler = new Crawler(ob_get_clean());

        // fields dropped on save without UPDATE right
        foreach (['input[name=externalid]', 'select[name=type]'] as $selector) {
            $field = $crawler->filter('#itil-data ' . $selector);
            $this->assertCount(1, $field, $selector);
            $this->assertSame($readonly, $field->attr('disabled') !== null, $selector);
        }

        // initial fields still editable by the requester
        $this->assertNull($crawler->filter('#itil-data select[name=urgency]')->attr('disabled'));
        $this->assertCount(1, $crawler->filter('.edit-timeline-item'));
        $this->assertCount(1, $crawler->filter('#single-action'));

        ob_start();
        Ticket::showEditDescriptionForm($ticket);
        $crawler = new Crawler(ob_get_clean());
        $this->assertSame($readonly, $crawler->filter('select[name=users_id_recipient]')->attr('disabled') !== null);
        $this->assertNull($crawler->filter('input[name=name]')->attr('disabled'));
    }

    public function testShowFormFromItemUsesItemEntity(): void
    {
        // Arrange: an asset in a sub-entity, while the current (default)
        // session entity is its parent entity
        $this->login('glpi', 'glpi');

        $root_entity = $this->getTestRootEntity(only_id: true);
        $item_entity = getItemByTypeName('Entity', '_test_child_2', true);
        $computer = $this->createItem(Computer::class, [
            'name'        => 'A computer used to create a ticket from item',
            'entities_id' => $item_entity,
        ]);

        // Active entity is the parent entity (with access to its sub-entities),
        // which is not the same as the asset's own entity
        $this->assertTrue(Session::changeActiveEntities($root_entity, true));

        $ticket = new Ticket();
        $ticket->getEmpty();

        // Act: render form for a new ticket created from the asset
        ob_start();
        $ticket->showForm($ticket->getID(), [
            '_add_fromitem' => true,
            'itemtype'      => Computer::class,
            'items_id'      => [Computer::class => [$computer->getID()]],
        ]);
        ob_get_clean();

        // Assert: the ticket entity follows the asset entity, not the
        // currently active session entity
        $this->assertEquals($item_entity, (int) $ticket->fields['entities_id']);
        $this->assertNotEquals($root_entity, (int) $ticket->fields['entities_id']);
    }

    public function testShowFormFromItemIgnoresInaccessibleItemEntity(): void
    {
        // Arrange: an asset in an entity the current session has no access to
        $this->login('glpi', 'glpi');

        $item_entity = getItemByTypeName('Entity', '_test_child_2', true);
        $computer = $this->createItem(Computer::class, [
            'name'        => 'A computer in an entity the session cannot access',
            'entities_id' => $item_entity,
        ]);

        $active_entity = getItemByTypeName('Entity', '_test_child_1', true);
        // Restrict the active session to a sibling entity only (no access to
        // the asset's entity, even though the user's profile is recursive
        // from a common ancestor)
        $this->assertTrue(Session::changeActiveEntities($active_entity, false));

        $ticket = new Ticket();
        $ticket->getEmpty();

        // Act: render form for a new ticket created from the (inaccessible) asset
        ob_start();
        $ticket->showForm($ticket->getID(), [
            '_add_fromitem' => true,
            'itemtype'      => Computer::class,
            'items_id'      => [Computer::class => [$computer->getID()]],
        ]);
        ob_get_clean();

        // Assert: the ticket falls back to the active session entity, the
        // asset entity is NOT used since the session has no access to it
        $this->assertEquals($active_entity, (int) $ticket->fields['entities_id']);
        $this->assertNotEquals($item_entity, (int) $ticket->fields['entities_id']);
    }

    public function testFormPostOnly()
    {
        $auth = new \Auth();
        $this->assertTrue((bool) $auth->login('post-only', 'postonly', true));

        //create a new ticket
        $ticket = new Ticket();
        $this->assertGreaterThan(
            0,
            (int) $ticket->add([
                'name'    => '',
                'content' => 'A ticket to check displayed postonly form',
            ])
        );
        $this->assertTrue($ticket->getFromDB($ticket->getId()));

        $this->checkFormOutput(
            $ticket,
            name: false,
            textarea: true,
            priority: false,
            save: false,
            assign: false,
            openDate: false,
            timeOwnResolve: false,
            type: false,
            status: false,
            urgency: false,
            impact: false,
            category: false,
            requestSource: false,
            location: false,
            itil_form: true,
            cancel_ticket: true,
        );

        $uid = getItemByTypeName('User', TU_USER, true);
        //add a followup to the ticket
        $fup = new ITILFollowup();
        $this->assertGreaterThan(
            0,
            (int) $fup->add([
                'itemtype'  => 'Ticket',
                'items_id'   => $ticket->getID(),
                'users_id'     => $uid,
                'content'      => 'A simple followup',
            ])
        );

        $this->checkFormOutput(
            $ticket,
            $name = false,
            $textarea = false,
            $priority = false,
            $save = false,
            $assign = false,
            $openDate = false,
            $timeOwnResolve = false,
            $type = false,
            $status = false,
            $urgency = false,
            $impact = false,
            $category = false,
            $requestSource = false,
            $location = false,
            itil_form: true,
            cancel_ticket: false, // Can no longer cancel once a followup is added
        );

        // Display extra fields
        $this->login('glpi', 'glpi'); // Need to be admin to update entities
        $this->updateItem(Entity::class, 0, [
            'show_tickets_properties_on_helpdesk' => 1,
        ]);
        $this->login('post-only', 'postonly');
        $this->checkFormOutput(
            $ticket,
            name: false,
            textarea: false,
            priority: false,
            save: false,
            assign: false,
            openDate: false,
            timeOwnResolve: false,
            type: false,
            status: false,
            urgency: false,
            impact: false,
            category: false,
            requestSource: false,
            location: false,
            itil_form: true,
            cancel_ticket: false, // Can no longer cancel once a followup is added
        );
    }

    public function testFormTech()
    {
        //create a new ticket with tu user
        $auth = new \Auth();
        $this->login();
        $ticket = new Ticket();
        $this->assertGreaterThan(
            0,
            (int) $ticket->add([
                'name'                => '',
                'content'             => 'A ticket to check displayed tech form',
                '_users_id_requester' => '3', // post-only
                '_users_id_assign'    => '4', // tech
            ])
        );
        $this->assertTrue($ticket->getFromDB($ticket->getId()));

        //check output with default ACLs
        $this->changeTechRights(['ticket' => null]);
        $this->checkFormOutput(
            $ticket,
            $name = false,
            $textarea = true,
            $priority = false,
            $save = true,
            $assign = false,
            $openDate = true,
            $timeOwnResolve = true,
            $type = true,
            $status = true,
            $urgency = true,
            $impact = true,
            $category = true,
            $requestSource = true,
            $location = true
        );

        //drop UPDATE ticket right from tech profile (still with OWN): only initial fields are saved
        $this->changeTechRights(['ticket' => 168965]);
        $this->checkFormOutput(
            $ticket,
            $name = false,
            $textarea = true,
            $priority = false,
            $save = true,
            $assign = false,
            $openDate = false,
            $timeOwnResolve = false,
            $type = false,
            $status = false,
            $urgency = true,
            $impact = false,
            $category = true,
            $requestSource = false,
            $location = false
        );

        //without UPDATE right, STEAL right still allows to save the status (see handleTemplateFields())
        $this->changeTechRights(['ticket' => 168965 | Ticket::STEAL]);
        $this->checkFormOutput(
            $ticket,
            name: false,
            textarea: true,
            priority: false,
            save: true,
            assign: false,
            openDate: false,
            timeOwnResolve: false,
            type: false,
            status: true,
            urgency: true,
            impact: false,
            category: true,
            requestSource: false,
            location: false
        );

        //drop UPDATE ticket right from tech profile (without OWN)
        $this->changeTechRights(['ticket' => 136197]);
        $this->checkFormOutput(
            $ticket,
            $name = false,
            $textarea = false,
            $priority = false,
            $save = false,
            $assign = false,
            $openDate = false,
            $timeOwnResolve = false,
            $type = false,
            $status = false,
            $urgency = false,
            $impact = false,
            $category = false,
            $requestSource = false,
            $location = false
        );

        // only assign and priority right for tech (without UPDATE and OWN rights): ASSIGN allows to save the status
        $this->changeTechRights(['ticket' => 94209]);
        $this->checkFormOutput(
            $ticket,
            $name = false,
            $textarea = false,
            $priority = true,
            $save = true,
            $assign = true,
            $openDate = false,
            $timeOwnResolve = false,
            $type = false,
            $status = true,
            $urgency = false,
            $impact = false,
            $category = false,
            $requestSource = false,
            $location = false
        );

        $this->changeTechRights([
            'ticket'    => 168967,
            'slm'       => 256,
        ]);
        $this->checkFormOutput(
            $ticket,
            $name = true,
            $textarea = true,
            $priority = false,
            $save = true,
            $assign = true,
            $openDate = true,
            $timeOwnResolve = true,
            $type = true,
            $status = true,
            $urgency = true,
            $impact = true,
            $category = true,
            $requestSource = true,
            $location = true
        );

        $this->changeTechRights([
            'ticket'    => 168967,
            'slm'       => 255,
        ]);
        $this->checkFormOutput(
            $ticket,
            $name = true,
            $textarea = true,
            $priority = false,
            $save = true,
            $assign = true,
            $openDate = true,
            $timeOwnResolve = false,
            $type = true,
            $status = true,
            $urgency = true,
            $impact = true,
            $category = true,
            $requestSource = true,
            $location = true
        );

        // no update rights, only display for tech
        $this->changeTechRights(['ticket' => 3077]);
        $this->checkFormOutput(
            $ticket,
            $name = false,
            $textarea = false,
            $priority = false,
            $save = false,
            $assign = false,
            $openDate = false,
            $timeOwnResolve = false,
            $type = false,
            $status = false,
            $urgency = false,
            $impact = false,
            $category = false,
            $requestSource = false,
            $location = false
        );

        $uid = getItemByTypeName('User', TU_USER, true);
        //add a followup to the ticket
        $fup = new ITILFollowup();
        $this->assertGreaterThan(
            0,
            (int) $fup->add([
                'itemtype'  => 'Ticket',
                'items_id'   => $ticket->getID(),
                'users_id'     => $uid,
                'content'      => 'A simple followup',
            ])
        );

        //check output with changed ACLs when a followup has been added
        $this->checkFormOutput(
            $ticket,
            $name = false,
            $textarea = false,
            $priority = false,
            $save = false,
            $assign = false,
            $openDate = false,
            $timeOwnResolve = false,
            $type = false,
            $status = false,
            $urgency = false,
            $impact = false,
            $category = false,
            $requestSource = false,
            $location = false
        );
    }

    /**
     * Update tech user rights (and relogin to apply these rights)
     *
     * $rights parameter is an array with the following format:
     * key : object type (e.g. ticket)
     * value : right (e.g. \Ticket::READNEWTICKET)
     * @param array<string, int> $rights
     * @throws \Exception
     */
    public function changeTechRights(array $rights): void
    {
        global $DB;

        $default_rights = [
            'ticket'    => 168967,
            'slm'       => 255,
        ];

        foreach ($rights as $name => $value) {
            if (is_array($value) && isset($value['default'])) {
                $default_rights[$name] = $value;
            }
            $default_value = $default_rights[$name] ?? null;
            if ($default_value === null) {
                throw new \Exception("Unknown right $name with no default value specified");
            }
            if ($value === null) {
                $value = $default_value;
            }

            // set new rights
            $this->assertTrue(
                $DB->update(
                    'glpi_profilerights',
                    ['rights' => $value],
                    [
                        'profiles_id'  => 6,
                        'name'         => $name,
                    ]
                )
            );

            //ACLs have changed: login again.
            $auth = new \Auth();
            $this->assertTrue((bool) $auth->Login('tech', 'tech', true));

            if ($rights != $default_value) {
                //reset rights. Done here so ACLs are reset even if tests fails.
                $this->assertTrue(
                    $DB->update(
                        'glpi_profilerights',
                        ['rights' => $default_value],
                        [
                            'profiles_id'  => 6,
                            'name'         => $name,
                        ]
                    )
                );
            }
        }
    }

    public function testPriorityAcl()
    {
        $this->login();

        $ticket = new Ticket();
        $this->assertGreaterThan(
            0,
            (int) $ticket->add([
                'name'    => '',
                'content' => 'A ticket to check priority ACLS',
            ])
        );

        $auth = new \Auth();
        $this->assertTrue((bool) $auth->login('tech', 'tech', true));
        $this->assertTrue((bool) $ticket->getFromDB($ticket->getID()));

        $this->assertFalse((bool) Session::haveRight(Ticket::$rightname, Ticket::CHANGEPRIORITY));
        //check output with default ACLs
        $this->checkFormOutput(
            $ticket,
            $name = false,
            $textarea = true,
            $priority = false,
            $save = true,
            $assign = false,
            $openDate = true,
            $timeOwnResolve = true,
            $type = true,
            $status = true,
            $urgency = true,
            $impact = true,
            $category = true,
            $requestSource = true,
            $location = true
        );

        //Add priority right from tech profile
        global $DB;
        $this->assertTrue(
            $DB->update(
                'glpi_profilerights',
                ['rights' => 234503],
                [
                    'profiles_id'  => 6,
                    'name'         => 'ticket',
                ]
            )
        );

        //ACLs have changed: login again.
        $this->assertTrue((bool) $auth->login('tech', 'tech', true));

        //reset rights. Done here so ACLs are reset even if tests fails.
        $this->assertTrue(
            $DB->update(
                'glpi_profilerights',
                ['rights' => 168967],
                [
                    'profiles_id'  => 6,
                    'name'         => 'ticket',
                ]
            )
        );

        $this->assertTrue((bool) Session::haveRight(Ticket::$rightname, Ticket::CHANGEPRIORITY));
        //check output with changed ACLs
        $this->checkFormOutput(
            $ticket,
            $name = false,
            $textarea = true,
            $priority = true,
            $save = true,
            $assign = false,
            $openDate = true,
            $timeOwnResolve = true,
            $type = true,
            $status = true,
            $urgency = true,
            $impact = true,
            $category = true,
            $requestSource = true,
            $location = true
        );
    }

    public function testAssignAcl()
    {
        $this->login();

        $ticket = new Ticket();
        $this->assertGreaterThan(
            0,
            (int) $ticket->add([
                'name'    => '',
                'content' => 'A ticket to check assign ACLS',
                '_users_id_assign' => getItemByTypeName("User", TU_USER, true),
            ])
        );

        $auth = new \Auth();
        $this->assertTrue((bool) $auth->login('tech', 'tech', true));
        $this->assertTrue((bool) $ticket->getFromDB($ticket->getID()));

        $this->assertFalse((bool) $ticket->canAssign());
        $this->assertFalse((bool) $ticket->canAssignToMe());
        $this->changeTechRights(['ticket' => 168967]);
        //check output with default ACLs
        $this->checkFormOutput(
            $ticket,
            $name = false,
            $textarea = true,
            $priority = false,
            $save = true,
            $assign = false,
            $openDate = true,
            $timeOwnResolve = true,
            $type = true,
            $status = true,
            $urgency = true,
            $impact = true,
            $category = true,
            $requestSource = true,
            $location = true
        );

        //Drop being in charge from tech profile
        global $DB;
        $this->assertTrue(
            $DB->update(
                'glpi_profilerights',
                ['rights' => 136199],
                [
                    'profiles_id'  => 6,
                    'name'         => 'ticket',
                ]
            )
        );

        //ACLs have changed: login again.
        $this->assertTrue((bool) $auth->login('tech', 'tech', true));

        //reset rights. Done here so ACLs are reset even if tests fails.
        $this->assertTrue(
            $DB->update(
                'glpi_profilerights',
                ['rights' => 168967],
                [
                    'profiles_id'  => 6,
                    'name'         => 'ticket',
                ]
            )
        );

        $this->assertFalse((bool) $ticket->canAssign());
        $this->assertFalse((bool) $ticket->canAssignToMe());
        //check output with changed ACLs
        $this->checkFormOutput(
            $ticket,
            $name = false,
            $textarea = true,
            $priority = false,
            $save = true,
            $assign = false,
            $openDate = true,
            $timeOwnResolve = true,
            $type = true,
            $status = true,
            $urgency = true,
            $impact = true,
            $category = true,
            $requestSource = true,
            $location = true
        );

        //Add assign in charge from tech profile
        $this->assertTrue(
            $DB->update(
                'glpi_profilerights',
                ['rights' => 144391],
                [
                    'profiles_id'  => 6,
                    'name'         => 'ticket',
                ]
            )
        );

        //ACLs have changed: login again.
        $this->assertTrue((bool) $auth->login('tech', 'tech', true));

        //reset rights. Done here so ACLs are reset even if tests fails.
        $DB->update(
            'glpi_profilerights',
            ['rights' => 168967],
            [
                'profiles_id'  => 6,
                'name'         => 'ticket',
            ]
        );

        $this->assertTrue((bool) $ticket->canAssign());
        $this->assertFalse((bool) $ticket->canAssignToMe());
        //check output with changed ACLs
        $this->checkFormOutput(
            $ticket,
            $name = false,
            $textarea = true,
            $priority = false,
            $save = true,
            $assign = true,
            $openDate = true,
            $timeOwnResolve = true,
            $type = true,
            $status = true,
            $urgency = true,
            $impact = true,
            $category = true,
            $requestSource = true,
            $location = true
        );

        // Assign right without UPDATE: status is still saved (see handleTemplateFields())
        $this->changeTechRights(['ticket' => Ticket::ASSIGN | Ticket::READALL]);
        $this->checkFormOutput(
            $ticket,
            $name = false,
            $textarea = false,
            $priority = false,
            $save = true,
            $assign = true,
            $openDate = false,
            $timeOwnResolve = false,
            $type = false,
            $status = true,
            $urgency = false,
            $impact = false,
            $category = false,
            $requestSource = false,
            $location = false
        );
    }

    public function testRequesterWithoutUpdateRightCanUpdateObservers(): void
    {
        $this->login();

        $tech_id   = getItemByTypeName(User::class, 'tech', true);
        $normal_id = getItemByTypeName(User::class, 'normal', true);
        $group_id  = getItemByTypeName(Group::class, '_test_group_1', true);

        $requester_actor = ['itemtype' => User::class, 'items_id' => $tech_id, 'use_notification' => 1, 'alternative_email' => ''];
        $group_actor     = ['itemtype' => Group::class, 'items_id' => $group_id];
        $observer_actor  = ['itemtype' => User::class, 'items_id' => $normal_id, 'use_notification' => 1, 'alternative_email' => ''];

        // Ticket without followup nor task, created with an observer group
        $ticket = $this->createItem(Ticket::class, [
            'name'                => 'Requester without update right',
            'content'             => 'Observers can be updated by the requester',
            '_users_id_requester' => $tech_id,
            '_groups_id_observer' => $group_id,
        ]);

        // Same ticket, with a followup
        $ticket_with_followup = $this->createItem(Ticket::class, [
            'name'                => 'Requester without update right, with a followup',
            'content'             => 'Observers cannot be updated by the requester anymore',
            '_users_id_requester' => $tech_id,
            '_groups_id_observer' => $group_id,
        ]);
        $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket_with_followup->getID(),
            'content'  => 'A followup',
        ]);

        // Remove UPDATE right from the tech profile
        $this->changeTechRights(['ticket' => 168967 & ~UPDATE]);
        $this->assertFalse(Session::haveRight(Ticket::$rightname, UPDATE));

        $update_input = [
            '_actors' => [
                'requester' => [$requester_actor],
                'observer'  => [$group_actor, $observer_actor],
            ],
        ];

        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertTrue($ticket->canUpdateItem());
        $this->assertTrue($ticket->update(['id' => $ticket->getID()] + $update_input));
        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertTrue($ticket->isUser(CommonITILActor::OBSERVER, $normal_id));
        $this->assertTrue($ticket->isGroup(CommonITILActor::OBSERVER, $group_id));
        $this->assertTrue($ticket->isUser(CommonITILActor::REQUESTER, $tech_id));

        // Observer can also be removed
        $this->assertTrue($ticket->update([
            'id'      => $ticket->getID(),
            '_actors' => [
                'requester' => [$requester_actor],
                'observer'  => [$group_actor],
            ],
        ]));
        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertFalse($ticket->isUser(CommonITILActor::OBSERVER, $normal_id));
        $this->assertTrue($ticket->isGroup(CommonITILActor::OBSERVER, $group_id));

        // Once a followup exists, the requester can no longer update actors
        $this->assertTrue($ticket_with_followup->getFromDB($ticket_with_followup->getID()));
        $this->assertFalse($ticket_with_followup->canUpdateItem());
        $ticket_with_followup->update(['id' => $ticket_with_followup->getID()] + $update_input);
        $this->assertTrue($ticket_with_followup->getFromDB($ticket_with_followup->getID()));
        $this->assertFalse($ticket_with_followup->isUser(CommonITILActor::OBSERVER, $normal_id));
        $this->assertTrue($ticket_with_followup->isGroup(CommonITILActor::OBSERVER, $group_id));
    }

    public function testUpdateFollowup()
    {
        $uid = getItemByTypeName('User', 'tech', true);
        $auth = new \Auth();
        $this->assertTrue((bool) $auth->login('tech', 'tech', true));

        $ticket = new Ticket();
        $this->assertGreaterThan(
            0,
            (int) $ticket->add([
                'name'    => '',
                'content' => 'A ticket to check followup updates',
            ])
        );

        //add a followup to the ticket
        $fup = new ITILFollowup();
        $this->assertGreaterThan(
            0,
            (int) $fup->add([
                'itemtype'  => $ticket::getType(),
                'items_id'   => $ticket->getID(),
                'users_id'     => $uid,
                'content'      => 'A simple followup',
            ])
        );

        $this->login();
        $uid2 = getItemByTypeName('User', TU_USER, true);
        $this->assertTrue($fup->getFromDB($fup->getID()));
        $this->assertTrue($fup->update([
            'id'        => $fup->getID(),
            'content'   => 'A simple edited followup',
        ]));

        $this->assertTrue($fup->getFromDB($fup->getID()));
        $this->assertIsArray($fup->fields);
        $this->assertEquals($uid, $fup->fields['users_id']);
        $this->assertEquals($uid2, $fup->fields['users_id_editor']);
    }

    public function testClone()
    {
        $this->login();
        $this->setEntity('Root entity', true);
        $ticket = new Ticket();
        $ticket_id = $ticket->add([
            'name'    => 'Ticket to check cloning',
            'content' => 'Ticket to check cloning',
        ]);
        $this->assertGreaterThan(0, $ticket_id);
        $task = new TicketTask();
        $this->assertGreaterThan(
            0,
            (int) $task->add([
                'tickets_id' => $ticket_id,
                'content'    => 'A task to check cloning',
                'actiontime' => 3600,
            ])
        );

        $date = date('Y-m-d H:i:s');
        $_SESSION['glpi_currenttime'] = $date;

        // Test item cloning
        $added = $ticket->clone();
        $this->assertGreaterThan(0, (int) $added);

        $clonedTicket = new Ticket();
        $this->assertTrue($clonedTicket->getFromDB($added));

        // Check timeline items are not cloned
        $this->assertEquals(0, (int) $clonedTicket->getTimelineItems());

        $fields = $ticket->fields;

        // Check the ticket values. Id and dates must be different, everything else must be equal
        foreach ($fields as $k => $v) {
            switch ($k) {
                case 'id':
                    $this->assertNotEquals($ticket->getField($k), $clonedTicket->getField($k));
                    break;
                case 'date_mod':
                case 'date_creation':
                    $dateClone = new \DateTime($clonedTicket->getField($k));
                    $expectedDate = new \DateTime($date);
                    $this->assertEquals($expectedDate, $dateClone);
                    break;
                case 'name':
                    $this->assertEquals("{$ticket->getField($k)} (copy)", $clonedTicket->getField($k));
                    break;
                default:
                    $this->assertEquals($ticket->getField($k), $clonedTicket->getField($k), "$k");
            }
        }
    }

    public function testCloneActor()
    {
        $this->login();
        $this->setEntity('Root entity', true);
        $ticket = getItemByTypeName('Ticket', '_ticket01');

        $ticket_user = new Ticket_User();
        $this->assertGreaterThan(
            0,
            (int) $ticket_user->add([
                'tickets_id' => $ticket->getID(),
                'users_id' => (int) getItemByTypeName('User', 'post-only', true), //requester
                'type' => 1,
            ])
        );

        $this->assertGreaterThan(
            0,
            $ticket_user->add([
                'tickets_id' => $ticket->getID(),
                'users_id' => (int) getItemByTypeName('User', 'tech', true), //assign
                'type' => 2,
            ])
        );

        $ticket_Supplier = new Supplier_Ticket();
        $this->assertGreaterThan(
            0,
            (int) $ticket_Supplier->add([
                'tickets_id' => $ticket->getID(),
                'suppliers_id' => (int) getItemByTypeName('Supplier', '_suplier01_name', true), //observer
                'type' => 3,
            ])
        );

        $this->assertGreaterThan(
            0,
            (int) $ticket_Supplier->add([
                'tickets_id' => $ticket->getID(),
                'suppliers_id' => (int) getItemByTypeName('Supplier', '_suplier02_name', true), //requester
                'type' => 1,
            ])
        );

        $this->assertGreaterThan(
            0,
            $ticket_user->add([
                'tickets_id' => $ticket->getID(),
                'users_id' => (int) getItemByTypeName('User', 'normal', true), //observer
                'type' => 3,
            ])
        );

        $group_ticket = new Group_Ticket();
        $this->assertGreaterThan(
            0,
            $group_ticket->add([
                'tickets_id' => $ticket->getID(),
                'groups_id' => (int) getItemByTypeName('Group', '_test_group_1', true), //observer
                'type' => 3,
            ])
        );

        $this->assertGreaterThan(
            0,
            $group_ticket->add([
                'tickets_id' => $ticket->getID(),
                'groups_id' => (int) getItemByTypeName('Group', '_test_group_2', true), //assign
                'type' => 3,
            ])
        );

        $date = date('Y-m-d H:i:s');
        $_SESSION['glpi_currenttime'] = $date;

        // Test item cloning
        $added = $ticket->clone();
        $this->assertGreaterThan(0, (int) $added);

        $clonedTicket = new Ticket();
        $this->assertTrue($clonedTicket->getFromDB($added));

        // Check timeline items are not cloned except log
        $this->assertCount(
            0,
            $clonedTicket->getTimelineItems(['with_logs' => false])
        );

        $this->assertCount(
            8,
            $clonedTicket->getTimelineItems(['with_logs' => true])
        );
        //User: Add a link with an item: 5 times
        //Group: Add a link with an item: 2 times
        //Status: Change New to Processing (assigned): once

        //check actors
        $this->assertTrue(
            $ticket_user->getFromDBByCrit([
                'tickets_id' => $clonedTicket->getID(),
                'users_id' => (int) getItemByTypeName('User', 'post-only', true), //requester
                'type' => 1,
            ])
        );

        $this->assertTrue(
            $ticket_user->getFromDBByCrit([
                'tickets_id' => $clonedTicket->getID(),
                'users_id' => (int) getItemByTypeName('User', 'tech', true), //assign
                'type' => 2,
            ])
        );

        $this->assertTrue(
            $ticket_user->getFromDBByCrit([
                'tickets_id' => $clonedTicket->getID(),
                'users_id' => (int) getItemByTypeName('User', 'normal', true), //observer
                'type' => 3,
            ])
        );

        $this->assertTrue(
            $ticket_Supplier->getFromDBByCrit([
                'tickets_id' => $ticket->getID(),
                'suppliers_id' => (int) getItemByTypeName('Supplier', '_suplier01_name', true), //observer
                'type' => 3,
            ])
        );

        $this->assertTrue(
            $ticket_Supplier->getFromDBByCrit([
                'tickets_id' => $ticket->getID(),
                'suppliers_id' => (int) getItemByTypeName('Supplier', '_suplier02_name', true), //requester
                'type' => 1,
            ])
        );

        $this->assertTrue(
            $group_ticket->getFromDBByCrit([
                'tickets_id' => $clonedTicket->getID(),
                'groups_id' => (int) getItemByTypeName('Group', '_test_group_1', true), //observer
                'type' => 3,
            ])
        );

        $this->assertTrue(
            $group_ticket->getFromDBByCrit([
                'tickets_id' => $clonedTicket->getID(),
                'groups_id' => (int) getItemByTypeName('Group', '_test_group_2', true), //assign
                'type' => 3,
            ])
        );

        $fields = $ticket->fields;
        // Check the ticket values. Id and dates must be different, everything else must be equal
        foreach ($fields as $k => $v) {
            switch ($k) {
                case 'id':
                    $this->assertNotEquals($ticket->getField($k), $clonedTicket->getField($k));
                    break;
                case 'date_mod':
                case 'date_creation':
                    $dateClone = new \DateTime($clonedTicket->getField($k));
                    $expectedDate = new \DateTime($date);
                    $this->assertEquals($expectedDate, $dateClone);
                    break;
                case 'name':
                    $this->assertEquals("{$ticket->getField($k)} (copy)", $clonedTicket->getField($k));
                    break;
                default:
                    $this->assertEquals($ticket->getField($k), $clonedTicket->getField($k), "$k");
            }
        }
    }

    protected function testGetTimelinePosition2($tlp, $tickets_id)
    {
        foreach ($tlp as $users_name => $user) {
            $this->login($users_name, $user['pass']);
            $uid = getItemByTypeName('User', $users_name, true);

            // ITILFollowup
            $fup = new ITILFollowup();
            $this->assertGreaterThan(
                0,
                (int) $fup->add([
                    'itemtype'  => 'Ticket',
                    'items_id'   => $tickets_id,
                    'users_id'     => $uid,
                    'content'      => 'A simple followup',
                ])
            );

            $this->assertEquals(
                $user['pos'],
                (int) $fup->fields['timeline_position']
            );

            // TicketTask
            $task = new TicketTask();
            $this->assertGreaterThan(
                0,
                (int) $task->add([
                    'tickets_id'   => $tickets_id,
                    'users_id'     => $uid,
                    'content'      => 'A simple Task',
                ])
            );

            $this->assertEquals(
                $user['pos'],
                (int) $task->fields['timeline_position']
            );

            // Document and Document_Item
            $doc = new \Document();
            $this->assertGreaterThan(
                0,
                (int) $doc->add([
                    'users_id'     => $uid,
                    'tickets_id'   => $tickets_id,
                    'name'         => 'A simple document object',
                ])
            );

            $doc_item = new \Document_Item();
            $this->assertGreaterThan(
                0,
                (int) $doc_item->add([
                    'users_id'      => $uid,
                    'items_id'      => $tickets_id,
                    'itemtype'      => 'Ticket',
                    'documents_id'  => $doc->getID(),
                ])
            );

            $this->assertEquals(
                $user['pos'],
                (int) $doc_item->fields['timeline_position']
            );

            // TicketValidation
            $val = new TicketValidation();
            $this->assertGreaterThan(
                0,
                (int) $val->add([
                    'tickets_id'   => $tickets_id,
                    'comment_submission'      => 'A simple validation',
                    'itemtype_target' => 'User',
                    'items_id_target' => 5, // normal
                    'status' => 2,
                ])
            );

            $this->assertEquals(
                $user['pos'],
                (int) $val->fields['timeline_position']
            );
        }
    }

    protected function testGetTimelinePositionSolution($tlp, $tickets_id)
    {
        foreach ($tlp as $users_name => $user) {
            $this->login($users_name, $user['pass']);
            $uid = getItemByTypeName('User', $users_name, true);

            // Ticket Solution
            $tkt = new Ticket();
            $this->assertTrue(
                (bool) $tkt->update([
                    'id'   => $tickets_id,
                    'solution'      => 'A simple solution from ' . $users_name,
                ])
            );

            $this->assertEquals(
                $user['pos'],
                (int) $tkt->getTimelinePosition($tickets_id, 'ITILSolution', $uid)
            );
        }
    }

    public function testGetTimelinePosition()
    {

        // login TU_USER
        $this->login();

        // create ticket
        // with post-only as requester
        // tech as assigned to
        // normal as observer
        $ticket = new Ticket();
        $this->assertGreaterThan(
            0,
            (int) $ticket->add([
                'name'                => 'ticket title',
                'content'             => 'a description',
                '_users_id_requester' => '3', // post-only
                '_users_id_observer'  => '5', // normal
                '_users_id_assign'    => ['4', '5'], // tech and normal
            ])
        );

        $tlp = [
            'glpi'      => ['pass' => 'glpi',     'pos' => CommonITILObject::TIMELINE_LEFT],
            'post-only' => ['pass' => 'postonly', 'pos' => CommonITILObject::TIMELINE_LEFT],
            'tech'      => ['pass' => 'tech',     'pos' => CommonITILObject::TIMELINE_RIGHT],
            'normal'    => ['pass' => 'normal',   'pos' => CommonITILObject::TIMELINE_RIGHT],
        ];

        $this->testGetTimelinePosition2($tlp, $ticket->getID());

        // Solution timeline tests
        $tlp = [
            'tech' => [
                'pass' => 'tech',
                'pos' => CommonITILObject::TIMELINE_RIGHT,
            ],
        ];

        $this->testGetTimelinePositionSolution($tlp, $ticket->getID());

        return $ticket->getID();
    }

    public function testGetTimelineItemsPosition()
    {

        $tkt_id = $this->testGetTimelinePosition();

        // login TU_USER
        $this->login();

        $ticket = new Ticket();
        $this->assertTrue(
            (bool) $ticket->getFromDB($tkt_id)
        );

        // test timeline_position from getTimelineItems()
        $timeline_items = $ticket->getTimelineItems();

        foreach ($timeline_items as $item) {
            switch ($item['type']) {
                case 'ITILFollowup':
                case 'TicketTask':
                case 'TicketValidation':
                case 'Document_Item':
                    if (in_array($item['item']['users_id'], [2, 3])) {
                        $this->assertEquals(CommonITILObject::TIMELINE_LEFT, (int) $item['item']['timeline_position']);
                    } else {
                        $this->assertEquals(CommonITILObject::TIMELINE_RIGHT, (int) $item['item']['timeline_position']);
                    }
                    break;
                case 'ITILSolution':
                    $this->assertEquals(CommonITILObject::TIMELINE_RIGHT, (int) $item['item']['timeline_position']);
                    break;
            }
        }
    }

    public static function inputProvider()
    {
        return [
            [
                'input'     => [
                    'name'     => 'This is a title',
                    'content'   => 'This is a content',
                ],
                'expected'  => [
                    'name' => 'This is a title',
                    'content' => 'This is a content',
                ],
            ], [
                'input'     => [
                    'name'      => '',
                    'content'   => 'This is a content',
                ],
                'expected'  => [
                    'name' => 'This is a content',
                    'content' => 'This is a content',
                ],
            ], [
                'input'     => [
                    'name'      => '',
                    'content'   => "This is a content\nwith a carriage return",
                ],
                'expected'  => [
                    'name' => 'This is a content with a carriage return',
                    'content' => "This is a content\nwith a carriage return",
                ],
            ], [
                'input'     => [
                    'name'      => '',
                    'content'   => "This is a content\r\nwith a carriage return",
                ],
                'expected'  => [
                    'name' => 'This is a content with a carriage return',
                    'content' => "This is a content\nwith a carriage return",
                ],
            ], [
                'input'     => [
                    'name'      => '',
                    'content'   => "<p>This is a content\r\nwith a carriage return</p>",
                ],
                'expected'  => [
                    'name' => 'This is a content with a carriage return',
                    'content' => "<p>This is a content\nwith a carriage return</p>",
                ],
            ], [
                'input'     => [
                    'name'      => '',
                    'content'   => 'Test for buggy &#039; character',
                ],
                'expected'  => [
                    'name'      => "Test for buggy ' character",
                    'content'   => "Test for buggy &#039; character",
                ],
            ],
        ];
    }

    #[DataProvider('inputProvider')]
    public function testPrepareInputForAdd($input, $expected)
    {
        $instance = new Ticket();
        $prepared = $instance->prepareInputForAdd($input);
        $this->assertSame($expected['name'], $prepared['name']);
        $this->assertSame($expected['content'], $prepared['content']);
    }

    public function testAssignChangeStatus()
    {
        // login postonly
        $this->login('post-only', 'postonly');

        //create a new ticket
        $ticket = new Ticket();
        $this->assertGreaterThan(
            0,
            (int) $ticket->add([
                'name'    => '',
                'content' => 'A ticket to check change of status when using "associate myself" feature',
            ])
        );
        $tickets_id = $ticket->getID();
        $this->assertTrue($ticket->getFromDB($tickets_id));

        // login TU_USER
        $this->login();

        // simulate "associate myself" feature
        $ticket_user = new Ticket_User();
        $input_ticket_user = [
            'tickets_id'       => $tickets_id,
            'users_id'         => Session::getLoginUserID(),
            'use_notification' => 1,
            'type'             => CommonITILActor::ASSIGN,
        ];
        $this->assertGreaterThan(0, (int) $ticket_user->add($input_ticket_user));
        $this->assertTrue($ticket_user->getFromDB($ticket_user->getId()));

        // check status (should be ASSIGNED)
        $this->assertTrue($ticket->getFromDB($tickets_id));
        $this->assertEquals(CommonITILObject::ASSIGNED, (int) $ticket->fields['status']);

        // remove associated user
        $ticket_user->delete([
            'id' => $ticket_user->getId(),
        ]);

        // check status (should be INCOMING)
        $this->assertTrue($ticket->getFromDB($tickets_id));
        $this->assertEquals(CommonITILObject::INCOMING, (int) $ticket->fields['status']);

        // drop UPDATE right to TU_USER and redo "associate myself"
        $saverights = $_SESSION['glpiactiveprofile'];
        $_SESSION['glpiactiveprofile']['ticket'] -= \UPDATE;
        $this->assertGreaterThan(0, (int) $ticket_user->add($input_ticket_user));
        // restore rights
        $_SESSION['glpiactiveprofile'] = $saverights;
        //check ticket creation
        $this->assertTrue($ticket_user->getFromDB($ticket_user->getId()));

        // check status (should be ASSIGNED)
        $this->assertTrue($ticket->getFromDB($tickets_id));
        $this->assertEquals(CommonITILObject::ASSIGNED, (int) $ticket->fields['status']);

        // remove associated user
        $ticket_user->delete([
            'id' => $ticket_user->getId(),
        ]);

        // check status (should be INCOMING)
        $this->assertTrue($ticket->getFromDB($tickets_id));
        $this->assertEquals(CommonITILObject::INCOMING, (int) $ticket->fields['status']);

        // remove associated user
        $ticket_user->delete([
            'id' => $ticket_user->getId(),
        ]);

        // check with very limited rights and redo "associate myself"
        $_SESSION['glpiactiveprofile']['ticket'] = \CREATE
                                               + Ticket::READMY
                                               + Ticket::READALL
                                               + Ticket::READGROUP
                                               + Ticket::OWN; // OWN right must allow self-assign
        $this->assertGreaterThan(0, (int) $ticket_user->add($input_ticket_user));
        // restore rights
        $_SESSION['glpiactiveprofile'] = $saverights;
        //check ticket creation
        $this->assertTrue($ticket_user->getFromDB($ticket_user->getId()));

        // check status (should still be ASSIGNED)
        $this->assertTrue($ticket->getFromDB($tickets_id));
        $this->assertEquals(CommonITILObject::ASSIGNED, (int) $ticket->fields['status']);

        // remove associated user
        $this->assertTrue($ticket->update([
            'id'     => $tickets_id,
            '_actors' => [
                'assign' => [],
            ],
        ]));
        // check status (should be INCOMING)
        $this->assertTrue($ticket->getFromDB($tickets_id));
        $this->assertEquals(CommonITILObject::INCOMING, (int) $ticket->fields['status']);

        // add associated user
        $this->assertTrue($ticket->update([
            'id'     => $tickets_id,
            '_actors' => [
                'assign' => [
                    [
                        'itemtype' => 'User',
                        'items_id' => 2,
                        'use_notification' => 0,
                        'default_email' => '',
                        'alternative_email' => '',
                    ],
                ],
            ],
        ]));
        // check status (should be ASSIGNED)
        $this->assertTrue($ticket->getFromDB($tickets_id));
        $this->assertEquals(CommonITILObject::ASSIGNED, (int) $ticket->fields['status']);

        // replace associated user
        $this->assertTrue($ticket->update([
            'id'     => $tickets_id,
            '_actors' => [
                'assign' => [
                    [
                        'itemtype' => 'User',
                        'items_id' => 4,
                        'use_notification' => 0,
                        'default_email' => '',
                        'alternative_email' => '',
                    ],
                ],
            ],
        ]));
        // check status (should still be ASSIGNED)
        $this->assertTrue($ticket->getFromDB($tickets_id));
        $this->assertEquals(CommonITILObject::ASSIGNED, (int) $ticket->fields['status']);

        // change status to WAITING
        $this->assertTrue($ticket->update([
            'id'     => $tickets_id,
            'status' => CommonITILObject::WAITING,
        ]));

        // replace associated user
        $this->assertTrue($ticket->update([
            'id'     => $tickets_id,
            '_actors' => [
                'assign' => [
                    [
                        'itemtype' => 'User',
                        'items_id' => 2,
                        'use_notification' => 0,
                        'default_email' => '',
                        'alternative_email' => '',
                    ],
                ],
            ],
        ]));
        // check status (should still be WAITING)
        $this->assertTrue($ticket->getFromDB($tickets_id));
        $this->assertEquals(CommonITILObject::WAITING, (int) $ticket->fields['status']);
    }

    public function testClosedTicketTransfer()
    {
        // dropdown values are deleted (and replaced) by a user having the update right on tickets
        $this->login();

        // 1- create a category and location
        $itilcat      = new ITILCategory();
        $first_cat_id = $itilcat->add([
            'name' => 'my first cat',
        ]);
        $this->assertFalse($itilcat->isNewItem());

        $itilloc      = new \Location();
        $first_loc_id = $itilloc->add([
            'name' => 'my first loc',
        ]);
        $this->assertFalse($itilloc->isNewItem());

        // 2- create a category and location
        $second_cat    = new ITILCategory();
        $second_cat_id = $second_cat->add([
            'name' => 'my second cat',
        ]);
        $this->assertFalse($second_cat->isNewItem());

        $second_loc    = new \Location();
        $second_loc_id = $second_loc->add([
            'name' => 'my second loc',
        ]);
        $this->assertFalse($second_loc->isNewItem());

        // 3- create ticket
        $ticket    = new Ticket();
        $ticket_id = $ticket->add([
            'name'              => 'A ticket to check the category change when using the "transfer" function.',
            'content'           => 'A ticket to check the category change when using the "transfer" function.',
            'itilcategories_id' => $first_cat_id,
            'status'            => CommonITILObject::CLOSED,
            'locations_id'       => $first_loc_id,
        ]);

        $this->assertFalse($ticket->isNewItem());

        // 4 - delete category and location with replacement
        $itilcat->delete(['id'          => $first_cat_id,
            '_replace_by' => $second_cat_id,
        ], 1);

        $itilloc->delete(['id'          => $first_loc_id,
            '_replace_by' => $second_loc_id,
        ], 1);

        // 5 - check that the category and the location has been replaced in the ticket
        $ticket->getFromDB($ticket_id);
        $this->assertEquals($second_cat_id, (int) $ticket->fields['itilcategories_id']);
        $this->assertEquals($second_loc_id, (int) $ticket->fields['locations_id']);
    }

    public static function computePriorityProvider()
    {
        return [
            [
                'input'    => [
                    'urgency'   => 2,
                    'impact'    => 2,
                ],
                'urgency'  => 2,
                'impact'   => 2,
                'priority' => 2,
            ], [
                'input'    => [
                    'urgency'   => 5,
                ],
                'urgency'  => 5,
                'impact'   => 3,
                'priority' => 4,
            ], [
                'input'    => [
                    'impact'   => 5,
                ],
                'urgency'  => 3,
                'impact'   => 5,
                'priority' => 4,
            ], [
                'input'    => [
                    'urgency'   => 5,
                    'impact'    => 5,
                ],
                'urgency'  => 5,
                'impact'   => 5,
                'priority' => 5,
            ], [
                'input'    => [
                    'urgency'   => 5,
                    'impact'    => 1,
                ],
                'urgency'  => 5,
                'impact'   => 1,
                'priority' => 2,
            ],
        ];
    }

    #[DataProvider('computePriorityProvider')]
    public function testComputePriority($input, $urgency, $impact, $priority)
    {
        $this->login();
        $ticket = getItemByTypeName('Ticket', '_ticket01');
        $input['id'] = $ticket->fields['id'];
        $result = $ticket->prepareInputForUpdate($input);
        $this->assertSame($urgency, $result['urgency']);
        $this->assertSame($impact, $result['impact']);
        $this->assertSame($priority, $result['priority']);
    }

    public function testNewTicketFormPriorityOnReload(): void
    {
        $category = $this->createItem(ITILCategory::class, [
            'name'        => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);

        // Form reloaded on category change: the disabled priority field is not submitted
        $reload_input = [
            'urgency'           => 5,
            'impact'            => 5,
            'itilcategories_id' => $category->getID(),
        ];

        $this->login('tech', 'tech');
        $this->assertFalse((bool) Session::haveRight(Ticket::$rightname, Ticket::CHANGEPRIORITY));

        ob_start();
        (new Ticket())->showForm(0, $reload_input);
        $crawler = new Crawler(ob_get_clean());
        $this->assertSame('5', $crawler->filter('select[name="priority"] option[selected]')->attr('value'));

        // A user allowed to change the priority keeps the submitted value
        $_SESSION['glpiactiveprofile']['ticket'] |= Ticket::CHANGEPRIORITY;

        ob_start();
        (new Ticket())->showForm(0, $reload_input + ['priority' => 2]);
        $crawler = new Crawler(ob_get_clean());
        $this->assertSame('2', $crawler->filter('select[name="priority"] option[selected]')->attr('value'));
    }

    public function testComputePriorityWithPermissions()
    {
        $this->login();

        $ticket = new Ticket();
        $ticket_id = $ticket->add([
            'name'    => 'Test priority recalculation',
            'content' => 'Testing priority computation with permissions',
            'urgency' => 3,
            'impact'  => 3,
            'priority' => 3,
        ]);
        $this->assertGreaterThan(0, $ticket_id);

        $this->login('tech', 'tech');
        $this->assertFalse((bool) Session::haveRight(Ticket::$rightname, Ticket::CHANGEPRIORITY));

        $ticket->getFromDB($ticket_id);

        $result = $ticket->prepareInputForUpdate([
            'id'     => $ticket_id,
            'impact' => 5,
        ]);
        $this->assertSame(3, $result['urgency']);
        $this->assertSame(5, $result['impact']);
        $this->assertSame(4, $result['priority']);

        $result = $ticket->prepareInputForUpdate([
            'id'      => $ticket_id,
            'urgency' => 5,
        ]);
        $this->assertSame(5, $result['urgency']);
        $this->assertSame(3, $result['impact']);
        $this->assertSame(4, $result['priority']);

        $_SESSION['glpiactiveprofile']['ticket'] |= Ticket::CHANGEPRIORITY;
        $this->assertTrue((bool) Session::haveRight(Ticket::$rightname, Ticket::CHANGEPRIORITY));

        $result = $ticket->prepareInputForUpdate([
            'id'     => $ticket_id,
            'impact' => 5,
        ]);
        $this->assertSame(3, $result['urgency']);
        $this->assertSame(5, $result['impact']);
        $this->assertSame(4, $result['priority']);

        $result = $ticket->prepareInputForUpdate([
            'id'       => $ticket_id,
            'impact'   => 5,
            'priority' => 3,
        ]);
        $this->assertSame(3, $result['priority']);

        $result = $ticket->prepareInputForUpdate([
            'id'      => $ticket_id,
            'urgency' => 5,
        ]);
        $this->assertSame(5, $result['urgency']);
        $this->assertSame(3, $result['impact']);
        $this->assertSame(4, $result['priority']);

        $result = $ticket->prepareInputForUpdate([
            'id'      => $ticket_id,
            'urgency' => 5,
            'impact'  => 5,
        ]);
        $this->assertSame(5, $result['urgency']);
        $this->assertSame(5, $result['impact']);
        $this->assertSame(5, $result['priority']);
    }

    public function testGetDefaultValues()
    {
        $input = Ticket::getDefaultValues();

        $this->assertEquals(0, $input['_users_id_requester']);
        $this->assertContains('1', $input['_users_id_requester_notif']['use_notification']);
        $this->assertContains('', $input['_users_id_requester_notif']['alternative_email']);

        $this->assertEquals(0, $input['_groups_id_requester']);

        $this->assertEquals(0, $input['_users_id_assign']);
        $this->assertContains('1', $input['_users_id_assign_notif']['use_notification']);
        $this->assertContains('', $input['_users_id_assign_notif']['alternative_email']);

        $this->assertEquals(0, $input['_groups_id_assign']);

        $this->assertEquals(0, $input['_users_id_observer']);
        $this->assertContains(1, $input['_users_id_observer_notif']['use_notification']);
        $this->assertContains('', $input['_users_id_observer_notif']['alternative_email']);

        $this->assertEquals(0, $input['_suppliers_id_assign']);
        $this->assertContains(1, $input['_suppliers_id_assign_notif']['use_notification']);
        $this->assertContains('', $input['_suppliers_id_assign_notif']['alternative_email']);

        $this->assertEquals('', $input['name']);
        $this->assertEquals('', $input['content']);
        $this->assertEquals(0, (int) $input['itilcategories_id']);
        $this->assertEquals(3, (int) $input['urgency']);
        $this->assertEquals(3, (int) $input['impact']);
        $this->assertEquals(3, (int) $input['priority']);
        $this->assertEquals(1, (int) $input['requesttypes_id']);
        $this->assertEquals(0, (int) $input['actiontime']);
        $this->assertEquals(0, (int) $input['entities_id']);
        $this->assertEquals(Ticket::INCOMING, (int) $input['status']);
        $this->assertCount(0, $input['followup']);
        $this->assertEquals('', $input['itemtype']);
        $this->assertEquals(0, (int) $input['items_id']);
        $this->assertCount(0, $input['plan']);

        $this->assertEquals('NULL', $input['time_to_resolve']);
        $this->assertEquals('NULL', $input['time_to_own']);
        $this->assertEquals(0, (int) $input['slas_id_tto']);
        $this->assertEquals(0, (int) $input['slas_id_ttr']);

        $this->assertEquals(0, (int) $input['_add_validation']);

        $this->assertCount(0, $input['_validation_targets']);
        $this->assertEquals(Ticket::INCIDENT_TYPE, (int) $input['type']);
        $this->assertCount(0, $input['_documents_id']);
        $this->assertCount(0, $input['_tasktemplates_id']);
        $this->assertCount(0, $input['_filename']);
        $this->assertCount(0, $input['_tag_filename']);
    }

    /**
     * @see self::testCanTakeIntoAccount()
     */
    public static function canTakeIntoAccountProvider()
    {
        return [
            [
                'input'    => [
                    '_users_id_requester' => ['3'], // "post-only"
                ],
                'user'     => [
                    'login'    => 'post-only',
                    'password' => 'postonly',
                ],
                'expected' => false, // is requester, so cannot take into account
            ],
            [
                'input'    => [
                    '_users_id_requester' => ['3', '4'], // "post-only" and "tech"
                ],
                'user'     => [
                    'login'    => 'tech',
                    'password' => 'tech',
                ],
                'expected' => false, // is requester, so cannot take into account
            ],
            [
                'input'    => [
                    '_users_id_requester' => ['3'], // "post-only"
                ],
                'user'     => [
                    'login'    => 'tech',
                    'password' => 'tech',
                ],
                'expected' => true, // has enough rights so can take into account
            ],
            [
                'input'    => [
                    '_users_id_requester' => ['3'], // "post-only"
                ],
                'user'     => [
                    'login'    => 'tech',
                    'password' => 'tech',
                    'rights'   => [
                        'task' => \READ,
                        'followup' => \READ,
                    ],
                ],
                'expected' => false, // has not enough rights so cannot take into account
            ],
            [
                'input'    => [
                    '_users_id_requester' => ['3'], // "post-only"
                ],
                'user'     => [
                    'login'    => 'tech',
                    'password' => 'tech',
                    'rights'   => [
                        'task' => \READ + \CommonITILTask::ADDALLITEM,
                        'followup' => \READ,
                    ],
                ],
                'expected' => true, // has enough rights so can take into account
            ],
            [
                'input'    => [
                    '_users_id_requester' => ['3'], // "post-only"
                ],
                'user'     => [
                    'login'    => 'tech',
                    'password' => 'tech',
                    'rights'   => [
                        'task' => \READ,
                        'followup' => \READ + ITILFollowup::ADDALLITEM,
                    ],
                ],
                'expected' => true, // has enough rights so can take into account
            ],
            [
                'input'    => [
                    '_users_id_requester' => ['3'], // "post-only"
                ],
                'user'     => [
                    'login'    => 'tech',
                    'password' => 'tech',
                    'rights'   => [
                        'task' => \READ,
                        'followup' => \READ + ITILFollowup::ADDMY,
                    ],
                ],
                'expected' => true, // has enough rights so can take into account
            ],
            [
                'input'    => [
                    '_users_id_requester' => ['3'], // "post-only"
                ],
                'user'     => [
                    'login'    => 'tech',
                    'password' => 'tech',
                    'rights'   => [
                        'task' => \READ,
                        'followup' => \READ + ITILFollowup::ADD_AS_GROUP,
                    ],
                ],
                'expected' => true, // has enough rights so can take into account
            ],
            [
                'input'    => [
                    '_do_not_compute_takeintoaccount' => 1,
                    '_users_id_requester'             => ['4'], // "tech"
                    '_users_id_assign'                => ['4'], // "tech"
                ],
                'user'     => [
                    'login'    => 'tech',
                    'password' => 'tech',
                ],
                // is requester but also assigned, so can take into account
                // this is only possible if "_do_not_compute_takeintoaccount" flag is set by business rules
                'expected' => true,
            ],
        ];
    }

    /**
     * Tests ability to take a ticket into account.
     *
     * @param array   $input    Input used to create the ticket
     * @param array   $user     Array containing 'login' and 'password' fields of tested user,
     *                          and a 'rights' array if rights have to be forced
     * @param bool $expected Expected result of "Ticket::canTakeIntoAccount()" method
     */
    #[DataProvider('canTakeIntoAccountProvider')]
    public function testCanTakeIntoAccount(array $input, array $user, bool $expected)
    {
        // Create a ticket
        $this->login();
        $_SESSION['glpiset_default_tech'] = false;
        $ticket = new Ticket();
        $ticketId = $ticket->add(
            $input + [
                'name'    => '',
                'content' => 'A ticket to check canTakeIntoAccount() results',
                'status'  => CommonITILObject::ASSIGNED,
            ]
        );
        $this->assertGreaterThan(0, (int) $ticketId);
        // Reload ticket to get all default fields values
        $this->assertTrue($ticket->getFromDB($ticketId));
        // Validate that "takeintoaccount_delay_stat" is not automatically defined
        $this->assertEquals(0, (int) $ticket->fields['takeintoaccount_delay_stat']);
        $this->assertEquals(null, $ticket->fields['takeintoaccountdate']);
        // Login with tested user
        $this->login($user['login'], $user['password']);
        // Apply specific rights if defined
        if (array_key_exists('rights', $user)) {
            foreach ($user['rights'] as $rightname => $rightvalue) {
                $_SESSION['glpiactiveprofile'][$rightname] = $rightvalue;
            }
        }
        // Verify result
        $this->assertEquals($expected, $ticket->canTakeIntoAccount());

        // Check that computation of "takeintoaccount_delay_stat" can be prevented
        $this->modifyCurrentTime('+1 second'); // be sure to wait at least one second before updating
        $this->assertTrue(
            $ticket->update(
                [
                    'id'                              => $ticketId,
                    'content'                         => 'Updated ticket 1',
                    '_do_not_compute_takeintoaccount' => 1,
                ]
            )
        );
        $this->assertEquals(0, (int) $ticket->fields['takeintoaccount_delay_stat']);
        $this->assertEquals(null, $ticket->fields['takeintoaccountdate']);

        // Check that computation of "takeintoaccount_delay_stat" is done if user can take into account
        $this->assertTrue(
            $ticket->update(
                [
                    'id'      => $ticketId,
                    'content' => 'Updated ticket 2',
                ]
            )
        );
        if (!$expected) {
            $this->assertEquals(0, (int) $ticket->fields['takeintoaccount_delay_stat']);
            $this->assertEquals(null, $ticket->fields['takeintoaccountdate']);
        } else {
            $this->assertGreaterThan(0, (int) $ticket->fields['takeintoaccount_delay_stat']);
            $this->assertEquals($_SESSION['glpi_currenttime'], $ticket->fields['takeintoaccountdate']);
        }
    }

    /**
     * Tests taken into account state.
     */
    public function testIsAlreadyTakenIntoAccount()
    {
        // Create a ticket
        $this->login();
        $_SESSION['glpiset_default_tech'] = false;
        $ticket = new Ticket();
        $ticket_id = $ticket->add(
            [
                'name'    => '',
                'content' => 'A ticket to check isAlreadyTakenIntoAccount() results',
            ]
        );
        $this->assertGreaterThan(0, (int) $ticket_id);

        // Reload ticket to get all default fields values
        $this->assertTrue($ticket->getFromDB($ticket_id));

        // Empty ticket is not taken into account
        $this->assertFalse($ticket->isAlreadyTakenIntoAccount());

        // Take into account
        $this->login('tech', 'tech');
        $ticket_user = new Ticket_User();
        $ticket_user_id = $ticket_user->add(
            [
                'tickets_id'       => $ticket_id,
                'users_id'         => Session::getLoginUserID(),
                'use_notification' => 1,
                'type'             => CommonITILActor::ASSIGN,
            ]
        );
        $this->assertGreaterThan(0, (int) $ticket_user_id);

        // Assign to tech made ticket taken into account
        $this->assertTrue($ticket->getFromDB($ticket_id));
        $this->assertTrue($ticket->isAlreadyTakenIntoAccount());
    }

    public function testCronCloseTicket()
    {
        global $DB;
        $this->login();
        // set default calendar and autoclose delay in root entity
        $entity = new Entity();
        $this->assertTrue($entity->update([
            'id'              => 0,
            'calendars_id'    => 1,
            'autoclose_delay' => 5,
        ]));

        // create some solved tickets at various solvedate
        $ticket = new Ticket();
        $tickets_id_1 = $ticket->add([
            'name'        => "test autoclose 1",
            'content'     => "test autoclose 1",
            'entities_id' => 0,
            'status'      => CommonITILObject::SOLVED,
        ]);
        $this->assertGreaterThan(0, (int) $tickets_id_1);
        $DB->update('glpi_tickets', [
            'solvedate' => date('Y-m-d 10:00:00', time() - 10 * DAY_TIMESTAMP),
        ], [
            'id' => $tickets_id_1,
        ]);
        $tickets_id_2 = $ticket->add([
            'name'        => "test autoclose 1",
            'content'     => "test autoclose 1",
            'entities_id' => 0,
            'status'      => CommonITILObject::SOLVED,
        ]);
        $DB->update('glpi_tickets', [
            'solvedate' => date('Y-m-d 10:00:00', time()),
        ], [
            'id' => $tickets_id_2,
        ]);
        $this->assertGreaterThan(0, (int) $tickets_id_2);

        // launch Cron for closing tickets
        $mode = - CronTask::MODE_EXTERNAL; // force
        CronTask::launch($mode, 5, 'closeticket');

        // check ticket status
        $this->assertTrue($ticket->getFromDB($tickets_id_1));
        $this->assertEquals(CommonITILObject::CLOSED, (int) $ticket->fields['status']);
        $this->assertTrue($ticket->getFromDB($tickets_id_2));
        $this->assertEquals(CommonITILObject::SOLVED, (int) $ticket->fields['status']);
    }

    /**
     * @see self::testTakeIntoAccountDelayComputationOnCreate()
     * @see self::testTakeIntoAccountDelayComputationOnUpdate()
     *
     * side effect : create a group and add 'tech' into.
     */
    protected function takeIntoAccountDelayComputationProvider()
    {
        $this->login();
        $group = new Group();
        // actors must be visible in the entity of the ticket
        $group_id = $group->add(['name' => 'Test group', 'entities_id' => $this->getTestRootEntity(true)]);
        $this->assertGreaterThan(0, (int) $group_id);

        $group_user = new Group_User();
        $this->assertGreaterThan(
            0,
            (int) $group_user->add([
                'groups_id' => $group_id,
                'users_id'  => '4', // "tech"
            ])
        );

        $test_cases = [
            [
                'input'    => [
                    'content' => 'test',
                ],
                'computed' => false, // not computed as tech is requester
            ],
            [
                'input'    => [
                    '_users_id_assign' => '4', // "tech"
                ],
                'computed' => true, // computed on asignment
            ],
            [
                'input'    => [
                    '_users_id_observer' => '4', // "tech"
                ],
                'computed' => false, // not computed as new actor is not assigned
            ],
            /* Triggers PHP error "Uncaught Error: [] operator not supported for strings in /var/www/glpi/inc/ticket.class.php:1162"
         [
            'input'    => [
               '_users_id_requester' => '3', // "post-only"
            ],
            'computed' => false, // not computed as new actor is not assigned
         ],
         */
            [
                'input'    => [
                    '_users_id_assign' => ['4'], // "tech"
                ],
                'computed' => true, // computed on asignment
            ],
            [
                'input'    => [
                    '_users_id_observer' => ['4'], // "tech"
                ],
                'computed' => false, // not computed as new actor is not assigned
            ],
            [
                'input'    => [
                    '_users_id_requester' => ['2'], // "post-only"
                ],
                'computed' => false, // not computed as new actor is not assigned
            ],
            [
                'input'    => [
                    '_groups_id_assign' => $group_id,
                ],
                'computed' => true, // computed on asignment
            ],
            [
                'input'    => [
                    '_groups_id_observer' => $group_id,
                ],
                'computed' => false, // not computed as new actor is not assigned
            ],
            [
                'input'    => [
                    '_groups_id_requester' => $group_id,
                ],
                'computed' => false, // not computed as new actor is not assigned
            ],
            [
                'input'    => [
                    '_groups_id_assign' => [$group_id],
                ],
                'computed' => true, // computed on asignment
            ],
            [
                'input'    => [
                    '_groups_id_observer' => [$group_id],
                ],
                'computed' => false, // not computed as new actor is not assigned
            ],
            [
                'input'    => [
                    '_groups_id_requester' => [$group_id],
                ],
                'computed' => false, // not computed as new actor is not assigned
            ],
            /* Not computing delay, do not know why
         [
            'input'    => [
               '_suppliers_id_assign' => '1', // "_suplier01_name"
            ],
            'computed' => true, // computed on asignment
         ],
         */
            [
                'input'    => [
                    '_suppliers_id_assign' => ['1'], // "_suplier01_name"
                ],
                'computed' => true, // computed on asignment
            ],
        ];

        // for all test cases that expect a computation
        // add a test case with '_do_not_compute_takeintoaccount' flag to check that computation is prevented
        foreach ($test_cases as $test_case) {
            $test_case['input']['_do_not_compute_takeintoaccount'] = 1;
            $test_case['computed'] = false;
            $test_cases[] = $test_case;
        }

        return $test_cases;
    }

    /**
     * Tests that "takeintoaccount_delay_stat" is computed (or not) as expected on ticket creation.
     */
    public function testTakeIntoAccountDelayComputationOnCreate()
    {
        $provider = $this->takeIntoAccountDelayComputationProvider();
        $this->login('tech', 'tech'); // Login with tech to be sure to be the requester
        $_SESSION['glpiactiveprofile'][Ticket::$rightname] |= Ticket::ASSIGN; // assigning a group requires the assign right

        foreach ($provider as $row) {
            $input = $row['input'];
            $computed = $row['computed'];

            // Create a ticket
            $_SESSION['glpiset_default_tech'] = false; // do not set an assignee by default
            $ticket = new Ticket();
            $ticketId = $ticket->add(
                $input + [
                    'name' => '',
                    'content' => 'A ticket to check takeintoaccount_delay_stat computation state',
                    'entities_id' => $this->getTestRootEntity(true),
                ]
            );
            $this->assertGreaterThan(0, (int) $ticketId);

            // Reload ticket to get all default fields values
            $this->assertTrue($ticket->getFromDB($ticketId));

            if (!$computed) {
                $this->assertEquals(0, (int) $ticket->fields['takeintoaccount_delay_stat']);
                $this->assertEquals(null, $ticket->fields['takeintoaccountdate']);
            } else {
                $this->assertGreaterThan(0, (int) $ticket->fields['takeintoaccount_delay_stat']);
                $this->assertEquals($_SESSION['glpi_currenttime'], $ticket->fields['takeintoaccountdate']);
            }
        }
    }

    public function testGetSlasData(): void
    {
        $this->login();
        // arrange - create a ticket with TTO SLA
        ['sla' => $sla_tto] = $this->createSla(sla_type: SLM::TTO);
        ['sla' => $sla_ttr] = $this->createSla(sla_type: SLM::TTR);
        $ticket = $this->createTicket(['slas_id_tto' => $sla_tto->getID()]);

        // act + assert
        $slas_data = $ticket->getSlasData();
        $this->assertCount(1, $slas_data);
        $this->assertEquals($sla_tto->getID(), $slas_data[0]['id']);

        // arrange - add TTR SLA to the ticket
        $ticket = $this->updateItem($ticket::class, $ticket->getID(), [            'slas_id_ttr' => $sla_ttr->getID(),        ]);
        $slas_data = $ticket->getSlasData();
        $this->assertCount(2, $slas_data);
        $this->assertEqualsCanonicalizing([$sla_ttr->getID(), $sla_tto->getID()], array_column($slas_data, 'id'));
    }

    /**
     * Tests that "takeintoaccount_delay_stat" is computed (or not) as expected on ticket update.
     */
    public function testTakeIntoAccountDelayComputationOnUpdate()
    {
        $provider = $this->takeIntoAccountDelayComputationProvider();
        $this->login('tech', 'tech'); // Login with tech to be sure to be the requester

        foreach ($provider as $row) {
            $input = $row['input'];
            $computed = $row['computed'];

            // Create a ticket
            $_SESSION['glpiset_default_tech'] = false;
            $ticket = new Ticket();
            $ticketId = $ticket->add(
                [
                    'name' => '',
                    'content' => 'A ticket to check takeintoaccount_delay_stat computation state',
                    'entities_id' => $this->getTestRootEntity(true),
                ]
            );
            $this->assertGreaterThan(0, (int) $ticketId);

            // Reload ticket to get all default fields values
            $this->assertTrue($ticket->getFromDB($ticketId));

            // Validate that "takeintoaccount_delay_stat" is not automatically defined
            $this->assertEquals(0, (int) $ticket->fields['takeintoaccount_delay_stat']);
            $this->assertEquals(null, $ticket->fields['takeintoaccountdate']);

            // Login with tech to be sure to be have rights to take into account
            $this->login('tech', 'tech');
            $_SESSION['glpiactiveprofile'][Ticket::$rightname] |= Ticket::ASSIGN; // assigning a group requires the assign right

            $this->modifyCurrentTime('+1 second'); // be sure to wait at least one second before updating
            $this->assertTrue(
                $ticket->update(
                    $input + [
                        'id' => $ticketId,
                    ]
                )
            );

            // Reload ticket to get fresh values that can be defined by a tier object
            $this->assertTrue($ticket->getFromDB($ticketId));

            if (!$computed) {
                $this->assertEquals(0, (int) $ticket->fields['takeintoaccount_delay_stat']);
                $this->assertEquals(null, $ticket->fields['takeintoaccountdate']);
            } else {
                $this->assertGreaterThan(0, (int) $ticket->fields['takeintoaccount_delay_stat']);
                $this->assertEquals($_SESSION['glpi_currenttime'], $ticket->fields['takeintoaccountdate']);
            }
        }
    }

    /**
     * @see self::testStatusComputationOnCreate()
     */
    protected function statusComputationOnCreateProvider()
    {

        $group = new Group();
        // actors must be visible in the entity of the ticket
        $group_id = $group->add(['name' => 'Test group', 'entities_id' => $this->getTestRootEntity(true)]);
        $this->assertGreaterThan(0, (int) $group_id);

        return [
            [
                'input'    => [
                    '_users_id_assign' => ['4'], // "tech"
                    'status' => CommonITILObject::INCOMING,
                ],
                'expected' => CommonITILObject::ASSIGNED, // incoming changed to assign as actors are set
            ],
            [
                'input'    => [
                    '_groups_id_assign' => $group_id,
                    'status' => CommonITILObject::INCOMING,
                ],
                'expected' => CommonITILObject::ASSIGNED, // incoming changed to assign as actors are set
            ],
            [
                'input'    => [
                    '_suppliers_id_assign' => '1', // "_suplier01_name"
                    'status' => CommonITILObject::INCOMING,
                ],
                'expected' => CommonITILObject::ASSIGNED, // incoming changed to assign as actors are set
            ],
            [
                'input'    => [
                    '_users_id_assign' => ['4'], // "tech"
                    'status' => CommonITILObject::INCOMING,
                    '_do_not_compute_status' => '1',
                ],
                'expected' => CommonITILObject::INCOMING, // flag prevent status change
            ],
            [
                'input'    => [
                    '_groups_id_assign' => $group_id,
                    'status' => CommonITILObject::INCOMING,
                    '_do_not_compute_status' => '1',
                ],
                'expected' => CommonITILObject::INCOMING, // flag prevent status change
            ],
            [
                'input'    => [
                    '_suppliers_id_assign' => '1', // "_suplier01_name"
                    'status' => CommonITILObject::INCOMING,
                    '_do_not_compute_status' => '1',
                ],
                'expected' => CommonITILObject::INCOMING, // flag prevent status change
            ],
            [
                'input'    => [
                    '_users_id_assign' => ['4'], // "tech"
                    'status' => CommonITILObject::WAITING,
                ],
                'expected' => CommonITILObject::WAITING, // status not changed as not "new"
            ],
            [
                'input'    => [
                    '_groups_id_assign' => $group_id,
                    'status' => CommonITILObject::WAITING,
                ],
                'expected' => CommonITILObject::WAITING, // status not changed as not "new"
            ],
            [
                'input'    => [
                    '_suppliers_id_assign' => '1', // "_suplier01_name"
                    'status' => CommonITILObject::WAITING,
                ],
                'expected' => CommonITILObject::WAITING, // status not changed as not "new"
            ],
        ];
    }

    /**
     * Check computed status on ticket creation
     */
    public function testStatusComputationOnCreate()
    {
        $provider = $this->statusComputationOnCreateProvider();
        foreach ($provider as $row) {
            $input = $row['input'];
            $expected = $row['expected'];

            // Create a ticket
            $this->login();
            $_SESSION['glpiset_default_tech'] = false;
            $ticket = new Ticket();
            $ticketId = (int) $ticket->add([
                'name' => '',
                'content' => 'A ticket to check status computation',
                'entities_id' => $this->getTestRootEntity(true),
            ] + $input);
            $this->assertGreaterThan(0, $ticketId);

            // Reload ticket to get computed fields values
            $this->assertTrue($ticket->getFromDB($ticketId));

            // Check status
            $this->assertEquals($expected, (int) $ticket->fields['status']);
        }
    }

    public function testLocationAssignment()
    {
        $this->login();

        $rule = new Rule();
        $rule->getFromDBByCrit([
            'sub_type' => 'RuleTicket',
            'name' => 'Ticket location from user',
        ]);
        $location = new \Location();
        $location->getFromDBByCrit([
            'name' => '_location01',
        ]);
        $user = new User();
        $user->add([
            'name' => $this->getUniqueString(),
            'locations_id' => $location->getID(),
        ]);

        // test ad ticket with single requester
        $ticket = new Ticket();
        $rule->update([
            'id' => $rule->getID(),
            'is_active' => '1',
        ]);
        $ticket->add([
            '_users_id_requester' => $user->getID(),
            'name' => 'test location assignment',
            'content' => 'test location assignment',
        ]);
        $rule->update([
            'id' => $rule->getID(),
            'is_active' => '0',
        ]);
        $ticket->getFromDB($ticket->getID());
        $this->assertEquals($location->getID(), (int) $ticket->fields['locations_id']);

        // test add ticket with multiple requesters
        $ticket = new Ticket();
        $rule->update([
            'id' => $rule->getID(),
            'is_active' => '1',
        ]);
        $ticket->add([
            '_users_id_requester' => [$user->getID(), 2],
            'name' => 'test location assignment',
            'content' => 'test location assignment',
        ]);
        $rule->update([
            'id' => $rule->getID(),
            'is_active' => '0',
        ]);
        $ticket->getFromDB($ticket->getID());
        $this->assertEquals($location->getID(), (int) $ticket->fields['locations_id']);

        // test add ticket with multiple requesters
        $ticket = new Ticket();
        $rule->update([
            'id' => $rule->getID(),
            'is_active' => '1',
        ]);
        $ticket->add([
            '_users_id_requester' => [2, $user->getID()],
            'name' => 'test location assignment',
            'content' => 'test location assignment',
        ]);
        $rule->update([
            'id' => $rule->getID(),
            'is_active' => '0',
        ]);
        $ticket->getFromDB($ticket->getID());
        $this->assertEquals(0, (int) $ticket->fields['locations_id']);
    }

    public function testCronPurgeTicket()
    {

        $this->login(); // must be logged as Document_Item uses Session::getLoginUserID()

        global $DB;
        // set default calendar and autoclose delay in root entity
        $entity = new Entity();
        $this->assertTrue($entity->update([
            'id'              => 0,
            'calendars_id'    => 1,
            'autopurge_delay' => 5,
        ]));

        $doc = new \Document();
        $did = (int) $doc->add([
            'name'   => 'test doc',
        ]);
        $this->assertGreaterThan(0, $did);

        // create some closed tickets at various solvedate
        $ticket = new Ticket();
        $tickets_id_1 = $ticket->add([
            'name'            => "test autopurge 1",
            'content'         => "test autopurge 1",
            'entities_id'     => 0,
            'status'          => CommonITILObject::CLOSED,
            '_documents_id'   => [$did],
        ]);
        $this->assertGreaterThan(0, (int) $tickets_id_1);
        $this->assertTrue(
            $DB->update('glpi_tickets', [
                'closedate' => date('Y-m-d 10:00:00', time() - 10 * DAY_TIMESTAMP),
            ], [
                'id' => $tickets_id_1,
            ])
        );
        $this->assertTrue($ticket->getFromDB($tickets_id_1));

        $docitem = new \Document_Item();
        $this->assertTrue($docitem->getFromDBByCrit(['itemtype' => 'Ticket', 'items_id' => $tickets_id_1]));

        $tickets_id_2 = $ticket->add([
            'name'        => "test autopurge 2",
            'content'     => "test autopurge 2",
            'entities_id' => 0,
            'status'      => CommonITILObject::CLOSED,
        ]);
        $this->assertGreaterThan(0, (int) $tickets_id_2);
        $this->assertTrue(
            $DB->update('glpi_tickets', [
                'closedate' => date('Y-m-d 10:00:00', time()),
            ], [
                'id' => $tickets_id_2,
            ])
        );

        /**
         * Ticket with satisfaction
         */
        // Update Entity to enable survey
        $entity = new Entity();
        $result = $entity->update([
            'id'                => 0,
            'inquest_config'    => 1,
            'inquest_rate'      => 100,
            'inquest_delay'     => 0,
        ]);
        $this->assertTrue($result);
        // Create a ticket
        $ticket = new Ticket();
        $tickets_id_3 = $ticket->add([
            'name'        => "test autopurge 3",
            'content'     => "test autopurge 3",
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, (int) $tickets_id_3);
        // Close ticket
        $this->assertTrue($ticket->update([
            'id' => $tickets_id_3,
            'status' => CommonITILObject::CLOSED,
        ]));
        // Set closedate to 15 days ago
        $this->assertTrue(
            $DB->update('glpi_tickets', [
                'closedate' => date('Y-m-d 10:00:00', time() - 15 * DAY_TIMESTAMP),
            ], [
                'id' => $tickets_id_3,
            ])
        );
        // Verify survey created
        $satisfaction = new TicketSatisfaction();
        $this->assertTrue($satisfaction->getFromDBByCrit(['tickets_id' => $tickets_id_3]));


        // launch Cron for closing tickets
        $mode = - CronTask::MODE_EXTERNAL; // force
        CronTask::launch($mode, 5, 'purgeticket');

        // check ticket presence
        // first ticket should have been removed
        $this->assertFalse($ticket->getFromDB($tickets_id_1));
        //also ensure linked document has been dropped
        $this->assertFalse($docitem->getFromDBByCrit(['itemtype' => 'Ticket', 'items_id' => $tickets_id_1]));
        $this->assertTrue($doc->getFromDB($did)); //document itself remains
        //second ticket is still present
        $this->assertTrue($ticket->getFromDB($tickets_id_2));
        $this->assertEquals(CommonITILObject::CLOSED, (int) $ticket->fields['status']);

        // third ticket should have been removed with its satisfaction
        $this->assertFalse($ticket->getFromDB($tickets_id_3));
        $this->assertFalse($satisfaction->getFromDBByCrit(['tickets_id' => $tickets_id_3]));
    }

    public function testAddWithDocumentsIdLinksOnlyViewableDocuments(): void
    {
        // --- arrange ---
        $this->login();
        $other_document = $this->createItem(\Document::class, ['name' => __FUNCTION__ . ' not owned', 'entities_id' => 0]);

        $this->login('post-only', 'postonly');
        // created as post-only: Document::prepareInputForAdd() forces users_id to the logged-in user
        $own_document = $this->createItem(\Document::class, ['name' => __FUNCTION__ . ' owned', 'entities_id' => 0]);
        assert($own_document->fields['users_id'] === Session::getLoginUserID(), 'The post-only user must own the document so that they are allowed to view it.');
        assert(!$other_document->canViewFile(), 'The post-only user must not be allowed to view the document created by another user.');

        // --- act ---
        $ticket = $this->createItem(Ticket::class, [
            'name'          => __FUNCTION__,
            'content'       => __FUNCTION__,
            'entities_id'   => $this->getTestRootEntity(true),
            '_documents_id' => [$other_document->getID(), $own_document->getID()],
        ]);

        // --- assert ---
        $criteria = ['itemtype' => Ticket::class, 'items_id' => $ticket->getID()];
        $this->assertSame(1, countElementsInTable(\Document_Item::getTable(), $criteria + ['documents_id' => $own_document->getID()]));
        $this->assertSame(0, countElementsInTable(\Document_Item::getTable(), $criteria + ['documents_id' => $other_document->getID()]));
    }

    /**
     * post_addItem() links a `_documents_id` only if the current user can view the document, so a requester cannot read an arbitrary document by linking it to their ticket.
     * That check is skipped when rights checks are disabled: the form destination (AbstractCommonITILFormDestination::createDestinationItems())
     * creates the ticket through Session::callAsSystem() with the documents uploaded to "File" questions, which the submitter
     * may not be able to view (unauthenticated form, document entity outside the submitter's). This test guards that this path still links them.
     */
    public function testAddWithDocumentsIdAsSystemLinksAnyDocument(): void
    {
        // --- arrange ---
        $this->login();
        $other_document = $this->createItem(\Document::class, ['name' => __FUNCTION__, 'entities_id' => 0]);

        $this->login('post-only', 'postonly');
        assert(!$other_document->canViewFile(), 'The post-only user must not be allowed to view the document created by another user.');

        // --- act ---
        $name = __FUNCTION__;
        $ticket = Session::callAsSystem(fn() => $this->createItem(Ticket::class, [
            'name'          => $name,
            'content'       => $name,
            'entities_id'   => $this->getTestRootEntity(true),
            '_documents_id' => [$other_document->getID()],
        ]));

        // --- assert ---
        $this->assertSame(1, countElementsInTable(\Document_Item::getTable(), [
            'itemtype'     => Ticket::class,
            'items_id'     => $ticket->getID(),
            'documents_id' => $other_document->getID(),
        ]));
    }

    public function testMerge()
    {
        $this->login();
        $_SESSION['glpiactiveprofile']['interface'] = '';
        $this->setEntity('Root entity', true);

        $ticket = new Ticket();
        $ticket1 = $ticket->add([
            'name'        => "test merge 1",
            'content'     => "test merge 1",
            'entities_id' => 0,
            'status'      => CommonITILObject::INCOMING,
        ]);
        $ticket2 = $ticket->add([
            'name'        => "test merge 2",
            'content'     => "test merge 2",
            'entities_id' => 0,
            'status'      => CommonITILObject::INCOMING,
        ]);
        $ticket3 = $ticket->add([
            'name'        => "test merge 3",
            'content'     => "test merge 3",
            'entities_id' => 0,
            'status'      => CommonITILObject::INCOMING,
        ]);

        $task = new TicketTask();
        $fup = new ITILFollowup();
        $task->add([
            'tickets_id'   => $ticket2,
            'content'      => 'ticket 2 task 1',
        ]);
        $task->add([
            'tickets_id'   => $ticket3,
            'content'      => 'ticket 3 task 1',
        ]);
        $fup->add([
            'itemtype'  => 'Ticket',
            'items_id'  => $ticket2,
            'content'   => 'ticket 2 fup 1',
        ]);
        $fup->add([
            'itemtype'  => 'Ticket',
            'items_id'  => $ticket3,
            'content'   => 'ticket 3 fup 1',
        ]);

        $document = new \Document();
        $documents_id = $document->add([
            'name'     => 'basic document in both',
            'filename' => 'doc.xls',
            'users_id' => '2', // user "glpi"
        ]);
        $documents_id2 = $document->add([
            'name'     => 'basic document in target',
            'filename' => 'doc.xls',
            'users_id' => '2', // user "glpi"
        ]);
        $documents_id3 = $document->add([
            'name'     => 'basic document in sources',
            'filename' => 'doc.xls',
            'users_id' => '2', // user "glpi"
        ]);

        $document_item = new \Document_Item();
        // Add document to two tickets to test merging duplicates
        $document_item->add([
            'itemtype'     => 'Ticket',
            'items_id'     => $ticket2,
            'documents_id' => $documents_id,
            'entities_id'  => '0',
            'is_recursive' => 0,
        ]);
        $document_item->add([
            'itemtype'     => 'Ticket',
            'items_id'     => $ticket1,
            'documents_id' => $documents_id,
            'entities_id'  => '0',
            'is_recursive' => 0,
        ]);
        $document_item->add([
            'itemtype'     => 'Ticket',
            'items_id'     => $ticket1,
            'documents_id' => $documents_id2,
            'entities_id'  => '0',
            'is_recursive' => 0,
        ]);
        $document_item->add([
            'itemtype'     => 'Ticket',
            'items_id'     => $ticket2,
            'documents_id' => $documents_id3,
            'entities_id'  => '0',
            'is_recursive' => 0,
        ]);
        $document_item->add([
            'itemtype'     => 'Ticket',
            'items_id'     => $ticket3,
            'documents_id' => $documents_id3,
            'entities_id'  => '0',
            'is_recursive' => 0,
        ]);

        $ticket_user = new Ticket_User();
        $ticket_user->add([
            'tickets_id'         => $ticket1,
            'type'               => Ticket_User::REQUESTER,
            'users_id'           => 2,
        ]);
        $ticket_user->add([ // Duplicate with #1
            'tickets_id'         => $ticket3,
            'type'               => Ticket_User::REQUESTER,
            'users_id'           => 2,
        ]);
        $ticket_user->add([
            'tickets_id'         => $ticket1,
            'users_id'           => 0,
            'type'               => Ticket_User::REQUESTER,
            'alternative_email'  => 'test@glpi.com',
        ]);
        $ticket_user->add([ // Duplicate with #3
            'tickets_id'         => $ticket2,
            'users_id'           => 0,
            'type'               => Ticket_User::REQUESTER,
            'alternative_email'  => 'test@glpi.com',
        ]);
        $ticket_user->add([ // Duplicate with #1
            'tickets_id'         => $ticket2,
            'users_id'           => 2,
            'type'               => Ticket_User::REQUESTER,
            'alternative_email'  => 'test@glpi.com',
        ]);
        $ticket_user->add([
            'tickets_id'         => $ticket3,
            'users_id'           => 2,
            'type'               => Ticket_User::ASSIGN,
            'alternative_email'  => 'test@glpi.com',
        ]);

        $ticket_group = new Group_Ticket();
        $ticket_group->add([
            'tickets_id'         => $ticket1,
            'groups_id'          => 1,
            'type'               => Group_Ticket::REQUESTER,
        ]);
        $ticket_group->add([ // Duplicate with #1
            'tickets_id'         => $ticket3,
            'groups_id'          => 1,
            'type'               => Group_Ticket::REQUESTER,
        ]);
        $ticket_group->add([
            'tickets_id'         => $ticket3,
            'groups_id'          => 1,
            'type'               => Group_Ticket::ASSIGN,
        ]);

        $ticket_supplier = new Supplier_Ticket();
        $ticket_supplier->add([
            'tickets_id'         => $ticket1,
            'type'               => Supplier_Ticket::REQUESTER,
            'suppliers_id'       => 2,
        ]);
        $ticket_supplier->add([ // Duplicate with #1
            'tickets_id'         => $ticket3,
            'type'               => Supplier_Ticket::REQUESTER,
            'suppliers_id'       => 2,
        ]);
        $ticket_supplier->add([
            'tickets_id'         => $ticket1,
            'suppliers_id'       => 0,
            'type'               => Supplier_Ticket::REQUESTER,
            'alternative_email'  => 'test@glpi.com',
        ]);
        $ticket_supplier->add([ // Duplicate with #3
            'tickets_id'         => $ticket2,
            'suppliers_id'       => 0,
            'type'               => Supplier_Ticket::REQUESTER,
            'alternative_email'  => 'test@glpi.com',
        ]);
        $ticket_supplier->add([ // Duplicate with #1
            'tickets_id'         => $ticket2,
            'suppliers_id'       => 2,
            'type'               => Supplier_Ticket::REQUESTER,
            'alternative_email'  => 'test@glpi.com',
        ]);
        $ticket_supplier->add([
            'tickets_id'         => $ticket3,
            'suppliers_id'       => 2,
            'type'               => Supplier_Ticket::ASSIGN,
            'alternative_email'  => 'test@glpi.com',
        ]);

        $status = [];
        $mergeparams = [
            'linktypes' => [
                'ITILFollowup',
                'TicketTask',
                'Document',
            ],
            'link_type'  => \CommonITILObject_CommonITILObject::SON_OF,
        ];

        Ticket::merge($ticket1, [$ticket2, $ticket3], $status, $mergeparams);

        $status_counts = array_count_values($status);
        $failure_count = 0;
        if (array_key_exists(1, $status_counts)) {
            $failure_count += $status_counts[1];
        }
        if (array_key_exists(2, $status_counts)) {
            $failure_count += $status_counts[2];
        }

        $this->assertEquals(0, (int) $failure_count);

        $task_count = count($task->find(['tickets_id' => $ticket1]));
        $fup_count = count($fup->find([
            'itemtype' => 'Ticket',
            'items_id' => $ticket1,
        ]));
        $doc_count = count($document_item->find([
            'itemtype' => 'Ticket',
            'items_id' => $ticket1,
        ]));
        $user_count = count($ticket_user->find([
            'tickets_id' => $ticket1,
        ]));
        $group_count = count($ticket_group->find([
            'tickets_id' => $ticket1,
        ]));
        $supplier_count = count($ticket_supplier->find([
            'tickets_id' => $ticket1,
        ]));

        // Target ticket should have all tasks
        $this->assertEquals(2, (int) $task_count);
        // Target ticket should have all followups + 1 for each source ticket description
        $this->assertEquals(4, (int) $fup_count);
        // Target ticket should have the original document, one instance of the duplicate, and the new document from one of the source tickets
        $this->assertEquals(3, (int) $doc_count);
        // Target ticket should have all users not marked as duplicates above
        $this->assertEquals(3, (int) $user_count);
        // Target ticket should have all groups not marked as duplicates above
        $this->assertEquals(2, (int) $group_count);
        // Target ticket should have all suppliers not marked as duplicates above
        $this->assertEquals(3, (int) $supplier_count);
    }

    /**
     * After a ticket has been merged (set as deleted), the responses from the child tickets should be copied to the parent ticket.
     */
    public function testResponsesAfterMerge(): void
    {
        $this->login();
        $_SESSION['glpiactiveprofile']['interface'] = '';
        $this->setEntity('Root entity', true);

        $ticket = new Ticket();
        $ticket1 = $ticket->add([
            'name'        => "Parent ticket",
            'content'     => "Parent ticket",
            'entities_id' => 0,
            'status'      => CommonITILObject::INCOMING,
        ]);
        $ticket2 = $ticket->add([
            'name'        => "Child ticket",
            'content'     => "Child ticket",
            'entities_id' => 0,
            'status'      => CommonITILObject::INCOMING,
        ]);

        $status = [];
        $mergeparams = [
            'linktypes' => [
                'ITILFollowup',
                'TicketTask',
                'Document',
            ],
            'link_type'  => \Ticket_Ticket::SON_OF,
        ];

        Ticket::merge($ticket1, [$ticket2], $status, $mergeparams);

        $status_counts = array_count_values($status);
        $failure_count = 0;
        if (array_key_exists(1, $status_counts)) {
            $failure_count += $status_counts[1];
        }
        if (array_key_exists(2, $status_counts)) {
            $failure_count += $status_counts[2];
        }

        $this->assertEquals(0, (int) $failure_count);

        // Add a followup to the child ticket
        $followup = new ITILFollowup();
        $this->assertGreaterThan(
            0,
            $followup->add([
                'itemtype'  => 'Ticket',
                'items_id'  => $ticket2,
                'content'   => 'Child ticket followup',
            ])
        );

        // Check that the followup was copied to the parent ticket
        $this->assertNotEmpty($followup->find([
            'itemtype' => 'Ticket',
            'items_id' => $ticket1,
            'sourceitems_id' => $ticket2,
            'content' => 'Child ticket followup',
        ]));

        // Add a task to the child ticket
        $task = new TicketTask();
        $this->assertGreaterThan(
            0,
            $task->add([
                'tickets_id'   => $ticket2,
                'content'      => 'Child ticket task',
            ])
        );

        // Check that the task was copied to the parent ticket
        $this->assertNotEmpty($task->find([
            'tickets_id' => $ticket1,
            'sourceitems_id' => $ticket2,
            'content' => 'Child ticket task',
        ]));

        // Add a document to the child ticket
        $document = new \Document();
        $documents_id = $document->add([
            'name'     => 'Child ticket document',
            'filename' => 'doc.xls',
            'users_id' => '2', // user "glpi"
        ]);
        $this->assertGreaterThan(0, $documents_id);

        $document_item = new \Document_Item();
        $this->assertGreaterThan(
            0,
            $document_item->add([
                'itemtype'     => 'Ticket',
                'items_id'     => $ticket2,
                'documents_id' => $documents_id,
                'entities_id'  => '0',
                'is_recursive' => 0,
            ])
        );

        // Check that the document was copied to the parent ticket
        $this->assertNotEmpty($document_item->find([
            'itemtype' => 'Ticket',
            'items_id' => $ticket1,
            'documents_id' => $documents_id,
        ]));
    }

    public function testMergeDoesNotTriggerNotifications(): void
    {
        global $CFG_GLPI;

        $CFG_GLPI['use_notifications'] = 1;
        $CFG_GLPI['notifications_mailing'] = 1;

        $this->login();
        $_SESSION['glpiactiveprofile']['interface'] = '';
        $this->setEntity('Root entity', true);

        $user = getItemByTypeName(User::class, 'tech');
        $this->createItem(UserEmail::class, [
            'users_id'    => $user->getID(),
            'is_default'  => 1,
            'email'       => 'tech@tech.tech',
        ]);

        $ticket1 = $this->createItem(Ticket::class, [
            'name'        => 'merge notif target',
            'content'     => 'merge notif target',
            'entities_id' => 0,
            'status'      => CommonITILObject::INCOMING,
            '_actors'     => [
                'requester' => [
                    ['itemtype' => 'User', 'items_id' => $user->getID(), 'use_notification' => 1],
                ],
            ],
        ])->getID();
        $ticket2 = $this->createItem(Ticket::class, [
            'name'        => 'merge notif source',
            'content'     => 'merge notif source',
            'entities_id' => 0,
            'status'      => CommonITILObject::INCOMING,
        ])->getID();

        $fup = new ITILFollowup();
        $fup->add([
            'itemtype'  => 'Ticket',
            'items_id'  => $ticket2,
            'content'   => 'source ticket followup',
        ]);

        $task = new TicketTask();
        $task->add([
            'tickets_id' => $ticket2,
            'content'    => 'source ticket task',
        ]);

        $status = [];
        Ticket::merge($ticket1, [$ticket2], $status, [
            'linktypes'  => ['ITILFollowup', 'TicketTask'],
            'link_type'  => \CommonITILObject_CommonITILObject::SON_OF,
        ]);
        $this->assertSame([$ticket2 => 0], $status);

        // Merging must not queue any "add_followup"/"add_task" notification for the merged-in content
        $queue = new \QueuedNotification();
        $this->assertFalse($queue->getFromDBByCrit([
            'itemtype' => Ticket::class,
            'items_id' => $ticket1,
            'event'    => 'add_followup',
        ]));
        $this->assertFalse($queue->getFromDBByCrit([
            'itemtype' => Ticket::class,
            'items_id' => $ticket1,
            'event'    => 'add_task',
        ]));
    }

    /**
     * When two tickets have a SON_OF link but the child is NOT deleted (not actually merged),
     * responses added to the child must NOT be propagated to the parent.
     */
    public function testResponsesNotPropagatedWhenChildNotDeleted(): void
    {
        $this->login();
        $_SESSION['glpiactiveprofile']['interface'] = '';
        $this->setEntity('Root entity', true);

        $parent_id = $this->createItem(
            Ticket::class,
            [
                'name'        => 'Parent ticket',
                'content'     => 'Parent ticket',
                'entities_id' => 0,
                'status'      => CommonITILObject::INCOMING,
            ]
        )->getID();

        $child_id = $this->createItem(
            Ticket::class,
            [
                'name'        => 'Child ticket',
                'content'     => 'Child ticket',
                'entities_id' => 0,
                'status'      => CommonITILObject::INCOMING,
            ]
        )->getID();

        // Create a SON_OF link WITHOUT merging (child is not deleted)
        $this->createItem(
            \Ticket_Ticket::class,
            [
                'link'         => \Ticket_Ticket::SON_OF,
                'tickets_id_1' => $child_id,
                'tickets_id_2' => $parent_id,
            ]
        );

        // Add a followup to the child ticket
        $followup = $this->createItem(
            ITILFollowup::class,
            [
                'itemtype' => 'Ticket',
                'items_id' => $child_id,
                'content'  => 'Followup on non-deleted child',
            ]
        );

        // The followup must NOT have been copied to the parent
        $this->assertEmpty($followup->find([
            'itemtype'       => 'Ticket',
            'items_id'       => $parent_id,
            'sourceitems_id' => $child_id,
        ]));

        // Add a task to the child ticket
        $task = $this->createItem(
            TicketTask::class,
            [
                'tickets_id' => $child_id,
                'content'    => 'Task on non-deleted child',
            ]
        );

        // The task must NOT have been copied to the parent
        $this->assertEmpty($task->find([
            'tickets_id'     => $parent_id,
            'sourceitems_id' => $child_id,
        ]));

        // Add a document to the child ticket
        $documents_id = $this->createDocumentWithFilename(
            [
                'name'     => 'Child ticket document',
                'filename' => 'doc.xls',
                'users_id' => Session::getLoginUserID(),
            ]
        )->getID();

        $document_item = $this->createItem(
            \Document_Item::class,
            [
                'itemtype'     => 'Ticket',
                'items_id'     => $child_id,
                'documents_id' => $documents_id,
                'entities_id'  => '0',
                'is_recursive' => 0,
            ]
        );

        // The document must NOT have been copied to the parent
        $this->assertEmpty($document_item->find([
            'itemtype'     => 'Ticket',
            'items_id'     => $parent_id,
            'documents_id' => $documents_id,
        ]));
    }

    public function testKeepScreenshotsOnFormReload()
    {
        //login to get session
        $auth = new \Auth();
        $this->assertTrue($auth->login(TU_USER, TU_PASS, true));

        $base64Image = base64_encode(file_get_contents(FIXTURE_DIR . '/uploads/foo.png'));

        // Test display of saved inputs from a previous submit
        $_SESSION['saveInput'][Ticket::class] = [
            'content' => '&lt;p&gt; &lt;/p&gt;&lt;p&gt;&lt;img id="3e29dffe-0237ea21-5e5e7034b1d1a1.77230247"'
         . ' src="data:image/png;base64,' . $base64Image . '" width="12" height="12" /&gt;&lt;/p&gt;',
        ];

        ob_start();
        $instance = new Ticket();
        $instance->showForm('-1');
        $output = ob_get_clean();
        $this->assertStringContainsString('src&amp;#61;&amp;#34;data:image/png;base64,' . str_replace(['+', '='], ['&amp;#43;', '&amp;#61;'], $base64Image) . '&amp;#34;', $output);
    }

    public function testScreenshotConvertedIntoDocument()
    {

        $this->login(); // must be logged as Document_Item uses Session::getLoginUserID()

        // Test uploads for item creation
        $base64Image = base64_encode(file_get_contents(FIXTURE_DIR . '/uploads/foo.png'));
        $filename = '5e5e92ffd9bd91.11111111image_paste22222222.png';
        $instance = new Ticket();
        $input = [
            'name'    => 'a ticket',
            'content' => <<<HTML
<p>Test with a ' (add)</p>
<p><img id="3e29dffe-0237ea21-5e5e7034b1d1a1.00000000" src="data:image/png;base64,{$base64Image}" width="12" height="12"></p>
HTML,
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [
                '3e29dffe-0237ea21-5e5e7034b1d1a1.00000000',
            ],
            '_prefix_filename' => [
                '5e5e92ffd9bd91.11111111',
            ],
        ];
        copy(FIXTURE_DIR . '/uploads/foo.png', GLPI_TMP_DIR . '/' . $filename);
        $instance->add($input);
        $this->assertTrue($instance->getFromDB($instance->getId()));
        $expected = 'a href="/front/document.send.php?docid=';
        $this->assertStringContainsString($expected, $instance->fields['content']);

        // Test uploads for item update
        $base64Image = base64_encode(file_get_contents(FIXTURE_DIR . '/uploads/bar.png'));
        $filename = '5e5e92ffd9bd91.44444444image_paste55555555.png';
        copy(FIXTURE_DIR . '/uploads/bar.png', GLPI_TMP_DIR . '/' . $filename);
        $instance->update([
            'id' => $instance->getID(),
            'content' => <<<HTML
<p>Test with a ' (update)</p>
<p><img id="3e29dffe-0237ea21-5e5e7034b1d1a1.33333333" src="data:image/png;base64,{$base64Image}" width="12" height="12"></p>
HTML,
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [
                '3e29dffe-0237ea21-5e5e7034b1d1a1.33333333',
            ],
            '_prefix_filename' => [
                '5e5e92ffd9bd91.44444444',
            ],
        ]);
        $this->assertTrue($instance->getFromDB($instance->getId()));
        $expected = 'a href="/front/document.send.php?docid=';
        $this->assertStringContainsString($expected, $instance->fields['content']);
    }

    public function testUploadDocuments()
    {

        $this->login(); // must be logged as Document_Item uses Session::getLoginUserID()

        // Test uploads for item creation
        $filename = '5e5e92ffd9bd91.11111111' . 'foo.txt';
        $instance = new Ticket();
        $input = [
            'name'    => 'a ticket',
            'content' => 'testUploadDocuments',
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [
                '3e29dffe-0237ea21-5e5e7034b1ffff.00000000',
            ],
            '_prefix_filename' => [
                '5e5e92ffd9bd91.11111111',
            ],
        ];
        copy(FIXTURE_DIR . '/uploads/foo.txt', GLPI_TMP_DIR . '/' . $filename);
        $instance->add($input);
        $this->assertStringContainsString('testUploadDocuments', $instance->fields['content']);
        $count = (new \DBUtils())->countElementsInTable(\Document_Item::getTable(), [
            'itemtype' => 'Ticket',
            'items_id' => $instance->getID(),
        ]);
        $this->assertEquals(1, $count);

        // Test uploads for item update (adds a 2nd document)
        $filename = '5e5e92ffd9bd91.44444444bar.txt';
        copy(FIXTURE_DIR . '/uploads/bar.txt', GLPI_TMP_DIR . '/' . $filename);
        $instance->update([
            'id' => $instance->getID(),
            'content' => 'update testUploadDocuments',
            '_filename' => [
                $filename,
            ],
            '_tag_filename' => [
                '3e29dffe-0237ea21-5e5e7034b1d1a1.33333333',
            ],
            '_prefix_filename' => [
                '5e5e92ffd9bd91.44444444',
            ],
        ]);
        $this->assertStringContainsString('update testUploadDocuments', $instance->fields['content']);
        $count = (new \DBUtils())->countElementsInTable(\Document_Item::getTable(), [
            'itemtype' => 'Ticket',
            'items_id' => $instance->getID(),
        ]);
        $this->assertEquals(2, $count);
    }

    public function testCanAddFollowupsDefaults()
    {
        $tech_id = getItemByTypeName('User', 'tech', true);
        $normal_id = getItemByTypeName('User', 'normal', true);
        $post_only_id = getItemByTypeName('User', 'post-only', true);

        $this->login();

        $ticket = new Ticket();
        $this->assertGreaterThan(
            0,
            (int) $ticket->add([
                'name'    => '',
                'content' => 'A ticket to check ACLS',
            ])
        );

        $this->assertTrue((bool) $ticket->canUserAddFollowups($tech_id));
        $this->assertFalse((bool) $ticket->canUserAddFollowups($normal_id));
        $this->assertFalse((bool) $ticket->canUserAddFollowups($post_only_id));

        $this->login('tech', 'tech');
        $this->assertTrue((bool) $ticket->canAddFollowups());
        $this->login('normal', 'normal');
        $this->assertFalse((bool) $ticket->canAddFollowups());
        $this->login('post-only', 'postonly');
        $this->assertFalse((bool) $ticket->canAddFollowups());
    }

    public function testCanAddFollowupsAsRecipient()
    {
        global $DB;

        $post_only_id = getItemByTypeName('User', 'post-only', true);

        $this->login();

        $ticket = new Ticket();
        $this->assertGreaterThan(
            0,
            (int) $ticket->add([
                'name'               => '',
                'content'            => 'A ticket to check ACLS',
                'users_id_recipient' => $post_only_id,
                '_auto_import'       => false,
            ])
        );

        // Drop all followup rights
        $DB->update(
            'glpi_profilerights',
            [
                'rights' => 0,
            ],
            [
                'profiles_id' => getItemByTypeName('Profile', 'Self-Service', true),
                'name'        => ITILFollowup::$rightname,
            ]
        );

        // Cannot add followup as user do not have ADDMY right
        $this->login();
        $this->assertFalse((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertFalse((bool) $ticket->canAddFollowups());

        // Add user right
        $DB->update(
            'glpi_profilerights',
            [
                'rights' => ITILFollowup::ADDMY,
            ],
            [
                'profiles_id' => getItemByTypeName('Profile', 'Self-Service', true),
                'name'        => ITILFollowup::$rightname,
            ]
        );

        // User is recipient and have ADDMY, he should be able to add followup
        $this->login();
        $this->assertTrue((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertTrue((bool) $ticket->canAddFollowups());
    }

    public function testCanAddFollowupsAsRequester()
    {
        global $DB;

        $post_only_id = getItemByTypeName('User', 'post-only', true);

        $this->login();

        $ticket = new Ticket();
        $this->assertGreaterThan(
            0,
            (int) $ticket->add([
                'name'    => '',
                'content' => 'A ticket to check ACLS',
            ])
        );

        // Drop all followup rights
        $DB->update(
            'glpi_profilerights',
            [
                'rights' => 0,
            ],
            [
                'profiles_id' => getItemByTypeName('Profile', 'Self-Service', true),
                'name'        => ITILFollowup::$rightname,
            ]
        );

        // Cannot add followups by default
        $this->login();
        $this->assertFalse((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertFalse((bool) $ticket->canAddFollowups());

        // Add user as requester
        $this->login();
        $ticket_user = new Ticket_User();
        $input_ticket_user = [
            'tickets_id' => $ticket->getID(),
            'users_id'   => $post_only_id,
            'type'       => CommonITILActor::REQUESTER,
        ];
        $this->assertGreaterThan(0, (int) $ticket_user->add($input_ticket_user));
        $this->assertTrue($ticket->getFromDB($ticket->getID())); // Reload ticket actors

        // Cannot add followup as user do not have ADDMY right
        $this->login();
        $this->assertFalse((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertFalse((bool) $ticket->canAddFollowups());

        // Add user right
        $DB->update(
            'glpi_profilerights',
            [
                'rights' => ITILFollowup::ADDMY,
            ],
            [
                'profiles_id' => getItemByTypeName('Profile', 'Self-Service', true),
                'name'        => ITILFollowup::$rightname,
            ]
        );

        // User is requester and have ADDMY, he should be able to add followup
        $this->login();
        $this->assertTrue((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertTrue((bool) $ticket->canAddFollowups());
    }

    /**
     * Assigning a group to a Ticket preserve previous associated groups when previous groups_id not passed in input
     *
     * Scenario :
     * - create a ticket associated with a group
     * - update the ticket to associate with another group (without first group in input)
     * -> both groups are associated
     *
     * Notice behavior is not always the same, @see \tests\units\Glpi\Features\AssignableItemTest::testAssignGroupRemovePreviousData()
     */
    public function testAssignGroup(): void
    {
        // --- arrange : create groups + ticket
        $this->login();

        $group_1 = $this->createItem(Group::class, $this->getMinimalCreationInput(Group::class));
        $group_2 = $this->createItem(Group::class, $this->getMinimalCreationInput(Group::class));

        $ticket = $this->createItem(
            Ticket::class,
            ['_groups_id_assign' => [$group_1->getID()]] + $this->getMinimalCreationInput(Ticket::class)
        );

        // check for one associated element
        $this->assertEquals(
            1,
            countElementsInTable(
                Group_Ticket::getTable(),
                [   'groups_id'  =>  $group_1->getID(),
                    'tickets_id'   => $ticket->getID(),
                    'type' => CommonITILActor::ASSIGN,
                ]
            )
        );

        // --- act : update ticket content to match rule
        $this->updateItem(
            Ticket::class,
            $ticket->getID(),
            ['_groups_id_assign'   => [$group_2->getID()],]
        );

        // --- assert : groups 1 & 2 are assigned
        $this->assertEquals(
            2,
            countElementsInTable(
                Group_Ticket::getTable(),
                [   'groups_id'  =>  [$group_1->getID(), $group_2->getID()],
                    'tickets_id'   => $ticket->getID(),
                    'type' => CommonITILActor::ASSIGN,
                ]
            )
        );
    }

    public function testCanAddFollowupsAsRequesterGroup()
    {
        global $DB;

        $post_only_id = getItemByTypeName('User', 'post-only', true);

        $this->login();

        $ticket = new Ticket();
        $this->assertGreaterThan(
            0,
            (int) $ticket->add([
                'name'    => '',
                'content' => 'A ticket to check ACLS',
            ])
        );

        // Drop all followup rights
        $DB->update(
            'glpi_profilerights',
            [
                'rights' => 0,
            ],
            [
                'profiles_id' => getItemByTypeName('Profile', 'Self-Service', true),
                'name'        => ITILFollowup::$rightname,
            ]
        );

        // Cannot add followups by default
        $this->login();
        $this->assertFalse((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertFalse((bool) $ticket->canAddFollowups());

        // Add user's group as requester
        $this->login();
        $group = new Group();
        $group_id = $group->add(['name' => 'Test group']);
        $this->assertGreaterThan(0, (int) $group_id);
        $group_user = new Group_User();
        $this->assertGreaterThan(
            0,
            (int) $group_user->add([
                'groups_id' => $group_id,
                'users_id'  => $post_only_id,
            ])
        );

        $group_ticket = new Group_Ticket();
        $input_group_ticket = [
            'tickets_id' => $ticket->getID(),
            'groups_id'  => $group_id,
            'type'       => CommonITILActor::REQUESTER,
        ];
        $this->assertGreaterThan(0, (int) $group_ticket->add($input_group_ticket));
        $this->assertTrue($ticket->getFromDB($ticket->getID())); // Reload ticket actors

        // Cannot add followup as user do not have ADD_AS_GROUP right
        $this->login();
        $this->assertFalse((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertFalse((bool) $ticket->canAddFollowups());

        // Add user rights
        $DB->update(
            'glpi_profilerights',
            [
                'rights' => ITILFollowup::ADD_AS_GROUP,
            ],
            [
                'profiles_id' => getItemByTypeName('Profile', 'Self-Service', true),
                'name'        => ITILFollowup::$rightname,
            ]
        );

        // User is requester and have ADD_AS_GROUP bot not UPDATEMY, he shouldn't be able to add followup
        $this->login();
        $this->assertfalse((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertFalse((bool) $ticket->canAddFollowups());

        // Add user rights
        $DB->update(
            'glpi_profilerights',
            [
                'rights' => ITILFollowup::ADD_AS_GROUP | ITILFollowup::ADDMY,
            ],
            [
                'profiles_id' => getItemByTypeName('Profile', 'Self-Service', true),
                'name'        => ITILFollowup::$rightname,
            ]
        );

        // User is requester and have ADD_AS_GROUP & UPDATEMY, he should be able to add followup
        $this->login();
        $this->assertTrue((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertTrue((bool) $ticket->canAddFollowups());
    }

    public function testCanAddFollowupsAsAssigned()
    {
        global $DB;

        $post_only_id = getItemByTypeName('User', 'post-only', true);

        $this->login();

        $ticket = new Ticket();
        $this->assertGreaterThan(
            0,
            (int) $ticket->add([
                'name'    => '',
                'content' => 'A ticket to check ACLS',
            ])
        );

        // Drop all followup rights
        $DB->update(
            'glpi_profilerights',
            [
                'rights' => 0,
            ],
            [
                'profiles_id' => getItemByTypeName('Profile', 'Self-Service', true),
                'name'        => ITILFollowup::$rightname,
            ]
        );

        // Cannot add followups by default
        $this->login();
        $this->assertFalse((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertFalse((bool) $ticket->canAddFollowups());

        // Add user as requester
        $this->login();
        $ticket_user = new Ticket_User();
        $input_ticket_user = [
            'tickets_id' => $ticket->getID(),
            'users_id'   => $post_only_id,
            'type'       => CommonITILActor::ASSIGN,
        ];
        $this->assertGreaterThan(0, (int) $ticket_user->add($input_ticket_user));
        $this->assertTrue($ticket->getFromDB($ticket->getID())); // Reload ticket actors

        // Cant add followup as user is assigned but do not have ADD_AS_TECHNICIAN right
        $this->login();
        $this->assertFalse((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertFalse((bool) $ticket->canAddFollowups());

        // Add user right
        $DB->update(
            'glpi_profilerights',
            [
                'rights' => ITILFollowup::ADD_AS_TECHNICIAN,
            ],
            [
                'profiles_id' => getItemByTypeName('Profile', 'Self-Service', true),
                'name'        => ITILFollowup::$rightname,
            ]
        );

        // User is assigned and have ADD_AS_TECHNICIAN, he should be able to add followup
        $this->login();
        $this->assertTrue((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertTrue((bool) $ticket->canAddFollowups());
    }

    public function testCanAddFollowupsAsAssignedGroup()
    {
        global $DB;

        $post_only_id = getItemByTypeName('User', 'post-only', true);

        $this->login();

        $ticket = new Ticket();
        $this->assertGreaterThan(
            0,
            (int) $ticket->add([
                'name'    => '',
                'content' => 'A ticket to check ACLS',
            ])
        );

        // Drop all followup rights
        $DB->update(
            'glpi_profilerights',
            [
                'rights' => 0,
            ],
            [
                'profiles_id' => getItemByTypeName('Profile', 'Self-Service', true),
                'name'        => ITILFollowup::$rightname,
            ]
        );

        // Cannot add followups by default
        $this->login();
        $this->assertFalse((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertFalse((bool) $ticket->canAddFollowups());

        // Add user's group as requester
        $this->login();
        $group = new Group();
        $group_id = $group->add(['name' => 'Test group']);
        $this->assertGreaterThan(0, (int) $group_id);
        $group_user = new Group_User();
        $this->assertGreaterThan(
            0,
            (int) $group_user->add([
                'groups_id' => $group_id,
                'users_id'  => $post_only_id,
            ])
        );

        $group_ticket = new Group_Ticket();
        $input_group_ticket = [
            'tickets_id' => $ticket->getID(),
            'groups_id'  => $group_id,
            'type'       => CommonITILActor::ASSIGN,
        ];
        $this->assertGreaterThan(0, (int) $group_ticket->add($input_group_ticket));
        $this->assertTrue($ticket->getFromDB($ticket->getID())); // Reload ticket actors

        // Cant add followup as user is assigned but do not have ADD_AS_TECHNICIAN right
        $this->login();
        $this->assertFalse((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertFalse((bool) $ticket->canAddFollowups());

        // Add user right
        $DB->update(
            'glpi_profilerights',
            [
                'rights' => ITILFollowup::ADD_AS_TECHNICIAN,
            ],
            [
                'profiles_id' => getItemByTypeName('Profile', 'Self-Service', true),
                'name'        => ITILFollowup::$rightname,
            ]
        );

        // User is assigned and have ADD_AS_TECHNICIAN, he should be able to add followup
        $this->login();
        $this->assertTrue((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertTrue((bool) $ticket->canAddFollowups());
    }

    public function testCanAddFollowupsAsObserver()
    {
        global $DB;

        $post_only_id = getItemByTypeName('User', 'post-only', true);

        $this->login();

        $ticket = new Ticket();
        $this->assertGreaterThan(
            0,
            (int) $ticket->add([
                'name'    => '',
                'content' => 'A ticket to check ACLS',
            ])
        );

        // Cannot add followups by default
        $this->login();
        $this->assertFalse((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertFalse((bool) $ticket->canAddFollowups());

        // Add user as observer
        $this->login();
        $ticket_user = new Ticket_User();
        $input_ticket_user = [
            'tickets_id' => $ticket->getID(),
            'users_id'   => $post_only_id,
            'type'       => CommonITILActor::OBSERVER,
        ];
        $this->assertGreaterThan(0, (int) $ticket_user->add($input_ticket_user));
        $this->assertTrue($ticket->getFromDB($ticket->getID())); // Reload ticket actors

        // Cannot add followup as user do not have ADD_AS_OBSERVER right
        $this->login();
        $this->assertFalse((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertFalse((bool) $ticket->canAddFollowups());

        // Add user right
        $DB->update(
            'glpi_profilerights',
            [
                'rights' => ITILFollowup::ADD_AS_OBSERVER,
            ],
            [
                'profiles_id' => getItemByTypeName('Profile', 'Self-Service', true),
                'name'        => ITILFollowup::$rightname,
            ]
        );

        // User is observer and have ADD_AS_OBSERVER, he should be able to add followup
        $this->login();
        $this->assertTrue((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertTrue((bool) $ticket->canAddFollowups());

        // Remove user as observer
        $this->assertGreaterThan(0, (int) $ticket_user->deleteByCriteria([
            'tickets_id' => $ticket->getID(),
            'users_id'   => $post_only_id,
            'type'       => CommonITILActor::OBSERVER,
        ]));
        $this->assertTrue($ticket->getFromDB($ticket->getID())); // Reload ticket actors

        // Add user to a group and assign the group as observer
        $group = new Group();
        $group_id = $group->add(['name' => 'Test group']);
        $this->assertGreaterThan(0, (int) $group_id);

        $group_user = new Group_User();
        $this->assertGreaterThan(
            0,
            (int) $group_user->add([
                'groups_id' => $group_id,
                'users_id'  => $post_only_id,
            ])
        );

        $group_ticket = new Group_Ticket();
        $input_group_ticket = [
            'tickets_id' => $ticket->getID(),
            'groups_id'  => $group_id,
            'type'       => CommonITILActor::OBSERVER,
        ];
        $this->assertGreaterThan(0, (int) $group_ticket->add($input_group_ticket));
        $this->assertTrue($ticket->getFromDB($ticket->getID())); // Reload ticket actors

        // User is in a group that is observer and has ADD_AS_OBSERVER rights but not ADD_AS_GROUP
        $this->login();
        $this->assertFalse((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertFalse((bool) $ticket->canAddFollowups());

        // Add user right
        $DB->update(
            'glpi_profilerights',
            [
                'rights' => ITILFollowup::ADD_AS_OBSERVER | ITILFollowup::ADD_AS_GROUP,
            ],
            [
                'profiles_id' => getItemByTypeName('Profile', 'Self-Service', true),
                'name'        => ITILFollowup::$rightname,
            ]
        );

        // User is observer and have ADD_AS_OBSERVER & ADD_AS_GROUP, he should be able to add followup
        $this->login();
        $this->assertTrue((bool) $ticket->canUserAddFollowups($post_only_id));
        $this->login('post-only', 'postonly');
        $this->assertTrue((bool) $ticket->canAddFollowups());
    }

    public static function convertContentForTicketProvider(): iterable
    {
        yield [
            'content'  => '',
            'files'    => [],
            'tags'     => [],
            'expected' => '',
        ];

        foreach (['"', "'", ''] as $quote_style) {
            // `img` of embedded image that has only a `src` attribute.
            yield [
                'content'  => <<<HTML
Here is the screenshot:
<img src={$quote_style}screenshot.png{$quote_style}>
blabla
HTML,
                'files'    => [
                    'screenshot.png' => 'screenshot.png',
                ],
                'tags'     => [
                    'screenshot.png' => '9faff0a6-f37490bd-60e2af9721f420.96500246',
                ],
                'expected' => <<<HTML
Here is the screenshot:
<img id="9faff0a6-f37490bd-60e2af9721f420.96500246">
blabla
HTML,
            ];
            // `img` of embedded image that has multiple attributes including width/height.
            yield [
                'content'  => <<<HTML
Here is the screenshot:
<img id="img-id" src={$quote_style}screenshot.png{$quote_style} height="150" width="100" />
blabla
HTML,
                'files'    => [
                    'screenshot.png' => 'screenshot.png',
                ],
                'tags'     => [
                    'screenshot.png' => '9faff0a6-f37490bd-60e2af9721f420.96500246',
                ],
                'expected' => <<<HTML
Here is the screenshot:
<img id="9faff0a6-f37490bd-60e2af9721f420.96500246" width="100" height="150">
blabla
HTML,
            ];

            // Content with leading external image that will not be replaced by a tag.
            yield [
                'content'  => <<<HTML
<img src={$quote_style}http://test.glpi-project.org/logo.png{$quote_style} />
Here is the screenshot:
<img src={$quote_style}img.jpg{$quote_style} />
blabla
HTML,
                'files'    => [
                    'img.jpg' => 'img.jpg',
                ],
                'tags'     => [
                    'img.jpg' => '3eaff0a6-f37490bd-60e2a59721f420.96500246',
                ],
                'expected' => <<<HTML
<img src={$quote_style}http://test.glpi-project.org/logo.png{$quote_style} />
Here is the screenshot:
<img id="3eaff0a6-f37490bd-60e2a59721f420.96500246">
blabla
HTML,
            ];
        }
    }

    #[DataProvider('convertContentForTicketProvider')]
    public function testConvertContentForTicket(string $content, array $files, array $tags, string $expected)
    {
        $instance = new Ticket();
        $this->assertEquals($expected, $instance->convertContentForTicket($content, $files, $tags));
    }

    public function testGetTeamRoles(): void
    {
        $roles = Ticket::getTeamRoles();
        $this->assertContains(CommonITILActor::ASSIGN, $roles);
        $this->assertContains(CommonITILActor::OBSERVER, $roles);
        $this->assertContains(CommonITILActor::REQUESTER, $roles);
    }

    public function testGetTeamRoleName(): void
    {
        $roles = Ticket::getTeamRoles();
        foreach ($roles as $role) {
            $this->assertNotEmpty(Ticket::getTeamRoleName($role));
        }
    }

    /**
     * Tests addTeamMember, deleteTeamMember, and getTeamMembers methods
     */
    public function testTeamManagement(): void
    {

        $ticket = new Ticket();

        $tickets_id = $ticket->add([
            'name'      => 'Team test',
            'content'   => 'Team test',
        ]);
        $this->assertGreaterThan(0, $tickets_id);

        $this->assertEmpty($ticket->getTeam());

        // Add team members
        $this->assertTrue($ticket->addTeamMember(User::class, 4, ['role' => Team::ROLE_ASSIGNED])); // using constant value
        $this->assertTrue($ticket->addTeamMember(User::class, 2, ['role' => 'observer'])); // using CommonITILActor contant name

        // Reload ticket from DB
        $this->assertTrue($ticket->getFromDB($tickets_id));

        // Check team members
        $team = $ticket->getTeam();
        $this->assertCount(2, $team);
        $member = array_shift($team);
        $this->assertArrayHasKey('itemtype', $member);
        $this->assertArrayHasKey('items_id', $member);
        $this->assertArrayHasKey('role', $member);
        $this->assertEquals(User::class, $member['itemtype']);
        $this->assertEquals(2, $member['items_id']);
        $this->assertEquals(Team::ROLE_OBSERVER, $member['role']);
        $member = array_shift($team);
        $this->assertArrayHasKey('itemtype', $member);
        $this->assertArrayHasKey('items_id', $member);
        $this->assertArrayHasKey('role', $member);
        $this->assertEquals(User::class, $member['itemtype']);
        $this->assertEquals(4, $member['items_id']);
        $this->assertEquals(Team::ROLE_ASSIGNED, $member['role']);

        // Delete team member
        $this->assertTrue($ticket->deleteTeamMember(User::class, 4, ['role' => Team::ROLE_ASSIGNED]));

        //Reload ticket from DB
        $this->assertTrue($ticket->getFromDB($tickets_id));

        // Check team members
        $team = $ticket->getTeam();
        $this->assertCount(1, $team);
        $member = array_shift($team);
        $this->assertArrayHasKey('itemtype', $member);
        $this->assertArrayHasKey('items_id', $member);
        $this->assertArrayHasKey('role', $member);
        $this->assertEquals(User::class, $member['itemtype']);
        $this->assertEquals(2, $member['items_id']);
        $this->assertEquals(Team::ROLE_OBSERVER, $member['role']);

        // Delete team member
        $this->assertTrue($ticket->deleteTeamMember(User::class, 2, ['role' => Team::ROLE_OBSERVER]));

        //Reload ticket from DB
        $this->assertTrue($ticket->getFromDB($tickets_id));

        // Check team members
        $this->assertEmpty($team);

        // Add team members
        $this->assertTrue($ticket->addTeamMember(Group::class, 2, ['role' => Team::ROLE_ASSIGNED]));

        // Reload ticket from DB
        $this->assertTrue($ticket->getFromDB($tickets_id));

        // Check team members
        $team = $ticket->getTeam();
        $this->assertCount(1, $team);
        $this->assertArrayHasKey('itemtype', $team[0]);
        $this->assertArrayHasKey('items_id', $team[0]);
        $this->assertArrayHasKey('role', $team[0]);
        $this->assertEquals(Group::class, $team[0]['itemtype']);
        $this->assertEquals(2, $team[0]['items_id']);
        $this->assertEquals(Team::ROLE_ASSIGNED, $team[0]['role']);
    }

    public function testGetTeamWithInvalidData(): void
    {
        global $DB;

        $this->login();

        $user_id = getItemByTypeName(User::class, TU_USER, true);

        $ticket = $this->createItem(
            Ticket::class,
            [
                'name'             => __FUNCTION__,
                'content'          => __FUNCTION__,
                'entities_id'      => $this->getTestRootEntity(true),
                '_users_id_assign' => $user_id,
            ]
        );

        $this->assertCount(1, $ticket->getTeam()); // TU_USER as assignee

        // Create invalid entries
        foreach ([CommonITILActor::REQUESTER, CommonITILActor::OBSERVER, CommonITILActor::ASSIGN] as $role) {
            $this->assertTrue(
                $DB->insert(
                    Ticket_User::getTable(),
                    [
                        'tickets_id' => $ticket->getID(),
                        'users_id'   => 978897, // not a valid id
                        'type'       => $role,
                    ]
                )
            );
            $this->assertTrue(
                $DB->insert(
                    Group_Ticket::getTable(),
                    [
                        'tickets_id' => $ticket->getID(),
                        'groups_id'  => 46543, // not a valid id
                        'type'       => $role,
                    ]
                )
            );
            $this->assertTrue(
                $DB->insert(
                    Supplier_Ticket::getTable(),
                    [
                        'tickets_id'   => $ticket->getID(),
                        'suppliers_id' => 99999, // not a valid id
                        'type'         => $role,
                    ]
                )
            );
        }

        $this->assertTrue($ticket->getFromDB($ticket->getID()));

        // Does not contains invalid entries
        $this->assertCount(1, $ticket->getTeam()); // TU_USER as assignee

        // Check team in global Kanban
        $kanban = Ticket::getDataToDisplayOnKanban(-1);
        $kanban_ticket = array_pop($kanban); // checked ticket is the last created
        $this->assertArrayHasKey('id', $kanban_ticket);
        $this->assertArrayHasKey('_itemtype', $kanban_ticket);
        $this->assertArrayHasKey('_team', $kanban_ticket);
        $this->assertEquals($ticket->getID(), $kanban_ticket['id']);
        $this->assertEquals(Ticket::class, $kanban_ticket['_itemtype']);
        $this->assertEquals(
            [
                [
                    'itemtype'  => User::class,
                    'id'        => $user_id,
                    'firstname' => null,
                    'realname'  => null,
                    'name'      => '_test_user',
                ],
            ],
            $kanban_ticket['_team']
        );
    }

    protected function testUpdateLoad1NTableDataProvider(): \Generator
    {
        // Build test data
        $ticket = $this->createItem('Ticket', [
            'name'    => 'testUpdate1NTableData ticket',
            'content' => 'testUpdate1NTableData ticket',
        ]);

        // Build test params
        $user1 = getItemByTypeName('User', 'glpi', true);
        $user2 = getItemByTypeName('User', 'tech', true);
        $user3 = getItemByTypeName('User', 'post-only', true);
        $user4 = getItemByTypeName('User', 'normal', true);

        $tickets_base_params = [
            'item'              => $ticket,
            'commondb_relation' => Ticket_User::class,
            'field'             => 'assigned_users',
            'extra_input'       => ['type' => CommonITILActor::ASSIGN],
        ];

        // Add two users
        $ticket->input = [
            'id' => $ticket->getID(),
            'assigned_users' => [$user1, $user2],
        ];
        yield $tickets_base_params;

        // Remove one user
        $ticket->input = [
            'id' => $ticket->getID(),
            'assigned_users' => [$user1],
        ];
        yield $tickets_base_params;

        // Add one user
        $ticket->input = [
            'id' => $ticket->getID(),
            'assigned_users' => [$user1, $user3],
        ];
        yield $tickets_base_params;

        // Change both users
        $ticket->input = [
            'id' => $ticket->getID(),
            'assigned_users' => [$user2, $user4],
        ];
        yield $tickets_base_params;

        // Remove all users
        $ticket->input = [
            'id' => $ticket->getID(),
            'assigned_users' => [],
        ];
        yield $tickets_base_params;

        // Try from the opposite side of the relation
        $user = getItemByTypeName('User', 'glpi');

        // Build test data
        $this->createItems('Ticket', [
            [
                'name'    => 'testUpdate1NTableData1',
                'content' => 'testUpdate1NTableData1',
            ],
            [
                'name'    => 'testUpdate1NTableData2',
                'content' => 'testUpdate1NTableData2',
            ],
            [
                'name'    => 'testUpdate1NTableData3',
                'content' => 'testUpdate1NTableData3',
            ],
            [
                'name'    => 'testUpdate1NTableData4',
                'content' => 'testUpdate1NTableData4',
            ],
        ]);
        $ticket1 = getItemByTypeName('Ticket', 'testUpdate1NTableData1', true);
        $ticket2 = getItemByTypeName('Ticket', 'testUpdate1NTableData2', true);
        $ticket3 = getItemByTypeName('Ticket', 'testUpdate1NTableData3', true);
        $ticket4 = getItemByTypeName('Ticket', 'testUpdate1NTableData4', true);

        $user_base_params = [
            'item'              => $user,
            'commondb_relation' => Ticket_User::class,
            'field'             => 'linked_tickets',
            'extra_input'       => ['type' => CommonITILActor::ASSIGN],
        ];

        // Add two tickets
        $user->input = [
            'id' => $user->getID(),
            'linked_tickets' => [$ticket1, $ticket2],
        ];
        yield $user_base_params;

        // Remove one ticket
        $user->input = [
            'id' => $user->getID(),
            'linked_tickets' => [$ticket1],
        ];
        yield $user_base_params;

        // Add one tickett
        $user->input = [
            'id' => $user->getID(),
            'linked_tickets' => [$ticket1, $ticket3],
        ];
        yield $user_base_params;

        // Change both tickets
        $user->input = [
            'id' => $user->getID(),
            'linked_tickets' => [$ticket2, $ticket4],
        ];
        yield $user_base_params;

        // Remove all tickets
        $user->input = [
            'id' => $user->getID(),
            'linked_tickets' => [],
        ];
        yield $user_base_params;
    }

    /**
     * Functional tests for update1NTableData and load1NTableData
     */
    public function testUpdateLoad1NTableData(): void
    {
        $provider = $this->testUpdateLoad1NTableDataProvider();
        foreach ($provider as $row) {
            $item = $row['item'];
            $commondb_relation = $row['commondb_relation'];
            $field = $row['field'];
            $extra_input = $row['extra_input'];

            // Keep track of the linked items
            $linked = $item->input[$field];
            $this->assertIsArray($linked);

            // Update DB
            $this->callPrivateMethod($item, 'update1NTableData', $commondb_relation, $field, $extra_input);

            // Load values
            $this->callPrivateMethod($item, 'load1NTableData', $commondb_relation, $field, $extra_input);

            // Compare values
            $this->assertEquals($linked, $item->fields[$field]);
        }
    }

    public function testNewToSolvedUnassigned()
    {
        $this->login();
        // Create ticket without automatic assignment
        $ticket = new Ticket();
        $tickets_id = $ticket->add([
            'name' => 'testNewToSolvedUnassigned',
            'content' => 'testNewToSolvedUnassigned',
            '_skip_auto_assign' => true,
        ]);
        $this->assertGreaterThan(0, $tickets_id);

        // Check ticket status is new
        $this->assertTrue($ticket->getFromDB($tickets_id));
        $this->assertEquals(0, $ticket->countUsers(CommonITILActor::ASSIGN));
        $this->assertEquals(CommonITILObject::INCOMING, $ticket->fields['status']);

        // Set status to solved
        $this->assertTrue($ticket->update([
            'id' => $tickets_id,
            'status' => CommonITILObject::SOLVED,
            '_skip_auto_assign' => true,
        ]));

        // Check ticket status is solved
        $this->assertTrue($ticket->getFromDB($tickets_id));
        $this->assertEquals(CommonITILObject::SOLVED, $ticket->fields['status']);

        // Set status to new
        $this->assertTrue($ticket->update([
            'id' => $tickets_id,
            'status' => CommonITILObject::INCOMING,
            '_skip_auto_assign' => true,
        ]));

        // Check ticket status is new
        $this->assertTrue($ticket->getFromDB($tickets_id));
        $this->assertEquals(CommonITILObject::INCOMING, $ticket->fields['status']);

        // Set status to closed
        $this->assertTrue($ticket->update([
            'id' => $tickets_id,
            'status' => CommonITILObject::CLOSED,
            '_skip_auto_assign' => true,
        ]));

        // Check ticket status is closed
        $this->assertTrue($ticket->getFromDB($tickets_id));
        $this->assertEquals(CommonITILObject::CLOSED, $ticket->fields['status']);
    }

    public function testSurveyCreation()
    {
        global $DB;

        $this->login();
        // Create ticket
        $ticket = new Ticket();
        $tickets_id = $ticket->add([
            'name' => 'testSurveyCreation',
            'content' => 'testSurveyCreation',
        ]);
        $this->assertGreaterThan(0, $tickets_id);

        $entities_id = $ticket->fields['entities_id'];
        // Update Entity to enable survey
        $entity = new Entity();
        $result = $entity->update([
            'id'                => $entities_id,
            'inquest_config'    => 1,
            'inquest_rate'      => 100,
            'inquest_delay'     => 0,
        ]);
        $this->assertTrue($result);

        $inquest = new TicketSatisfaction();

        // Verify no existing survey for ticket
        $it = $DB->request([
            'SELECT' => ['id'],
            'FROM' => TicketSatisfaction::getTable(),
            'WHERE' => [
                'tickets_id' => $tickets_id,
            ],
        ]);
        $this->assertEquals(0, $it->count());

        // Close ticket
        $this->assertTrue($ticket->update([
            'id' => $tickets_id,
            'status' => CommonITILObject::CLOSED,
        ]));

        // Verify survey created
        $it = $DB->request([
            'SELECT' => ['id'],
            'FROM' => TicketSatisfaction::getTable(),
            'WHERE' => [
                'tickets_id' => $tickets_id,
            ],
        ]);
        $this->assertEquals(1, $it->count());
    }

    public function testSurveyCreationOnReopened()
    {
        global $DB;

        $this->login();
        // Create ticket
        $ticket = new Ticket();
        $tickets_id = $ticket->add([
            'name' => 'testSurveyCreation',
            'content' => 'testSurveyCreation',
        ]);
        $this->assertGreaterThan(0, $tickets_id);

        $entities_id = $ticket->fields['entities_id'];
        // Update Entity to enable survey
        $entity = new Entity();
        $result = $entity->update([
            'id' => $entities_id,
            'inquest_config' => 1,
            'inquest_rate' => 100,
            'inquest_delay' => 0,
        ]);
        $this->assertTrue($result);

        $inquest = new TicketSatisfaction();

        // Verify no existing survey for ticket
        $it = $DB->request([
            'SELECT' => ['id'],
            'FROM' => TicketSatisfaction::getTable(),
            'WHERE' => [
                'tickets_id' => $tickets_id,
            ],
        ]);
        $this->assertEquals(0, $it->count());

        // Close ticket
        $this->assertTrue($ticket->update([
            'id' => $tickets_id,
            'status' => CommonITILObject::CLOSED,
        ]));

        // Reopen ticket
        $this->assertTrue($ticket->update([
            'id' => $tickets_id,
            'status' => CommonITILObject::INCOMING,
        ]));

        $result = $entity->update([
            'id' => $entities_id,
            'inquest_config' => 1,
            'inquest_rate' => 100,
            'inquest_delay' => 0,
        ]);
        $this->assertTrue($result);

        // Re-close ticket
        $this->assertTrue($ticket->update([
            'id' => $tickets_id,
            'status' => CommonITILObject::CLOSED,
        ]));

        // Verify survey created and only one exists
        $it = $DB->request([
            'SELECT' => ['id'],
            'FROM' => TicketSatisfaction::getTable(),
            'WHERE' => [
                'tickets_id' => $tickets_id,
            ],
        ]);
        $this->assertEquals(1, $it->count());
    }

    public function testCronSurveyCreation(): void
    {
        $this->login();

        $root_entity_id    = $this->getTestRootEntity(true);
        $child_1_entity_id = getItemByTypeName('Entity', '_test_child_1', true);
        $child_2_entity_id = getItemByTypeName('Entity', '_test_child_2', true);

        $now              = Session::getCurrentTime();
        $twelve_hours_ago = date("Y-m-d H:i:s", strtotime('-12 hours'));
        $six_hours_ago    = date("Y-m-d H:i:s", strtotime('-4 hours'));
        $four_hours_ago   = date("Y-m-d H:i:s", strtotime('-4 hours'));
        $two_hours_ago    = date("Y-m-d H:i:s", strtotime('-2 hours'));

        $this->updateItem(
            Entity::class,
            0,
            [
                'inquest_config' => 1, // GLPI native survey
                'inquest_rate'   => 100, // always generate a survey for closed tickets
                'inquest_delay'  => 0, // instant survey generation
            ]
        );
        $this->updateItem(
            Entity::class,
            $root_entity_id,
            [
                'inquest_config' => Entity::CONFIG_PARENT, // inherits
            ]
        );
        $this->updateItem(
            Entity::class,
            $child_1_entity_id,
            [
                'inquest_config' => Entity::CONFIG_PARENT, // inherits
            ]
        );
        $this->updateItem(
            Entity::class,
            $child_2_entity_id,
            [
                'inquest_config' => 1, // GLPI native survey
                'inquest_rate'   => 100, // always generate a survey for closed tickets
                'inquest_delay'  => 0, // instant survey generation
            ]
        );

        foreach ([0, $root_entity_id, $child_1_entity_id, $child_2_entity_id] as $entity_id) {
            // Ensure `max_closedate` is in the past
            $this->updateItem(
                Entity::class,
                $entity_id,
                [
                    'max_closedate'  => $twelve_hours_ago,
                ]
            );
        }

        // Create a closed ticket on test root entity
        $_SESSION['glpi_currenttime'] = $six_hours_ago;
        $root_ticket = $this->createItem(
            Ticket::class,
            [
                'name'        => "test root entity survey",
                'content'     => "test root entity survey",
                'entities_id' => $root_entity_id,
                'status'      => CommonITILObject::CLOSED,
            ]
        );

        // Create a closed ticket on test child entity 1
        $_SESSION['glpi_currenttime'] = $four_hours_ago;
        $child_1_ticket = $this->createItem(
            Ticket::class,
            [
                'name'        => "test child entity 1 survey",
                'content'     => "test child entity 1 survey",
                'entities_id' => $child_1_entity_id,
                'status'      => CommonITILObject::CLOSED,
            ]
        );

        // Create a closed ticket on test child entity 2
        $_SESSION['glpi_currenttime'] = $two_hours_ago;
        $child_1_ticket = $this->createItem(
            Ticket::class,
            [
                'name'        => "test child entity 2 survey",
                'content'     => "test child entity 2 survey",
                'entities_id' => $child_2_entity_id,
                'status'      => CommonITILObject::CLOSED,
            ]
        );

        // Ensure no survey has been created yet
        $ticket_satisfaction = new TicketSatisfaction();
        $this->assertEquals(0, count($ticket_satisfaction->find(['tickets_id' => $root_ticket->getID()])));
        $this->assertEquals(0, count($ticket_satisfaction->find(['tickets_id' => $child_1_ticket->getID()])));

        // Launch cron to create surveys
        CronTask::launch(
            - CronTask::MODE_INTERNAL, // force
            1,
            'createinquestticket'
        );

        // Ensure survey has been created
        $ticket_satisfaction = new TicketSatisfaction();
        $this->assertEquals(1, count($ticket_satisfaction->find(['tickets_id' => $root_ticket->getID()])));
        $this->assertEquals(1, count($ticket_satisfaction->find(['tickets_id' => $child_1_ticket->getID()])));

        // Check `max_closedate` values in DB
        $expected_db_values = [
            0                  => $four_hours_ago,   // last ticket closedate from entities that inherits the config
            $root_entity_id    => $twelve_hours_ago, // not updated as it inherits the config
            $child_1_entity_id => $twelve_hours_ago, // not updated as it inherits the config
            $child_2_entity_id => $two_hours_ago,    // last ticket closedate from self as it has its own config
        ];
        foreach ($expected_db_values as $entity_id => $date) {
            $entity = new Entity();
            $this->assertTrue($entity->getFromDB($entity_id));
            $this->assertEquals($date, $entity->fields['max_closedate']);
        }

        // Check `max_closedate` returned by `Entity::getUsedConfig()`
        $expected_config_values = [
            0                  => $four_hours_ago, // last ticket closedate from entities that inherits the config
            $root_entity_id    => $four_hours_ago, // inherited value
            $child_1_entity_id => $four_hours_ago, // inherited value
            $child_2_entity_id => $two_hours_ago,  // last ticket closedate from self as it has its own config
        ];
        foreach ($expected_config_values as $entity_id => $date) {
            $this->assertEquals($date, Entity::getUsedConfig('inquest_config', $entity_id, 'max_closedate'));
        }
    }

    public function testAddAssignWithoutUpdateRight()
    {
        $this->login();

        $ticket = new Ticket();
        $tickets_id = $ticket->add([
            'name' => 'testAddAssignWithoutUpdateRight',
            'content' => 'testAddAssignWithoutUpdateRight',
            '_skip_auto_assign' => true,
        ]);
        $this->assertGreaterThan(0, $tickets_id);

        $ticket->loadActors();
        $this->assertEquals(0, $ticket->countUsers(CommonITILActor::ASSIGN));
        $this->assertEquals(0, $ticket->countUsers(CommonITILActor::REQUESTER));

        $this->changeTechRights(['ticket' => Ticket::ASSIGN | Ticket::READALL]);
        $this->assertFalse($ticket->canUpdateItem());
        $this->assertTrue((bool) $ticket->canAssign());
        $this->assertTrue($ticket->update([
            'id' => $tickets_id,
            '_actors' => [
                'requester' => [
                    [
                        'itemtype'  => 'User',
                        'items_id'  => getItemByTypeName('User', 'post-only', true),
                        'use_notification' => 0,
                        'alternative_email' => '',
                    ],
                    [
                        'itemtype'  => 'User',
                        'items_id'  => getItemByTypeName('User', 'tech', true),
                        'use_notification' => 0,
                        'alternative_email' => '',
                    ],
                ],
                'assign' => [
                    [
                        'itemtype'  => 'User',
                        'items_id'  => getItemByTypeName('User', 'tech', true),
                        'use_notification' => 0,
                        'alternative_email' => '',
                    ],
                ],
            ],
        ]));
        $ticket->loadActors();
        // Verify new assignee was added
        $this->assertEquals(1, $ticket->countUsers(CommonITILActor::ASSIGN));
        // Verify new requester wasn't added
        $this->assertEquals(0, $ticket->countUsers(CommonITILActor::REQUESTER));
    }

    public function testAddAssignWithoutAssignRight()
    {
        $this->login();

        $ticket = new Ticket();
        $tickets_id = $ticket->add([
            'name' => 'testAddAssignWithoutAssignRight',
            'content' => 'testAddAssignWithoutAssignRight',
            '_skip_auto_assign' => true,
        ]);
        $this->assertGreaterThan(0, $tickets_id);

        $ticket->loadActors();
        $this->assertEquals(0, $ticket->countUsers(CommonITILActor::ASSIGN));
        $this->assertEquals(0, $ticket->countUsers(CommonITILActor::REQUESTER));

        $this->changeTechRights(['ticket' => Ticket::READALL | UPDATE]);
        $this->assertTrue($ticket->canUpdateItem());
        $this->assertFalse((bool) $ticket->canAssign());
        $this->assertTrue($ticket->update([
            'id' => $tickets_id,
            '_actors' => [
                'requester' => [
                    [
                        'itemtype'  => 'User',
                        'items_id'  => getItemByTypeName('User', 'post-only', true),
                        'use_notification' => 0,
                        'alternative_email' => '',
                    ],
                    [
                        'itemtype'  => 'User',
                        'items_id'  => getItemByTypeName('User', 'tech', true),
                        'use_notification' => 0,
                        'alternative_email' => '',
                    ],
                ],
                'assign' => [
                    [
                        'itemtype'  => 'User',
                        'items_id'  => getItemByTypeName('User', 'tech', true),
                        'use_notification' => 0,
                        'alternative_email' => '',
                    ],
                ],
            ],
        ]));
        $ticket->loadActors();
        // Verify new assignee wasn't added
        $this->assertEquals(0, $ticket->countUsers(CommonITILActor::ASSIGN));
        // Verify new requester was added
        $this->assertEquals(2, $ticket->countUsers(CommonITILActor::REQUESTER));
    }

    public function testAddActorsWithAssignAndUpdateRight()
    {
        $this->login();

        $ticket = new Ticket();
        $tickets_id = $ticket->add([
            'name' => 'testAddActorsWithAssignAndUpdateRight',
            'content' => 'testAddActorsWithAssignAndUpdateRight',
            '_skip_auto_assign' => true,
        ]);
        $this->assertGreaterThan(0, $tickets_id);

        $ticket->loadActors();
        $this->assertEquals(0, $ticket->countUsers(CommonITILActor::ASSIGN));
        $this->assertEquals(0, $ticket->countUsers(CommonITILActor::REQUESTER));

        $this->changeTechRights(['ticket' => Ticket::ASSIGN | UPDATE | Ticket::READALL]);
        $this->assertTrue($ticket->canUpdateItem());
        $this->assertTrue((bool) $ticket->canAssign());
        $this->assertTrue($ticket->update([
            'id' => $tickets_id,
            '_actors' => [
                'requester' => [
                    [
                        'itemtype'  => 'User',
                        'items_id'  => getItemByTypeName('User', 'post-only', true),
                        'use_notification' => 0,
                        'alternative_email' => '',
                    ],
                    [
                        'itemtype'  => 'User',
                        'items_id'  => getItemByTypeName('User', 'tech', true),
                        'use_notification' => 0,
                        'alternative_email' => '',
                    ],
                ],
                'assign' => [
                    [
                        'itemtype'  => 'User',
                        'items_id'  => getItemByTypeName('User', 'tech', true),
                        'use_notification' => 0,
                        'alternative_email' => '',
                    ],
                ],
            ],
        ]));
        $ticket->loadActors();
        // Verify new assignee was added
        $this->assertEquals(1, $ticket->countUsers(CommonITILActor::ASSIGN));
        // Verify new requester was added
        $this->assertEquals(2, $ticket->countUsers(CommonITILActor::REQUESTER));
    }


    public function testGetActorsForType()
    {
        $this->login();

        $ticket = new Ticket();
        $ticket->getEmpty();

        $tech_id = getItemByTypeName('User', 'tech', true);
        $postonly_id = getItemByTypeName('User', 'post-only', true);

        // ## 1st - test auto requester and assign feature
        // ###############################################

        $this->assertCount(1, $ticket->getActorsForType(CommonITILActor::REQUESTER));
        $this->assertCount(0, $ticket->getActorsForType(CommonITILActor::OBSERVER));
        $this->assertCount(1, $ticket->getActorsForType(CommonITILActor::ASSIGN));

        // disable autoactor by parameter
        $params = ['_skip_default_actor' => true];
        $this->assertCount(0, $ticket->getActorsForType(CommonITILActor::REQUESTER, $params));
        $this->assertCount(0, $ticket->getActorsForType(CommonITILActor::OBSERVER, $params));
        $this->assertCount(0, $ticket->getActorsForType(CommonITILActor::ASSIGN, $params));

        // disable autoactor in session
        $_SESSION['glpiset_default_requester'] = false;
        $_SESSION['glpiset_default_tech']      = false;
        $this->assertCount(0, $ticket->getActorsForType(CommonITILActor::REQUESTER));
        $this->assertCount(0, $ticket->getActorsForType(CommonITILActor::OBSERVER));
        $this->assertCount(0, $ticket->getActorsForType(CommonITILActor::ASSIGN));

        // ## 2nd - test load actors from templates (simulated)
        // ####################################################
        //reset session
        $_SESSION['glpiset_default_requester'] = true;
        $_SESSION['glpiset_default_tech']      = true;
        //prepare params
        $params = [
            '_template_changed'  => true,
            '_predefined_fields' => [
                '_users_id_requester' => $postonly_id,
                '_users_id_observer'  => $postonly_id,
                '_users_id_assign'    => $tech_id,
            ],
        ];
        $this->assertCount(2, $ticket->getActorsForType(CommonITILActor::REQUESTER, $params));
        $this->assertCount(1, $ticket->getActorsForType(CommonITILActor::OBSERVER, $params));
        $this->assertCount(2, $ticket->getActorsForType(CommonITILActor::ASSIGN, $params));

        $_SESSION['glpiset_default_requester'] = false;
        $_SESSION['glpiset_default_tech']      = false;

        $actors = $ticket->getActorsForType(CommonITILActor::REQUESTER, $params);
        $this->assertCount(1, $actors);
        $this->assertEquals($postonly_id, $actors[0]['items_id']);

        $actors = $ticket->getActorsForType(CommonITILActor::OBSERVER, $params);
        $this->assertCount(1, $actors);
        $this->assertEquals($postonly_id, $actors[0]['items_id']);

        $actors = $ticket->getActorsForType(CommonITILActor::ASSIGN, $params);
        $this->assertCount(1, $actors);
        $this->assertEquals($tech_id, $actors[0]['items_id']);

        // apend groups
        $params['_predefined_fields']['_groups_id_requester'] = [1];
        $params['_predefined_fields']['_groups_id_observer'] = [1];
        $params['_predefined_fields']['_groups_id_assign'] = [1];

        $actors = $ticket->getActorsForType(CommonITILActor::REQUESTER, $params);
        $this->assertCount(2, $actors);
        $this->assertEquals('_test_group_1', $actors[1]['text']);

        $actors = $ticket->getActorsForType(CommonITILActor::OBSERVER, $params);
        $this->assertCount(2, $actors);
        $this->assertEquals('_test_group_1', $actors[1]['text']);

        $actors = $ticket->getActorsForType(CommonITILActor::ASSIGN, $params);
        $this->assertCount(2, $actors);
        $this->assertEquals('_test_group_1', $actors[1]['text']);

        // ## 2nd - test load actors from _actors key (reload simulated)
        // #############################################################
        //reset session
        $_SESSION['glpiset_default_requester'] = true;
        $_SESSION['glpiset_default_tech']      = true;
        //prepare params
        $params = [
            '_skip_default_actor' => true,
            '_actors'             => [
                'requester' => [
                    ['itemtype' => 'User',  'items_id' => $postonly_id],
                    ['itemtype' => 'Group', 'items_id' => 1],
                ],
                'observer'  => [
                    ['itemtype' => 'User',  'items_id' => $postonly_id],
                    ['itemtype' => 'Group', 'items_id' => 1],
                ],
                'assign'    => [
                    ['itemtype' => 'User',  'items_id' => $tech_id],
                    ['itemtype' => 'Group', 'items_id' => 1],
                ],
            ],
        ];
        $requesters = $ticket->getActorsForType(CommonITILActor::REQUESTER, $params);
        $this->assertCount(2, $requesters);
        $this->assertEquals('post-only', $requesters[0]['text']);
        $this->assertEquals('_test_group_1', $requesters[1]['text']);

        $observers = $ticket->getActorsForType(CommonITILActor::OBSERVER, $params);
        $this->assertCount(2, $observers);
        $this->assertEquals('post-only', $observers[0]['text']);
        $this->assertEquals('_test_group_1', $observers[1]['text']);

        $assignees = $ticket->getActorsForType(CommonITILActor::ASSIGN, $params);
        $this->assertCount(2, $assignees);
        $this->assertEquals('tech', $assignees[0]['text']);
        $this->assertEquals('_test_group_1', $assignees[1]['text']);
    }

    public function testGetActorsForTypeNoDuplicates()
    {
        $this->login();

        $ticket = new Ticket();
        $ticket->getEmpty();
        $tech_id = getItemByTypeName('User', 'tech', true);
        $postonly_id = getItemByTypeName('User', 'post-only', true);

        $params = [
            '_template_changed'  => true,
            '_users_id_requester' => $postonly_id,
            '_users_id_observer'  => $postonly_id,
            '_users_id_assign'    => $tech_id,
            '_predefined_fields' => [
                '_users_id_requester' => $postonly_id,
                '_users_id_observer'  => $postonly_id,
                '_users_id_assign'    => $tech_id,
                '_groups_id_requester' => 1,
                '_groups_id_observer'  => 1,
                '_groups_id_assign'    => 1,
            ],
        ];

        $this->assertCount(2, $ticket->getActorsForType(CommonITILActor::REQUESTER, $params));
        $this->assertCount(2, $ticket->getActorsForType(CommonITILActor::OBSERVER, $params));
        $this->assertCount(2, $ticket->getActorsForType(CommonITILActor::ASSIGN, $params));

        $ticket->getEmpty();
        $params = [
            '_skip_default_actor' => true,
            '_actors'             => [
                'requester' => [
                    ['itemtype' => 'User',  'items_id' => $postonly_id],
                    ['itemtype' => 'User',  'items_id' => $postonly_id],
                    ['itemtype' => 'User',  'items_id' => $tech_id],
                    ['itemtype' => 'Group', 'items_id' => 1],
                    ['itemtype' => 'Group', 'items_id' => 1],
                ],
                'observer'  => [
                    ['itemtype' => 'User',  'items_id' => $tech_id],
                    ['itemtype' => 'Group', 'items_id' => 1],
                    ['itemtype' => 'User',  'items_id' => $tech_id],
                    ['itemtype' => 'Group', 'items_id' => 1],
                ],
                'assign'    => [
                    ['itemtype' => 'User',  'items_id' => $tech_id],
                    ['itemtype' => 'Group', 'items_id' => 1],
                    ['itemtype' => 'User',  'items_id' => $tech_id],
                    ['itemtype' => 'Group', 'items_id' => 1],
                ],
            ],
        ];

        $this->assertCount(3, $ticket->getActorsForType(CommonITILActor::REQUESTER, $params));
        $this->assertCount(2, $ticket->getActorsForType(CommonITILActor::OBSERVER, $params));
        $this->assertCount(2, $ticket->getActorsForType(CommonITILActor::ASSIGN, $params));
    }


    public function testNeedReopen()
    {
        $this->login();

        $tech_id     = getItemByTypeName('User', 'tech', true);
        $postonly_id = getItemByTypeName('User', 'post-only', true);
        $normal_id   = getItemByTypeName('User', 'normal', true);

        $requester_group = $this->createItem("Group", [
            'name' => "testNeedReopen",
        ]);
        $this->createItem("Group_User", [
            'users_id' => $normal_id,
            'groups_id' => $requester_group->getID(),
        ]);

        $ticket = new Ticket();
        $tickets_id = $ticket->add([
            'name'                => 'testNeedReopen',
            'content'             => 'testNeedReopen',
            '_users_id_requester' => $postonly_id,
            '_users_id_assign'    => $tech_id,
        ]);
        $this->assertGreaterThan(0, $tickets_id);
        $this->assertTrue((bool) $ticket->getFromDB($ticket->getID()));
        $this->assertEquals(Ticket::ASSIGNED, $ticket->fields['status']);
        $this->assertFalse((bool) $ticket->needReopen());

        $ticket->update([
            'id' => $tickets_id,
            'status' => Ticket::WAITING,
        ]);

        // tech user cant reopen
        $this->assertTrue((bool) $ticket->getFromDB($ticket->getID()));
        $this->assertEquals(Ticket::WAITING, $ticket->fields['status']);
        $this->assertFalse((bool) $ticket->needReopen());

        // requester can reopen
        $this->login('post-only', 'postonly');
        $this->assertTrue((bool) $ticket->getFromDB($ticket->getID()));
        $this->assertEquals(Ticket::WAITING, $ticket->fields['status']);
        $this->assertTrue((bool) $ticket->needReopen());

        // force a reopen
        $followup = new ITILFollowup();
        $followup->add([
            'itemtype'   => 'Ticket',
            'items_id'   => $tickets_id,
            'content'    => 'testNeedReopen',
            'add_reopen' => 1,
        ]);

        // requester cant reopen anymore (ticket is already in an open state)
        $this->assertTrue((bool) $ticket->getFromDB($ticket->getID()));
        $this->assertEquals(Ticket::ASSIGNED, $ticket->fields['status']);
        $this->assertFalse((bool) $ticket->needReopen());

        // Test reopen as a member of a requester group
        $ticket = $this->createItem('Ticket', [
            'name'                 => 'testNeedReopen requester group',
            'content'              => 'testNeedReopen requester group',
            '_users_id_requester'  => $postonly_id,
            '_groups_id_requester' => $requester_group->getID(),
            '_users_id_assign'     => $tech_id,
        ]);

        $this->updateItem('Ticket', $ticket->getID(), [
            'status' => Ticket::WAITING,
        ]);
        $ticket->getFromDB($ticket->getID());

        $this->login('normal', 'normal');
        $this->assertTrue((bool) $ticket->needReopen());
    }

    protected function assignFromCategoryOrItemProvider(): iterable
    {
        $tech_id    = getItemByTypeName('User', 'tech', true);
        $glpi_id    = getItemByTypeName('User', 'glpi', true);
        $normal_id  = getItemByTypeName('User', 'normal', true);

        $group_1_id = getItemByTypeName('Group', '_test_group_1', true);
        $group_2_id = getItemByTypeName('Group', '_test_group_2', true);

        $group = new Group();
        $group_3_id = $group->add(
            [
                'name'        => 'Group 3',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                'is_assign'   => 1,
            ]
        );
        $this->assertGreaterThan(0, $group_3_id);

        // _skip_auto_assign in input should prevent auto assign
        yield [
            'auto_assign_mode' => Entity::AUTO_ASSIGN_HARDWARE_CATEGORY,
            'category_input'   => [
                'users_id'  => $tech_id,
                'groups_id' => $group_1_id,
            ],
            'computer_input'   => [
                'users_id_tech'  => $glpi_id,
                'groups_id_tech' => $group_2_id,
            ],
            'ticket_input'     => [
                '_skip_auto_assign' => 1,
            ],
            'expected_actors'  => [
            ],
        ];

        // Entity::CONFIG_NEVER case
        yield [
            'auto_assign_mode' => Entity::CONFIG_NEVER,
            'category_input'   => [
                'users_id'  => $tech_id,
                'groups_id' => $group_1_id,
            ],
            'computer_input'   => [
                'users_id_tech'  => $glpi_id,
                'groups_id_tech' => $group_2_id,
            ],
            'ticket_input'     => [
            ],
            'expected_actors'  => [
            ],
        ];

        // Entity::AUTO_ASSIGN_HARDWARE_CATEGORY case
        // - with no assignee from input
        // - with hardware having both user and group defined
        yield [
            'auto_assign_mode' => Entity::AUTO_ASSIGN_HARDWARE_CATEGORY,
            'category_input'   => [
                'users_id'  => $tech_id,
                'groups_id' => $group_1_id,
            ],
            'computer_input'   => [
                'users_id_tech'  => $glpi_id,
                'groups_id_tech' => $group_2_id,
            ],
            'ticket_input'     => [
            ],
            'expected_actors'  => [
                [
                    'itemtype' => User::class,
                    'items_id' => $glpi_id,
                ],
                [
                    'itemtype' => Group::class,
                    'items_id' => $group_2_id,
                ],
            ],
        ];

        // Entity::AUTO_ASSIGN_HARDWARE_CATEGORY case
        // - with no assignee from input
        // - with hardware having only user defined
        // - with category having both user and group defined
        yield [
            'auto_assign_mode' => Entity::AUTO_ASSIGN_HARDWARE_CATEGORY,
            'category_input'   => [
                'users_id'  => $tech_id,
                'groups_id' => $group_1_id,
            ],
            'computer_input'   => [
                'users_id_tech'  => 0,
                'groups_id_tech' => $group_2_id,
            ],
            'ticket_input'     => [
            ],
            'expected_actors'  => [
                [
                    'itemtype' => User::class,
                    'items_id' => $tech_id,
                ],
                [
                    'itemtype' => Group::class,
                    'items_id' => $group_2_id,
                ],
            ],
        ];

        // Entity::AUTO_ASSIGN_HARDWARE_CATEGORY case
        // - with no assignee from input
        // - with hardware having only group defined
        // - with category having both user and group defined
        yield [
            'auto_assign_mode' => Entity::AUTO_ASSIGN_HARDWARE_CATEGORY,
            'category_input'   => [
                'users_id'  => $tech_id,
                'groups_id' => $group_1_id,
            ],
            'computer_input'   => [
                'users_id_tech'  => $glpi_id,
                'groups_id_tech' => 0,
            ],
            'ticket_input'     => [
            ],
            'expected_actors'  => [
                [
                    'itemtype' => User::class,
                    'items_id' => $glpi_id,
                ],
                [
                    'itemtype' => Group::class,
                    'items_id' => $group_1_id,
                ],
            ],
        ];

        // Entity::AUTO_ASSIGN_HARDWARE_CATEGORY case
        // - with no assignee from input
        // - with hardware having neither user or group defined
        // - with category having both user and group defined
        yield [
            'auto_assign_mode' => Entity::AUTO_ASSIGN_HARDWARE_CATEGORY,
            'category_input'   => [
                'users_id'  => $tech_id,
                'groups_id' => $group_1_id,
            ],
            'computer_input'   => [
                'users_id_tech'  => 0,
                'groups_id_tech' => 0,
            ],
            'ticket_input'     => [
            ],
            'expected_actors'  => [
                [
                    'itemtype' => User::class,
                    'items_id' => $tech_id,
                ],
                [
                    'itemtype' => Group::class,
                    'items_id' => $group_1_id,
                ],
            ],
        ];

        // Entity::AUTO_ASSIGN_HARDWARE_CATEGORY case
        // - with assignee from input (user)
        // - with hardware having both user and group defined
        yield [
            'auto_assign_mode' => Entity::AUTO_ASSIGN_HARDWARE_CATEGORY,
            'category_input'   => [
                'users_id'  => $tech_id,
                'groups_id' => $group_1_id,
            ],
            'computer_input'   => [
                'users_id_tech'  => $glpi_id,
                'groups_id_tech' => $group_2_id,
            ],
            'ticket_input'     => [
                '_users_id_assign' => [$normal_id],
            ],
            'expected_actors'  => [
                [
                    'itemtype' => User::class,
                    'items_id' => $normal_id,
                ],
                [
                    'itemtype' => Group::class,
                    'items_id' => $group_2_id,
                ],
            ],
        ];

        // Entity::AUTO_ASSIGN_HARDWARE_CATEGORY case
        // - with assignee from input ("email" actor)
        // - with hardware having both user and group defined
        yield [
            'auto_assign_mode' => Entity::AUTO_ASSIGN_HARDWARE_CATEGORY,
            'category_input'   => [
                'users_id'  => $tech_id,
                'groups_id' => $group_1_id,
            ],
            'computer_input'   => [
                'users_id_tech'  => $glpi_id,
                'groups_id_tech' => $group_2_id,
            ],
            'ticket_input'     => [
                '_users_id_assign' => [0],
                '_users_id_assign_notif' => [
                    'use_notification'  => [1],
                    'alternative_email' => ['test@glpi-project.org'],
                ],
            ],
            'expected_actors'  => [
                [
                    'itemtype' => User::class,
                    'items_id' => 0,
                    'use_notification'  => 1,
                    'alternative_email' => 'test@glpi-project.org',
                ],
                [
                    'itemtype' => Group::class,
                    'items_id' => $group_2_id,
                ],
            ],
        ];

        // Entity::AUTO_ASSIGN_HARDWARE_CATEGORY case
        // - with assignee from input (group)
        // - with hardware having both user and group defined
        yield [
            'auto_assign_mode' => Entity::AUTO_ASSIGN_HARDWARE_CATEGORY,
            'category_input'   => [
                'users_id'  => $tech_id,
                'groups_id' => $group_1_id,
            ],
            'computer_input'   => [
                'users_id_tech'  => $glpi_id,
                'groups_id_tech' => $group_2_id,
            ],
            'ticket_input'     => [
                '_groups_id_assign' => [$group_3_id],
            ],
            'expected_actors'  => [
                [
                    'itemtype' => User::class,
                    'items_id' => $glpi_id,
                ],
                [
                    'itemtype' => Group::class,
                    'items_id' => $group_3_id,
                ],
            ],
        ];

        // Entity::AUTO_ASSIGN_CATEGORY_HARDWARE case
        // - with no assignee from input
        // - with category having both user and group defined
        yield [
            'auto_assign_mode' => Entity::AUTO_ASSIGN_CATEGORY_HARDWARE,
            'category_input'   => [
                'users_id'  => $tech_id,
                'groups_id' => $group_1_id,
            ],
            'computer_input'   => [
                'users_id_tech'  => $glpi_id,
                'groups_id_tech' => $group_2_id,
            ],
            'ticket_input'     => [
            ],
            'expected_actors'  => [
                [
                    'itemtype' => User::class,
                    'items_id' => $tech_id,
                ],
                [
                    'itemtype' => Group::class,
                    'items_id' => $group_1_id,
                ],
            ],
        ];

        // Entity::AUTO_ASSIGN_CATEGORY_HARDWARE case
        // - with no assignee from input
        // - with category having only user defined
        // - with hardware having both user and group defined
        yield [
            'auto_assign_mode' => Entity::AUTO_ASSIGN_CATEGORY_HARDWARE,
            'category_input'   => [
                'users_id'  => $tech_id,
                'groups_id' => 0,
            ],
            'computer_input'   => [
                'users_id_tech'  => $glpi_id,
                'groups_id_tech' => $group_2_id,
            ],
            'ticket_input'     => [
            ],
            'expected_actors'  => [
                [
                    'itemtype' => User::class,
                    'items_id' => $tech_id,
                ],
                [
                    'itemtype' => Group::class,
                    'items_id' => $group_2_id,
                ],
            ],
        ];

        // Entity::AUTO_ASSIGN_CATEGORY_HARDWARE case
        // - with no assignee from input
        // - with category having only group defined
        // - with hardware having both user and group defined
        yield [
            'auto_assign_mode' => Entity::AUTO_ASSIGN_CATEGORY_HARDWARE,
            'category_input'   => [
                'users_id'  => 0,
                'groups_id' => $group_1_id,
            ],
            'computer_input'   => [
                'users_id_tech'  => $glpi_id,
                'groups_id_tech' => $group_2_id,
            ],
            'ticket_input'     => [
            ],
            'expected_actors'  => [
                [
                    'itemtype' => User::class,
                    'items_id' => $glpi_id,
                ],
                [
                    'itemtype' => Group::class,
                    'items_id' => $group_1_id,
                ],
            ],
        ];

        // Entity::AUTO_ASSIGN_CATEGORY_HARDWARE case
        // - with no assignee from input
        // - with category having neither user or group defined
        // - with hardware having both user and group defined
        yield [
            'auto_assign_mode' => Entity::AUTO_ASSIGN_CATEGORY_HARDWARE,
            'category_input'   => [
                'users_id'  => 0,
                'groups_id' => 0,
            ],
            'computer_input'   => [
                'users_id_tech'  => $glpi_id,
                'groups_id_tech' => $group_2_id,
            ],
            'ticket_input'     => [
            ],
            'expected_actors'  => [
                [
                    'itemtype' => User::class,
                    'items_id' => $glpi_id,
                ],
                [
                    'itemtype' => Group::class,
                    'items_id' => $group_2_id,
                ],
            ],
        ];

        // Entity::AUTO_ASSIGN_CATEGORY_HARDWARE case
        // - with assignee from input (user)
        // - with hardware having both user and group defined
        yield [
            'auto_assign_mode' => Entity::AUTO_ASSIGN_CATEGORY_HARDWARE,
            'category_input'   => [
                'users_id'  => $tech_id,
                'groups_id' => $group_1_id,
            ],
            'computer_input'   => [
                'users_id_tech'  => $glpi_id,
                'groups_id_tech' => $group_2_id,
            ],
            'ticket_input'     => [
                '_users_id_assign' => [$normal_id],
            ],
            'expected_actors'  => [
                [
                    'itemtype' => User::class,
                    'items_id' => $normal_id,
                ],
                [
                    'itemtype' => Group::class,
                    'items_id' => $group_1_id,
                ],
            ],
        ];

        // Entity::AUTO_ASSIGN_CATEGORY_HARDWARE case
        // - with assignee from input ("email" actor)
        // - with category having both user and group defined
        yield [
            'auto_assign_mode' => Entity::AUTO_ASSIGN_CATEGORY_HARDWARE,
            'category_input'   => [
                'users_id'  => $tech_id,
                'groups_id' => $group_1_id,
            ],
            'computer_input'   => [
                'users_id_tech'  => $glpi_id,
                'groups_id_tech' => $group_2_id,
            ],
            'ticket_input'     => [
                '_users_id_assign' => [0],
                '_users_id_assign_notif' => [
                    'use_notification'  => [1],
                    'alternative_email' => ['test@glpi-project.org'],
                ],
            ],
            'expected_actors'  => [
                [
                    'itemtype' => User::class,
                    'items_id' => 0,
                    'use_notification'  => 1,
                    'alternative_email' => 'test@glpi-project.org',
                ],
                [
                    'itemtype' => Group::class,
                    'items_id' => $group_1_id,
                ],
            ],
        ];

        // Entity::AUTO_ASSIGN_CATEGORY_HARDWARE case
        // - with assignee from input (group)
        // - with category having both user and group defined
        yield [
            'auto_assign_mode' => Entity::AUTO_ASSIGN_CATEGORY_HARDWARE,
            'category_input'   => [
                'users_id'  => $tech_id,
                'groups_id' => $group_1_id,
            ],
            'computer_input'   => [
                'users_id_tech'  => $glpi_id,
                'groups_id_tech' => $group_2_id,
            ],
            'ticket_input'     => [
                '_groups_id_assign' => [$group_3_id],
            ],
            'expected_actors'  => [
                [
                    'itemtype' => User::class,
                    'items_id' => $tech_id,
                ],
                [
                    'itemtype' => Group::class,
                    'items_id' => $group_3_id,
                ],
            ],
        ];
    }

    public function testAssignFromCategoryOrItem(): void
    {
        $provider = $this->assignFromCategoryOrItemProvider();
        $entity_id = getItemByTypeName('Entity', '_test_root_entity', true);
        $this->login();

        foreach ($provider as $row) {
            $auto_assign_mode = $row['auto_assign_mode'];
            $category_input = $row['category_input'] ?? null;
            $computer_input = $row['computer_input'] ?? null;
            $ticket_input = $row['ticket_input'];
            $expected_actors = $row['expected_actors'];

            $entity = new Entity();
            $this->assertTrue($entity->update(['id' => $entity_id, 'auto_assign_mode' => $auto_assign_mode]));

            $itilcategory_id = 0;
            if ($category_input !== null) {
                $itilcategory = new ITILCategory();
                $itilcategory_id = $itilcategory->add(
                    $category_input + [
                        'name' => __METHOD__,
                        'entities_id' => $entity_id,
                    ]
                );
                $this->assertGreaterThan(0, $itilcategory_id);
            }

            $items_id = [];
            if ($computer_input !== null) {
                $computer = new Computer();
                $computer_id = $computer->add(
                    $computer_input + [
                        'name' => __METHOD__,
                        'entities_id' => $entity_id,
                    ]
                );
                $this->assertGreaterThan(0, $computer_id);
                $items_id[Computer::class] = [$computer_id];
            }

            $ticket = new Ticket();
            $ticket_id = $ticket->add(
                $ticket_input + [
                    'name' => __METHOD__,
                    'content' => __METHOD__,
                    'entities_id' => $entity_id,
                    'itilcategories_id' => $itilcategory_id,
                    'items_id' => $items_id,
                ]
            );
            $this->assertGreaterThan(0, $ticket_id);

            $ticket->getFromDB($ticket->getID());
            $actors = $ticket->getActorsForType(CommonITILActor::ASSIGN);
            $this->assertCount(count($expected_actors), $actors);

            foreach ($expected_actors as $expected_actor) {
                $found = false;
                foreach ($actors as $actor) {
                    if (array_intersect_assoc($expected_actor, $actor) === $expected_actor) {
                        // Found an actor that has same properties as those defined in expected actor
                        $found = true;
                        break;
                    }
                }
                $this->assertTrue(
                    $found,
                    sprintf(
                        "Expected:\n%s\nFound:\n%s",
                        json_encode($expected_actor),
                        json_encode($actors)
                    )
                );
            }
        }
    }

    protected function providerGetPrimaryRequesterUser()
    {
        $this->login();
        $entity_id = 0;

        $ticket = new Ticket();
        yield [
            'ticket' => $ticket,
            'expected' => null,
        ];

        $ticket = new Ticket();
        $ticket->add([
            'name'              => __METHOD__,
            'content'           => __METHOD__,
            'entities_id'       => $entity_id,
            '_skip_auto_assign' => true,
        ]);
        yield [
            'ticket' => $ticket,
            'expected' => null,
        ];

        $ticket = new Ticket();
        $ticket->add([
            'name'              => __METHOD__,
            'content'           => __METHOD__,
            'entities_id'       => $entity_id,
            '_actors'           => [
                'requester'       => [
                    [
                        'itemtype'          => User::class,
                        'items_id'          => $_SESSION['glpiID'],
                        'use_notification'  => 0,
                        'alternative_email' => '',
                    ],
                ],
            ],
        ]);
        yield [
            'ticket' => $ticket,
            'expected' => $_SESSION['glpiID'],
        ];

        $glpi_user = new User();
        $glpi_user->getFromDBbyName('glpi');
        $normal_user = new User();
        $normal_user->getFromDBbyName('normal');
        $ticket = new Ticket();
        $ticket->add([
            'name'              => __METHOD__,
            'content'           => __METHOD__,
            'entities_id'       => $entity_id,
            '_actors'           => [
                'requester'       => [
                    [
                        'itemtype'          => User::class,
                        'items_id'          => $normal_user->getID(),
                        'use_notification'  => 0,
                        'alternative_email' => '',
                    ], [
                        'itemtype'          => User::class,
                        'items_id'          => $glpi_user->getID(),
                        'use_notification'  => 0,
                        'alternative_email' => '',
                    ],
                ],
            ],
        ]);
        yield [
            'ticket' => $ticket,
            'expected' => $normal_user->getID(),
        ];
    }

    public function testGetPrimaryRequesterUser()
    {
        $provider = $this->providerGetPrimaryRequesterUser();
        foreach ($provider as $row) {
            /** @var Ticket $ticket */
            $ticket = $row['ticket'];
            $expected = $row['expected'];
            $output = $ticket->getPrimaryRequesterUser();
            if ($expected === null) {
                $this->assertNull($output);
            } else {
                $this->assertSame($expected, $output->getID());
            }
        }
    }

    protected function requestersEntitiesProvider(): iterable
    {
        $this->login();

        $entity_1 = $this->createItem(
            Entity::class,
            [
                'name'        => __FUNCTION__ . '1',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ]
        );

        $entity_2 = $this->createItem(
            Entity::class,
            [
                'name'        => __FUNCTION__ . '2',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ]
        );

        $profile_id = getItemByTypeName('Profile', 'Self-Service', true);

        // User 1 is attached only to Entity 1
        $user_1 = $this->createItem(
            User::class,
            [
                'name'         => __FUNCTION__ . '1',
                '_profiles_id' => $profile_id,
                '_entities_id' => $entity_1->getID(),
                'entities_id'  => $entity_1->getID(),
            ]
        );

        // User 2 is attached to Entity 1 and Entity 2
        $user_2 = $this->createItem(
            User::class,
            [
                'name'         => __FUNCTION__ . '2',
                '_profiles_id' => $profile_id,
                '_entities_id' => $entity_1->getID(),
                'entities_id'  => $entity_1->getID(),
            ]
        );
        $this->createItem(
            Profile_User::class,
            [
                'entities_id' => $entity_2->getID(),
                'profiles_id' => $profile_id,
                'users_id'    => $user_2->getID(),
            ]
        );

        // Check for User 1
        yield [
            'params'   => [
                '_users_id_requester' => $user_1->getID(),
            ],
            'expected' => [
                $entity_1->getID(),
            ],
        ];
        yield [
            'params'   => [
                '_actors' => [
                    'requester' => [
                        [
                            'itemtype'          => User::class,
                            'items_id'          => $user_1->getID(),
                            'use_notification'  => 1,
                            'alternative_email' => '',
                        ],
                    ],
                ],
            ],
            'expected' => [
                $entity_1->getID(),
            ],
        ];

        // Check for User 2
        yield [
            'params'   => [
                '_users_id_requester' => $user_2->getID(),
            ],
            'expected' => [
                $entity_1->getID(),
                $entity_2->getID(),
            ],
        ];
        yield [
            'params'   => [
                '_actors' => [
                    'requester' => [
                        [
                            'itemtype'          => User::class,
                            'items_id'          => $user_2->getID(),
                            'use_notification'  => 1,
                            'alternative_email' => '',
                        ],
                    ],
                ],
            ],
            'expected' => [
                $entity_1->getID(),
                $entity_2->getID(),
            ],
        ];

        // Check for User 1 + User 2
        yield [
            'params'   => [
                '_users_id_requester' => [$user_1->getID(), $user_2->getID()],
            ],
            'expected' => [
                $entity_1->getID(),
            ],
        ];
        yield [
            'params'   => [
                '_actors' => [
                    'requester' => [
                        [
                            'itemtype'          => User::class,
                            'items_id'          => $user_1->getID(),
                            'use_notification'  => 1,
                            'alternative_email' => '',
                        ],
                        [
                            'itemtype'          => User::class,
                            'items_id'          => $user_2->getID(),
                            'use_notification'  => 1,
                            'alternative_email' => '',
                        ],
                    ],
                ],
            ],
            'expected' => [
                $entity_1->getID(),
            ],
        ];

        // Check for "email" actor
        yield [
            'params'   => [
                '_actors' => [
                    'requester' => [
                        [
                            'itemtype'          => User::class,
                            'items_id'          => 0,
                            'use_notification'  => 1,
                            'alternative_email' => 'notaglpiuser@domain.tld',
                        ],
                    ],
                ],
            ],
            'expected' => array_values($_SESSION['glpiactiveentities']),
        ];
    }

    public function testGetEntitiesForRequesters()
    {
        $this->login();
        $provider = $this->requestersEntitiesProvider();
        foreach ($provider as $row) {
            $params = $row['params'];
            $expected = $row['expected'];

            $instance = new Ticket();
            $this->assertSame($expected, $instance->getEntitiesForRequesters($params));
        }
    }

    public function testViewIncomingTicketWithoutNewTicketRight()
    {
        $this->login();

        $ticket = new Ticket();
        $tickets_id = $ticket->add([
            'name' => 'testViewIncomingTicketWithoutNewTicketRight',
            'content' => 'testViewIncomingTicketWithoutNewTicketRight',
        ]);
        $this->assertGreaterThan(0, $tickets_id);

        $this->changeTechRights(['ticket' => Ticket::READMY]);
        $this->assertFalse($ticket->canViewItem());
    }

    public function testViewIncomingTicketWithNewTicketRight()
    {
        $this->login();

        $ticket = new Ticket();
        $tickets_id = $ticket->add([
            'name' => 'testViewIncomingTicketWithoutNewTicketRight',
            'content' => 'testViewIncomingTicketWithoutNewTicketRight',
        ]);
        $this->assertGreaterThan(0, $tickets_id);

        $this->changeTechRights(['ticket' => Ticket::READNEWTICKET]);
        $this->assertTrue($ticket->canViewItem());
    }

    /**
     * The right "View new tickets" should not include those with the "approval" status.
     */
    public function testUserCannotViewApprovalTicketsWithReadNewTicketRight()
    {
        $this->login();

        $ticket = $this->createItem('Ticket', [
            'name' => __FUNCTION__,
            'content' => __FUNCTION__,
            'status' => CommonITILObject::APPROVAL,
        ]);

        $this->changeTechRights(['ticket' => Ticket::READNEWTICKET]);
        $this->assertFalse($ticket->canViewItem());
    }

    public function testAssignToMe()
    {
        $this->login();
        $entity_id = 0;

        $ticket = new Ticket();

        //create a ticket
        $ticket = $this->createItem(Ticket::class, [
            'name'                  => __METHOD__,
            'content'               => __METHOD__,
            'entities_id'           => $entity_id,
            '_skip_auto_assign'     => true,
            '_users_id_requester'   => getItemByTypeName('User', 'normal', true),
        ]);
        $ticket_id = $ticket->getID();

        //add a followup to the ticket without assigning to me (tech)
        $this->login('tech', 'tech');
        $tech_user = $this->updateItem(User::class, Session::getLoginUserID(), ['set_followup_tech' => 0]);
        $tech_user->loadPreferencesInSession();
        $this->createItem(
            ITILFollowup::class,
            [
                'itemtype'  => 'Ticket',
                'items_id'  => $ticket_id,
                'content'   => 'A simple followup',
                'users_id'  => $tech_user->getID(),
            ]
        );

        $ticket->getFromDB($ticket_id);
        $actors = $ticket->getActorsForType(CommonITILActor::ASSIGN);
        $this->assertCount(0, $actors);

        //add a private followup to the ticket and NOT assign to me (tech)
        $tech_user = $this->updateItem(User::class, Session::getLoginUserID(), ['set_followup_tech' => 1]);
        $tech_user->loadPreferencesInSession();
        $this->createItem(
            ITILFollowup::class,
            [
                'itemtype'      => 'Ticket',
                'items_id'      => $ticket_id,
                'content'       => 'A simple followup',
                'is_private'    => 1,
                'users_id'      => $tech_user->getID(),
            ]
        );

        $ticket->getFromDB($ticket_id);
        $actors = $ticket->getActorsForType(CommonITILActor::ASSIGN);
        $this->assertCount(0, $actors);

        //add a followup to the ticket and assign to me (tech)
        $this->createItem(
            ITILFollowup::class,
            [
                'itemtype'  => 'Ticket',
                'items_id'  => $ticket_id,
                'content'   => 'A simple followup',
                'users_id'  => $tech_user->getID(),
            ]
        );

        $ticket->getFromDB($ticket_id);
        $actors = $ticket->getActorsForType(CommonITILActor::ASSIGN);
        $this->assertCount(1, $actors);
        $this->assertSame(User::class, array_values($actors)[0]['itemtype']);
        $this->assertSame($tech_user->getID(), (int) array_values($actors)[0]['items_id']);

        //add a solution to the ticket and assign to me
        $this->login('glpi', 'glpi');
        $glpi_user = $this->updateItem(User::class, Session::getLoginUserID(), ['set_solution_tech' => 1]);
        $glpi_user->loadPreferencesInSession();
        $this->createItem(
            ITILSolution::class,
            [
                'itemtype'  => 'Ticket',
                'items_id'  => $ticket_id,
                'content'   => 'A simple solution',
            ]
        );

        $ticket->getFromDB($ticket_id);
        $actors = $ticket->getActorsForType(CommonITILActor::ASSIGN);
        $this->assertCount(2, $actors);
        $this->assertSame(User::class, array_values($actors)[1]['itemtype']);
        $this->assertSame($glpi_user->getID(), (int) array_values($actors)[1]['items_id']);

        //create a new ticket
        $ticket = $this->createItem(
            Ticket::class,
            [
                'name'                  => __METHOD__,
                'content'               => __METHOD__,
                'entities_id'           => $entity_id,
                '_skip_auto_assign'     => true,
                '_users_id_requester'   => getItemByTypeName('User', 'normal', true),
            ]
        );
        $ticket_id = $ticket->getID();

        //add a solution to the ticket without assigning to me
        $this->login('tech', 'tech');
        $tech_user = $this->updateItem(User::class, Session::getLoginUserID(), ['set_solution_tech' => 0]);
        $tech_user->loadPreferencesInSession();
        $this->createItem(
            ITILSolution::class,
            [
                'itemtype'  => 'Ticket',
                'items_id'  => $ticket_id,
                'content'   => 'A simple solution',
            ]
        );

        $ticket->getFromDB($ticket_id);
        $actors = $ticket->getActorsForType(CommonITILActor::ASSIGN);
        $this->assertCount(0, $actors);

        $requester_id = getItemByTypeName('User', 'glpi', true);

        //create a new ticket
        $ticket = $this->createItem(
            Ticket::class,
            [
                'name'                  => __METHOD__,
                'content'               => __METHOD__,
                'entities_id'           => $entity_id,
                '_skip_auto_assign'     => true,
                '_users_id_requester'   => $requester_id,
                '_users_id_observer'    => getItemByTypeName('User', 'tech', true),
            ]
        );
        $ticket_id = $ticket->getID();

        $actors = $ticket->getActorsForType(CommonITILActor::REQUESTER);
        $this->assertCount(1, $actors);
        $this->assertSame(User::class, array_values($actors)[0]['itemtype']);
        $this->assertSame($requester_id, (int) array_values($actors)[0]['items_id']);

        //add a followup to the ticket without assigning to me
        $this->login('glpi', 'glpi');
        $glpi_user = $this->updateItem(User::class, Session::getLoginUserID(), ['set_followup_tech' => 1]);
        $glpi_user->loadPreferencesInSession();
        $this->createItem(
            ITILFollowup::class,
            [
                'itemtype'  => 'Ticket',
                'items_id'  => $ticket_id,
                'content'   => 'A simple followup',
                'users_id'  => $glpi_user->getID(),
            ]
        );

        //add a followup to the ticket without assigning to me
        $this->login('tech', 'tech');
        $tech_user = $this->updateItem(User::class, Session::getLoginUserID(), ['set_followup_tech' => 1]);
        $tech_user->loadPreferencesInSession();
        $this->createItem(
            ITILFollowup::class,
            [
                'itemtype'  => 'Ticket',
                'items_id'  => $ticket_id,
                'content'   => 'A simple followup',
                'users_id'  => $tech_user->getID(),
            ]
        );

        $ticket->getFromDB($ticket_id);
        $actors = $ticket->getActorsForType(CommonITILActor::ASSIGN);
        $this->assertCount(0, $actors);

        //add a solution to the ticket without assigning to me
        $this->login('glpi', 'glpi');
        $glpi_user = $this->updateItem(User::class, Session::getLoginUserID(), ['set_solution_tech' => 1]);
        $glpi_user->loadPreferencesInSession();
        $this->createItem(
            ITILSolution::class,
            [
                'itemtype'  => 'Ticket',
                'items_id'  => $ticket_id,
                'content'   => 'A simple solution',
            ]
        );

        $ticket->getFromDB($ticket_id);
        $actors = $ticket->getActorsForType(CommonITILActor::ASSIGN);
        $this->assertCount(0, $actors);
    }

    public static function assignToMeWithoutUpdateRightProvider(): iterable
    {
        yield 'steal' => [Ticket::READALL + Ticket::STEAL, true, true];
        yield 'steal and assign' => [Ticket::READALL + Ticket::STEAL + Ticket::ASSIGN, true, true];
        yield 'own on unassigned ticket' => [Ticket::READALL + Ticket::OWN, false, true];
        yield 'own on assigned ticket' => [Ticket::READALL + Ticket::OWN, true, false];
        yield 'no assign right' => [Ticket::READALL, false, false];
    }

    #[DataProvider('assignToMeWithoutUpdateRightProvider')]
    public function testAssignToMeWithoutUpdateRight(int $rights, bool $already_assigned, bool $expected): void
    {
        $this->login();
        $glpi_id = getItemByTypeName('User', 'glpi', true);
        $ticket = $this->createItem(Ticket::class, [
            'name'                => __METHOD__,
            'content'             => __METHOD__,
            'entities_id'         => 0,
            '_skip_auto_assign'   => true,
            '_users_id_requester' => getItemByTypeName('User', 'normal', true),
            '_users_id_assign'    => $already_assigned ? $glpi_id : 0,
        ]);

        $this->changeTechRights(['ticket' => $rights]);
        $tech_id = Session::getLoginUserID();

        // Same input as the "Associate myself" button
        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $ticket->update(array_merge($ticket->fields, [
            '_itil_assign' => [
                '_type'            => 'user',
                'users_id'         => $tech_id,
                'use_notification' => 1,
            ],
        ]));

        // Self-assignment never removes the existing assignee
        $ticket->getFromDB($ticket->getID());
        $this->assertSame($expected, $ticket->isUser(CommonITILActor::ASSIGN, $tech_id));
        $this->assertSame($already_assigned, $ticket->isUser(CommonITILActor::ASSIGN, $glpi_id));
    }

    public static function assignOtherActorWithoutUpdateRightProvider(): iterable
    {
        $actors = [
            'user'     => fn() => ['_type' => 'user', 'users_id' => getItemByTypeName('User', 'glpi', true)],
            'group'    => fn() => ['_type' => 'group', 'groups_id' => getItemByTypeName('Group', '_test_group_1', true)],
            'supplier' => fn() => ['_type' => 'supplier', 'suppliers_id' => getItemByTypeName('Supplier', '_suplier01_name', true)],
        ];
        foreach ($actors as $type => $actor) {
            yield "$type with own" => [Ticket::READALL + Ticket::OWN, $actor, false];
            yield "$type with steal" => [Ticket::READALL + Ticket::STEAL, $actor, false];
            yield "$type with assign" => [Ticket::READALL + Ticket::ASSIGN, $actor, true];
        }
    }

    #[DataProvider('assignOtherActorWithoutUpdateRightProvider')]
    public function testAssignOtherActorWithoutUpdateRight(int $rights, callable $actor, bool $expected): void
    {
        $this->login();
        $ticket = $this->createItem(Ticket::class, [
            'name'                => __METHOD__,
            'content'             => __METHOD__,
            // Ticket in the entity of its test actors (group and supplier), which must be visible there
            'entities_id'         => $this->getTestRootEntity(true),
            '_skip_auto_assign'   => true,
            '_users_id_requester' => getItemByTypeName('User', 'normal', true),
        ]);

        $this->changeTechRights(['ticket' => $rights]);

        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $ticket->update(array_merge($ticket->fields, [
            '_itil_assign' => $actor() + ['use_notification' => 1],
        ]));

        $ticket->getFromDB($ticket->getID());
        $this->assertCount($expected ? 1 : 0, $ticket->getActorsForType(CommonITILActor::ASSIGN));
    }

    public static function assignActorInputKeyWithoutUpdateRightProvider(): iterable
    {
        $inputs = [
            'self user'  => fn() => ['_users_id_assign' => Session::getLoginUserID()],
            'other user' => fn() => ['_users_id_assign' => getItemByTypeName('User', 'glpi', true)],
            'group'      => fn() => ['_groups_id_assign' => getItemByTypeName('Group', '_test_group_1', true)],
            'supplier'   => fn() => ['_suppliers_id_assign' => getItemByTypeName('Supplier', '_suplier01_name', true)],
        ];
        foreach ($inputs as $type => $input) {
            yield "$type with own" => [Ticket::READALL + Ticket::OWN, $input, $type === 'self user'];
            yield "$type with steal" => [Ticket::READALL + Ticket::STEAL, $input, $type === 'self user'];
            yield "$type with assign" => [Ticket::READALL + Ticket::ASSIGN, $input, true];
        }
        yield 'self user with own on assigned ticket' => [Ticket::READALL + Ticket::OWN, $inputs['self user'], false, true];
    }

    #[DataProvider('assignActorInputKeyWithoutUpdateRightProvider')]
    public function testAssignActorInputKeyWithoutUpdateRight(
        int $rights,
        callable $input,
        bool $expected,
        bool $already_assigned = false
    ): void {
        $this->login();
        $ticket = $this->createItem(Ticket::class, [
            'name'                => __METHOD__,
            'content'             => __METHOD__,
            // Ticket in the entity of its test actors (group and supplier), which must be visible there
            'entities_id'         => $this->getTestRootEntity(true),
            '_skip_auto_assign'   => true,
            '_users_id_requester' => getItemByTypeName('User', 'normal', true),
            '_users_id_assign'    => $already_assigned ? getItemByTypeName('User', 'glpi', true) : 0,
        ]);

        $this->changeTechRights(['ticket' => $rights]);

        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $ticket->update(['id' => $ticket->getID()] + $input());

        $ticket->getFromDB($ticket->getID());
        $this->assertCount(
            (int) $already_assigned + (int) $expected,
            $ticket->getActorsForType(CommonITILActor::ASSIGN)
        );
    }

    public function testAssignToMeOnFollowupWithoutUpdateRight(): void
    {
        $this->login();
        $ticket = $this->createItem(Ticket::class, [
            'name'                => __METHOD__,
            'content'             => __METHOD__,
            'entities_id'         => 0,
            '_skip_auto_assign'   => true,
            '_users_id_requester' => getItemByTypeName('User', 'normal', true),
        ]);

        $this->changeTechRights(['ticket' => Ticket::READALL + Ticket::STEAL]);
        $tech_user = $this->updateItem(User::class, Session::getLoginUserID(), ['set_followup_tech' => 1]);
        $tech_user->loadPreferencesInSession();

        // Ticket::assignToMe() sends '_users_id_assign' set to the followup author
        $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => __METHOD__,
            'users_id' => $tech_user->getID(),
        ]);

        $ticket->getFromDB($ticket->getID());
        $this->assertTrue($ticket->isUser(CommonITILActor::ASSIGN, $tech_user->getID()));
    }

    public static function mailCollectorFollowupSetAssigneeProvider(): array
    {
        return [
            'self_service_user_has_no_tech_rights' => [
                'from_user'        => 'post-only',
                'set_followup_tech' => 1,
                'expected_actors_count' => 0,
            ],
            'tech_user_disabled_preference' => [
                'from_user'        => 'tech',
                'set_followup_tech' => 0,
                'expected_actors_count' => 0,
            ],
            'tech_user_enabled_preference' => [
                'from_user'        => 'tech',
                'set_followup_tech' => 1,
                'expected_actors_count' => 1,
            ],
        ];
    }

    #[DataProvider('mailCollectorFollowupSetAssigneeProvider')]
    public function testMailCollectorFollowupSetAssignee(string $from_user, int $set_followup_tech, int $expected_actors_count): void
    {
        // Log in as glpi and enable "assign me" preference to simulate the mail collector's
        // own session
        $this->login();
        $glpi_user = $this->updateItem(User::class, Session::getLoginUserID(), ['set_followup_tech' => 1]);
        $glpi_user->loadPreferencesInSession();

        // Set the followup author's own preference in the database
        $from_user_id = getItemByTypeName('User', $from_user, true);
        $this->updateItem(User::class, $from_user_id, ['set_followup_tech' => $set_followup_tech]);

        // Associate an email address with the sender so MailCollector can resolve them
        $sender_email = $from_user . '@test.glpi.com';
        $this->createItem(
            UserEmail::class,
            ['users_id' => $from_user_id, 'is_default' => 1, 'email' => $sender_email]
        );

        $collector = $this->createItem(
            MailCollector::class,
            [
                'name'             => 'test-collector',
                'is_active'        => 1,
                'filesize_max'     => 2097152,
                'requester_field'  => MailCollector::REQUESTER_FIELD_FROM,
                'mail_server'      => 'imap.test.glpi.com',
                'server_type'      => '/imap',
            ],
            ['mail_server', 'server_type']
        );
        $mailgate_id = $collector->getID();

        // Create a ticket with no assignee
        $ticket = $this->createItem(Ticket::class, [
            'name'              => __METHOD__,
            'content'           => __METHOD__,
            'entities_id'       => 0,
            '_skip_auto_assign' => true,
        ]);
        $ticket_id = $ticket->getID();
        // GLPI zero-pads the ticket id to at least 7 digits in notification subjects.
        $padded_ticket_id = sprintf('%07d', $ticket_id);

        // Build a raw email from the sender replying to the ticket (linked via subject line)
        $raw = implode("\r\n", [
            "From: {$from_user} <{$sender_email}>",
            "To: helpdesk@glpi.com",
            "Subject: Re: [GLPI #{$padded_ticket_id}]",
            "Message-ID: <test-{$from_user}-followup@glpi-test.com>",
            "Date: Mon, 01 Jan 2024 12:00:00 +0000",
            "",
            "This is a test followup sent via email.",
        ]);
        $message = new MailMessage(['raw' => $raw]);

        $tkt = $collector->buildTicket(1, $message, ['mailgates_id' => $mailgate_id, 'play_rules' => false]);

        $this->assertFalse($tkt['_blacklisted']);
        $this->assertArrayHasKey('tickets_id', $tkt);
        $this->assertSame($ticket_id, $tkt['tickets_id']);
        $this->assertSame($from_user_id, $tkt['users_id']);

        // Replicate the followup-creation logic from MailCollector::collect()
        $fup_input             = $tkt;
        $fup_input['itemtype'] = Ticket::class;
        $fup_input['items_id'] = $fup_input['tickets_id'];
        unset($fup_input['tickets_id']);

        $this->createItem(ITILFollowup::class, $fup_input, ['name', 'add_reopen']);

        $ticket->getFromDB($ticket_id);
        $actors = $ticket->getActorsForType(CommonITILActor::ASSIGN);
        $this->assertCount($expected_actors_count, $actors);
        if ($expected_actors_count > 0) {
            $this->assertSame(User::class, array_values($actors)[0]['itemtype']);
            $this->assertSame($from_user_id, (int) array_values($actors)[0]['items_id']);
        }
    }

    public function testNotificationDisabled()
    {
        //setup
        $this->login();

        $user = new User();

        //check default computed value
        $this->assertTrue((bool) $user->getFromDB(Session::getLoginUserID()));
        $this->assertNull($user->fields['is_notif_enable_default']); //default value from user table
        $this->assertTrue((bool) $user->isUserNotificationEnable()); //like default configuration

        $ticket = new Ticket();
        $ticket_id = $ticket->add(
            [
                'name'        => 'ticket title',
                'content'     => 'a description',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                "_users_id_requester" => Session::getLoginUserID(),
            ] + $ticket->getDefaultValues(getItemByTypeName('Entity', '_test_root_entity', true))
        );
        $this->assertGreaterThan(0, $ticket_id);

        //load ticket actor
        $ticket_user = new Ticket_User();
        $actors = $ticket_user->find([
            "tickets_id" => $ticket_id,
            "type" => CommonITILActor::REQUESTER,
        ]);
        $this->assertCount(1, $actors);
        $this->assertEquals(1, reset($actors)['use_notification']);

        //update user to explicitly refuse notification
        $this->assertTrue($user->update([
            'id' => Session::getLoginUserID(),
            'is_notif_enable_default' => '0',
        ]));
        //check computed value
        $this->assertTrue($user->getFromDB(Session::getLoginUserID()));
        $this->assertFalse((bool) $user->fields['is_notif_enable_default']);
        $this->assertFalse($user->isUserNotificationEnable());

        $ticket = new Ticket();
        $ticket_id = $ticket->add(
            [
                'name'        => 'other ticket title',
                'content'     => 'other description',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ] + $ticket->getDefaultValues(getItemByTypeName('Entity', '_test_root_entity', true))
        );
        $this->assertGreaterThan(0, $ticket_id);

        //load ticket actor
        $ticket_user = new Ticket_User();
        $actors = $ticket_user->find([
            "tickets_id" => $ticket_id,
            "type" => CommonITILActor::REQUESTER,
        ]);
        $this->assertCount(1, $actors);
        $this->assertEquals(0, reset($actors)['use_notification']);
    }

    public function testShowCentralCountCriteria()
    {
        global $DB;

        $this->login();

        // Create entities
        $entity = new Entity();
        $entity_id = $entity->add([
            'name' => 'testShowCentralCountCriteria',
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);
        $this->assertGreaterThan(0, $entity_id);

        // Create a new user
        $user = new User();
        $user_id = $user->add([
            'name' => 'testShowCentralCountCriteria',
            'password' => 'testShowCentralCountCriteria',
            'password2' => 'testShowCentralCountCriteria',
            '_profiles_id' => getItemByTypeName('Profile', 'Self-Service', true),
            '_entities_id' => $entity_id,
            'entities_id' => $entity_id,
        ]);
        $this->assertGreaterThan(0, $user_id);

        // Create a new ticket with the user as requester
        $ticket_requester = new Ticket();
        $ticket_id_requester = $ticket_requester->add([
            'name' => 'testShowCentralCountCriteria',
            'content' => 'testShowCentralCountCriteria',
            'entities_id' => $entity_id,
        ]);
        $this->assertGreaterThan(0, $ticket_id_requester);

        // Add the user as requester for the ticket
        $ticket_user_requester = new Ticket_User();
        $ticket_user_id_requester = $ticket_user_requester->add([
            'tickets_id' => $ticket_id_requester,
            'users_id' => $user_id,
            'type' => CommonITILActor::REQUESTER,
        ]);
        $this->assertGreaterThan(0, $ticket_user_id_requester);

        // Create a new ticket with the user as observer
        $ticket_observer = new Ticket();
        $ticket_id_observer = $ticket_observer->add([
            'name' => 'testShowCentralCountCriteria',
            'content' => 'testShowCentralCountCriteria',
            'entities_id' => $entity_id,
        ]);
        $this->assertGreaterThan(0, $ticket_id_observer);

        // Add the user as observer for the ticket
        $ticket_user_observer = new Ticket_User();
        $ticket_user_observer_id = $ticket_user_observer->add([
            'tickets_id' => $ticket_id_observer,
            'users_id' => $user_id,
            'type' => CommonITILActor::OBSERVER,
        ]);
        $this->assertGreaterThan(0, $ticket_user_observer_id);

        // Create a new ticket
        $ticket = new Ticket();
        $ticket_id = $ticket->add([
            'name' => 'testShowCentralCountCriteria',
            'content' => 'testShowCentralCountCriteria',
            'entities_id' => $entity_id,
        ]);
        $this->assertGreaterThan(0, $ticket_id);

        // Login with the new user
        $this->login('testShowCentralCountCriteria', 'testShowCentralCountCriteria');

        // Check if the user can see 2 tickets
        $criteria = $this->callPrivateMethod(new Ticket(), 'showCentralCountCriteria', true);
        $iterator = $DB->request($criteria);
        foreach ($iterator as $data) {
            $this->assertArrayHasKey('status', $data);
            $this->assertArrayHasKey('COUNT', $data);
            $this->assertEquals(1, $data['status']);
            $this->assertEquals(2, $data['COUNT']);
        }

        // Check if the global view return 3 tickets
        $criteria = $this->callPrivateMethod(new Ticket(), 'showCentralCountCriteria', false);
        $iterator = $DB->request($criteria);
        foreach ($iterator as $data) {
            $this->assertArrayHasKey('status', $data);
            $this->assertArrayHasKey('COUNT', $data);
            $this->assertEquals(1, $data['status']);
            $this->assertEquals(3, $data['COUNT']);
        }
    }

    protected function timelineItemsProvider(): iterable
    {
        $now = time();

        $postonly_user_id = getItemByTypeName(User::class, 'post-only', true);
        $normal_user_id   = getItemByTypeName(User::class, 'normal', true);
        $tech_user_id     = getItemByTypeName(User::class, 'tech', true);
        $glpi_user_id     = getItemByTypeName(User::class, 'glpi', true);

        $profile_id = getItemByTypeName(Profile::class, 'Observer', true);

        $profile_right = new ProfileRight();
        $profile_right->getFromDBByCrit([
            'profiles_id' => $profile_id,
            'name'        => 'task',
        ]);

        $this->updateItem(
            ProfileRight::class,
            $profile_right->getID(),
            [
                'rights' => \CommonITILTask::SEEPRIVATEGROUPS + \CommonITILTask::SEEPUBLIC,
            ]
        );

        $tprofile_id = getItemByTypeName(Profile::class, 'Technician', true);

        $profile_right = new ProfileRight();
        $profile_right->getFromDBByCrit([
            'profiles_id' => $tprofile_id,
            'name'        => 'task',
        ]);

        $this->updateItem(
            ProfileRight::class,
            $profile_right->getID(),
            [
                'rights' => \CommonITILTask::SEEPRIVATEGROUPS + \CommonITILTask::SEEPUBLIC,
            ]
        );

        $group = $this->createItem(
            Group::class,
            [
                'name' => 'Test_Group_Task',
            ]
        );

        $this->createItem(
            Group_User::class,
            [
                'groups_id' => $group->getID(),
                'users_id'  => $normal_user_id,
            ]
        );

        $seegroup_id = $group->getID();

        $this->login();

        $ticket = $this->createItem(
            Ticket::class,
            [
                'name'                => __FUNCTION__,
                'content'             => __FUNCTION__,
                '_users_id_requester' => $postonly_user_id,
                '_users_id_observer'  => $normal_user_id,
                '_users_id_assign'    => [$tech_user_id, $glpi_user_id],
                '_groups_id_assign'   => $seegroup_id,
            ]
        );

        $this->createItem(
            ITILFollowup::class,
            [
                'itemtype'      => Ticket::class,
                'items_id'      => $ticket->getID(),
                'content'       => 'public followup',
                'date_creation' => date('Y-m-d H:i:s', strtotime('+10s', $now)), // to ensure result order is correct
            ]
        );

        $this->createItem(
            ITILFollowup::class,
            [
                'itemtype'      => Ticket::class,
                'items_id'      => $ticket->getID(),
                'content'       => 'private followup of tech user',
                'is_private'    => 1,
                'users_id'      => $tech_user_id,
                'date_creation' => date('Y-m-d H:i:s', strtotime('+20s', $now)), // to ensure result order is correct
            ]
        );

        $this->createItem(
            ITILFollowup::class,
            [
                'itemtype'   => Ticket::class,
                'items_id'   => $ticket->getID(),
                'content'    => 'private followup of normal user',
                'is_private' => 1,
                'users_id'   => $normal_user_id,
                'date_creation' => date('Y-m-d H:i:s', strtotime('+30s', $now)), // to ensure result order is correct
            ]
        );

        $task1 = $this->createItem(
            TicketTask::class,
            [
                'tickets_id'    => $ticket->getID(),
                'content'       => 'public task',
                'date_creation' => date('Y-m-d H:i:s', strtotime('+10s', $now)), // to ensure result order is correct
            ]
        );

        $task2 = $this->createItem(
            TicketTask::class,
            [
                'tickets_id'    => $ticket->getID(),
                'content'       => 'private task of tech user',
                'is_private'    => 1,
                'users_id'      => $tech_user_id,
                'date_creation' => date('Y-m-d H:i:s', strtotime('+20s', $now)), // to ensure result order is correct
            ]
        );

        $task3 = $this->createItem(
            TicketTask::class,
            [
                'tickets_id'    => $ticket->getID(),
                'content'       => 'private task of normal user',
                'is_private'    => 1,
                'users_id'      => $normal_user_id,
                'date_creation' => date('Y-m-d H:i:s', strtotime('+30s', $now)), // to ensure result order is correct
            ]
        );

        $task4 = $this->createItem(
            TicketTask::class,
            [
                'tickets_id'    => $ticket->getID(),
                'content'       => 'private task assigned to normal user',
                'is_private'    => 1,
                'users_id_tech' => $normal_user_id,
                'date_creation' => date('Y-m-d H:i:s', strtotime('+40s', $now)), // to ensure result order is correct
            ]
        );

        $task5 = $this->createItem(
            TicketTask::class,
            [
                'tickets_id'        => $ticket->getID(),
                'content'           => 'private task assigned to see group',
                'is_private'        => 1,
                'groups_id_tech'    => $seegroup_id,
                'date_creation'     => date('Y-m-d H:i:s', strtotime('+50s', $now)), // to ensure result order is correct
            ]
        );

        $task6 = $this->createItem(
            TicketTask::class,
            [
                'tickets_id'    => $ticket->getID(),
                'content'       => 'private task assign to tech user',
                'is_private'    => 1,
                'users_id_tech' => $tech_user_id,
                'date_creation' => date('Y-m-d H:i:s', strtotime('+20s', $now)), // to ensure result order is correct
            ]
        );

        $document = $this->createTxtDocument();
        $weblink_document = $this->createItem(
            \Document::class,
            [
                'name' => 'weblink document',
                'link' => 'https://example.com/document.txt',
                'entities_id' => $this->getTestRootEntity(true),
            ],
        );

        $this->createItems(
            \Document_Item::class,
            [
                [
                    'documents_id'   => $document->getID(),
                    'items_id'       => $task1->getID(),
                    'itemtype'       => TicketTask::class,
                ],
                [
                    'documents_id'   => $document->getID(),
                    'items_id'       => $task2->getID(),
                    'itemtype'       => TicketTask::class,
                ],
                [
                    'documents_id'   => $document->getID(),
                    'items_id'       => $task3->getID(),
                    'itemtype'       => TicketTask::class,
                ],
                [
                    'documents_id'   => $document->getID(),
                    'items_id'       => $task4->getID(),
                    'itemtype'       => TicketTask::class,
                ],
                [
                    'documents_id'   => $document->getID(),
                    'items_id'       => $task5->getID(),
                    'itemtype'       => TicketTask::class,
                ],
                [
                    'documents_id'   => $document->getID(),
                    'items_id'       => $task6->getID(),
                    'itemtype'       => TicketTask::class,
                ],
                [
                    'documents_id'   => $weblink_document->getID(),
                    'items_id'       => $ticket->getID(),
                    'itemtype'       => Ticket::class,
                ],
            ]
        );

        // glpi has rights to see all private followups/tasks
        yield [
            'login'              => 'glpi',
            'pass'               => 'glpi',
            'ticket_id'          => $ticket->getID(),
            'options'            => [],
            'expected_followups' => [
                'private followup of normal user',
                'private followup of tech user',
                'public followup',
            ],
            'expected_tasks'     => [
                'private task assigned to see group',
                'private task assigned to normal user',
                'private task of normal user',
                'private task of tech user',
                'private task assign to tech user',
                'public task',
            ],
        ];

        // tech will only see own private tasks and all private followups
        yield [
            'login'              => 'tech',
            'pass'               => 'tech',
            'ticket_id'          => $ticket->getID(),
            'options'            => [],
            'expected_followups' => [
                'private followup of normal user',
                'private followup of tech user',
                'public followup',
            ],
            'expected_tasks'     => [
                'private task of tech user',
                'private task assign to tech user',
                'public task',
            ],
        ];

        // normal will only see own private followups/tasks + private followups/tasks from its group
        yield [
            'login'              => 'normal',
            'pass'               => 'normal',
            'ticket_id'          => $ticket->getID(),
            'options'            => [],
            'expected_followups' => [
                'private followup of normal user',
                'public followup',
            ],
            'expected_tasks'     => [
                'private task assigned to see group',
                'private task assigned to normal user',
                'private task of normal user',
                'public task',
            ],
        ];

        // post-only will only see public followup/tasks
        yield [
            'login'              => 'post-only',
            'pass'               => 'postonly',
            'ticket_id'          => $ticket->getID(),
            'options'            => [],
            'expected_followups' => [
                'public followup',
            ],
            'expected_tasks'     => [
                'public task',
            ],
        ];

        foreach (['' => null, 'post-only' => 'postonly', 'tech' => 'tech'] as $login => $pass) {
            // usage of `check_view_rights` should produce the same result whoever is logged-in (used for notifications)
            yield [
                'login'              => $login,
                'pass'               => $pass,
                'ticket_id'          => $ticket->getID(),
                'options'            => [
                    'check_view_rights'  => false,
                    'hide_private_items' => false,
                ],
                'expected_followups' => [
                    'private followup of normal user',
                    'private followup of tech user',
                    'public followup',
                ],
                'expected_tasks'     => [
                    'private task assigned to see group',
                    'private task assigned to normal user',
                    'private task of normal user',
                    'private task of tech user',
                    'private task assign to tech user',
                    'public task',
                ],
            ];

            // usage of `check_view_rights` should produce the same result whoever is logged-in (used for notifications)
            yield [
                'login'              => $login,
                'pass'               => $pass,
                'ticket_id'          => $ticket->getID(),
                'options'            => [
                    'check_view_rights'  => false,
                    'hide_private_items' => true,
                ],
                'expected_followups' => [
                    'public followup',
                ],
                'expected_tasks'     => [
                    'public task',
                ],
            ];
        }
    }

    public function testGetTimelineItems(): void
    {
        $provider = $this->timelineItemsProvider();
        foreach ($provider as $row) {
            $login = $row['login'] ?? null;
            $pass = $row['pass'] ?? null;
            $ticket_id = $row['ticket_id'];
            $options = $row['options'];
            $expected_followups = $row['expected_followups'];
            $expected_tasks = $row['expected_tasks'];

            if ($pass !== null) {
                $this->login($login, $pass);
            } else {
                $this->resetSession();
            }

            $ticket = new Ticket();
            $this->assertTrue($ticket->getFromDB($ticket_id));

            $this->assertIsArray($timeline = $ticket->getTimelineItems($options));

            $followups_content = array_map(
                fn($entry) => $entry['item']['content'],
                array_values(
                    array_filter(
                        $timeline,
                        fn($entry) => $entry['type'] === ITILFollowup::class
                    )
                ),
            );
            $this->assertEquals($expected_followups, $followups_content);

            $tasks_content = array_map(
                fn($entry) => $entry['item']['content'],
                array_values(
                    array_filter(
                        $timeline,
                        fn($entry) => $entry['type'] === TicketTask::class
                    )
                ),
            );
            $this->assertEquals($expected_tasks, $tasks_content);

            $has_weblink = false;
            foreach ($timeline as $entry) {
                if (
                    $entry['type'] === TicketTask::class
                    && isset($entry['item']['content'])
                    && $entry['item']['content'] !== 'private task assigned to normal user'
                ) {
                    $this->assertArrayHasKey('documents', $entry);
                }
                if ($entry['type'] === \Document_Item::class && !empty($entry['item']['link'])) {
                    $this->assertFalse($entry['_is_image']);
                    $has_weblink = true;
                }
            }
            $this->assertTrue($has_weblink);
        }
    }

    public function testGetTimelineItemsAutoReminder()
    {
        global $DB;

        $this->login();
        $ticket = $this->createItem(
            Ticket::class,
            [
                'name' => __FUNCTION__,
                'content' => __FUNCTION__,
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ],
        );
        $DB->insert(ITILReminder::getTable(), [
            'itemtype' => Change::class,
            'items_id' => $ticket->getID(),
            'name' => 'Right ID, wrong itemtype',
            'content' => 'Test',
        ]);

        $timeline_items = $ticket->getTimelineItems();
        $reminder_items = array_filter($timeline_items, static fn($entry) => $entry['type'] === ITILReminder::class);
        $this->assertCount(0, $reminder_items);

        $DB->insert(ITILReminder::getTable(), [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'name' => 'Right ID, right itemtype',
            'content' => 'Test',
        ]);
        $timeline_items = $ticket->getTimelineItems();
        $reminder_items = array_filter($timeline_items, static fn($entry) => $entry['type'] === ITILReminder::class);
        $this->assertCount(1, $reminder_items);
    }

    /**
     * Check that when a ticket has multiple timeline items with the same creation date, they are ordered by ID
     * @return void
     * @see https://github.com/glpi-project/glpi/issues/15761
     */
    public function testGetTimelineItemsSameDate()
    {
        $this->login();

        $ticket = new Ticket();
        $this->assertGreaterThan(
            0,
            $tickets_id = $ticket->add([
                'name' => __FUNCTION__,
                'content' => __FUNCTION__,
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ])
        );

        $task = new TicketTask();
        $date = date('Y-m-d H:i:s');
        // Create one task with a different creation date after the others
        $this->assertGreaterThan(
            0,
            $task->add([
                'tickets_id' => $tickets_id,
                'content' => __FUNCTION__ . 'after',
                'date_creation' => date('Y-m-d H:i:s', strtotime('+1 second', strtotime($date))),
            ])
        );
        // Create one task with a different creation date before the others
        $this->assertGreaterThan(
            0,
            $task->add([
                'tickets_id' => $tickets_id,
                'content' => __FUNCTION__ . 'before',
                'date_creation' => date('Y-m-d H:i:s', strtotime('-1 second', strtotime($date))),
            ])
        );
        for ($i = 0; $i < 20; $i++) {
            $this->assertGreaterThan(
                0,
                $task->add([
                    'tickets_id' => $tickets_id,
                    'content' => __FUNCTION__,
                    'date_creation' => $date,
                ])
            );
        }

        $this->assertTrue($ticket->getFromDB($tickets_id));
        $timeline_items = $ticket->getTimelineItems();

        // Ensure that the tasks are ordered by creation date. And, if they have the same creation date, by ID
        $tasks = array_values(array_filter($timeline_items, static fn($entry) => $entry['type'] === TicketTask::class));
        // Check tasks are in order of creation date
        $creation_dates = array_map(static fn($entry) => $entry['item']['date_creation'], $tasks);
        $sorted_dates = $creation_dates;
        sort($sorted_dates);
        $this->assertEquals($sorted_dates, $creation_dates);
        // Check tasks with same creation date are ordered by ID
        $same_date_tasks = array_filter($tasks, static fn($entry) => $entry['item']['date_creation'] === $date);
        $ids = array_map(static fn($entry) => $entry['item']['id'], $same_date_tasks);
        $sorted_ids = $ids;
        sort($sorted_ids, SORT_NUMERIC);
        $this->assertEquals(array_values($sorted_ids), array_values($ids));

        // Check reverse timeline order
        $timeline_items = $ticket->getTimelineItems(['sort_by_date_desc' => true]);
        $tasks = array_values(array_filter($timeline_items, static fn($entry) => $entry['type'] === TicketTask::class));
        $creation_dates = array_map(static fn($entry) => $entry['item']['date_creation'], $tasks);
        $sorted_dates = $creation_dates;
        sort($sorted_dates);
        $sorted_dates = array_reverse($sorted_dates);
        $this->assertEquals($sorted_dates, $creation_dates);
        $same_date_tasks = array_filter($tasks, static fn($entry) => $entry['item']['date_creation'] === $date);
        $ids = array_map(static fn($entry) => $entry['item']['id'], $same_date_tasks);
        $sorted_ids = $ids;
        sort($sorted_ids, SORT_NUMERIC);
        $sorted_ids = array_reverse($sorted_ids);
        $this->assertEquals(array_values($sorted_ids), array_values($ids));
    }

    /**
     * Check that timeline items with NULL document dates don't cause strtotime errors
     * @return void
     * @see https://github.com/glpi-project/glpi/issues/22134
     */
    public function testTimelineSortingWithNullDocumentDates(): void
    {
        $this->login();

        $ticket_id = $this->createItem('Ticket', [
            'name' => 'Test timeline with null document dates',
            'content' => 'Testing bug #22134',
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ])->getID();

        // Create separate documents to avoid unicity constraint on (documents_id, itemtype, items_id, timeline_position)
        $document1 = $this->createItem('Document', [
            'name' => 'Test document 1 - null dates',
            'entities_id' => 0,
        ]);
        $document2 = $this->createItem('Document', [
            'name' => 'Test document 2 - partial null',
            'entities_id' => 0,
        ]);
        $document3 = $this->createItem('Document', [
            'name' => 'Test document 3 - valid dates',
            'entities_id' => 0,
        ]);

        global $DB;

        // Document with both dates NULL (bug #22134 scenario)
        $this->assertNotFalse($DB->insert('glpi_documents_items', [
            'documents_id' => $document1->getID(),
            'items_id' => $ticket_id,
            'itemtype' => 'Ticket',
            'entities_id' => 0,
            'timeline_position' => 1,
            'date_creation' => null,
            'date' => null,
        ]));

        // Document with date_creation NULL but date valid (fallback scenario)
        $this->assertNotFalse($DB->insert('glpi_documents_items', [
            'documents_id' => $document2->getID(),
            'items_id' => $ticket_id,
            'itemtype' => 'Ticket',
            'entities_id' => 0,
            'timeline_position' => 1,
            'date_creation' => null,
            'date' => '2024-01-15 10:00:00',
        ]));

        // Document with valid dates (regression check)
        $this->assertNotFalse($DB->insert('glpi_documents_items', [
            'documents_id' => $document3->getID(),
            'items_id' => $ticket_id,
            'itemtype' => 'Ticket',
            'entities_id' => 0,
            'timeline_position' => 1,
            'date_creation' => '2024-01-20 14:00:00',
            'date' => '2024-01-20 14:00:00',
        ]));

        $ticket = new Ticket();
        $this->assertTrue($ticket->getFromDB($ticket_id));

        // Should not throw "strtotime(): Argument #1 must be of type string, null given"
        $timeline = $ticket->getTimelineItems();
        $this->assertIsArray($timeline);

        // Verify documents are in the timeline
        $document_items = array_filter(
            $timeline,
            static fn($entry) => $entry['type'] === \Document_Item::class
        );
        $this->assertCount(3, $document_items);
    }

    /**
     * Data provider for the testCountActors function
     *
     * @return iterable
     */
    protected function testCountActorsProvider(): iterable
    {
        $root = getItemByTypeName('Entity', '_test_root_entity', true);

        // Get tests users
        $user_1 = getItemByTypeName('User', 'glpi', true);
        $user_2 = getItemByTypeName('User', 'tech', true);

        // Create groups
        $this->createItems('Group', [
            [
                'name' => 'Group 1',
                'entities_id' => $root,
            ],
            [
                'name' => 'Group 2',
                'entities_id' => $root,
            ],
        ]);
        $group_1 = getItemByTypeName('Group', 'Group 1', true);
        $group_2 = getItemByTypeName('Group', 'Group 2', true);

        // Create suppliers
        $this->createItems('Supplier', [
            [
                'name' => 'Supplier 1',
                'entities_id' => $root,
            ],
            [
                'name' => 'Supplier 2',
                'entities_id' => $root,
            ],
        ]);
        $supplier_1 = getItemByTypeName('Supplier', 'Supplier 1', true);
        $supplier_2 = getItemByTypeName('Supplier', 'Supplier 2', true);

        // Run tests cases
        $ticket = $this->createItem('Ticket', [
            'name'        => 'Ticket supplier 1 + supplier 2',
            'content'     => '',
            'entities_id' => $root,
            '_actors'     => [],
        ]);
        yield [$ticket, 0];

        $ticket = $this->createItem('Ticket', [
            'name'        => 'Ticket supplier 1 + supplier 2',
            'content'     => '',
            'entities_id' => $root,
            '_actors'     => [
                'assign' => [
                    ['itemtype' => 'Group', 'items_id' => $group_1],
                ],
            ],
        ]);
        yield [$ticket, 1];

        $ticket = $this->createItem('Ticket', [
            'name'        => 'Ticket supplier 1 + supplier 2',
            'content'     => '',
            'entities_id' => $root,
            '_actors'     => [
                'assign' => [
                    ['itemtype' => 'Group', 'items_id' => $group_1],
                    ['itemtype' => 'Supplier', 'items_id' => $supplier_1],
                    ['itemtype' => 'Supplier', 'items_id' => $supplier_2],
                ],
            ],
        ]);
        yield [$ticket, 3];

        $ticket = $this->createItem('Ticket', [
            'name'        => 'Ticket supplier 1 + supplier 2',
            'content'     => '',
            'entities_id' => $root,
            '_actors'     => [
                'assign' => [
                    ['itemtype' => 'Group', 'items_id' => $group_1],
                    ['itemtype' => 'Supplier', 'items_id' => $supplier_1],
                    ['itemtype' => 'Supplier', 'items_id' => $supplier_2],
                ],
                'observer' => [
                    ['itemtype' => 'Group', 'items_id' => $group_2],
                ],
            ],
        ]);
        yield [$ticket, 4];

        $ticket = $this->createItem('Ticket', [
            'name'        => 'Ticket supplier 1 + supplier 2',
            'content'     => '',
            'entities_id' => $root,
            '_actors'     => [
                'assign' => [
                    ['itemtype' => 'Group', 'items_id' => $group_1],
                    ['itemtype' => 'Supplier', 'items_id' => $supplier_1],
                    ['itemtype' => 'Supplier', 'items_id' => $supplier_2],
                ],
                'observer' => [
                    ['itemtype' => 'Group', 'items_id' => $group_2],
                ],
                'requester' => [
                    ['itemtype' => 'User', 'items_id' => $user_1],
                ],
            ],
        ]);
        yield [$ticket, 5];

        $ticket = $this->createItem('Ticket', [
            'name'        => 'Ticket supplier 1 + supplier 2',
            'content'     => '',
            'entities_id' => $root,
            '_actors'     => [
                'assign' => [
                    ['itemtype' => 'Group', 'items_id' => $group_1],
                    ['itemtype' => 'Supplier', 'items_id' => $supplier_1],
                    ['itemtype' => 'Supplier', 'items_id' => $supplier_2],
                ],
                'observer' => [
                    ['itemtype' => 'Group', 'items_id' => $group_2],
                ],
                'requester' => [
                    ['itemtype' => 'User', 'items_id' => $user_1],
                    ['itemtype' => 'User', 'items_id' => $user_2],
                ],
            ],
        ]);
        yield [$ticket, 6];
    }

    /**
     * Test the testCountActors method
     *
     * @return void
     */
    public function testCountActors(): void
    {
        $this->login();
        $provider = $this->testCountActorsProvider();
        foreach ($provider as $row) {
            /** @var Ticket $ticket */
            $ticket = $row[0];
            /** @var int $expected */
            $expected = $row[1];
            $this->assertEquals($expected, $ticket->countActors());
        }
    }

    /**
     * Data provider for the testActorsMagicProperties function
     *
     * @return iterable
     */
    protected function testActorsMagicPropertiesProvider(): iterable
    {
        $this->login();

        $root = getItemByTypeName('Entity', '_test_root_entity', true);

        // Get tests users
        $user_1 = getItemByTypeName('User', 'glpi', true);
        $user_2 = getItemByTypeName('User', 'tech', true);

        // Create tests groups
        $this->createItems('Group', [
            [
                'name' => 'Group 1',
                'entities_id' => $root,
            ],
            [
                'name' => 'Group 2',
                'entities_id' => $root,
            ],
        ]);
        $group_1 = getItemByTypeName('Group', 'Group 1', true);
        $group_2 = getItemByTypeName('Group', 'Group 2', true);

        // Create tests suppliers
        $this->createItems('Supplier', [
            [
                'name' => 'Supplier 1',
                'entities_id' => $root,
            ],
            [
                'name' => 'Supplier 2',
                'entities_id' => $root,
            ],
        ]);
        $supplier_1 = getItemByTypeName('Supplier', 'Supplier 1', true);
        $supplier_2 = getItemByTypeName('Supplier', 'Supplier 2', true);

        // Case 1: ticket without actors
        $ticket_1 = $this->createItem('Ticket', [
            'name'        => 'Ticket 1',
            'content'     => '',
            'entities_id' => $root,
            '_actors'     => [],
        ]);
        yield [$ticket_1, [], [], []];

        // Case 2: add actors to our ticket
        $this->updateItem('Ticket', $ticket_1->getID(), [
            '_actors'     => [
                'assign' => [
                    ['itemtype' => 'Group', 'items_id' => $group_1],
                    ['itemtype' => 'Supplier', 'items_id' => $supplier_1],
                    ['itemtype' => 'Supplier', 'items_id' => $supplier_2],
                ],
                'observer' => [
                    ['itemtype' => 'Group', 'items_id' => $group_2],
                ],
                'requester' => [
                    ['itemtype' => 'User', 'items_id' => $user_1],
                    ['itemtype' => 'User', 'items_id' => $user_2],
                ],
            ],
        ]);
        $ticket_1->getFromDB($ticket_1->getID());
        yield [
            $ticket_1,
            [CommonITILActor::REQUESTER => [$user_1, $user_2]],
            [
                CommonITILActor::ASSIGN => [$group_1,],
                CommonITILActor::OBSERVER => [$group_2],
            ],
            [CommonITILActor::ASSIGN => [$supplier_1, $supplier_2]],
        ];

        // Case 3: create another ticket directly with actors
        $ticket_2 = $this->createItem('Ticket', [
            'name'        => 'Ticket 2',
            'content'     => '',
            'entities_id' => $root,
            '_actors'     => [
                'assign' => [
                    ['itemtype' => 'User', 'items_id' => $user_1],
                    ['itemtype' => 'User', 'items_id' => $user_2],
                    ['itemtype' => 'Group', 'items_id' => $group_1],
                    ['itemtype' => 'Group', 'items_id' => $group_2],
                    ['itemtype' => 'Supplier', 'items_id' => $supplier_1],
                    ['itemtype' => 'Supplier', 'items_id' => $supplier_2],
                ],
            ],
        ]);
        yield [
            $ticket_2,
            [CommonITILActor::ASSIGN => [$user_1, $user_2]],
            [CommonITILActor::ASSIGN => [$group_1, $group_2]],
            [CommonITILActor::ASSIGN => [$supplier_1, $supplier_2]],
        ];

        // Case 4: load ticket 2 into ticket 1 variable (simulate reusing an object for multiple rows)
        $ticket_1->getFromDb($ticket_2->getID());
        yield [
            $ticket_1,
            [CommonITILActor::ASSIGN => [$user_1, $user_2]],
            [CommonITILActor::ASSIGN => [$group_1, $group_2]],
            [CommonITILActor::ASSIGN => [$supplier_1, $supplier_2]],
        ];
    }

    /**
     * Test the magic properties used to lazy load actors
     *
     * @return void
     */
    public function testActorsMagicProperties()
    {
        $provider = $this->testActorsMagicPropertiesProvider();
        foreach ($provider as $row) {
            $ticket = $row[0];
            $expected_users = $row[1];
            $expected_groups = $row[2];
            $expected_suppliers = $row[3];

            $actors = [
                User::class => $ticket->users,
                Group::class => $ticket->groups,
                Supplier::class => $ticket->suppliers,
            ];

            // Simplify data to be able to compare it easily to our expected values
            $simplied_actors = [
                User::class => [],
                Group::class => [],
                Supplier::class => [],
            ];
            foreach ($actors as $itemtype => $actor_types) {
                foreach ($actor_types as $actor_type => $values) {
                    // Extract users_id / groups_id / suppliers_id
                    $simplied_actors[$itemtype][$actor_type] = array_column(
                        $values,
                        $itemtype::getForeignKeyField()
                    );
                }
            }

            $this->assertEquals($expected_users, $simplied_actors[User::class]);
            $this->assertEquals($expected_groups, $simplied_actors[Group::class]);
            $this->assertEquals($expected_suppliers, $simplied_actors[Supplier::class]);
        }
    }

    public function testDynamicProperties(): void
    {
        $ticket = new Ticket();

        $reporting_level = \error_reporting(E_ALL); // be sure to report deprecations
        $ticket->plugin_xxx_data = 'test';
        \error_reporting($reporting_level); // restore previous level

        $this->hasPhpLogRecordThatContains(
            'Creation of dynamic property Ticket::$plugin_xxx_data is deprecated',
            LogLevel::INFO
        );

        $this->assertTrue(property_exists($ticket, 'plugin_xxx_data'));
        $this->assertEquals('test', $ticket->plugin_xxx_data);
    }

    protected function ageSearchOptionDataProvider()
    {
        $this->login();
        $_SESSION['glpi_currenttime'] = '2023-11-27 10:00:00';

        $entity = $this->createItem(
            Entity::class,
            [
                'name' => __FUNCTION__,
            ]
        );

        $calendar = $this->createItem(
            Calendar::class,
            [
                'name' => __FUNCTION__,
            ]
        );

        $segments = $this->createItems(CalendarSegment::class, [
            ['calendars_id' => $calendar->getID(), 'day' => 0, 'begin' => '00:00:00', 'end' => '24:00:00'],
            ['calendars_id' => $calendar->getID(), 'day' => 1, 'begin' => '00:00:00', 'end' => '24:00:00'],
            ['calendars_id' => $calendar->getID(), 'day' => 2, 'begin' => '00:00:00', 'end' => '24:00:00'],
            ['calendars_id' => $calendar->getID(), 'day' => 3, 'begin' => '00:00:00', 'end' => '24:00:00'],
            ['calendars_id' => $calendar->getID(), 'day' => 4, 'begin' => '00:00:00', 'end' => '24:00:00'],
            ['calendars_id' => $calendar->getID(), 'day' => 5, 'begin' => '00:00:00', 'end' => '24:00:00'],
            ['calendars_id' => $calendar->getID(), 'day' => 6, 'begin' => '00:00:00', 'end' => '24:00:00'],
        ]);

        $calendar2 = $this->createItem(
            Calendar::class,
            [
                'name' => __FUNCTION__,
            ]
        );

        $segments2 = $this->createItems(CalendarSegment::class, [
            ['calendars_id' => $calendar2->getID(), 'day' => 0, 'begin' => '08:00:00', 'end' => '17:00:00'],
            ['calendars_id' => $calendar2->getID(), 'day' => 1, 'begin' => '08:00:00', 'end' => '17:00:00'],
            ['calendars_id' => $calendar2->getID(), 'day' => 2, 'begin' => '08:00:00', 'end' => '17:00:00'],
            ['calendars_id' => $calendar2->getID(), 'day' => 3, 'begin' => '08:00:00', 'end' => '17:00:00'],
            ['calendars_id' => $calendar2->getID(), 'day' => 4, 'begin' => '08:00:00', 'end' => '17:00:00'],
            ['calendars_id' => $calendar2->getID(), 'day' => 5, 'begin' => '08:00:00', 'end' => '17:00:00'],
            ['calendars_id' => $calendar2->getID(), 'day' => 6, 'begin' => '08:00:00', 'end' => '17:00:00'],
        ]);

        $calendar3 = $this->createItem(
            Calendar::class,
            [
                'name' => __FUNCTION__,
            ]
        );

        $calendar4 = $this->createItem(
            Calendar::class,
            [
                'name' => __FUNCTION__,
            ]
        );

        $segmetns4 = $this->createItems(CalendarSegment::class, [
            ['calendars_id' => $calendar4->getID(), 'day' => 1, 'begin' => '08:00:00', 'end' => '17:00:00'],
            ['calendars_id' => $calendar4->getID(), 'day' => 2, 'begin' => '08:00:00', 'end' => '17:00:00'],
            ['calendars_id' => $calendar4->getID(), 'day' => 4, 'begin' => '08:00:00', 'end' => '17:00:00'],
            ['calendars_id' => $calendar4->getID(), 'day' => 5, 'begin' => '08:00:00', 'end' => '17:00:00'],
        ]);

        $data = [];

        // No calendar defined, 24/24
        $data[] = [
            $entity->getID(),
            0,
            '2023-11-26 10:00:00',
            '24 hours 0 minutes',
        ];

        // Calendar with 24/24 working hours
        $data[] = [
            $entity->getID(),
            $calendar2->getID(),
            '2023-11-11 10:00:00',
            '144 hours 0 minutes',
        ];

        // Calendar with 0 working hours
        $data[] = [
            $entity->getID(),
            $calendar3->getID(),
            '2023-11-11 10:00:00',
            '0 hours 0 minutes',
        ];

        // Calendar with working hours
        $data[] = [
            $entity->getID(),
            $calendar4->getID(),
            '2023-11-10 10:47:21',
            '80 hours 12 minutes',
        ];

        // Calendar with working hours with ticket creation date outside working hours
        $data[] = [
            $entity->getID(),
            $calendar4->getID(),
            '2023-11-11 10:00:00',
            '74 hours 0 minutes',
        ];

        return $data;
    }

    public function testAgeSearchOption()
    {
        $this->login();
        $_SESSION['glpi_currenttime'] = '2023-11-27 10:00:00';

        $provider = $this->ageSearchOptionDataProvider();
        foreach ($provider as $row) {
            $entity_id = $row[0];
            $calendar_id = $row[1];
            $date = $row[2];
            $expected = $row[3];

            if ($calendar_id) {
                $this->updateItem(
                    Entity::class,
                    $entity_id,
                    [
                        'calendars_id' => $calendar_id,
                    ]
                );
            }

            $ticket = $this->createItem(
                Ticket::class,
                [
                    'name' => __FUNCTION__,
                    'content' => __FUNCTION__,
                    'entities_id' => $entity_id,
                    'date' => $date,
                ]
            );

            $this->assertEquals(
                $expected,
                $ticket->getSpecificValueToDisplay(
                    '_virtual_age',
                    [
                        'entities_id' => $entity_id,
                        'date' => $date,
                    ]
                )
            );
        }
    }

    public function testRestrictedDropdownValues()
    {
        $this->login();

        $fn_dropdown_has_id = static function ($dropdown_values, $id) use (&$fn_dropdown_has_id) {
            foreach ($dropdown_values as $dropdown_value) {
                if (isset($dropdown_value['children'])) {
                    if ($fn_dropdown_has_id($dropdown_value['children'], $id)) {
                        return true;
                    }
                } elseif ((int) $dropdown_value['id'] === (int) $id) {
                    return true;
                }
            }
            return false;
        };

        $ticket = new Ticket();
        $this->assertGreaterThan(
            0,
            $not_my_tickets_id = $ticket->add([
                'name'      => __FUNCTION__,
                'content'   => __FUNCTION__,
                'users_id'  => $_SESSION['glpiID'] + 1, // Not current user
                '_skip_auto_assign' => true,
                'entities_id' => $this->getTestRootEntity(true),
            ])
        );

        $dropdown_params = [
            'itemtype' => Ticket::class,
            'entity_restrict' => -1,
            'page_limit' => 1000,
        ];
        $idor = Session::getNewIDORToken(Ticket::class, $dropdown_params);
        $values = \Dropdown::getDropdownValue($dropdown_params + ['_idor_token' => $idor], false);
        $this->assertGreaterThan(1, count($values['results']));
        $this->assertTrue($fn_dropdown_has_id($values['results'], $not_my_tickets_id));

        // Remove permission to see all tickets
        $_SESSION['glpiactiveprofile']['ticket'] = READ;
        $idor = Session::getNewIDORToken(Ticket::class, $dropdown_params);
        $values = \Dropdown::getDropdownValue($dropdown_params + ['_idor_token' => $idor], false);
        $this->assertGreaterThan(1, count($values['results']));
        $this->assertFalse($fn_dropdown_has_id($values['results'], $not_my_tickets_id));

        // Add user as requester
        $ticket_user = new Ticket_User();
        $ticket_user->add([
            'tickets_id' => $not_my_tickets_id,
            'users_id' => $_SESSION['glpiID'],
            'type' => CommonITILActor::REQUESTER,
        ]);
        $idor = Session::getNewIDORToken(Ticket::class, $dropdown_params);
        $values = \Dropdown::getDropdownValue($dropdown_params + ['_idor_token' => $idor], false);
        $this->assertGreaterThan(1, count($values['results']));
        $this->assertTrue($fn_dropdown_has_id($values['results'], $not_my_tickets_id));
    }

    public function testDropdownValueOrderedByIdForLinkSearch()
    {
        $this->login();

        // Names are chosen so that alphabetical order (Alpha, Mid, Zulu) differs
        // from creation/id order, to distinguish the two sorting strategies.
        $prefix = $this->getUniqueString();
        $entities_id = $this->getTestRootEntity(true);
        $first = $this->createItem(Ticket::class, [
            'name'        => "$prefix Zulu",
            'content'     => $prefix,
            'entities_id' => $entities_id,
        ]);
        $second = $this->createItem(Ticket::class, [
            'name'        => "$prefix Alpha",
            'content'     => $prefix,
            'entities_id' => $entities_id,
        ]);
        $third = $this->createItem(Ticket::class, [
            'name'        => "$prefix Mid",
            'content'     => $prefix,
            'entities_id' => $entities_id,
        ]);

        $dropdown_params = [
            'itemtype'         => Ticket::class,
            'searchText'       => $prefix,
            'entity_restrict'  => $entities_id,
            'page_limit'       => 10,
        ];
        $idor = Session::getNewIDORToken(Ticket::class, $dropdown_params);
        $values = \Dropdown::getDropdownValue($dropdown_params + ['_idor_token' => $idor], false);

        $found_ids = array_column($values['results'], 'id');
        // Only the 3 tickets created above are expected, sorted by id descending
        // (most recent first), not alphabetically by name.
        $this->assertEquals(
            [$third->getID(), $second->getID(), $first->getID()],
            $found_ids
        );
    }

    public function testGetCommonCriteria()
    {
        global $DB;

        $this->login('tech', 'tech');

        $item = new \Project();
        $item->add([
            'name' => $this->getUniqueString(),
        ]);
        $this->assertFalse($item->isNewItem());

        // Find tickets already in the entity
        $request = Ticket::getCommonCriteria();
        $request['WHERE'] = $this->callPrivateMethod(new Ticket(), 'getListForItemRestrict', $item);
        $request['WHERE'] = $request['WHERE'] + getEntitiesRestrictCriteria(Ticket::getTable());
        $result = $DB->request($request);
        $existing_tickets = $result->count();

        // Create a ticket with no actor and a valdiator
        $ticket = new Ticket();
        $ticket->add([
            'name'      => __FUNCTION__,
            'content'   => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
            'users_id_recipient' => getItemByTypeName(User::class, 'tech', true),
        ]);
        $this->assertFalse($ticket->isNewItem());

        $item_ticket = new \Item_Ticket();
        $item_ticket->add([
            'tickets_id' => $ticket->getID(),
            'itemtype' => $item->getType(),
            'items_id' => $item->getID(),
        ]);
        $this->assertFalse($item_ticket->isNewItem());

        $user = new Ticket_User();
        $users = $user->find([
            'tickets_id' => $ticket->getID(),
        ]);
        $this->assertCount(0, $users);

        $this->login('post-only', 'postonly');
        $_SESSION['glpiactiveprofile'][TicketValidation::$rightname] = TicketValidation::VALIDATEINCIDENT + TicketValidation::VALIDATEREQUEST;

        // Check the ticket is not found
        $request['WHERE'] = $this->callPrivateMethod(new Ticket(), 'getListForItemRestrict', $item);
        $request['WHERE'] = $request['WHERE'] + getEntitiesRestrictCriteria(Ticket::getTable());
        $result = $DB->request($request);
        $this->assertEquals($existing_tickets, $result->count());

        $ticket_validation = new TicketValidation();
        $ticket_validation->add([
            'tickets_id'        => $ticket->getID(),
            'entities_id'       => $ticket->fields['entities_id'],
            'itemtype_target'   => User::class,
            'items_id_target'   => Session::getLoginUserID(),
            'timeline_position' => 1,
        ]);
        $this->assertFalse($ticket_validation->isNewItem());

        // Check the ticket under valdiation is found
        $result = $DB->request($request);
        $this->assertEquals($existing_tickets + 1, $result->count());
    }

    public function testComputeDefaultValuesForAdd(): void
    {
        // OK : Inputs dates are good (no modification expected)
        $this->createItem('Ticket', [
            'name'          => __FUNCTION__,
            'content'       => __FUNCTION__,
            'status'        => CommonITILObject::CLOSED,
            'date_creation' => '2024-01-11 09:00:00',
            'date'          => '2024-01-12 09:00:00',
            'solvedate'     => '2024-01-13 09:00:00',
            'date_mod'      => '2024-01-14 09:00:00',
            'closedate'     => '2024-01-15 09:00:00',
        ]);

        // OK : All inputs dates are equal (no modification expected)
        $this->createItem('Ticket', [
            'name'          => __FUNCTION__,
            'content'       => __FUNCTION__,
            'status'        => CommonITILObject::CLOSED,
            'date_creation' => '2024-01-11 09:00:00',
            'date'          => '2024-01-11 09:00:00',
            'solvedate'     => '2024-01-11 09:00:00',
            'date_mod'      => '2024-01-11 09:00:00',
            'closedate'     => '2024-01-11 09:00:00',
        ]);

        // NOK : Bad inputs dates -> fixed durring add
        $input = [
            'name'          => __FUNCTION__,
            'content'       => __FUNCTION__,
            'status'        => CommonITILObject::CLOSED,
            'date_creation' => '2024-01-11 09:00:00',
            'date'          => '2024-01-12 09:00:00',
            'solvedate'     => '2024-01-11 09:00:00',
            'date_mod'      => '2024-01-11 09:00:00',
            'closedate'     => '2024-01-11 09:00:00',
        ];
        $expected = $input;
        $expected['solvedate'] = $input['date'];
        $expected['closedate'] = $input['date'];

        $ticket = new Ticket();
        $id = $ticket->add($input);
        $this->assertGreaterThan(0, $id);
        $this->checkInput($ticket, $id, $expected);
    }

    public static function isCategoryValidProvider(): array
    {
        $ent0 = getItemByTypeName('Entity', '_test_root_entity', true);
        $ent1 = getItemByTypeName('Entity', '_test_child_1', true);

        return [
            [
                'category_fields' => [
                    'name' => 'category_root_entity_recursive',
                    'entities_id' => $ent0,
                    'is_recursive' => 1,
                ],
                'input' => [
                    'entities_id'       => $ent0,
                    'type'              => Ticket::INCIDENT_TYPE,
                ],
                'expected' => true,
            ],
            [
                'category_fields' => [
                    'name' => 'category_root_entity_recursive',
                    'entities_id' => $ent0,
                    'is_recursive' => 1,
                ],
                'input' => [
                    'entities_id'       => $ent1,
                    'type'              => Ticket::INCIDENT_TYPE,
                ],
                'expected' => true,
            ],
            [
                'category_fields' => [
                    'name' => 'category_root_entity_no_recursive',
                    'entities_id' => $ent0,
                    'is_recursive' => 0,
                ],
                'input' => [
                    'entities_id'       => $ent0,
                    'type'              => Ticket::INCIDENT_TYPE,
                ],
                'expected' => true,
            ],
            [
                'category_fields' => [
                    'name' => 'category_root_entity_no_recursive',
                    'entities_id' => $ent0,
                    'is_recursive' => 0,
                ],
                'input' => [
                    'entities_id'       => $ent1,
                    'type'              => Ticket::INCIDENT_TYPE,
                ],
                'expected' => false,
            ],
            [
                'category_fields' => [
                    'name' => 'category_child_entity',
                    'entities_id' => $ent1,
                ],
                'input' => [
                    'entities_id'       => $ent0,
                    'type'              => Ticket::INCIDENT_TYPE,
                ],
                'expected' => false,
            ],
            [
                'category_fields' => [
                    'name' => 'category_child_entity',
                    'entities_id' => $ent1,
                ],
                'input' => [
                    'entities_id'       => $ent1,
                    'type'              => Ticket::INCIDENT_TYPE,
                ],
                'expected' => true,
            ],
            [
                'category_fields' => [
                    'name' => 'category_no_request',
                    'entities_id' => $ent0,
                    'is_recursive' => 1,
                    'is_request' => 0,
                ],
                'input' => [
                    'entities_id'       => $ent0,
                    'type'              => Ticket::INCIDENT_TYPE,
                ],
                'expected' => true,
            ],
            [
                'category_fields' => [
                    'name' => 'category_no_request',
                    'entities_id' => $ent0,
                    'is_recursive' => 1,
                    'is_request' => 0,
                ],
                'input' => [
                    'entities_id'       => $ent0,
                    'type'              => Ticket::DEMAND_TYPE,
                ],
                'expected' => false,
            ],
            [
                'category_fields' => [
                    'name' => 'category_no_incident',
                    'entities_id' => $ent0,
                    'is_recursive' => 1,
                    'is_incident' => 0,
                ],
                'input' => [
                    'entities_id'       => $ent0,
                    'type'              => Ticket::INCIDENT_TYPE,
                ],
                'expected' => false,
            ],
            [
                'category_fields' => [
                    'name' => 'category_no_incident',
                    'entities_id' => $ent0,
                    'is_recursive' => 1,
                    'is_incident' => 0,
                ],
                'input' => [
                    'entities_id'       => $ent0,
                    'type'              => Ticket::DEMAND_TYPE,
                ],
                'expected' => true,
            ],
        ];
    }

    #[DataProvider('isCategoryValidProvider')]
    public function testIsCategoryValid(array $category_fields, array $input, bool $expected): void
    {
        $category = $this->createItem('ITILCategory', $category_fields);
        $input['itilcategories_id'] = $category->getID();
        $this->assertSame($expected, Ticket::isCategoryValid($input));
    }

    public function testCanAssign()
    {
        $this->login();

        $ticket = new Ticket();
        $tickets_id = $ticket->add([
            'name' => __FUNCTION__,
            'content' => __FUNCTION__,
            '_skip_auto_assign' => true,
            '_actors' => [
                'assign' => [
                    [
                        'itemtype'  => 'User',
                        'items_id'  => getItemByTypeName('User', 'tech', true),
                        'use_notification' => 0,
                        'alternative_email' => '',
                    ],
                ],
            ],
        ]);
        $this->assertGreaterThan(0, $tickets_id);
        $ticket->loadActors();
        $this->assertEquals(1, $ticket->countUsers(CommonITILActor::ASSIGN));

        // Assigning technician during creation of closed ticket should work
        $tickets_id = $ticket->add([
            'name' => __FUNCTION__,
            'content' => __FUNCTION__,
            'status' => CommonITILObject::CLOSED,
            '_actors' => [
                'assign' => [
                    [
                        'itemtype'  => 'User',
                        'items_id'  => getItemByTypeName('User', 'tech', true),
                        'use_notification' => 0,
                        'alternative_email' => '',
                    ],
                ],
            ],
            '_skip_auto_assign' => true,
        ]);
        $this->assertGreaterThan(0, $tickets_id);
        $ticket->loadActors();
        $this->assertEquals(1, $ticket->countUsers(CommonITILActor::ASSIGN));
        $this->assertEquals(CommonITILObject::CLOSED, $ticket->fields['status']);

        // Assigning technician in same update as closing should work
        $tickets_id = $ticket->add([
            'name' => __FUNCTION__,
            'content' => __FUNCTION__,
            '_skip_auto_assign' => true,
        ]);
        $this->assertGreaterThan(0, $tickets_id);
        $ticket->loadActors();
        $this->assertEquals(0, $ticket->countUsers(CommonITILActor::ASSIGN));
        $ticket->update([
            'id' => $tickets_id,
            'status' => CommonITILObject::CLOSED,
            '_actors' => [
                'assign' => [
                    [
                        'itemtype'  => 'User',
                        'items_id'  => getItemByTypeName('User', 'tech', true),
                        'use_notification' => 0,
                        'alternative_email' => '',
                    ],
                ],
            ],
        ]);
        $ticket->loadActors();
        $this->assertEquals(1, $ticket->countUsers(CommonITILActor::ASSIGN));
        $this->assertEquals(CommonITILObject::CLOSED, $ticket->fields['status']);

        // Assigning technician after ticket is already closed should be blocked
        $tickets_id = $ticket->add([
            'name' => __FUNCTION__,
            'content' => __FUNCTION__,
            'status' => CommonITILObject::CLOSED,
            '_skip_auto_assign' => true,
        ]);
        $this->assertGreaterThan(0, $tickets_id);
        $ticket->loadActors();
        $this->assertEquals(0, $ticket->countUsers(CommonITILActor::ASSIGN));
        $this->assertFalse($ticket->update([
            'id' => $tickets_id,
            '_actors' => [
                'assign' => [
                    [
                        'itemtype'  => 'User',
                        'items_id'  => getItemByTypeName('User', 'tech', true),
                        'use_notification' => 0,
                        'alternative_email' => '',
                    ],
                ],
            ],
        ]));
        $ticket->loadActors();
        $this->assertEquals(0, $ticket->countUsers(CommonITILActor::ASSIGN));
    }

    public function testDoNotComputeStatusFollowup()
    {
        $this->login('glpi', 'glpi');

        $user1 = new User();
        $user1->getFromDBbyName('glpi');
        $this->assertGreaterThan(0, $user1->getID());

        $user2 = new User();
        $user2->getFromDBbyName('tech');
        $this->assertGreaterThan(0, $user2->getID());

        $ticket = new Ticket();
        // Create ticket with two actors (requester and technician)
        $tickets_id = $ticket->add([
            'name' => __FUNCTION__,
            'content' => __FUNCTION__,
            'status' => CommonITILObject::WAITING,
            '_actors' => [
                'requester' => [
                    [
                        'items_id' => $user1->getID(),
                        'itemtype' => 'User',
                    ],
                ],
                'assign' => [
                    [
                        'items_id' => $user2->getID(),
                        'itemtype' => 'User',
                    ],
                ],
            ],
        ]);
        $this->assertGreaterThan(0, $tickets_id);

        $this->createItem('ITILFollowup', [
            'itemtype'               => $ticket::getType(),
            'items_id'               => $tickets_id,
            'content'                => 'do not compute status followup content',
            'date'                   => '2015-01-01 00:00:00',
            '_do_not_compute_status' => 1,
        ]);

        $ticket = new Ticket();
        $ticket->getFromDB($tickets_id);

        $this->assertEquals(CommonITILObject::WAITING, $ticket->fields['status']);

        $this->createItem('ITILFollowup', [
            'itemtype'               => $ticket::getType(),
            'items_id'               => $tickets_id,
            'content'                => 'simple followup content',
            'date'                   => '2015-01-01 00:00:00',
        ]);

        $ticket = new Ticket();
        $ticket->getFromDB($tickets_id);

        $this->assertEquals(CommonITILObject::ASSIGNED, $ticket->fields['status']);
    }

    public function testTechniciansDontSeeSolvedTicketsByDefault(): void
    {
        // Make sure the tested profile does not have the right to see all the
        // tickets to increase the test fidelity.
        $technician_profile = getItemByTypeName(Profile::class, 'Technician', true);
        $right = new ProfileRight();
        $right->getFromDBByCrit([
            'profiles_id' => $technician_profile,
            'name'        => Ticket::$rightname,
        ]);
        $this->updateItem(ProfileRight::class, $right->getID(), [
            'rights' => $right->fields['rights'] & ~Ticket::READALL,
        ]);

        // Need to login before creating the tickets to make sure they will be visible for our user.
        $this->login('tech', 'tech');

        // Arrange: create 3 open tickets and 2 solved.
        $entity_id = $this->getTestRootEntity(true);
        $to_create = [
            __FUNCTION__ . ' 1' => CommonITILObject::INCOMING,
            __FUNCTION__ . ' 2' => CommonITILObject::INCOMING,
            __FUNCTION__ . ' 3' => CommonITILObject::INCOMING,
            __FUNCTION__ . ' 4' => CommonITILObject::SOLVED,
            __FUNCTION__ . ' 5' => CommonITILObject::SOLVED,
        ];
        foreach ($to_create as $name => $status) {
            $this->createItem(Ticket::class, [
                'name'        => $name,
                'content'     => '...',
                'status'      => $status,
                'entities_id' => $entity_id,
            ]);
        }

        // Act: login as "tech" and get tickets using the default search request
        $criteria = Ticket::getDefaultSearchRequest();
        $results = Search::getDatas(Ticket::class, $criteria);
        $count = 0;
        foreach ($results['data']['rows'] as $item) {
            if (str_starts_with($item['raw']['ITEM_Ticket_1'], __FUNCTION__)) {
                $count++;
            }
        }

        // Assert: only the non solved tickets should be found.
        $this->assertEquals(3, $count);
    }

    public function testHelpdeskUsersCanSeeSolvedTicketsByDefault(): void
    {
        // Need to login before creating the tickets to make sure they will be visible for our user.
        $this->login('post-only', 'postonly');

        // Arrange: create 3 open tickets, 2 solved and 1 closed.
        $entity_id = $this->getTestRootEntity(true);
        $to_create = [
            'Ticket 1' => CommonITILObject::INCOMING,
            'Ticket 2' => CommonITILObject::INCOMING,
            'Ticket 3' => CommonITILObject::INCOMING,
            'Ticket 4' => CommonITILObject::SOLVED,
            'Ticket 5' => CommonITILObject::SOLVED,
            'Ticket 6' => CommonITILObject::CLOSED,
        ];
        foreach ($to_create as $name => $status) {
            $this->createItem(Ticket::class, [
                'name'        => $name,
                'content'     => '...',
                'status'      => $status,
                'entities_id' => $entity_id,
            ]);
        }

        // Act: Get tickets using the default search request
        $criteria = Ticket::getDefaultSearchRequest();
        $results = Search::getDatas(Ticket::class, $criteria);

        // Assert: only the non closed tickets should be found.
        $this->assertEquals(5, $results['data']['totalcount']);
    }

    public function testConditionalSearchOptions()
    {
        $this->login();
        $this->assertArrayHasKey('111', SearchOption::getCleanedOptions(Ticket::class));

        $this->login('post-only', 'postonly');
        SearchOption::clearSearchOptionCache(Ticket::class);
        $this->assertArrayNotHasKey('111', SearchOption::getCleanedOptions(Ticket::class));
    }

    public function testShowSubForm(): void
    {
        // Arrange: create a ticket
        $ticket = $this->createItem(Ticket::class, [
            'name' => 'My ticket',
            'content' => 'My content',
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);

        // Act: render sub form for this ticket
        $this->login();
        ob_start();
        Ticket::showSubForm($ticket, $ticket->getId(), [
            // Note: these parameters are ugly (ticket is both the target and
            // the parent somehow) but this is how its called from the actual
            // front files so we need to replicate it.
            'parent' => $ticket,
            'tickets_id' => $ticket->getID(),
        ]);
        $html = ob_get_clean();

        // Assert: make sure some html was generated
        $crawler = new Crawler($html);
        $this->assertCount(1, $crawler->filter('input[name="name"]'));
        $this->assertCount(1, $crawler->filter('textarea[name="content"]'));
    }

    public static function canAddDocumentProvider(): iterable
    {
        yield [
            'profilerights' => [
                'followup' => 0,
                'ticket'   => 0,
                'document' => 0,
            ],
            'expected' => false,
        ];

        yield [
            'profilerights' => [
                'followup' => ITILFollowup::ADDMY,
                'ticket'   => 0,
                'document' => 0,
            ],
            'expected' => true,
        ];

        yield [
            'profilerights' => [
                'followup' => 0,
                'ticket'   => UPDATE,
                'document' => 0,
            ],
            'expected' => false,
        ];

        yield [
            'profilerights' => [
                'followup' => 0,
                'ticket'   => 0,
                'document' => CREATE,
            ],
            'expected' => false,
        ];

        yield [
            'profilerights' => [
                'followup' => ITILFollowup::ADDMY,
                'ticket'   => UPDATE,
                'document' => 0,
            ],
            'expected' => true,
        ];

        yield [
            'profilerights' => [
                'followup' => ITILFollowup::ADDMY,
                'ticket'   => 0,
                'document' => CREATE,
            ],
            'expected' => true,
        ];

        yield [
            'profilerights' => [
                'followup' => 0,
                'ticket'   => CREATE,
                'document' => CREATE,
            ],
            'expected' => false,
        ];
    }

    #[DataProvider('canAddDocumentProvider')]
    public function testCanAddDocument(array $profilerights, bool $expected): void
    {
        global $DB;

        foreach ($profilerights as $right => $value) {
            $this->assertTrue($DB->update(
                'glpi_profilerights',
                ['rights' => $value],
                [
                    'profiles_id'  => 4,
                    'name'         => $right,
                ]
            ));
        }

        $this->login();

        $ticket = $this->createItem(Ticket::class, [
            'name' => 'Ticket Test',
            'content' => 'Ticket content',
            '_actors' => [
                'requester' => [
                    [
                        'itemtype'  => 'User',
                        'items_id'  => Session::getLoginUserID(),
                    ],
                ],
            ],
        ]);

        $input = ['itemtype' => Ticket::class, 'items_id' => $ticket->getID()];
        $doc = new \Document();
        $this->assertEquals($expected, $doc->can(-1, CREATE, $input));
    }

    /**
     * date & date_creation field initial value test
     *
     * - use the current time is not set
     * - use the value provided otherwise
     *
     * date field can be changed in front office
     * date_creation cannot be changed in front office, it is not supposed to be changed.
     */
    public function testDateFieldsInitialValues(): void
    {
        // test 1 : date & date_creation field is not set : current time is used
        $now = $this->setCurrentTime('2023-11-27 02:11:44');
        $ticket = $this->createTicket();

        $this->assertEquals($now->format('Y-m-d H:i:s'), $ticket->fields['date']);
        $this->assertEquals($now->format('Y-m-d H:i:s'), $ticket->fields['date_creation']);

        // test 2 : date & date_creation set : provided values used
        $provided_date = '2023-11-27 10:00:00';
        $ticket = $this->createTicket(['date' => $provided_date, 'date_creation' => $provided_date]);
        $this->assertEquals($provided_date, $ticket->fields['date']);
        $this->assertEquals($provided_date, $ticket->fields['date_creation']);
    }

    public function testRequesterHaveDoubleSolvedTicketNotification()
    {
        global $CFG_GLPI;
        $CFG_GLPI['use_notifications'] = 1;
        $CFG_GLPI['notifications_mailing'] = 1;

        $this->login('glpi', 'glpi');

        $user = getItemByTypeName(User::class, 'tech');

        $itilsolution_template = $this->createItem(
            \SolutionTemplate::class,
            [
                'entities_id' => 0,
                'name' => 'ITILsolution Template',
                'content' => 'ITILsolution Content',
            ]
        );

        $rule = $this->createItem(
            Rule::class,
            [
                'entities_id' => 0,
                'name' => 'Rule name',
                'sub_type' => 'RuleTicket',
                'match' => 'AND',
                'is_active' => 1,
                'condition' => 3,
            ]
        );

        $this->createItem(\RuleAction::class, [
            'rules_id' => $rule->getID(),
            'action_type' => 'assign',
            'field' => 'solution_template',
            'value' => $itilsolution_template->getID(),
        ]);

        $this->createItem(\RuleCriteria::class, [
            'rules_id' => $rule->getID(),
            'criteria' => 'name',
            'condition' => Rule::PATTERN_CONTAIN,
            'pattern' => 'ITILsolution',
        ]);

        $this->createItem(UserEmail::class, [
            'users_id' => $user->getID(),
            'is_default' => 1,
            'email' => 'tech@tech.tech',
        ]);

        //Test Notification for solved ticket with solution template rule at creation
        $ticket = $this->createItem(
            Ticket::class,
            [
                'name'        => 'ITILsolution Title',
                'content'     => 'content',
                'entities_id' => 0,
                '_actors'     => [
                    'requester' => [
                        ['itemtype' => 'User', 'items_id' => $user->getID(), 'use_notification' => 1],
                    ],
                ],
            ]
        );

        $queue = new \QueuedNotification();
        $this->assertTrue($queue->getFromDBByCrit([
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'event' => 'solved',
            'mode' => 'mailing',
            'recipientname' => 'tech',
        ]));

        $this->assertTrue($queue->delete(['id' => $queue->getID()], true));

        $solution = new ITILSolution();
        $this->assertTrue($solution->getFromDBByCrit([
            'items_id' => $ticket->getID(),
            'itemtype' => Ticket::class,
            'status'   => 2,
        ]));

        // Test Notification for solved ticket with solution template rule at update
        $this->updateItem(
            ITILSolution::class,
            $solution->getID(),
            [
                'status' => 3,
            ],
        );

        $this->updateItem(
            Ticket::class,
            $ticket->getID(),
            [
                'name'        => 'ITILsolution',
                'status'      => CommonITILObject::ASSIGNED,
            ],
            ['status']
        );

        $this->assertTrue($queue->getFromDBByCrit([
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'event' => 'solved',
            'mode' => 'mailing',
            'recipientname' => 'tech',
        ]));

        $this->assertTrue($queue->delete(['id' => $queue->getID()], true));

        $this->updateItem(
            Ticket::class,
            $ticket->getID(),
            [
                'status'      => CommonITILObject::ASSIGNED,
            ],
            ['status']
        );
        $solution = new ITILSolution();
        $this->createItem(
            ITILSolution::class,
            [
                'items_id' => $ticket->getID(),
                'itemtype' => Ticket::class,
                'content' => 'ITILsolution Content',
                'status' => 2,
            ]
        );

        $this->assertTrue($queue->getFromDBByCrit([
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'event' => 'solved',
            'mode' => 'mailing',
            'recipientname' => 'tech',
        ]));
    }

    public function testShowCentralListSurvey()
    {
        global $DB, $GLPI_CACHE;

        $this->login();

        $DB->insert('glpi_tickets', [
            'name' => __FUNCTION__ . ' old',
            'content' => '',
            'users_id_recipient' => Session::getLoginUserID(),
            'entities_id' => getItemByTypeName('Entity', '_test_child_1', true),
            'status' => CommonITILObject::CLOSED,
            'closedate' => date('Y-m-d', \Safe\strtotime(Session::getCurrentTime() . ' - 181 days')),
        ]);
        $this->assertNotFalse($DB->insert('glpi_ticketsatisfactions', [
            'tickets_id' => $DB->insertId(),
            'date_begin' => date('Y-m-d', \Safe\strtotime(Session::getCurrentTime() . ' - 181 days')),
        ]));
        $DB->insert('glpi_tickets', [
            'name' => __FUNCTION__ . ' 1',
            'content' => '',
            'users_id_recipient' => Session::getLoginUserID(),
            'entities_id' => getItemByTypeName('Entity', '_test_child_1', true),
            'status' => CommonITILObject::CLOSED,
            'closedate' => date('Y-m-d', \Safe\strtotime(Session::getCurrentTime() . ' - 10 days')),
        ]);
        $this->assertNotFalse($DB->insert('glpi_ticketsatisfactions', [
            'tickets_id' => $DB->insertId(),
            'date_begin' => date('Y-m-d', \Safe\strtotime(Session::getCurrentTime() . ' - 10 days')),
        ]));
        $DB->insert('glpi_tickets', [
            'name' => __FUNCTION__ . ' 2',
            'content' => '',
            'users_id_recipient' => Session::getLoginUserID(),
            'entities_id' => getItemByTypeName('Entity', '_test_child_1', true),
            'status' => CommonITILObject::CLOSED,
            'closedate' => date('Y-m-d', \Safe\strtotime(Session::getCurrentTime() . ' - 5 days')),
        ]);
        $this->assertNotFalse($DB->insert('glpi_ticketsatisfactions', [
            'tickets_id' => $DB->insertId(),
            'date_begin' => date('Y-m-d', \Safe\strtotime(Session::getCurrentTime() . ' - 5 days')),
        ]));

        $this->assertNotFalse($DB->update('glpi_entities', [
            'inquest_config' => Entity::CONFIG_PARENT,
        ], [
            'id' => getItemByTypeName('Entity', '_test_child_1', true),
        ]));
        $this->assertNotFalse($DB->update('glpi_entities', [
            'inquest_config' => 1,
            'inquest_duration' => 7,
        ], [
            'id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]));
        $GLPI_CACHE->clear();

        $result = Ticket::showCentralList(0, 'survey', false, false);
        $this->assertStringContainsString(__FUNCTION__ . ' 2', $result);
        $this->assertStringNotContainsString(__FUNCTION__ . ' 1', $result);
        $this->assertStringNotContainsString(__FUNCTION__ . ' old', $result);

        $DB->update('glpi_entities', [
            'inquest_duration' => 11,
        ], [
            'id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);
        $GLPI_CACHE->clear();
        $result = Ticket::showCentralList(0, 'survey', false, false);

        $this->assertStringContainsString(__FUNCTION__ . ' 2', $result);
        $this->assertStringContainsString(__FUNCTION__ . ' 1', $result);
        $this->assertStringNotContainsString(__FUNCTION__ . ' old', $result);

        $DB->update('glpi_entities', [
            'inquest_duration' => 200,
        ], [
            'id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);
        $GLPI_CACHE->clear();
        $result = Ticket::showCentralList(0, 'survey', false, false);

        $this->assertStringContainsString(__FUNCTION__ . ' 2', $result);
        $this->assertStringContainsString(__FUNCTION__ . ' 1', $result);
        $this->assertStringNotContainsString(__FUNCTION__ . ' old', $result);
    }

    public function testShowListForItem(): void
    {
        $this->login('glpi', 'glpi');

        $user = getItemByTypeName(User::class, 'glpi');
        $normal = getItemByTypeName(User::class, 'normal');

        // Ticket not visible for normal user
        $ticket1_id = $this->createItem(
            Ticket::class,
            [
                'name'        => 'Test Ticket 1',
                'content'     => 'Test Ticket 1 Content',
                'entities_id' => 0,
                '_actors'     => [
                    'requester' => [
                        ['itemtype' => 'User', 'items_id' => $user->getID()],
                    ],
                ],
            ],
        )->getID();

        // Ticket visible for normal user
        $ticket2_id = $this->createItem(
            Ticket::class,
            [
                'name'        => 'Test Ticket 2',
                'content'     => 'Test Ticket 2 Content',
                'entities_id' => 0,
                '_actors'     => [
                    'requester' => [
                        ['itemtype' => 'User', 'items_id' => $user->getID()],
                    ],
                    'observer' => [
                        ['itemtype' => 'User', 'items_id' => $normal->getID()],
                    ],
                ],
            ],
        )->getID();

        $this->login('normal', 'normal');

        // Remove permission to see all tickets
        $_SESSION['glpiactiveprofile']['ticket'] = Ticket::READMY;

        ob_start();
        Ticket::showListForItem($user);
        $out = ob_get_clean();

        $crawler = new Crawler($out);
        $rows = $crawler->filter('table.table.table-hover > tbody > tr');

        $found = [];
        foreach ($rows as $row) {
            $cells = (new Crawler($row))->filter('td');
            if (!empty($cells->getNode(0))) {
                $ticket_id = trim($cells->getNode(0)->textContent);
                if (!empty($ticket_id)) {
                    $found[$ticket_id] = true;
                }
            }
        }
        $this->assertArrayNotHasKey($ticket1_id, $found);
        $this->assertArrayHasKey($ticket2_id, $found);
    }

    public function testHandleAddContracts()
    {
        $this->login();
        $contract_1 = $this->createItem(Contract::class, [
            'name' => 'Contract 1',
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $contract_2 = $this->createItem(Contract::class, [
            'name' => 'Contract 2',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $ticket = $this->createItem(Ticket::class, [
            'name' => 'Ticket with contracts',
            'content' => 'test',
            'entities_id' => $this->getTestRootEntity(true),
            '_contracts_id' => $contract_1->getID(),
        ]);
        $tc = new Ticket_Contract();
        $linked_contracts = array_values($tc->find(['tickets_id' => $ticket->getID()]));
        $this->assertCount(1, $linked_contracts);
        $this->assertEquals($contract_1->getID(), $linked_contracts[0]['contracts_id']);

        $ticket->update([
            'id' => $ticket->getID(),
            '_contracts_id' => $contract_2->getID(),
        ]);
        $linked_contracts = array_values($tc->find(['tickets_id' => $ticket->getID()]));
        $this->assertCount(2, $linked_contracts);
        $this->assertContains($contract_1->getID(), array_column($linked_contracts, 'contracts_id'));
        $this->assertContains($contract_2->getID(), array_column($linked_contracts, 'contracts_id'));
    }

    /**
     * Ensure that there is no error triggered when refusing solutions or reopening tickets
     * with a SLA assigned on a specific calendar.
     * @see https://github.com/glpi-project/glpi/pull/21337
     */
    public function testTicketUnsolveWithSLA()
    {
        $this->login();

        $entity_id = getItemByTypeName('Entity', '_test_root_entity', true);

        // Create a calendar with working hours from 8 a.m. to 7 p.m. Monday to Friday
        $calendar = $this->createItem(Calendar::class, ['name' => 'Calendar']);
        $this->createItems(CalendarSegment::class, [
            ['calendars_id' => $calendar->getID(), 'day' => 1, 'begin' => '08:00:00', 'end' => '18:00:00'],
            ['calendars_id' => $calendar->getID(), 'day' => 2, 'begin' => '08:00:00', 'end' => '18:00:00'],
            ['calendars_id' => $calendar->getID(), 'day' => 3, 'begin' => '08:00:00', 'end' => '18:00:00'],
            ['calendars_id' => $calendar->getID(), 'day' => 4, 'begin' => '08:00:00', 'end' => '18:00:00'],
            ['calendars_id' => $calendar->getID(), 'day' => 5, 'begin' => '08:00:00', 'end' => '18:00:00'],
        ]);

        // Create SLM/SLA
        $slm = $this->createItem(SLM::class, [
            'name'                => 'SLM',
            'entities_id'         => $entity_id,
            'is_recursive'        => true,
            'use_ticket_calendar' => false,
            'calendars_id'        => $calendar->getID(),
        ]);
        $sla = $this->createItem(SLA::class, [
            'name'                => 'SLA TTR',
            'entities_id'         => $entity_id,
            'is_recursive'        => true,
            'type'                => SLM::TTR,
            'number_time'         => 4,
            'calendars_id'        => $calendar->getID(),
            'definition_time'     => 'hour',
            'end_of_working_day'  => false,
            'slms_id'             => $slm->getID(),
            'use_ticket_calendar' => false,
        ]);

        // Create a ticket
        $ticket_creation_date = '2025-10-06 11:26:34';
        $this->setCurrentTime($ticket_creation_date); // be sure to be on monday
        $ticket = $this->createItem(
            Ticket::class,
            [
                'name'          => __FUNCTION__,
                'content'       => __FUNCTION__,
                'slas_id_ttr'   => $sla->getID(),
            ]
        );

        // Add a solution
        $solution_creation_date = '2025-10-07 09:12:48';
        $this->setCurrentTime($solution_creation_date); // add some time to consistent stats
        $solution = $this->createItem(
            ITILSolution::class,
            [
                'itemtype'  => Ticket::class,
                'items_id'  => $ticket->getID(),
                'content'   => __FUNCTION__,
            ]
        );

        // $time_between_ticket_creation_and_solution is the result of $calendar->getActiveTimeBetween($ticket_creation_date, $solution_creation_date);
        // testing the value using the calendar makes no sense, if it returns a wrong value, the test will pass without we can detect it.
        // value is a number of seconds
        $time_between_ticket_creation_and_solution = 27974;
        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertEquals(CommonITILObject::SOLVED, $ticket->fields['status']);
        $this->assertEquals($time_between_ticket_creation_and_solution, $ticket->fields['solve_delay_stat']);
        $this->assertEquals(0, $ticket->fields['close_delay_stat']);
        $this->assertTrue($solution->getFromDB($solution->getID()));
        $this->assertSame(CommonITILValidation::WAITING, $solution->fields['status']);

        // Refuse the solution
        $solution_rejetion_date = '2025-10-07 10:47:10';
        $this->setCurrentTime($solution_rejetion_date); // add some time to consistent stats
        $this->createItem(
            ITILFollowup::class,
            [
                'itemtype'      => Ticket::class,
                'items_id'      => $ticket->getID(),
                'add_reopen'    => '1',
                'content'       => __FUNCTION__,
            ],
            ['add_reopen']
        );

        $expected_waiting_time = 5662; // result of $calendar->getActiveTimeBetween($solution_creation_date, $solution_rejetion_date);
        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertEquals(CommonITILObject::INCOMING, $ticket->fields['status']);
        $this->assertEquals(0, $ticket->fields['solve_delay_stat']); // solution is rejected, so not solved, so no solve delay set
        $this->assertEquals(0, $ticket->fields['close_delay_stat']);
        $this->assertEquals(0, $ticket->fields['begin_waiting_date'], 'begin_waiting_date should be reset to 0.');
        $this->assertEquals($expected_waiting_time, $ticket->fields['waiting_duration'], 'Unexpected waiting_duration, it should be greater than 0.');
        $this->assertTrue($solution->getFromDB($solution->getID()));
        $this->assertSame(CommonITILValidation::REFUSED, $solution->fields['status']);

        // Close the ticket
        $ticket_closing_date = '2025-10-08 14:17:31';
        $this->setCurrentTime($ticket_closing_date); // add some time to consistent stats
        $this->updateItem(Ticket::class, $ticket->getID(), ['status' => CommonITILObject::CLOSED]);

        // solve delay is the time elapsed between ticket creation and it's solved/closed time. It excludes the time between solution proposal and rejection
        $expected_solve_delay = 76595; // result of $calendar->getActiveTimeBetween($ticket_creation_date, $ticket_closing_date) - $expected_waiting_time;
        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertEquals($expected_solve_delay, $ticket->fields['solve_delay_stat']);
        $this->assertEquals($expected_solve_delay, $ticket->fields['close_delay_stat']);
        $this->assertEquals($expected_waiting_time, $ticket->fields['waiting_duration'], 'Unexpected waiting_duration, it should be greater than 0 and unchanged.');
        $this->assertNull($ticket->fields['begin_waiting_date'], 'begin_waiting_date should be null, ticket is closed.');

        // Reopen the ticket
        $this->setCurrentTime('2025-10-08 14:24:05'); // add some time to consistent stats
        $this->createItem(
            ITILFollowup::class,
            [
                'itemtype'      => Ticket::class,
                'items_id'      => $ticket->getID(),
                'add_reopen'    => '1',
                'content'       => __FUNCTION__,
            ],
            ['add_reopen']
        );

        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertEquals(CommonITILObject::INCOMING, $ticket->fields['status']);
        $this->assertEquals(0, $ticket->fields['solve_delay_stat']);
        $this->assertEquals(0, $ticket->fields['close_delay_stat']);
        $this->assertEquals($expected_waiting_time, $ticket->fields['waiting_duration'], 'Unexpected waiting_duration, it should not be changed.');
        $this->assertNull($ticket->fields['begin_waiting_date']);
    }

    public function testSatisfactionSurveyIsDisplayedOnHelpdesk(): void
    {
        // Arrange: create a ticket with a satisfaction survey
        $this->login('post-only');
        $ticket = $this->createItem(Ticket::class, [
            'name'    => "My ticket",
            'content' => "My ticket content",
            'status'  => 6,
        ]);
        $this->createItem(TicketSatisfaction::class, [
            'tickets_id' => $ticket->getID(),
            'type' => CommonITILSatisfaction::TYPE_INTERNAL,
        ]);

        // Act: render ticket form
        ob_start();
        $ticket->showForm($ticket->getID());
        $html = ob_get_clean();

        // Assert: make sure the satisfaction form was rendered
        $crawler = new Crawler($html);
        $survey = $crawler->filter('[data-testid="survey"]');
        $this->assertNotEmpty($survey);
    }

    public function testTimelineDoesNotBreakFormLayout(): void
    {
        $this->login('post-only');
        $ticket = $this->createItem(Ticket::class, [
            'name'    => "My ticket",
            'content' => "My ticket content",
        ]);

        ob_start();
        $ticket->showForm($ticket->getID());
        $html = ob_get_clean();

        // An unbalanced tag in the timeline would push the right side out of the ITIL object row
        $crawler = new Crawler($html);
        $this->assertCount(1, $crawler->filter('.itil-object > .itil-right-side'));
    }

    public function testGetAssociatedDocuments(): void
    {
        global $DB;

        $this->login();

        $postonly_user = getItemByTypeName(User::class, 'post-only', false);

        $ticket = $this->createItem(Ticket::class, [
            'name' => 'Ticket with documents',
            'content' => 'test',
            'entities_id' => $this->getTestRootEntity(true),
            '_users_id_requester'       => '0',     // anonymous requester
            '_users_id_requester_notif' => [
                'use_notification'   => '1',
                'alternative_email'  => 'unknownuser@localhost.local',
            ],
            '_users_id_observer' => [$postonly_user->getID()], // post-only observer
        ]);

        // Create a document linked to the ticket
        $doc1 = $this->createItem(\Document::class, [
            'tickets_id'   => $ticket->getID(),
            'name'         => 'Doc 1: linked to ticket',
        ]);
        $this->createItem(\Document_Item::class, [
            'items_id'      => $ticket->getID(),
            'itemtype'      => 'Ticket',
            'documents_id'  => $doc1->getID(),
        ]);

        // Create a document linked to a followup of the ticket
        $followup = $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content' => 'Followup content',
        ]);
        $doc2 = $this->createItem(\Document::class, [
            'name' => 'Doc 2: linked to followup',
        ]);
        $this->createItem(\Document_Item::class, [
            'items_id'      => $followup->getID(),
            'itemtype'      => 'ITILFollowup',
            'documents_id'  => $doc2->getID(),
        ]);

        // Create a document linked to a private followup of the ticket
        $private_followup = $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content' => 'Private Followup content',
            'is_private' => 1,
        ]);
        $doc3 = $this->createItem(\Document::class, [
            'name' => 'Doc 3: linked to private followup',
        ]);
        $this->createItem(\Document_Item::class, [
            'items_id'      => $private_followup->getID(),
            'itemtype'      => 'ITILFollowup',
            'documents_id'  => $doc3->getID(),
        ]);

        // Current user can see all 3 documents
        $doc_crit = $ticket->getAssociatedDocumentsCriteria();
        $doc_crit[] = [
            'timeline_position' => ['>', CommonITILObject::NO_TIMELINE],
        ];
        $doc_items_iterator = $DB->request(
            [
                'SELECT' => ['documents_id'],
                'FROM' => \Document_Item::getTable(),
                'WHERE' => $doc_crit,
            ]
        );
        $found_docs = [];
        foreach ($doc_items_iterator as $doc_item) {
            $found_docs[] = $doc_item['documents_id'];
        }
        $this->assertContains($doc1->getID(), $found_docs);
        $this->assertContains($doc2->getID(), $found_docs);
        $this->assertContains($doc3->getID(), $found_docs);

        // Post-only user can't see document linked to private followup
        $doc_crit = $ticket->getAssociatedDocumentsCriteria(false, $postonly_user);
        $doc_crit[] = [
            'timeline_position' => ['>', CommonITILObject::NO_TIMELINE],
        ];
        $doc_items_iterator = $DB->request(
            [
                'SELECT' => ['documents_id'],
                'FROM' => \Document_Item::getTable(),
                'WHERE' => $doc_crit,
            ]
        );
        $found_docs = [];
        foreach ($doc_items_iterator as $doc_item) {
            $found_docs[] = $doc_item['documents_id'];
        }
        $this->assertContains($doc1->getID(), $found_docs);
        $this->assertContains($doc2->getID(), $found_docs);
        $this->assertNotContains($doc3->getID(), $found_docs);

        // Anonymous user can't see documents linked to private followups
        $doc_crit = $ticket->getAssociatedDocumentsCriteria(false, null, true);
        $doc_crit[] = [
            'timeline_position' => ['>', CommonITILObject::NO_TIMELINE],
        ];
        $doc_items_iterator = $DB->request(
            [
                'SELECT' => ['documents_id'],
                'FROM' => \Document_Item::getTable(),
                'WHERE' => $doc_crit,
            ]
        );
        $found_docs = [];
        foreach ($doc_items_iterator as $doc_item) {
            $found_docs[] = $doc_item['documents_id'];
        }
        $this->assertContains($doc1->getID(), $found_docs);
        $this->assertContains($doc2->getID(), $found_docs);
        $this->assertNotContains($doc3->getID(), $found_docs);
    }

    public function testgetRecipientUserID(): void
    {
        $ticket = new Ticket();
        $ticket_id = $ticket->add(
            [
                'name'        => 'ticket title',
                'content'     => 'a description',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                'users_id_recipient' => getItemByTypeName('User', 'normal', true),
            ]
        );
        $this->assertGreaterThan(0, $ticket_id);
        //reload and check
        $this->assertTrue($ticket->getFromDB($ticket_id));
        $this->assertSame(getItemByTypeName('User', 'normal', true), $ticket->getRecipientUserID());

        $ticket = new Ticket();
        $ticket_id = $ticket->add(
            [
                'name'        => 'ticket title',
                'content'     => 'a description',
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                'users_id_recipient' => 999999,
            ]
        );
        $this->assertGreaterThan(0, $ticket_id);
        //reload and check
        $this->assertTrue($ticket->getFromDB($ticket_id));
        $this->assertNull($ticket->getRecipientUserID());
    }

    /**
     * @return array<array<string, int|string>, bool>
     */
    public static function contentsProvider(): array
    {
        $std_input = [Ticket::getTemplateFormFieldName() => 1];
        $providers = [
            [
                'input' => $std_input,
                'success' => false,
            ],
            [
                'input' => $std_input + ['content' => 'sthing'],
                'success' => true,
            ],
        ];

        $ko_contents = [
            ' ', //one space
            '      ', //several spaces
            ' ', // one nbsp space
            '      ', // several nbsp space
            '        ', // space/nbsp space mix
        ];
        foreach ($ko_contents as $ko_content) {
            $providers[] = [
                'input' => $std_input + ['content' => '<p>' . $ko_content . '</p>'],
                'success' => false,
            ];
        }

        //check adding some content is OK
        foreach ($ko_contents as $ko_content) {
            $providers[] = [
                'input' => $std_input + ['content' => '<p>' . $ko_content . ' and any text, inclugind  some nbsp</p>'],
                'success' => true,
            ];
        }

        return $providers;
    }

    /**
     * @param array<array<string, int|string> $input
     */
    #[DataProvider('contentsProvider')]
    public function testMandatoryContent(array $input, bool $success): void
    {
        $this->login();

        $ticket = new Ticket();

        $result = $ticket->add($input);
        if ($success) {
            $this->assertNotFalse($result);
        } else {
            $this->assertFalse($result);
            $this->hasSessionMessages(ERROR, ['Mandatory fields are not filled. Please correct: Description']);
        }
    }

    /**
     * Test that validates the fix for TypeError when mandatory fields receive array input.
     */
    public static function mandatoryFieldsWithArrayInputProvider(): iterable
    {
        yield 'actor field with array value should not trigger TypeError' => [
            'input' => [
                Ticket::getTemplateFormFieldName() => 1,
                'name' => 'Test ticket',
                'content' => 'Valid content',
                '_users_id_requester' => ['_actors_350' => 350],
            ],
            'mandatory_field' => '_users_id_requester',
            'should_succeed' => true,
        ];

        yield 'content as empty paragraph with spaces should be rejected' => [
            'input' => [
                Ticket::getTemplateFormFieldName() => 1,
                'name' => 'Test ticket',
                'content' => '<p>   </p>',
            ],
            'mandatory_field' => 'content',
            'should_succeed' => false,
        ];

        yield 'content as empty paragraph with nbsp should be rejected' => [
            'input' => [
                Ticket::getTemplateFormFieldName() => 1,
                'name' => 'Test ticket',
                'content' => '<p> </p>',
            ],
            'mandatory_field' => 'content',
            'should_succeed' => false,
        ];

        yield 'content with actual text should succeed' => [
            'input' => [
                Ticket::getTemplateFormFieldName() => 1,
                'name' => 'Test ticket',
                'content' => '<p>Real content here</p>',
            ],
            'mandatory_field' => 'content',
            'should_succeed' => true,
        ];

        yield 'content with text followed by empty paragraph should succeed' => [
            'input' => [
                Ticket::getTemplateFormFieldName() => 1,
                'name' => 'Test ticket',
                'content' => '<p>Real content here</p><p> </p>',
            ],
            'mandatory_field' => 'content',
            'should_succeed' => true,
        ];

        yield 'content with empty paragraph followed by text should succeed' => [
            'input' => [
                Ticket::getTemplateFormFieldName() => 1,
                'name' => 'Test ticket',
                'content' => '<p> </p><p>Real content here</p>',
            ],
            'mandatory_field' => 'content',
            'should_succeed' => true,
        ];

        yield 'content with multiple empty paragraphs should be rejected' => [
            'input' => [
                Ticket::getTemplateFormFieldName() => 1,
                'name' => 'Test ticket',
                'content' => '<p> </p><p> </p>',
            ],
            'mandatory_field' => 'content',
            'should_succeed' => false,
        ];

        yield 'content with image only should succeed' => [
            'input' => [
                Ticket::getTemplateFormFieldName() => 1,
                'name' => 'Test ticket',
                'content' => '<img src="image.jpg" />',
            ],
            'mandatory_field' => 'content',
            'should_succeed' => true,
        ];

        yield 'content with image inside paragraph should succeed' => [
            'input' => [
                Ticket::getTemplateFormFieldName() => 1,
                'name' => 'Test ticket',
                'content' => '<p><img src="image.jpg" /></p>',
            ],
            'mandatory_field' => 'content',
            'should_succeed' => true,
        ];
    }

    #[DataProvider('mandatoryFieldsWithArrayInputProvider')]
    public function testMandatoryFieldsWithArrayInput(array $input, string $mandatory_field, bool $should_succeed): void
    {
        $this->login();

        $template = $this->createItem(TicketTemplate::class, [
            'name' => 'Test template with mandatory field: ' . $mandatory_field,
        ]);

        $search_option_id = match ($mandatory_field) {
            'content' => (new Ticket())->getSearchOptionIDByField('field', 'content', 'glpi_tickets'),
            '_users_id_requester' => 4,
            '_groups_id_requester' => 71,
            '_users_id_assign' => 5,
            '_groups_id_assign' => 8,
            '_users_id_observer' => 66,
            default => 0,
        };

        $this->createItem(TicketTemplateMandatoryField::class, [
            'tickettemplates_id' => $template->getID(),
            'num' => $search_option_id,
        ]);

        $input[Ticket::getTemplateFormFieldName()] = $template->getID();

        $ticket = new Ticket();
        $result = $ticket->add($input);

        if ($should_succeed) {
            $this->assertGreaterThan(0, $result, 'Ticket creation should succeed');
        } else {
            $this->assertFalse($result, 'Ticket creation should fail due to mandatory field validation');
            if ($mandatory_field === 'content') {
                $this->hasSessionMessages(ERROR, ['Mandatory fields are not filled. Please correct: Description']);
            } else {
                $this->hasSessionMessages(ERROR, ['Mandatory fields are not filled']);
            }
        }
    }

    /**
     * A ticket created without template input (e.g. from mailcollector) must store the template
     */
    public function testTemplateIsStoredOnAddWithoutTemplateInput(): void
    {
        $this->login();

        $entity_id = getItemByTypeName(Entity::class, '_test_root_entity', true);

        $template = $this->createItem(TicketTemplate::class, [
            'name' => 'Dedicated template',
        ]);
        $category = $this->createItem(ITILCategory::class, [
            'name'                        => 'Category with dedicated template',
            'entities_id'                 => $entity_id,
            'is_recursive'                => 1,
            'tickettemplates_id_incident' => $template->getID(),
            'tickettemplates_id_demand'   => $template->getID(),
        ]);

        $rule = $this->createItem(Rule::class, [
            'name'         => 'Set category with dedicated template',
            'match'        => 'AND',
            'is_active'    => 1,
            'sub_type'     => 'RuleTicket',
            'condition'    => \RuleTicket::ONADD,
            'entities_id'  => $entity_id,
            'is_recursive' => 1,
        ]);
        $this->createItem(\RuleCriteria::class, [
            'rules_id'  => $rule->getID(),
            'criteria'  => 'name',
            'condition' => Rule::PATTERN_CONTAIN,
            'pattern'   => 'dedicated template',
        ]);
        $this->createItem(\RuleAction::class, [
            'rules_id'    => $rule->getID(),
            'action_type' => 'assign',
            'field'       => 'itilcategories_id',
            'value'       => $category->getID(),
        ]);

        $ticket = $this->createItem(Ticket::class, [
            'name'         => 'Ticket with dedicated template',
            'content'      => 'content',
            'entities_id'  => $entity_id,
            '_auto_import' => 1,
        ], ['_auto_import']);
        $this->assertEquals($category->getID(), $ticket->fields['itilcategories_id']);
        $this->assertEquals($template->getID(), $ticket->fields['tickettemplates_id']);

        // Without category template, profile or entity template must not be stored
        $ticket = $this->createItem(Ticket::class, [
            'name'         => 'Ticket without category',
            'content'      => 'content',
            'entities_id'  => $entity_id,
            '_auto_import' => 1,
        ], ['_auto_import']);
        $this->assertEquals(0, $ticket->fields['itilcategories_id']);
        $this->assertEquals(0, $ticket->fields['tickettemplates_id']);
    }

    /**
     * A mandatory template field added to a ticket after a solution was already submitted
     * must not prevent that solution from being validated, nor the ticket from being closed.
     */
    public function testValidateSolutionNotBlockedByMandatoryTemplateFieldAddedAfterward(): void
    {
        $this->login();

        $entity = getItemByTypeName(Entity::class, '_test_root_entity');

        // Create a ticket with an empty category
        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket with empty category',
            'content'     => 'content',
            'entities_id' => $entity->getID(),
        ]);
        $this->assertEquals(0, (int) $ticket->fields['itilcategories_id']);

        // Add a solution, which is waiting for approval by default
        $solution = $this->createItem(ITILSolution::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => 'solution content',
        ]);
        $this->assertEquals(CommonITILValidation::WAITING, (int) $solution->fields['status']);
        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertEquals(Ticket::SOLVED, (int) $ticket->fields['status']);

        // Only now, add a ticket template with the category as a mandatory field,
        // and assign it to the ticket's entity
        $template = $this->createItem(TicketTemplate::class, [
            'name' => 'Template with mandatory category',
        ]);
        $mandatory_field = new TicketTemplateMandatoryField();
        $this->createItem(TicketTemplateMandatoryField::class, [
            'tickettemplates_id' => $template->getID(),
            'num'                => $mandatory_field->getFieldNum($template, 'Category'),
        ]);
        $this->updateItem(Entity::class, $entity->getID(), [
            'tickettemplates_id' => $template->getID(),
        ]);

        // Validate the solution
        $this->createItem(ITILFollowup::class, [
            'itemtype'  => Ticket::class,
            'items_id'  => $ticket->getID(),
            'add_close' => '1',
        ], ['add_close']);

        $this->assertTrue($solution->getFromDB($solution->getID()));
        $this->assertEquals(CommonITILValidation::ACCEPTED, (int) $solution->fields['status'], 'Solution should have been accepted');

        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertEquals(Ticket::CLOSED, (int) $ticket->fields['status'], 'Ticket should have been closed');
    }

    /**
     * Data provider for testGetAssociatedDocumentsWithoutActiveSession
     * Returns different scenarios with timeline items (followup/task/solution) with various visibility and user rights
     */
    public static function associatedDocumentsWithoutSessionProvider(): iterable
    {
        foreach ([Ticket::class, Change::class, \Problem::class] as $itil_itemtype) {

            yield [
                'parent_itil_itemtype' => $itil_itemtype,
                'timeline_item_type' => ITILFollowup::class,
                'is_private' => false,
                'test_user' => 'tech',
                'expected' => true,
            ];
            yield [
                'parent_itil_itemtype' => $itil_itemtype,
                'timeline_item_type' => ITILFollowup::class,
                'is_private' => true,
                'test_user' => 'tech',
                'expected' => true,
            ];
            yield [
                'parent_itil_itemtype' => $itil_itemtype,
                'timeline_item_type' => $itil_itemtype . 'Task',
                'is_private' => false,
                'test_user' => 'tech',
                'expected' => true,
            ];
            yield [
                'parent_itil_itemtype' => $itil_itemtype,
                'timeline_item_type' => $itil_itemtype . 'Task',
                'is_private' => true,
                'test_user' => 'tech',
                'expected' => true,
            ];
            yield [
                'parent_itil_itemtype' => $itil_itemtype,
                'timeline_item_type' => ITILSolution::class,
                'is_private' => false,
                'test_user' => 'tech',
                'expected' => true,
            ];
            if ($itil_itemtype !== \Problem::class) {
                yield [
                    'parent_itil_itemtype' => $itil_itemtype,
                    'timeline_item_type' => $itil_itemtype . 'Validation',
                    'is_private' => false,
                    'test_user' => 'tech',
                    'expected' => true,
                ];
                yield [
                    'parent_itil_itemtype' => $itil_itemtype,
                    'timeline_item_type' => $itil_itemtype . 'Validation',
                    'is_private' => true,
                    'test_user' => 'tech',
                    'expected' => true,
                ];
            }
        }
        // Tests for helpdesk user (post-only)
        yield [
            'parent_itil_itemtype' => Ticket::class,
            'timeline_item_type' => ITILFollowup::class,
            'is_private' => true,
            'test_user' => 'post-only',
            'expected' => false,
        ];
        yield [
            'parent_itil_itemtype' => Ticket::class,
            'timeline_item_type' => ITILFollowup::class,
            'is_private' => false,
            'test_user' => 'post-only',
            'expected' => true,
        ];
        yield [
            'parent_itil_itemtype' => Ticket::class,
            'timeline_item_type' => TicketTask::class,
            'is_private' => true,
            'test_user' => 'post-only',
            'expected' => false,
        ];
        yield [
            'parent_itil_itemtype' => Ticket::class,
            'timeline_item_type' => TicketTask::class,
            'is_private' => false,
            'test_user' => 'post-only',
            'expected' => true,
        ];

        // Tests for anonymous user (no GLPI account)
        yield [
            'parent_itil_itemtype' => Ticket::class,
            'timeline_item_type' => ITILFollowup::class,
            'is_private' => false,
            'test_user' => null, // anonymous
            'expected' => true,
        ];
        yield [
            'parent_itil_itemtype' => Ticket::class,
            'timeline_item_type' => ITILFollowup::class,
            'is_private' => true,
            'test_user' => null, // anonymous
            'expected' => false,
        ];
        yield [
            'parent_itil_itemtype' => Ticket::class,
            'timeline_item_type' => TicketTask::class,
            'is_private' => false,
            'test_user' => null, // anonymous
            'expected' => true,
        ];
        yield [
            'parent_itil_itemtype' => Ticket::class,
            'timeline_item_type' => TicketTask::class,
            'is_private' => true,
            'test_user' => null, // anonymous
            'expected' => false,
        ];
        yield [
            'parent_itil_itemtype' => Ticket::class,
            'timeline_item_type' => ITILSolution::class,
            'is_private' => false,
            'test_user' => null, // anonymous
            'expected' => true,
        ];
    }

    /**
     * Test that documents attached to followups, tasks and solutions are included
     * in notification emails, even when there is no active session (cron context).
     * Tests various scenarios with different timeline item types, visibility, and user rights.
     */
    #[DataProvider('associatedDocumentsWithoutSessionProvider')]
    public function testGetAssociatedDocumentsWithoutActiveSession(
        string $parent_itil_itemtype,
        string $timeline_item_type,
        bool $is_private,
        ?string $test_user,
        bool $expected
    ): void {
        global $DB;

        $this->login();

        // Get the test user (or anonymous)
        $user = $test_user !== null ? getItemByTypeName(User::class, $test_user, false) : null;
        $is_anonymous = ($test_user === null);

        $parent_item = $this->createItem($parent_itil_itemtype, [
            'name'               => 'ITIL Object test',
            'content'            => 'test',
            'entities_id'        => $this->getTestRootEntity(true),
            '_users_id_requester' => $is_anonymous ? 0 : $user->getID(),
        ]);

        // Create a document linked directly to the parent item (ticket/change/problem)
        $doc_ticket = $this->createItem(\Document::class, [
            'name' => 'Doc',
        ]);
        $this->createItem(\Document_Item::class, [
            'items_id'          => $parent_item->getID(),
            'itemtype'          => $parent_itil_itemtype,
            'documents_id'      => $doc_ticket->getID(),
            'timeline_position' => CommonITILObject::TIMELINE_LEFT,
        ]);

        // Create the timeline item with document
        $timeline_item = null;
        $doc_timeline = null;

        if ($timeline_item_type === ITILFollowup::class) {
            $timeline_item = $this->createItem(ITILFollowup::class, [
                'itemtype'   => $parent_itil_itemtype,
                'items_id'   => $parent_item->getID(),
                'content'    => 'Followup with document',
                'is_private' => $is_private ? 1 : 0,
            ]);
            $doc_timeline = $this->createItem(\Document::class, [
                'name' => 'Doc: linked to ' . ($is_private ? 'private' : 'public') . ' followup',
            ]);
        } elseif (strpos($timeline_item_type, 'Task') !== false) {
            $fk_field = strtolower(str_replace('\\', '', $parent_itil_itemtype)) . 's_id';
            $timeline_item = $this->createItem($timeline_item_type, [
                $fk_field    => $parent_item->getID(),
                'content'    => 'Task with document',
                'is_private' => $is_private ? 1 : 0,
            ]);
            $doc_timeline = $this->createItem(\Document::class, [
                'name' => 'Doc: linked to ' . ($is_private ? 'private' : 'public') . ' task',
            ]);
        } elseif ($timeline_item_type === ITILSolution::class) {
            $timeline_item = $this->createItem(ITILSolution::class, [
                'itemtype' => $parent_itil_itemtype,
                'items_id' => $parent_item->getID(),
                'content'  => 'Solution with document',
            ]);
            $doc_timeline = $this->createItem(\Document::class, [
                'name' => 'Doc: linked to solution',
            ]);
        } elseif (strpos($timeline_item_type, 'Validation') !== false) {
            $fk_field = strtolower(str_replace('\\', '', $parent_itil_itemtype)) . 's_id';
            $timeline_item = $this->createItem($timeline_item_type, [
                $fk_field            => $parent_item->getID(),
                'comment_submission' => 'Validation request with document',
                'itemtype_target'    => User::class,
                'items_id_target'    => $is_anonymous ? Session::getLoginUserID() : $user->getID(),
            ]);
            $doc_timeline = $this->createItem(\Document::class, [
                'name' => 'Doc: linked to ticket validation',
            ]);
        }

        // Link document to timeline item
        $this->createItem(\Document_Item::class, [
            'items_id'          => $timeline_item->getID(),
            'itemtype'          => $timeline_item_type,
            'documents_id'      => $doc_timeline->getID(),
            'timeline_position' => CommonITILObject::TIMELINE_LEFT,
        ]);

        // First verify with active session
        $doc_crit = $parent_item->getAssociatedDocumentsCriteria(false, $is_anonymous ? null : $user, $is_anonymous);
        $doc_items_iterator = $DB->request([
            'SELECT' => ['documents_id'],
            'FROM'   => \Document_Item::getTable(),
            'WHERE'  => $doc_crit,
        ]);
        $found_docs_with_session = [];
        foreach ($doc_items_iterator as $doc_item) {
            $found_docs_with_session[] = $doc_item['documents_id'];
        }

        // Document linked to parent item (ticket/change/problem)
        $this->assertContains(
            $doc_ticket->getID(),
            $found_docs_with_session,
        );

        // Check timeline document visibility with session
        if ($expected) {
            $this->assertContains(
                $doc_timeline->getID(),
                $found_docs_with_session,
            );
        } else {
            $this->assertNotContains(
                $doc_timeline->getID(),
                $found_docs_with_session,
            );
        }

        // Simulate cron context: logout to clear session rights
        Session::destroy();
        $_SESSION['glpiactiveprofile'] = [];

        // Reload parent item from DB
        $parent_item->getFromDB($parent_item->getID());

        // Test that documents visibility is consistent without session
        $doc_crit = $parent_item->getAssociatedDocumentsCriteria(false, $is_anonymous ? null : $user, $is_anonymous);
        $doc_items_iterator = $DB->request([
            'SELECT' => ['documents_id'],
            'FROM'   => \Document_Item::getTable(),
            'WHERE'  => $doc_crit,
        ]);
        $found_docs_without_session = [];
        foreach ($doc_items_iterator as $doc_item) {
            $found_docs_without_session[] = $doc_item['documents_id'];
        }

        // Document linked to parent item (ticket/change/problem)
        $this->assertContains(
            $doc_ticket->getID(),
            $found_docs_without_session,
        );

        // Check timeline document visibility without session
        if ($expected) {
            $this->assertContains(
                $doc_timeline->getID(),
                $found_docs_without_session,
            );
        } else {
            $this->assertNotContains(
                $doc_timeline->getID(),
                $found_docs_without_session,
            );
        }
    }
    public function testUpdateActorsDisabledOrDeleted(): void
    {
        $this->login();

        // Disabled user as requester
        $user_id = $this->createItem(User::class, [
            'name' => $this->getUniqueString(),
            'is_active' => 0,
        ])->getID();

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket for disabled user',
            'content'     => 'test',
            'entities_id' => $this->getTestRootEntity(true),
            '_users_id_requester' => $user_id,
        ]);

        $this->checkActors($ticket, []);

        // Deleted user as requester
        $user_id = $this->createItem(User::class, [
            'name' => $this->getUniqueString(),
            'is_deleted' => 1,
        ])->getID();

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket for deleted user',
            'content'     => 'test',
            'entities_id' => $this->getTestRootEntity(true),
            '_users_id_requester' => $user_id,
        ]);

        $this->checkActors($ticket, []);
    }

    /**
     * @return iterable
     */
    public static function delActorNotificationProvider(): iterable
    {
        yield [
            'role'            => CommonITILActor::REQUESTER,
            'target_itemtype' => User::class,
            'event'           => 'remove_requester_user',
            'target'          => \Notification::OLD_REQUESTER_USER,
        ];
        yield [
            'role'            => CommonITILActor::REQUESTER,
            'target_itemtype' => Group::class,
            'event'           => 'remove_requester_group',
            'target'          => \Notification::OLD_REQUESTER_GROUP,
        ];
        yield [
            'role'            => CommonITILActor::OBSERVER,
            'target_itemtype' => User::class,
            'event'           => 'remove_observer_user',
            'target'          => \Notification::OLD_OBSERVER_USER,
        ];
        yield [
            'role'            => CommonITILActor::OBSERVER,
            'target_itemtype' => Group::class,
            'event'           => 'remove_observer_group',
            'target'          => \Notification::OLD_OBSERVER_GROUP,
        ];
        yield [
            'role'            => CommonITILActor::ASSIGN,
            'target_itemtype' => Group::class,
            'event'           => 'remove_assign_group',
            'target'          => \Notification::OLD_ASSIGN_GROUP,
        ];
        yield [
            'role'            => CommonITILActor::ASSIGN,
            'target_itemtype' => Supplier::class,
            'event'           => 'remove_assign_supplier',
            'target'          => \Notification::OLD_ASSIGN_SUPPLIER,
        ];
        yield [
            'role'            => CommonITILActor::ASSIGN,
            'target_itemtype' => User::class,
            'event'           => 'remove_assign_user',
            'target'          => \Notification::OLD_TECH_IN_CHARGE,
        ];
    }

    /**
     * Create the actor to be removed for {@see testDelActorNotification()}, along with its expected notification recipient email.
     *
     * @return array{0: int, 1: string}
     */
    private function createActorForDelNotificationTest(string $target_itemtype): array
    {
        $name  = $this->getUniqueString();
        $email = strtolower(str_replace(' ', '', $name)) . '@glpi-test.local';

        if ($target_itemtype === User::class) {
            $user = $this->createItem(User::class, ['name' => $name, '_profiles_id' => \getItemByTypeName(Profile::class, 'Technician', true)]);
            $this->createItem(UserEmail::class, [
                'users_id'   => $user->getID(),
                'is_default' => 1,
                'email'      => $email,
            ]);
            return [$user->getID(), $email];
        }

        if ($target_itemtype === Group::class) {
            $group = $this->createItem(Group::class, [
                'name'      => $name,
                'is_notify' => 1,
                'entities_id' => $this->getTestRootEntity(true),
            ]);
            $member = $this->createItem(User::class, ['name' => $this->getUniqueString()]);
            $this->createItem(UserEmail::class, [
                'users_id'   => $member->getID(),
                'is_default' => 1,
                'email'      => $email,
            ]);
            $this->createItem(Group_User::class, [
                'groups_id' => $group->getID(),
                'users_id'  => $member->getID(),
            ]);
            return [$group->getID(), $email];
        }

        // Supplier::class
        $supplier = $this->createItem(Supplier::class, [
            'name'        => $name,
            'entities_id' => $this->getTestRootEntity(true),
            'email'       => $email,
        ]);
        return [$supplier->getID(), $email];
    }

    #[DataProvider('delActorNotificationProvider')]
    public function testDelActorNotification(int $role, string $target_itemtype, string $event, int $target): void
    {
        global $CFG_GLPI;

        $this->login();
        $CFG_GLPI['use_notifications'] = true;
        $CFG_GLPI['notifications_mailing'] = true;

        $notif = $this->createItem(\Notification::class, [
            'name'         => 'Old actor test - ' . $event,
            'itemtype'     => Ticket::class,
            'event'        => $event,
            'is_active'    => 1,
            'is_recursive' => 1,
            'entities_id'  => 0,
        ]);
        $template = $this->createItem(\NotificationTemplate::class, [
            'name'     => 'Old actor test template - ' . $event,
            'itemtype' => Ticket::class,
        ]);
        $this->createItem(\NotificationTemplateTranslation::class, [
            'notificationtemplates_id' => $template->getID(),
            'language'                 => '',
            'subject'                  => '##ticket.action## ##ticket.title##',
            'content_text'             => '##ticket.action##',
            'content_html'             => '##ticket.action##',
        ]);
        $this->createItem(\Notification_NotificationTemplate::class, [
            'notifications_id'         => $notif->getID(),
            'mode'                     => 'mailing',
            'notificationtemplates_id' => $template->getID(),
        ]);
        $this->createItem(\NotificationTarget::class, [
            'notifications_id' => $notif->getID(),
            'type'             => \Notification::USER_TYPE,
            'items_id'         => $target,
        ]);

        [$actor_items_id, $expected_recipient] = $this->createActorForDelNotificationTest($target_itemtype);

        $role_key = match ($role) {
            CommonITILActor::REQUESTER => 'requester',
            CommonITILActor::OBSERVER  => 'observer',
            CommonITILActor::ASSIGN    => 'assign',
        };

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Old actor notification test',
            'content'     => 'test',
            'entities_id' => $this->getTestRootEntity(true),
            '_actors'     => [
                $role_key => [
                    [
                        'itemtype'         => $target_itemtype,
                        'items_id'         => $actor_items_id,
                        'use_notification' => 1,
                    ],
                ],
            ],
        ]);

        $link_class = match ($target_itemtype) {
            User::class     => Ticket_User::class,
            Group::class    => Group_Ticket::class,
            Supplier::class => Supplier_Ticket::class,
        };
        $link = new $link_class();
        $this->assertTrue($link->getFromDBByCrit([
            'tickets_id' => $ticket->getID(),
            $link->getActorForeignKey() => $actor_items_id,
            'type'       => $role,
        ]));
        $this->assertTrue($link->delete(['id' => $link->getID()], true));

        $queue = new \QueuedNotification();
        $this->assertTrue(
            $queue->getFromDBByCrit([
                'itemtype'  => Ticket::class,
                'items_id'  => $ticket->getID(),
                'event'     => $event,
                'mode'      => 'mailing',
                'recipient' => $expected_recipient,
            ]),
            sprintf('No queued notification found for event "%s" and recipient "%s"', $event, $expected_recipient)
        );
    }

    public function testDelActorNotificationSkippedWhenUseNotificationDisabled(): void
    {
        global $CFG_GLPI;

        $this->login();
        $CFG_GLPI['use_notifications'] = true;
        $CFG_GLPI['notifications_mailing'] = true;

        $event = 'remove_requester_user';

        $notif = $this->createItem(\Notification::class, [
            'name'         => 'Old actor test - ' . $event,
            'itemtype'     => Ticket::class,
            'event'        => $event,
            'is_active'    => 1,
            'is_recursive' => 1,
            'entities_id'  => 0,
        ]);
        $template = $this->createItem(\NotificationTemplate::class, [
            'name'     => 'Old actor test template - ' . $event,
            'itemtype' => Ticket::class,
        ]);
        $this->createItem(\NotificationTemplateTranslation::class, [
            'notificationtemplates_id' => $template->getID(),
            'language'                 => '',
            'subject'                  => '##ticket.action## ##ticket.title##',
            'content_text'             => '##ticket.action##',
            'content_html'             => '##ticket.action##',
        ]);
        $this->createItem(\Notification_NotificationTemplate::class, [
            'notifications_id'         => $notif->getID(),
            'mode'                     => 'mailing',
            'notificationtemplates_id' => $template->getID(),
        ]);
        $this->createItem(\NotificationTarget::class, [
            'notifications_id' => $notif->getID(),
            'type'             => \Notification::USER_TYPE,
            'items_id'         => \Notification::OLD_REQUESTER_USER,
        ]);

        [$actor_items_id, $expected_recipient] = $this->createActorForDelNotificationTest(User::class);

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Old actor notification test - use_notification disabled',
            'content'     => 'test',
            'entities_id' => $this->getTestRootEntity(true),
            '_actors'     => [
                'requester' => [
                    [
                        'itemtype'         => User::class,
                        'items_id'         => $actor_items_id,
                        'use_notification' => 0,
                    ],
                ],
            ],
        ]);

        $link = new Ticket_User();
        $this->assertTrue($link->getFromDBByCrit([
            'tickets_id' => $ticket->getID(),
            'users_id'   => $actor_items_id,
            'type'       => CommonITILActor::REQUESTER,
        ]));
        $this->assertTrue($link->delete(['id' => $link->getID()], true));

        $queue = new \QueuedNotification();
        $this->assertFalse(
            $queue->getFromDBByCrit([
                'itemtype'  => Ticket::class,
                'items_id'  => $ticket->getID(),
                'event'     => $event,
                'mode'      => 'mailing',
                'recipient' => $expected_recipient,
            ]),
            sprintf('Unexpected queued notification found for event "%s" and recipient "%s"', $event, $expected_recipient)
        );
    }

    /**
     * Test that sourceof_items_id / sourceitems_id references in followups and tasks are cleaned when a ticket is purged
     * @return void
     */
    public function testSourceOfSourceItemCleanup(): void
    {
        $this->login();

        $ticket = $this->createItem(Ticket::class, [
            'name' => 'Ticket with source item',
            'content' => 'test',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $ticket2 = $this->createItem(Ticket::class, [
            'name' => 'Another ticket',
            'content' => 'test',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $followup = $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket2->getID(),
            'content' => 'Followup content',
        ]);

        $task = $this->createItem(TicketTask::class, [
            'tickets_id' => $ticket2->getID(),
            'content' => 'Task content',
        ]);

        $followup->update([
            'id' => $followup->getID(),
            'sourceof_items_id' => $ticket->getID(),
            'sourceitems_id' => $ticket->getID(),
        ]);
        $task->update([
            'id' => $task->getID(),
            'sourceof_items_id' => $ticket->getID(),
            'sourceitems_id' => $ticket->getID(),
        ]);

        $this->assertTrue($ticket->delete(['id' => $ticket->getID()], true));

        $this->assertTrue($followup->getFromDB($followup->getID()));
        $task->getFromDB($task->getID());

        $this->assertEquals(0, $followup->fields['sourceof_items_id']);
        $this->assertEquals(0, $task->fields['sourceof_items_id']);
        $this->assertEquals(0, $followup->fields['sourceitems_id']);
        $this->assertEquals(0, $task->fields['sourceitems_id']);
    }

    // test with param _users_id_requester e.g in user profile
    // The user must be the requester
    public function testCreateTicketFromUser()
    {
        $this->login();

        $user_id = getItemByTypeName(User::class, 'glpi', true);

        $ticket_id = $this->createItem(Ticket::class, [
            'name'        => 'Ticket created from the user profile',
            'content'     => 'Hello world',
            'entities_id' => $this->getTestRootEntity(true),
            '_users_id_requester' => $user_id,
        ])->getID();

        $ticket = new Ticket();
        $this->assertTrue($ticket->getFromDB($ticket_id));

        $ticket_user = new Ticket_User();
        $found = $ticket_user->find([
            'tickets_id' => $ticket_id,
            'users_id'   => $user_id,
            'type'       => CommonITILActor::REQUESTER, // user is _users_id_requester
        ]);

        $this->assertCount(1, $found);
    }

    public function testTitleIsTruncatedTo255Characters(): void
    {
        $this->login();

        $ticket = $this->createItem(Ticket::class, [
            'name'        => str_repeat('a', 300),
            'content'     => 'Hello world',
            'entities_id' => $this->getTestRootEntity(true),
        ], ['name']);

        $this->assertSame(255, mb_strlen($ticket->fields['name']));
    }

    public function testGetAssociatedDocumentsOfPrivateTaskWithUnrelatedGroup(): void
    {
        global $DB;

        $this->login();

        $tech_user_id   = getItemByTypeName(User::class, 'tech', true);
        $normal_user_id = getItemByTypeName(User::class, 'normal', true);

        // Give the tech profile full visibility on private tasks (seeprivate)
        // in addition to seeprivategroups
        $tprofile_id = getItemByTypeName(Profile::class, 'Technician', true);
        $profile_right = new ProfileRight();
        $profile_right->getFromDBByCrit([
            'profiles_id' => $tprofile_id,
            'name'        => 'task',
        ]);
        $this->updateItem(
            ProfileRight::class,
            $profile_right->getID(),
            [
                'rights' => \CommonITILTask::SEEPUBLIC
                    + \CommonITILTask::SEEPRIVATE
                    + \CommonITILTask::SEEPRIVATEGROUPS,
            ]
        );

        // Group with no relation at all to the ticket or its tasks
        $unrelated_group = $this->createItem(Group::class, [
            'name' => 'Unrelated group',
        ]);
        $this->createItem(Group_User::class, [
            'groups_id' => $unrelated_group->getID(),
            'users_id'  => $tech_user_id,
        ]);

        $ticket = $this->createItem(Ticket::class, [
            'name'        => __FUNCTION__,
            'content'     => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        // Private task neither authored by assigned to nor linked by group to the tech user
        $task = $this->createItem(TicketTask::class, [
            'tickets_id'    => $ticket->getID(),
            'content'       => 'private task unrelated to tech user',
            'is_private'    => 1,
            'users_id'      => $normal_user_id,
            'users_id_tech' => $normal_user_id,
        ]);

        $doc = $this->createItem(\Document::class, [
            'name' => 'Doc linked to unrelated private task',
        ]);
        $this->createItem(\Document_Item::class, [
            'items_id'     => $task->getID(),
            'itemtype'     => TicketTask::class,
            'documents_id' => $doc->getID(),
        ]);

        // Tech user has seeprivate but also belongs to an
        // unrelated group with seeprivategroups enabled. Merely belonging to that
        // group must not restrict access to documents they are otherwise allowed to see
        $this->login('tech', 'tech');

        $doc_crit = $ticket->getAssociatedDocumentsCriteria();
        $doc_items_iterator = $DB->request([
            'SELECT' => ['documents_id'],
            'FROM'   => \Document_Item::getTable(),
            'WHERE'  => $doc_crit,
        ]);
        $found_docs = [];
        foreach ($doc_items_iterator as $doc_item) {
            $found_docs[] = $doc_item['documents_id'];
        }

        $this->assertContains($doc->getID(), $found_docs);
    }

    /**
     * Data provider for testShowCentralListRights
     */
    public static function showCentralListRightsProvider(): iterable
    {
        // "waiting": tickets on hold, assigned to the user or their group.
        yield [
            'status'           => 'waiting',
            'rights'           => [],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'waiting',
            'rights'           => [CREATE],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'waiting',
            'rights'           => [Ticket::READALL],
            'expected_tickets' => ['waiting_assign', 'waiting_requestbyself_assign', 'waiting_observer_assign', 'waiting_requestbyself_observer_assign'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'waiting',
            'rights'           => [Ticket::READASSIGN],
            'expected_tickets' => ['waiting_assign', 'waiting_requestbyself_assign', 'waiting_observer_assign', 'waiting_requestbyself_observer_assign'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'waiting',
            'rights'           => [Ticket::READGROUP],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'waiting',
            'rights'           => [Ticket::READMY],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'            => 'waiting',
            'rights'            => [],
            'validation_rights' => [TicketValidation::VALIDATEINCIDENT],
            'expected_tickets'  => ['waiting_assign', 'waiting_requestbyself_assign', 'waiting_observer_assign', 'waiting_requestbyself_observer_assign'],
            'showgrouptickets'  => false,
        ];

        yield [
            'status'           => 'waiting',
            'rights'           => [Ticket::READALL],
            'expected_tickets' => ['waiting_group_assign', 'waiting_group_requester_assign', 'waiting_group_observer_assign', 'waiting_group_requester_observer_assign'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'waiting',
            'rights'           => [Ticket::READASSIGN],
            'expected_tickets' => ['waiting_group_assign', 'waiting_group_requester_assign', 'waiting_group_observer_assign', 'waiting_group_requester_observer_assign'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'waiting',
            'rights'           => [Ticket::READGROUP],
            'expected_tickets' => [],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'waiting',
            'rights'           => [Ticket::READMY],
            'expected_tickets' => [],
            'showgrouptickets' => true,
        ];

        yield [
            'status'            => 'waiting',
            'rights'            => [],
            'validation_rights' => [TicketValidation::VALIDATEINCIDENT],
            'expected_tickets'  => [],
            'showgrouptickets'  => true,
        ];

        // "process": tickets to handle (incoming/planned/assigned), assigned to the user or their group.
        yield [
            'status'           => 'process',
            'rights'           => [Ticket::READALL],
            'expected_tickets' => ['incoming_assign', 'incoming_requestbyself_assign', 'incoming_observer_assign', 'incoming_requestbyself_observer_assign'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'process',
            'rights'           => [Ticket::READASSIGN],
            'expected_tickets' => ['incoming_assign', 'incoming_requestbyself_assign', 'incoming_observer_assign', 'incoming_requestbyself_observer_assign'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'process',
            'rights'           => [Ticket::READGROUP],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'process',
            'rights'           => [Ticket::READMY],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'            => 'process',
            'rights'            => [],
            'validation_rights' => [TicketValidation::VALIDATEINCIDENT],
            'expected_tickets'  => ['incoming_assign', 'incoming_requestbyself_assign', 'incoming_observer_assign', 'incoming_requestbyself_observer_assign'],
            'showgrouptickets'  => false,
        ];

        yield [
            'status'           => 'process',
            'rights'           => [Ticket::READALL],
            'expected_tickets' => ['incoming_group_assign', 'incoming_group_requester_assign', 'incoming_group_observer_assign', 'incoming_group_requester_observer_assign'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'process',
            'rights'           => [Ticket::READASSIGN],
            'expected_tickets' => ['incoming_group_assign', 'incoming_group_requester_assign', 'incoming_group_observer_assign', 'incoming_group_requester_observer_assign'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'process',
            'rights'           => [Ticket::READGROUP],
            'expected_tickets' => [],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'process',
            'rights'           => [Ticket::READMY],
            'expected_tickets' => [],
            'showgrouptickets' => true,
        ];

        yield [
            'status'            => 'process',
            'rights'            => [],
            'validation_rights' => [TicketValidation::VALIDATEINCIDENT],
            'expected_tickets'  => [],
            'showgrouptickets'  => true,
        ];

        // "toapprove": solved tickets requested by the user (or their group), pending approval.
        yield [
            'status'           => 'toapprove',
            'rights'           => [],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'toapprove',
            'rights'           => [Ticket::READALL],
            'expected_tickets' => ['solved_requestbyself'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'toapprove',
            'rights'           => [Ticket::READMY],
            'expected_tickets' => ['solved_requestbyself'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'toapprove',
            'rights'           => [Ticket::READASSIGN],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'toapprove',
            'rights'           => [Ticket::READGROUP],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'            => 'toapprove',
            'rights'            => [],
            'validation_rights' => [TicketValidation::VALIDATEINCIDENT],
            'expected_tickets'  => ['solved_requestbyself'],
            'showgrouptickets'  => false,
        ];

        yield [
            'status'           => 'toapprove',
            'rights'           => [Ticket::READALL],
            'expected_tickets' => ['solved_group_requester'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'toapprove',
            'rights'           => [Ticket::READGROUP],
            'expected_tickets' => ['solved_group_requester'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'toapprove',
            'rights'           => [Ticket::READASSIGN],
            'expected_tickets' => [],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'toapprove',
            'rights'           => [Ticket::READMY],
            'expected_tickets' => [],
            'showgrouptickets' => true,
        ];

        yield [
            'status'            => 'toapprove',
            'rights'            => [],
            'validation_rights' => [TicketValidation::VALIDATEINCIDENT],
            'expected_tickets'  => [],
            'showgrouptickets'  => true,
        ];

        // "tovalidate": tickets awaiting the user's validation, directly or via a group.
        yield [
            'status'           => 'tovalidate',
            'rights'           => [],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'tovalidate',
            'rights'           => [Ticket::READALL],
            'expected_tickets' => ['tovalidate_user', 'tovalidate_group'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'tovalidate',
            'rights'           => [Ticket::READMY],
            'expected_tickets' => ['tovalidate_user', 'tovalidate_group'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'tovalidate',
            'rights'           => [Ticket::READASSIGN],
            'expected_tickets' => ['tovalidate_user', 'tovalidate_group'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'tovalidate',
            'rights'           => [Ticket::READGROUP],
            'expected_tickets' => ['tovalidate_user', 'tovalidate_group'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'            => 'tovalidate',
            'rights'            => [],
            'validation_rights' => [TicketValidation::VALIDATEINCIDENT],
            'expected_tickets'  => ['tovalidate_user', 'tovalidate_group'],
            'showgrouptickets'  => false,
        ];

        yield [
            'status'           => 'tovalidate',
            'rights'           => [Ticket::READALL],
            'expected_tickets' => ['tovalidate_user', 'tovalidate_group'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'tovalidate',
            'rights'           => [Ticket::READMY],
            'expected_tickets' => ['tovalidate_user', 'tovalidate_group'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'tovalidate',
            'rights'           => [Ticket::READASSIGN],
            'expected_tickets' => ['tovalidate_user', 'tovalidate_group'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'tovalidate',
            'rights'           => [Ticket::READGROUP],
            'expected_tickets' => ['tovalidate_user', 'tovalidate_group'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'            => 'tovalidate',
            'rights'            => [],
            'validation_rights' => [TicketValidation::VALIDATEINCIDENT],
            'expected_tickets'  => ['tovalidate_user', 'tovalidate_group'],
            'showgrouptickets'  => true,
        ];

        // "validation.rejected": assigned tickets whose validation was refused.
        yield [
            'status'           => 'validation.rejected',
            'rights'           => [],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'validation.rejected',
            'rights'           => [Ticket::READALL],
            'expected_tickets' => ['rejected_assign'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'validation.rejected',
            'rights'           => [Ticket::READASSIGN],
            'expected_tickets' => ['rejected_assign'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'validation.rejected',
            'rights'           => [Ticket::READGROUP],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'validation.rejected',
            'rights'           => [Ticket::READMY],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'            => 'validation.rejected',
            'rights'            => [],
            'validation_rights' => [TicketValidation::VALIDATEINCIDENT],
            'expected_tickets'  => ['rejected_assign'],
            'showgrouptickets'  => false,
        ];

        yield [
            'status'           => 'validation.rejected',
            'rights'           => [Ticket::READALL],
            'expected_tickets' => ['rejected_group_assign'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'validation.rejected',
            'rights'           => [Ticket::READASSIGN],
            'expected_tickets' => ['rejected_group_assign'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'validation.rejected',
            'rights'           => [Ticket::READGROUP],
            'expected_tickets' => [],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'validation.rejected',
            'rights'           => [Ticket::READMY],
            'expected_tickets' => [],
            'showgrouptickets' => true,
        ];

        yield [
            'status'            => 'validation.rejected',
            'rights'            => [],
            'validation_rights' => [TicketValidation::VALIDATEINCIDENT],
            'expected_tickets'  => [],
            'showgrouptickets'  => true,
        ];

        // "solution.rejected": assigned tickets whose solution was refused.
        yield [
            'status'           => 'solution.rejected',
            'rights'           => [],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'solution.rejected',
            'rights'           => [Ticket::READALL],
            'expected_tickets' => ['solution_rejected_assign'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'solution.rejected',
            'rights'           => [Ticket::READASSIGN],
            'expected_tickets' => ['solution_rejected_assign'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'solution.rejected',
            'rights'           => [Ticket::READGROUP],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'solution.rejected',
            'rights'           => [Ticket::READMY],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'            => 'solution.rejected',
            'rights'            => [],
            'validation_rights' => [TicketValidation::VALIDATEINCIDENT],
            'expected_tickets'  => ['solution_rejected_assign'],
            'showgrouptickets'  => false,
        ];

        yield [
            'status'           => 'solution.rejected',
            'rights'           => [Ticket::READALL],
            'expected_tickets' => ['solution_rejected_group_assign'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'solution.rejected',
            'rights'           => [Ticket::READASSIGN],
            'expected_tickets' => ['solution_rejected_group_assign'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'solution.rejected',
            'rights'           => [Ticket::READGROUP],
            'expected_tickets' => [],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'solution.rejected',
            'rights'           => [Ticket::READMY],
            'expected_tickets' => [],
            'showgrouptickets' => true,
        ];

        yield [
            'status'            => 'solution.rejected',
            'rights'            => [],
            'validation_rights' => [TicketValidation::VALIDATEINCIDENT],
            'expected_tickets'  => [],
            'showgrouptickets'  => true,
        ];

        // "observed": tickets the user (or their group) observes, excluding ones also requested or assigned.
        yield [
            'status'           => 'observed',
            'rights'           => [],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'observed',
            'rights'           => [Ticket::READALL],
            'expected_tickets' => ['incoming_observed', 'waiting_observed'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'observed',
            'rights'           => [Ticket::READMY],
            'expected_tickets' => ['incoming_observed', 'waiting_observed'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'observed',
            'rights'           => [Ticket::READASSIGN],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'observed',
            'rights'           => [Ticket::READGROUP],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'            => 'observed',
            'rights'            => [],
            'validation_rights' => [TicketValidation::VALIDATEINCIDENT],
            'expected_tickets'  => ['incoming_observed', 'waiting_observed'],
            'showgrouptickets'  => false,
        ];

        yield [
            'status'           => 'observed',
            'rights'           => [Ticket::READALL],
            'expected_tickets' => ['incoming_group_observed', 'waiting_group_observed'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'observed',
            'rights'           => [Ticket::READGROUP],
            'expected_tickets' => ['incoming_group_observed', 'waiting_group_observed'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'observed',
            'rights'           => [Ticket::READASSIGN],
            'expected_tickets' => [],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'observed',
            'rights'           => [Ticket::READMY],
            'expected_tickets' => [],
            'showgrouptickets' => true,
        ];

        yield [
            'status'            => 'observed',
            'rights'            => [],
            'validation_rights' => [TicketValidation::VALIDATEINCIDENT],
            'expected_tickets'  => [],
            'showgrouptickets'  => true,
        ];

        // "survey": closed tickets with a pending satisfaction survey.
        yield [
            'status'           => 'survey',
            'rights'           => [],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'survey',
            'rights'           => [Ticket::READALL],
            'expected_tickets' => ['survey_requester'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'survey',
            'rights'           => [Ticket::READMY],
            'expected_tickets' => ['survey_requester'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'survey',
            'rights'           => [Ticket::READASSIGN],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'survey',
            'rights'           => [Ticket::READGROUP],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'            => 'survey',
            'rights'            => [],
            'validation_rights' => [TicketValidation::VALIDATEINCIDENT],
            'expected_tickets'  => ['survey_requester'],
            'showgrouptickets'  => false,
        ];

        yield [
            'status'           => 'survey',
            'rights'           => [Ticket::READASSIGN, Ticket::SURVEY],
            'expected_tickets' => ['survey_recipient'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'survey',
            'rights'           => [Ticket::READALL],
            'expected_tickets' => ['survey_group_requester'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'survey',
            'rights'           => [Ticket::READGROUP],
            'expected_tickets' => ['survey_group_requester'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'survey',
            'rights'           => [Ticket::READASSIGN],
            'expected_tickets' => [],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'survey',
            'rights'           => [Ticket::READMY],
            'expected_tickets' => [],
            'showgrouptickets' => true,
        ];

        yield [
            'status'            => 'survey',
            'rights'            => [],
            'validation_rights' => [TicketValidation::VALIDATEINCIDENT],
            'expected_tickets'  => [],
            'showgrouptickets'  => true,
        ];

        // "requestbyself": tickets requested by the user (or their group), excluding ones also assigned.
        yield [
            'status'           => 'requestbyself',
            'rights'           => [],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'requestbyself',
            'rights'           => [Ticket::READALL],
            'expected_tickets' => ['incoming_requestbyself', 'waiting_requestbyself', 'incoming_requestbyself_observer', 'waiting_requestbyself_observer'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'requestbyself',
            'rights'           => [Ticket::READMY],
            'expected_tickets' => ['incoming_requestbyself', 'waiting_requestbyself', 'incoming_requestbyself_observer', 'waiting_requestbyself_observer'],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'requestbyself',
            'rights'           => [Ticket::READASSIGN],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'           => 'requestbyself',
            'rights'           => [Ticket::READGROUP],
            'expected_tickets' => [],
            'showgrouptickets' => false,
        ];

        yield [
            'status'            => 'requestbyself',
            'rights'            => [],
            'validation_rights' => [TicketValidation::VALIDATEINCIDENT],
            'expected_tickets'  => ['incoming_requestbyself', 'waiting_requestbyself', 'incoming_requestbyself_observer', 'waiting_requestbyself_observer'],
            'showgrouptickets'  => false,
        ];

        yield [
            'status'           => 'requestbyself',
            'rights'           => [Ticket::READALL],
            'expected_tickets' => ['incoming_group_requester', 'waiting_group_requester', 'incoming_group_requester_observer', 'waiting_group_requester_observer'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'requestbyself',
            'rights'           => [Ticket::READGROUP],
            'expected_tickets' => ['incoming_group_requester', 'waiting_group_requester', 'incoming_group_requester_observer', 'waiting_group_requester_observer'],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'requestbyself',
            'rights'           => [Ticket::READASSIGN],
            'expected_tickets' => [],
            'showgrouptickets' => true,
        ];

        yield [
            'status'           => 'requestbyself',
            'rights'           => [Ticket::READMY],
            'expected_tickets' => [],
            'showgrouptickets' => true,
        ];

        yield [
            'status'            => 'requestbyself',
            'rights'            => [],
            'validation_rights' => [TicketValidation::VALIDATEINCIDENT],
            'expected_tickets'  => [],
            'showgrouptickets'  => true,
        ];
    }

    /**
     * Test that the central list of tickets shows the correct tickets based on user rights.
     */
    public function testShowCentralListRights(): void
    {
        $this->login();

        // Create a test user and assign rights
        $user = $this->createItem(User::class, [
            'name' => 'testShowCentralListRights_user',
            'password' => 'testShowCentralListRights_password',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $profile = $this->createItem(Profile::class, [
            'name' => 'testShowCentralListRights profile',
        ]);

        $this->createItem(Profile_User::class, [
            'profiles_id'  => $profile->getID(),
            'users_id'     => $user->getID(),
            'entities_id'  => $this->getTestRootEntity(true),
            'is_recursive' => 0,
        ]);

        // Fetched once so their rights can be reset between provider cases below.
        $ticket_profile_right = new ProfileRight();
        $ticket_profile_right->getFromDBByCrit([
            'profiles_id' => $profile->getID(),
            'name'        => Ticket::$rightname,
        ]);

        $validation_profile_right = new ProfileRight();
        $validation_profile_right->getFromDBByCrit([
            'profiles_id' => $profile->getID(),
            'name'        => TicketValidation::$rightname,
        ]);

        // the assignee needs the Ticket OWN right, reset by each provider case below
        $this->addRightToProfile($profile->fields['name'], Ticket::$rightname, Ticket::OWN);

        $group = $this->createItem(Group::class, [
            'name' => 'testShowCentralListRights group',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $this->createItem(Group_User::class, [
            'groups_id' => $group->getID(),
            'users_id'  => $user->getID(),
        ]);

        $entities_id = $this->getTestRootEntity(true);

        // Create tickets with various statuses and assignments
        $incoming_tickets = $this->createItems(
            Ticket::class,
            [
                [
                    'name' => 'incoming_requestbyself',
                    'content' => 'incoming requester ticket content',
                    '_users_id_requester' => $user->getID(),
                    'status' => Ticket::INCOMING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'incoming_observed',
                    'content' => 'observer ticket content',
                    '_users_id_observer' => $user->getID(),
                    'status' => Ticket::INCOMING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'incoming_assign',
                    'content' => 'assign ticket content',
                    '_users_id_assign' => $user->getID(),
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'incoming_requestbyself_observer',
                    'content' => 'incoming requester ticket content',
                    '_users_id_requester' => $user->getID(),
                    '_users_id_observer' => $user->getID(),
                    'status' => Ticket::INCOMING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'incoming_requestbyself_assign',
                    'content' => 'incoming requester ticket content',
                    '_users_id_requester' => $user->getID(),
                    '_users_id_assign' => $user->getID(),
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'incoming_observer_assign',
                    'content' => 'incoming requester ticket content',
                    '_users_id_observer' => $user->getID(),
                    '_users_id_assign' => $user->getID(),
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'incoming_requestbyself_observer_assign',
                    'content' => 'incoming requester ticket content',
                    '_users_id_requester' => $user->getID(),
                    '_users_id_observer' => $user->getID(),
                    '_users_id_assign' => $user->getID(),
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'incoming_group_requester',
                    'content' => 'group requester ticket content',
                    '_groups_id_requester' => $group->getID(),
                    'status' => Ticket::INCOMING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'incoming_group_observed',
                    'content' => 'group observer ticket content',
                    '_groups_id_observer' => $group->getID(),
                    'status' => Ticket::INCOMING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'incoming_group_assign',
                    'content' => 'group assign ticket content',
                    '_groups_id_assign' => $group->getID(),
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'incoming_group_requester_observer',
                    'content' => 'incoming group requester ticket content',
                    '_groups_id_requester' => $group->getID(),
                    '_groups_id_observer' => $group->getID(),
                    'status' => Ticket::INCOMING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'incoming_group_requester_assign',
                    'content' => 'incoming group requester ticket content',
                    '_groups_id_requester' => $group->getID(),
                    '_groups_id_assign' => $group->getID(),
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'incoming_group_observer_assign',
                    'content' => 'incoming group requester ticket content',
                    '_groups_id_observer' => $group->getID(),
                    '_groups_id_assign' => $group->getID(),
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'incoming_group_requester_observer_assign',
                    'content' => 'incoming group requester ticket content',
                    '_groups_id_requester' => $group->getID(),
                    '_groups_id_observer' => $group->getID(),
                    '_groups_id_assign' => $group->getID(),
                    'entities_id' => $entities_id,
                ],
            ]
        );

        $waiting_tickets = $this->createItems(
            Ticket::class,
            [
                [
                    'name' => 'waiting_requestbyself',
                    'content' => 'waiting requester ticket content',
                    '_users_id_requester' => $user->getID(),
                    'status' => Ticket::WAITING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'waiting_observed',
                    'content' => 'waiting observer ticket content',
                    '_users_id_observer' => $user->getID(),
                    'status' => Ticket::WAITING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'waiting_assign',
                    'content' => 'waiting assign ticket content',
                    '_users_id_assign' => $user->getID(),
                    'status' => Ticket::WAITING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'waiting_requestbyself_observer',
                    'content' => 'waiting requester ticket content',
                    '_users_id_requester' => $user->getID(),
                    '_users_id_observer' => $user->getID(),
                    'status' => Ticket::WAITING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'waiting_requestbyself_assign',
                    'content' => 'waiting requester ticket content',
                    '_users_id_requester' => $user->getID(),
                    '_users_id_assign' => $user->getID(),
                    'status' => Ticket::WAITING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'waiting_observer_assign',
                    'content' => 'waiting observer ticket content',
                    '_users_id_observer' => $user->getID(),
                    '_users_id_assign' => $user->getID(),
                    'status' => Ticket::WAITING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'waiting_requestbyself_observer_assign',
                    'content' => 'waiting requester ticket content',
                    '_users_id_requester' => $user->getID(),
                    '_users_id_observer' => $user->getID(),
                    '_users_id_assign' => $user->getID(),
                    'status' => Ticket::WAITING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'waiting_group_requester',
                    'content' => 'waiting group requester ticket content',
                    '_groups_id_requester' => $group->getID(),
                    'status' => Ticket::WAITING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'waiting_group_observed',
                    'content' => 'waiting group observer ticket content',
                    '_groups_id_observer' => $group->getID(),
                    'status' => Ticket::WAITING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'waiting_group_assign',
                    'content' => 'waiting group assign ticket content',
                    '_groups_id_assign' => $group->getID(),
                    'status' => Ticket::WAITING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'waiting_group_requester_observer',
                    'content' => 'waiting group requester ticket content',
                    '_groups_id_requester' => $group->getID(),
                    '_groups_id_observer' => $group->getID(),
                    'status' => Ticket::WAITING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'waiting_group_requester_assign',
                    'content' => 'waiting group requester ticket content',
                    '_groups_id_requester' => $group->getID(),
                    '_groups_id_assign' => $group->getID(),
                    'status' => Ticket::WAITING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'waiting_group_observer_assign',
                    'content' => 'waiting group observer ticket content',
                    '_groups_id_observer' => $group->getID(),
                    '_groups_id_assign' => $group->getID(),
                    'status' => Ticket::WAITING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'waiting_group_requester_observer_assign',
                    'content' => 'waiting group requester ticket content',
                    '_groups_id_requester' => $group->getID(),
                    '_groups_id_observer' => $group->getID(),
                    '_groups_id_assign' => $group->getID(),
                    'status' => Ticket::WAITING,
                    'entities_id' => $entities_id,
                ],
            ]
        );

        $solved_tickets = $this->createItems(
            Ticket::class,
            [
                [
                    'name' => 'solved_requestbyself',
                    'content' => 'solved requester ticket content',
                    '_users_id_requester' => $user->getID(),
                    'status' => Ticket::SOLVED,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'solved_group_requester',
                    'content' => 'solved group requester ticket content',
                    '_groups_id_requester' => $group->getID(),
                    'status' => Ticket::SOLVED,
                    'entities_id' => $entities_id,
                ],
            ]
        );

        // GLPI modifies changes the status to ASSIGNED when a technician is assigned to a new ticket.
        // We reassign the "INCOMING" status.
        foreach ($incoming_tickets as $incoming_ticket) {
            $this->updateItem(Ticket::class, $incoming_ticket->getID(), [
                'status' => Ticket::INCOMING,
            ]);
        }

        [$tovalidate_user_ticket, $tovalidate_group_ticket, $tovalidate_closed_ticket, $tovalidate_accepted_ticket] = $this->createItems(
            Ticket::class,
            [
                [
                    'name' => 'tovalidate_user',
                    'content' => 'tovalidate ticket content',
                    'status' => Ticket::INCOMING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'tovalidate_group',
                    'content' => 'tovalidate ticket content',
                    'status' => Ticket::INCOMING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'tovalidate_closed',
                    'content' => 'tovalidate ticket content',
                    'status' => Ticket::INCOMING,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'tovalidate_accepted',
                    'content' => 'tovalidate ticket content',
                    'status' => Ticket::INCOMING,
                    'entities_id' => $entities_id,
                ],
            ]
        );
        $tovalidate_tickets = [$tovalidate_user_ticket, $tovalidate_group_ticket, $tovalidate_closed_ticket, $tovalidate_accepted_ticket];

        // Waiting validation targeting the user directly.
        $this->createItem(TicketValidation::class, [
            'tickets_id'      => $tovalidate_user_ticket->getID(),
            'entities_id'     => $entities_id,
            'itemtype_target' => User::class,
            'items_id_target' => $user->getID(),
        ]);

        // Waiting validation targeting one of the user's groups
        $this->createItem(TicketValidation::class, [
            'tickets_id'      => $tovalidate_group_ticket->getID(),
            'entities_id'     => $entities_id,
            'itemtype_target' => Group::class,
            'items_id_target' => $group->getID(),
        ]);

        // Waiting validation, but the ticket itself is closed.
        $this->createItem(TicketValidation::class, [
            'tickets_id'      => $tovalidate_closed_ticket->getID(),
            'entities_id'     => $entities_id,
            'itemtype_target' => User::class,
            'items_id_target' => $user->getID(),
        ]);
        $this->updateItem(Ticket::class, $tovalidate_closed_ticket->getID(), [
            'status' => Ticket::CLOSED,
        ]);

        // Validation already answered.
        $tovalidate_accepted_validation = $this->createItem(TicketValidation::class, [
            'tickets_id'      => $tovalidate_accepted_ticket->getID(),
            'entities_id'     => $entities_id,
            'itemtype_target' => User::class,
            'items_id_target' => $user->getID(),
        ]);

        [$rejected_assign_ticket, $rejected_group_assign_ticket, $rejected_closed_ticket] = $this->createItems(
            Ticket::class,
            [
                [
                    'name' => 'rejected_assign',
                    'content' => 'rejected ticket content',
                    '_users_id_assign' => $user->getID(),
                    'status' => Ticket::SOLVED,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'rejected_group_assign',
                    'content' => 'rejected group ticket content',
                    '_groups_id_assign' => $group->getID(),
                    'status' => Ticket::SOLVED,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'rejected_closed',
                    'content' => 'rejected closed ticket content',
                    '_users_id_assign' => $user->getID(),
                    'status' => Ticket::SOLVED,
                    'entities_id' => $entities_id,
                ],
            ]
        );
        $rejected_tickets = [$rejected_assign_ticket, $rejected_group_assign_ticket, $rejected_closed_ticket];

        $rejected_assign_validation = $this->createItem(TicketValidation::class, [
            'tickets_id'      => $rejected_assign_ticket->getID(),
            'entities_id'     => $entities_id,
            'itemtype_target' => User::class,
            'items_id_target' => $user->getID(),
        ]);

        $rejected_group_assign_validation = $this->createItem(TicketValidation::class, [
            'tickets_id'      => $rejected_group_assign_ticket->getID(),
            'entities_id'     => $entities_id,
            'itemtype_target' => User::class,
            'items_id_target' => $user->getID(),
        ]);

        $rejected_closed_validation = $this->createItem(TicketValidation::class, [
            'tickets_id'      => $rejected_closed_ticket->getID(),
            'entities_id'     => $entities_id,
            'itemtype_target' => User::class,
            'items_id_target' => $user->getID(),
        ]);
        $this->updateItem(Ticket::class, $rejected_closed_ticket->getID(), [
            'status' => Ticket::CLOSED,
        ]);

        [$solution_rejected_assign_ticket, $solution_rejected_group_assign_ticket, $solution_rejected_closed_ticket] = $this->createItems(
            Ticket::class,
            [
                [
                    'name' => 'solution_rejected_assign',
                    'content' => 'solution rejected ticket content',
                    '_users_id_assign' => $user->getID(),
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'solution_rejected_group_assign',
                    'content' => 'solution rejected group ticket content',
                    '_groups_id_assign' => $group->getID(),
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'solution_rejected_closed',
                    'content' => 'solution rejected closed ticket content',
                    '_users_id_assign' => $user->getID(),
                    'entities_id' => $entities_id,
                ],
            ]
        );
        $solution_rejected_tickets = [$solution_rejected_assign_ticket, $solution_rejected_group_assign_ticket, $solution_rejected_closed_ticket];

        foreach ($solution_rejected_tickets as $solution_rejected_ticket) {
            $solution = $this->createItem(ITILSolution::class, [
                'itemtype' => Ticket::class,
                'items_id' => $solution_rejected_ticket->getID(),
                'content'  => 'content',
            ]);
            $this->updateItem(ITILSolution::class, $solution->getID(), [
                'status' => CommonITILValidation::REFUSED,
            ]);
        }

        // The solution is refused above, but the ticket itself gets closed:.
        $this->updateItem(Ticket::class, $solution_rejected_closed_ticket->getID(), [
            'status' => Ticket::CLOSED,
        ]);

        [
            $survey_requester_ticket,
            $survey_group_requester_ticket,
            $survey_recipient_ticket,
            $survey_answered_ticket,
            $survey_expired_ticket,
        ] = $this->createItems(
            Ticket::class,
            [
                [
                    'name' => 'survey_requester',
                    'content' => 'survey ticket content',
                    '_users_id_requester' => $user->getID(),
                    'status' => Ticket::CLOSED,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'survey_group_requester',
                    'content' => 'survey group ticket content',
                    '_groups_id_requester' => $group->getID(),
                    'status' => Ticket::CLOSED,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'survey_recipient',
                    'content' => 'survey recipient ticket content',
                    'users_id_recipient' => $user->getID(),
                    '_skip_auto_assign' => true,
                    'status' => Ticket::CLOSED,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'survey_answered',
                    'content' => 'survey answered ticket content',
                    '_users_id_requester' => $user->getID(),
                    'status' => Ticket::CLOSED,
                    'entities_id' => $entities_id,
                ],
                [
                    'name' => 'survey_expired',
                    'content' => 'survey expired ticket content',
                    '_users_id_requester' => $user->getID(),
                    'status' => Ticket::CLOSED,
                    // Closed more than Entity::MAX_INQUEST_DURATION_DAYS days ago: must NOT appear.
                    'date' => '2020-01-01 00:00:00',
                    'closedate' => '2020-01-01 00:00:00',
                    'entities_id' => $entities_id,
                ],
            ]
        );
        $survey_tickets = [
            $survey_requester_ticket,
            $survey_group_requester_ticket,
            $survey_recipient_ticket,
            $survey_answered_ticket,
            $survey_expired_ticket,
        ];

        foreach ([$survey_requester_ticket, $survey_group_requester_ticket, $survey_recipient_ticket] as $survey_ticket) {
            $this->createItem(TicketSatisfaction::class, [
                'tickets_id' => $survey_ticket->getID(),
                'type'       => CommonITILSatisfaction::TYPE_INTERNAL,
                'date_begin' => $_SESSION['glpi_currenttime'],
            ]);
        }

        // Survey already answered: must NOT appear.
        $this->createItem(TicketSatisfaction::class, [
            'tickets_id'    => $survey_answered_ticket->getID(),
            'type'          => CommonITILSatisfaction::TYPE_INTERNAL,
            'date_begin'    => $_SESSION['glpi_currenttime'],
            'date_answered' => $_SESSION['glpi_currenttime'],
        ]);

        $this->createItem(TicketSatisfaction::class, [
            'tickets_id' => $survey_expired_ticket->getID(),
            'type'       => CommonITILSatisfaction::TYPE_INTERNAL,
            'date_begin' => '2020-01-01 00:00:00',
        ]);

        $tickets = array_merge(
            $incoming_tickets,
            $waiting_tickets,
            $solved_tickets,
            $tovalidate_tickets,
            $rejected_tickets,
            $solution_rejected_tickets,
            $survey_tickets
        );

        // Log in as the test user and change to the created profile
        $this->login($user->fields['name'], 'testShowCentralListRights_password');

        Session::changeProfile($profile->getID());

        // Answering a validation is only allowed to its target, so this must happen
        // once logged in as the test user.
        $this->updateItem(TicketValidation::class, $tovalidate_accepted_validation->getID(), [
            'status' => CommonITILValidation::ACCEPTED,
        ]);
        foreach ([$rejected_assign_validation, $rejected_group_assign_validation, $rejected_closed_validation] as $validation) {
            $this->updateItem(TicketValidation::class, $validation->getID(), [
                'status'             => CommonITILValidation::REFUSED,
                'comment_validation' => 'refused for test purposes',
            ]);
        }

        // Run every provider case
        foreach (self::showCentralListRightsProvider() as $case) {
            $status = $case['status'];
            $rights = $case['rights'];
            $expected_tickets = $case['expected_tickets'];
            $showgrouptickets = $case['showgrouptickets'];
            $validation_rights = $case['validation_rights'] ?? [];

            $this->updateItem(ProfileRight::class, $ticket_profile_right->getID(), ['rights' => 0]);
            $this->updateItem(ProfileRight::class, $validation_profile_right->getID(), ['rights' => 0]);

            foreach ($rights as $right) {
                $this->addRightToProfile($profile->fields['name'], Ticket::$rightname, $right);
            }
            foreach ($validation_rights as $right) {
                $this->addRightToProfile($profile->fields['name'], TicketValidation::$rightname, $right);
            }

            Session::changeProfile($profile->getID());

            // Show the central list of tickets and capture the output
            $output = Ticket::showCentralList(0, $status, $showgrouptickets, false);

            // Extract ticket IDs from the output using regex
            preg_match_all('/ticket\.form\.php\?id=(\d+)/', (string) $output, $matches);
            $found_ids = array_map('intval', $matches[1]);

            // Assert that the number of found tickets matches the expected count
            $this->assertCount(
                count($expected_tickets),
                $found_ids,
            );

            // Assert that each expected ticket is present in the found IDs
            foreach ($tickets as $ticket) {
                $name = $ticket->fields['name'];
                $this->assertSame(
                    in_array($name, $expected_tickets, true),
                    in_array($ticket->getID(), $found_ids, true),
                );
            }
        }
    }

    public function testUpdateFormRequiresAccessToTheTicket(): void
    {
        $this->login();
        $entity_1 = getItemByTypeName(Entity::class, '_test_child_1', true);
        $entity_2 = getItemByTypeName(Entity::class, '_test_child_2', true);
        $ticket_1 = $this->createItem(Ticket::class, ['name' => 'Ticket 1', 'content' => 'Content', 'entities_id' => $entity_1]);
        $ticket_2 = $this->createItem(Ticket::class, ['name' => 'Ticket 2', 'content' => 'Content', 'entities_id' => $entity_2]);

        // A technician that can only access the first entity
        $this->createItem(User::class, [
            'name'          => 'restricted_technician',
            'password'      => 'Restricted-Pass-123!',
            'password2'     => 'Restricted-Pass-123!',
            '_profiles_id'  => getItemByTypeName(Profile::class, 'Technician', true),
            '_entities_id'  => $entity_1,
            '_is_recursive' => 0,
        ], skip_fields: ['password', 'password2']);
        $this->login('restricted_technician', 'Restricted-Pass-123!');
        $this->assertTrue(Ticket::canUpdate());
        $this->assertFalse((new Ticket())->can($ticket_2->getID(), READ));

        $submit = function (Ticket $ticket, string $name): ?\Throwable {
            $_POST = ['update' => 1, 'id' => $ticket->getID(), 'name' => $name];
            $exception = null;
            try {
                include GLPI_ROOT . '/front/ticket.form.php';
            } catch (\Throwable $e) {
                $exception = $e;
            } finally {
                $_POST = [];
            }
            return $exception;
        };

        // The ticket of the other entity cannot be updated
        $this->assertInstanceOf(AccessDeniedHttpException::class, $submit($ticket_2, 'Updated'));
        $this->assertTrue($ticket_2->getFromDB($ticket_2->getID()));
        $this->assertSame('Ticket 2', $ticket_2->fields['name']);

        // The ticket of the entity of the technician can be updated
        $this->assertNotInstanceOf(AccessDeniedHttpException::class, $submit($ticket_1, 'Updated'));
        $this->assertTrue($ticket_1->getFromDB($ticket_1->getID()));
        $this->assertSame('Updated', $ticket_1->fields['name']);
    }

    public function testReassignDoesNotNotifyRemovedTechnician(): void
    {
        global $CFG_GLPI;

        $CFG_GLPI['use_notifications'] = 1;
        $CFG_GLPI['notifications_mailing'] = 1;

        $this->login();
        $this->setEntity('Root entity', true);

        $old_tech = getItemByTypeName(User::class, 'tech');
        $new_tech = getItemByTypeName(User::class, TU_USER);
        foreach ([$old_tech, $new_tech] as $user) {
            $this->createItem(UserEmail::class, [
                'users_id'   => $user->getID(),
                'is_default' => 1,
                'email'      => $user->fields['name'] . '@reassign.test',
            ]);
        }

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'reassign notif',
            'content'     => 'reassign notif',
            'entities_id' => 0,
            '_actors'     => [
                'assign' => [
                    ['itemtype' => 'User', 'items_id' => $old_tech->getID(), 'use_notification' => 1],
                ],
            ],
        ]);

        $this->updateItem(Ticket::class, $ticket->getID(), [
            '_actors' => [
                'assign' => [
                    ['itemtype' => 'User', 'items_id' => $new_tech->getID(), 'use_notification' => 1],
                ],
            ],
        ]);

        $recipients = array_column(
            getAllDataFromTable('glpi_queuednotifications', [
                'itemtype' => Ticket::class,
                'items_id' => $ticket->getID(),
                'event'    => 'assign_user',
            ]),
            'recipient'
        );
        $this->assertContains($new_tech->fields['name'] . '@reassign.test', $recipients);
        $this->assertNotContains($old_tech->fields['name'] . '@reassign.test', $recipients);
    }

    public function testAddingSeveralTechniciansNotifiesEachOnce(): void
    {
        global $CFG_GLPI;

        $CFG_GLPI['use_notifications'] = 1;
        $CFG_GLPI['notifications_mailing'] = 1;

        $this->login();
        $this->setEntity('Root entity', true);

        $techs = [getItemByTypeName(User::class, 'tech'), getItemByTypeName(User::class, TU_USER)];
        $actors = [];
        foreach ($techs as $user) {
            $this->createItem(UserEmail::class, [
                'users_id'   => $user->getID(),
                'is_default' => 1,
                'email'      => $user->fields['name'] . '@several.test',
            ]);
            $actors[] = ['itemtype' => 'User', 'items_id' => $user->getID(), 'use_notification' => 1];
        }

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'several techs',
            'content'     => 'several techs',
            'entities_id' => 0,
        ]);
        $this->updateItem(Ticket::class, $ticket->getID(), ['_actors' => ['assign' => $actors]]);

        $recipients = array_column(
            getAllDataFromTable('glpi_queuednotifications', [
                'itemtype' => Ticket::class,
                'items_id' => $ticket->getID(),
                'event'    => 'assign_user',
            ]),
            'recipient'
        );
        foreach ($techs as $user) {
            $this->assertCount(1, array_keys($recipients, $user->fields['name'] . '@several.test'));
        }
    }

    public function testTimelineDisplaysTheInfoCardOfEachAuthor(): void
    {
        $this->login();

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Timeline authors',
            'content'     => 'Timeline authors',
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);

        // Two authors, the first one having several entries
        $authors = [
            getItemByTypeName(User::class, TU_USER),
            getItemByTypeName(User::class, 'tech'),
            getItemByTypeName(User::class, TU_USER),
        ];
        $followups = [];
        foreach ($authors as $author) {
            $followups[] = $this->createItem(ITILFollowup::class, [
                'itemtype' => Ticket::class,
                'items_id' => $ticket->getID(),
                'content'  => 'Followup of ' . $author->fields['name'],
                'users_id' => $author->getID(),
            ]);
        }

        ob_start();
        $ticket->showForm($ticket->getID());
        $crawler = new Crawler(ob_get_clean());

        foreach ($followups as $index => $followup) {
            $author = $authors[$index];
            $entry  = $crawler->filter('#ITILFollowup_' . $followup->getID());
            $this->assertCount(1, $entry);

            $this->assertStringContainsString(
                $author->getFriendlyName(),
                $entry->filter('.timeline-header .creator')->text()
            );

            // One info card for the picture of the author, another one for its name
            $info_cards = $entry->filter('.user-info-card');
            $this->assertCount(2, $info_cards);
            foreach ($info_cards as $info_card) {
                $info_card = new Crawler($info_card);
                $this->assertSame($author->getFriendlyName(), $info_card->filter('.card-title')->text());
                $this->assertStringContainsString(
                    'user.form.php?id=' . $author->getID(),
                    $info_card->filter('.card-title a')->attr('href')
                );
            }
        }
    }

    public function testTimelineQueriesOnAuthorsDoNotDependOnEntriesCount(): void
    {
        $this->login();

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Timeline queries',
            'content'     => 'Timeline queries',
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);
        $author = getItemByTypeName(User::class, 'tech');
        $add_followup = function () use ($ticket, $author): void {
            $this->createItem(ITILFollowup::class, [
                'itemtype' => Ticket::class,
                'items_id' => $ticket->getID(),
                'content'  => 'Followup',
                'users_id' => $author->getID(),
            ]);
        };

        // Number of queries run on the users and on their emails to display the ticket
        $count_queries = static function () use ($ticket): array {
            $_SESSION['glpi_use_mode'] = Session::DEBUG_MODE;
            $before = count(\Glpi\Debug\Profile::getCurrent()->getDebugInfo()['sql']['queries'] ?? []);
            ob_start();
            $ticket->showForm($ticket->getID());
            ob_end_clean();
            $queries = array_slice(\Glpi\Debug\Profile::getCurrent()->getDebugInfo()['sql']['queries'], $before);
            $_SESSION['glpi_use_mode'] = Session::NORMAL_MODE;

            $counts = [];
            foreach (['glpi_users', 'glpi_useremails'] as $table) {
                $counts[$table] = count(array_filter(
                    $queries,
                    static fn(array $query): bool => str_contains($query['query'], "FROM `$table`")
                ));
            }
            return $counts;
        };

        $add_followup();
        $count_queries(); // The first display fills the caches
        $expected = $count_queries();
        $this->assertGreaterThan(0, $expected['glpi_users']);
        $this->assertGreaterThan(0, $expected['glpi_useremails']);

        for ($i = 0; $i < 5; $i++) {
            $add_followup();
        }

        // An author is loaded once, and so are the data of its info card, whatever the number of its entries
        $this->assertSame($expected, $count_queries());
    }
}
