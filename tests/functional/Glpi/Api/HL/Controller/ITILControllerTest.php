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

namespace tests\units\Glpi\Api\HL\Controller;

use Change;
use ChangeValidation;
use CommonITILObject;
use CommonITILTask;
use Glpi\Api\HL\Middleware\InternalAuthMiddleware;
use Glpi\Http\Request;
use Glpi\Tests\HLAPITestCase;
use Group_User;
use ITILFollowup;
use ITILSolution;
use PHPUnit\Framework\Attributes\DataProvider;
use Problem;
use Ticket;
use TicketValidation;
use User;

class ITILControllerTest extends HLAPITestCase
{
    public function testCreateGetUpdateDelete()
    {
        $this->login();
        $itil_types = ['Ticket', 'Change', 'Problem'];
        $func_name = __FUNCTION__;

        foreach ($itil_types as $itil_type) {
            $this->api->autoTestCRUD('/Assistance/' . $itil_type, [
                'name' => $func_name,
                'content' => 'test',
                'entity' => getItemByTypeName('Entity', '_test_root_entity', true),
                'status' => 1,
            ], [
                'name' => $func_name . '2',
                'status' => 6,
            ]);
        }
    }

    public function testCreateGetUpdateDeleteFollowup()
    {
        $this->login();
        $itil_types = ['Ticket', 'Change', 'Problem'];

        foreach ($itil_types as $itil_type) {
            // Create ITIL Object
            $request = new Request('POST', '/Assistance/' . $itil_type);
            $request->setParameter('name', __FUNCTION__);
            $request->setParameter('content', 'test');
            $request->setParameter('entity', getItemByTypeName('Entity', '_test_root_entity', true));
            $itil_base_path = null;
            $this->api->call($request, function ($call) use ($itil_type, &$itil_base_path) {
                $call->response
                    ->isOK()
                    ->headers(function ($headers) use ($itil_type, &$itil_base_path) {
                        $this->assertStringContainsString('/Assistance/' . $itil_type, $headers['Location']);
                        $itil_base_path = $headers['Location'];
                    });
            });

            $this->api->autoTestCRUD($itil_base_path . '/Timeline/Followup', [
                'content' => 'test',
            ]);
        }
    }

    public function testCreateGetUpdateDeleteTask()
    {
        $this->login();
        $itil_types = ['Ticket', 'Change', 'Problem'];

        foreach ($itil_types as $itil_type) {
            // Create ITIL Object
            $request = new Request('POST', '/Assistance/' . $itil_type);
            $request->setParameter('name', __FUNCTION__);
            $request->setParameter('content', 'test');
            $request->setParameter('entity', getItemByTypeName('Entity', '_test_root_entity', true));
            $itil_base_path = null;
            $this->api->call($request, function ($call) use ($itil_type, &$itil_base_path) {
                $call->response
                    ->isOK()
                    ->headers(function ($headers) use ($itil_type, &$itil_base_path) {
                        $this->assertStringContainsString('/Assistance/' . $itil_type, $headers['Location']);
                        $itil_base_path = $headers['Location'];
                    });
            });

            $this->api->autoTestCRUD($itil_base_path . '/Timeline/Task', [
                'content' => 'test',
            ]);
        }
    }

    public function testGetTimeline()
    {
        $this->login();
        $itil_types = ['Ticket', 'Change', 'Problem'];

        foreach ($itil_types as $itil_type) {
            // Create ITIL Object
            $request = new Request('POST', '/Assistance/' . $itil_type);
            $request->setParameter('name', __FUNCTION__);
            $request->setParameter('content', 'test');
            $request->setParameter('entity', getItemByTypeName('Entity', '_test_root_entity', true));
            $itil_base_path = null;
            $this->api->call($request, function ($call) use ($itil_type, &$itil_base_path) {
                $call->response
                    ->isOK()
                    ->headers(function ($headers) use ($itil_type, &$itil_base_path) {
                        $this->assertStringContainsString('/Assistance/' . $itil_type, $headers['Location']);
                        $itil_base_path = $headers['Location'];
                    });
            });

            // Create 2 followups and tasks
            $subtypes = ['Followup', 'Task'];
            foreach ($subtypes as $subtype) {
                for ($i = 0; $i < 2; $i++) {
                    $request = new Request('POST', $itil_base_path . '/Timeline/' . $subtype);
                    $request->setParameter('content', 'test' . $i);
                    $this->api->call($request, function ($call) {
                        $call->response->isOK();
                    });
                }
            }

            // Get timeline
            $this->api->call(new Request('GET', $itil_base_path . '/Timeline'), function ($call) {
                $call->response
                    ->isOK()
                    ->jsonContent(function ($content) {
                        $this->assertGreaterThanOrEqual(4, count($content));
                        // Ensure there are 2 items with type=Task and 2 items with type=Followup
                        $remaining_matches = [
                            'Task' => ['test0' => 1, 'test1' => 1],
                            'Followup' => ['test0' => 1, 'test1' => 1],
                        ];
                        $tasks = array_filter($content, static function ($item) {
                            return $item['type'] === 'Task';
                        });
                        $this->assertCount(2, $tasks);
                        foreach ($tasks as $task) {
                            unset($remaining_matches['Task'][$task['item']['content']]);
                        }

                        $fups = array_filter($content, static function ($item) {
                            return $item['type'] === 'Followup';
                        });
                        $this->assertCount(2, $fups);
                        foreach ($fups as $fup) {
                            unset($remaining_matches['Followup'][$fup['item']['content']]);
                        }

                        $this->assertEmpty($remaining_matches['Task']);
                        $this->assertEmpty($remaining_matches['Followup']);
                    });
            });
        }
    }

    public function getSpecificTimelineType()
    {
        $this->login();
        $itil_types = ['Ticket', 'Change', 'Problem'];
        $subtypes = ['Followup', 'Task'];

        foreach ($itil_types as $itil_type) {
            // Create ITIL Object
            $request = new Request('POST', '/Assistance/' . $itil_type);
            $request->setParameter('name', __FUNCTION__);
            $request->setParameter('content', 'test');
            $request->setParameter('entity', getItemByTypeName('Entity', '_test_root_entity', true));
            $itil_base_path = null;
            $this->api->call($request, function ($call) use ($itil_type, &$itil_base_path) {
                $call->response
                    ->isOK()
                    ->headers(function ($headers) use ($itil_type, &$itil_base_path) {
                        $this->array($headers)->hasKey('Location');
                        $this->string($headers['Location'])->isNotEmpty();
                        $this->string($headers['Location'])->contains('/Assistance/' . $itil_type);
                        $itil_base_path = $headers['Location'];
                    });
            });

            // Create 2 of the specific subtypes
            foreach ($subtypes as $subtype) {
                for ($i = 0; $i < 2; $i++) {
                    $request = new Request('POST', $itil_base_path . '/Timeline/' . $subtype);
                    $request->setParameter('content', 'test' . $i);
                    $this->api->call($request, function ($call) {
                        $call->response->isOK();
                    });
                }
            }

            // Get the specific subtype
            foreach ($subtypes as $subtype) {
                $this->api->call(new Request('GET', $itil_base_path . '/Timeline/' . $subtype), function ($call) use ($subtype) {
                    $call->response
                        ->isOK()
                        ->jsonContent(function ($content) use ($subtype) {
                            $this->array($content)->hasSize(2);
                            $this->array(array_column($content, '_itemtype'))->isEqualTo([$subtype, $subtype]);
                        });
                });
            }
        }
    }

    public function testCRUDRecurringITIL()
    {
        $this->login();
        $func_name = __FUNCTION__;

        foreach (['Ticket', 'Change'] as $itil_type) {
            // Create a ITIL template
            $template_class = $itil_type . 'Template';
            $template = new $template_class();
            $this->assertGreaterThan(0, $templates_id = $template->add([
                'name' => __FUNCTION__,
                'content' => 'test',
                'is_recursive' => 1,
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ]));

            $this->api->autoTestCRUD('/Assistance/Recurring' . $itil_type, [
                'name' => $func_name,
                'template' => $templates_id,
            ]);
        }
    }

    /**
     * Make sure users cannot change the parent of a timeline subitem
     * @return void
     */
    public function testBlockOverridingParentItem()
    {
        $this->loginWeb();

        $ticket = new Ticket();
        $this->assertGreaterThan(0, $tickets_id = $ticket->add([
            'name' => __FUNCTION__,
            'content' => 'test',
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]));

        $fup = new ITILFollowup();
        $task = new \TicketTask();
        $solution = new ITILSolution();
        $validation = new TicketValidation();
        $document = new \Document();
        $document_item = new \Document_Item();

        // Create a followup
        $this->assertGreaterThan(0, $fup_id = $fup->add([
            'name' => __FUNCTION__,
            'content' => 'test',
            'itemtype' => 'Ticket',
            'items_id' => $tickets_id,
        ]));

        // Create a task
        $this->assertGreaterThan(0, $task_id = $task->add([
            'name' => __FUNCTION__,
            'content' => 'test',
            'tickets_id' => $tickets_id,
        ]));

        // Create a solution
        $this->assertGreaterThan(0, $solution_id = $solution->add([
            'name' => __FUNCTION__,
            'content' => 'test',
            'itemtype' => 'Ticket',
            'items_id' => $tickets_id,
        ]));

        // Create a validation
        $this->assertGreaterThan(0, $validation_id = $validation->add([
            'name' => __FUNCTION__,
            'content' => 'test',
            'tickets_id' => $tickets_id,
            'itemtype_target' => 'User',
            'items_id_target' => 2,
        ]));

        // Create a document
        $this->assertGreaterThan(0, $document_id = $document->add([
            'name' => __FUNCTION__,
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]));

        // Link the document to the ticket
        $this->assertGreaterThan(0, $document_item_id = $document_item->add([
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            'documents_id' => $document_id,
            'itemtype' => 'Ticket',
            'items_id' => $tickets_id,
        ]));

        // Need to login to use the API
        $this->login('glpi', 'glpi');

        // Try to change the parent of the followup
        $request = new Request('PATCH', "/Assistance/Ticket/$tickets_id/Timeline/Followup/$fup_id");
        $request->setParameter('itemtype', 'Change');
        $request->setParameter('items_id', $tickets_id + 1);
        $this->api->call($request, function ($call) {
            $call->response->isOK();
        });
        // verify the parent was not changed
        $this->api->call(new Request('GET', "/Assistance/Ticket/$tickets_id/Timeline/Followup/$fup_id"), function ($call) use ($tickets_id) {
            $call->response->isOK();
            $call->response->jsonContent(function ($content) use ($tickets_id) {
                $this->assertEquals($tickets_id, $content['items_id']);
                $this->assertEquals('Ticket', $content['itemtype']);
            });
        });

        // Try to change the parent of the task
        $request = new Request('PATCH', "/Assistance/Ticket/$tickets_id/Timeline/Task/$task_id");
        $request->setParameter('tickets_id', $tickets_id + 1);
        $this->api->call($request, function ($call) {
            $call->response->isOK();
        });
        // verify the parent was not changed
        $this->api->call(new Request('GET', "/Assistance/Ticket/$tickets_id/Timeline/Task/$task_id"), function ($call) use ($tickets_id) {
            $call->response->isOK();
            $call->response->jsonContent(function ($content) use ($tickets_id) {
                $this->assertEquals($tickets_id, $content['tickets_id']);
            });
        });

        // Try to change the parent of the solution
        $request = new Request('PATCH', "/Assistance/Ticket/$tickets_id/Timeline/Solution/$solution_id");
        $request->setParameter('itemtype', 'Change');
        $request->setParameter('items_id', $tickets_id + 1);
        $this->api->call($request, function ($call) {
            $call->response->isOK();
        });
        // verify the parent was not changed
        $this->api->call(new Request('GET', "/Assistance/Ticket/$tickets_id/Timeline/Solution/$solution_id"), function ($call) use ($tickets_id) {
            $call->response->isOK();
            $call->response->jsonContent(function ($content) use ($tickets_id) {
                $this->assertEquals($tickets_id, $content['items_id']);
                $this->assertEquals('Ticket', $content['itemtype']);
            });
        });

        // Try to change the parent of the validation
        $request = new Request('PATCH', "/Assistance/Ticket/$tickets_id/Timeline/Validation/$validation_id");
        $request->setParameter('tickets_id', $tickets_id + 1);
        $this->api->call($request, function ($call) {
            $call->response->isOK();
        });
        // verify the parent was not changed
        $this->api->call(new Request('GET', "/Assistance/Ticket/$tickets_id/Timeline/Validation/$validation_id"), function ($call) use ($tickets_id) {
            $call->response->isOK();
            $call->response->jsonContent(function ($content) use ($tickets_id) {
                $this->assertEquals($tickets_id, $content['tickets_id']);
            });
        });

        // Try to change the parent of the document
        $request = new Request('PATCH', "/Assistance/Ticket/$tickets_id/Timeline/Document/$document_item_id");
        $request->setParameter('itemtype', 'Change');
        $request->setParameter('items_id', $tickets_id + 1);
        $this->api->call($request, function ($call) {
            $call->response->isOK();
        });
        // verify the parent was not changed
        $this->api->call(new Request('GET', "/Assistance/Ticket/$tickets_id/Timeline/Document/$document_item_id"), function ($call) use ($tickets_id) {
            $call->response->isOK();
            $call->response->jsonContent(function ($content) use ($tickets_id) {
                $this->assertEquals($tickets_id, $content['items_id']);
                $this->assertEquals('Ticket', $content['itemtype']);
            });
        });
    }

    public function testCRUDNoRights()
    {
        /** @var array<class-string<CommonITILObject>, string> $itil_types */
        $itil_types = [
            Ticket::class => 'Ticket',
            Change::class => 'Change',
            Problem::class => 'Problem',
        ];

        foreach ($itil_types as $itil_type => $schema_name) {
            $this->api->autoTestCRUDNoRights(
                endpoint: '/Assistance/' . $schema_name,
                itemtype: $itil_type,
                items_id: getItemByTypeName($itil_type, strtolower('_' . $itil_type . '01'), true),
                deny_read: static function () use ($itil_type) {
                    // Access on validations affects `canView` of ITIL objects
                    $_SESSION['glpiactiveprofile'][TicketValidation::$rightname] = 0;
                    $_SESSION['glpiactiveprofile'][ChangeValidation::$rightname] = 0;
                    $_SESSION['glpiactiveprofile'][$itil_type::$rightname] = 0;
                }
            );
        }
    }

    public function testRestrictedRead()
    {
        $func_name = __FUNCTION__;
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        $_SESSION['glpiactiveprofile'][TicketValidation::$rightname] = 0;
        $_SESSION['glpiactiveprofile'][ChangeValidation::$rightname] = 0;

        /** @var class-string<CommonITILObject> $itil_type */
        foreach ([Change::class, Problem::class, Ticket::class] as $itil_type) {
            $this->createItems($itil_type, [
                [
                    'name' => $func_name . '1',
                    'content' => 'test',
                    'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                ],
                [
                    'name' => $func_name . '2',
                    'content' => 'test',
                    'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                    'users_id_recipient' => 1, // Some other user
                    '_users_id_requester' => 1, // Some other user
                    '_skip_auto_assign' => 1,
                ],
                [
                    'name' => $func_name . '3',
                    'content' => 'test',
                    'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                    'users_id_recipient' => 1, // Some other user,
                    '_users_id_requester' => $_SESSION['glpiID'],
                    '_skip_auto_assign' => 1,
                ],
                [
                    'name' => $func_name . '4',
                    'content' => 'test',
                    'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                    'users_id_recipient' => 1, // Some other user,
                    '_groups_id_requester' => getItemByTypeName('Group', '_test_group_1', true),
                    '_skip_auto_assign' => 1,
                ],
                [
                    'name' => $func_name . '5',
                    'content' => 'test',
                    'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                    'users_id_recipient' => 1, // Some other user,
                    '_groups_id_requester' => getItemByTypeName('Group', '_test_group_2', true), // Some other group,
                    '_skip_auto_assign' => 1,
                ],
                [
                    'name' => $func_name . '6',
                    'content' => 'test',
                    'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                    'users_id_recipient' => 1, // Some other user
                    '_users_id_requester' => 1,
                    '_users_id_assign' => $_SESSION['glpiID'],
                    '_skip_auto_assign' => 1,
                ],
                [
                    'name' => $func_name . '7',
                    'content' => 'test',
                    'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                    'users_id_recipient' => 1, // Some other user
                    '_users_id_requester' => 1,
                    '_groups_id_assign' => getItemByTypeName('Group', '_test_group_1', true),
                    '_skip_auto_assign' => 1,
                ],
                [
                    'name' => $func_name . '8',
                    'content' => 'test',
                    'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                    'status' => CommonITILObject::ASSIGNED,
                    'users_id_recipient' => 1, // Some other user
                    '_users_id_requester' => 1, // Some other user
                    '_skip_auto_assign' => 1,
                ],
            ]);
            $_SESSION['glpigroups'][] = getItemByTypeName('Group', '_test_group_1', true); // Group of the ticket
            $request = new Request('GET', '/Assistance/' . $itil_type);
            $request->setParameter('filter', ['name=ilike=' . $func_name . '*']);

            if ($itil_type !== Ticket::class) {
                $_SESSION['glpiactiveprofile'][$itil_type::$rightname] = CommonITILObject::READMY;
                $this->api->call($request, function ($call) use ($func_name) {
                    $call->response
                        ->isOK()
                        ->jsonContent(function ($content) use ($func_name) {
                            $readable_names = array_column($content, 'name');
                            $this->assertCount(5, $readable_names);
                            $this->assertContains($func_name . '1', $readable_names);
                            $this->assertContains($func_name . '3', $readable_names);
                            $this->assertContains($func_name . '4', $readable_names);
                            $this->assertContains($func_name . '6', $readable_names);
                            $this->assertContains($func_name . '7', $readable_names);
                        });
                });
            } else {
                $_SESSION['glpiactiveprofile'][$itil_type::$rightname] = CommonITILObject::READMY;
                $this->api->call($request, function ($call) use ($func_name) {
                    $call->response
                        ->isOK()
                        ->jsonContent(function ($content) use ($func_name) {
                            $readable_names = array_column($content, 'name');
                            $this->assertCount(2, $readable_names);
                            $this->assertContains($func_name . '1', $readable_names);
                            $this->assertContains($func_name . '3', $readable_names);
                        });
                });

                $_SESSION['glpiactiveprofile'][$itil_type::$rightname] = Ticket::READGROUP;
                $this->api->call($request, function ($call) use ($func_name) {
                    $call->response
                        ->isOK()
                        ->jsonContent(function ($content) use ($func_name) {
                            $readable_names = array_column($content, 'name');
                            $this->assertContains($func_name . '4', $readable_names);
                        });
                });

                $_SESSION['glpiactiveprofile'][$itil_type::$rightname] = Ticket::OWN;
                $this->api->call($request, function ($call) use ($func_name) {
                    $call->response
                        ->isOK()
                        ->jsonContent(function ($content) use ($func_name) {
                            $readable_names = array_column($content, 'name');
                            $this->assertCount(1, $readable_names);
                            $this->assertContains($func_name . '6', $readable_names);
                        });
                });

                $_SESSION['glpiactiveprofile'][$itil_type::$rightname] = Ticket::READASSIGN;
                $this->api->call($request, function ($call) use ($func_name) {
                    $call->response
                        ->isOK()
                        ->jsonContent(function ($content) use ($func_name) {
                            $readable_names = array_column($content, 'name');
                            $this->assertCount(2, $readable_names);
                            $this->assertContains($func_name . '6', $readable_names);
                            $this->assertContains($func_name . '7', $readable_names);
                        });
                });

                $_SESSION['glpiactiveprofile'][$itil_type::$rightname] = Ticket::READNEWTICKET;
                $this->api->call($request, function ($call) use ($func_name) {
                    $call->response
                        ->isOK()
                        ->jsonContent(function ($content) use ($func_name) {
                            $readable_names = array_column($content, 'name');
                            $this->assertCount(5, $readable_names);
                            $this->assertContains($func_name . '1', $readable_names);
                            $this->assertContains($func_name . '2', $readable_names);
                            $this->assertContains($func_name . '3', $readable_names);
                            $this->assertContains($func_name . '4', $readable_names);
                            $this->assertContains($func_name . '5', $readable_names);
                        });
                });
            }
        }
    }

    public static function timelineParentProvider(): iterable
    {
        foreach ([Ticket::class, Change::class, Problem::class] as $itil_type) {
            yield "$itil_type in another entity" => [$itil_type, '_test_child_2', CommonITILObject::READALL];
            yield "$itil_type of another user" => [$itil_type, '_test_child_1', CommonITILObject::READMY];
        }
    }

    /**
     * Timeline items must not be readable when their parent item is not readable.
     */
    #[DataProvider('timelineParentProvider')]
    public function testTimelineItemsNotReadableWithoutParent(string $itil_type, string $hidden_entity, int $right): void
    {
        global $DB;

        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $parents = [];
        $subitems = [];
        foreach (['readable' => '_test_child_1', 'hidden' => $hidden_entity] as $case => $entity) {
            // The current user must not be an actor of the hidden item
            $users_id = getItemByTypeName('User', $case === 'hidden' ? 'normal' : TU_USER, true);
            $parent_id = $this->createItem($itil_type, [
                'name' => $case,
                'content' => 'test',
                'entities_id' => getItemByTypeName('Entity', $entity, true),
                'users_id_recipient' => $users_id,
                '_users_id_requester' => $users_id,
                '_skip_auto_assign' => 1,
            ])->getID();
            $parents[$case] = $parent_id;

            $polymorphic_link = ['itemtype' => $itil_type, 'items_id' => $parent_id];
            $inputs = [
                'Followup' => [ITILFollowup::class, $polymorphic_link],
                'Task' => [$itil_type::getTaskClass(), [$itil_type::getForeignKeyField() => $parent_id]],
                'Solution' => [ITILSolution::class, $polymorphic_link],
            ];
            foreach ($inputs as $subtype => [$subitem_class, $link]) {
                // Direct insertion, the parent status and actors must not be altered
                $this->assertTrue($DB->insert($subitem_class::getTable(), $link + ['content' => 'test']));
                $subitems[$case][$subtype] = $DB->insertId();
            }
        }

        $this->setEntity('_test_child_1', false);
        $_SESSION['glpiactiveprofile'][$itil_type::$rightname] = $right;

        $readable_path = "/Assistance/$itil_type/{$parents['readable']}";
        $hidden_path = "/Assistance/$itil_type/{$parents['hidden']}";

        $this->api->call(new Request('GET', $readable_path), fn($call) => $call->response->isOK());
        $this->api->call(new Request('GET', $hidden_path), fn($call) => $call->response->isNotFoundError());

        $this->api->call(new Request('GET', "$readable_path/Timeline"), function ($call) {
            $call->response->isOK()->jsonContent(function ($content) {
                $this->assertEqualsCanonicalizing(['Followup', 'Task', 'Solution'], array_column($content, 'type'));
            });
        });
        $this->api->call(new Request('GET', "$hidden_path/Timeline"), fn($call) => $call->response->isNotFoundError());

        foreach (['Followup', 'Task', 'Solution'] as $subtype) {
            $readable_subitem_id = $subitems['readable'][$subtype];
            $hidden_subitem_id = $subitems['hidden'][$subtype];

            $this->api->call(new Request('GET', "$readable_path/Timeline/$subtype/$readable_subitem_id"), fn($call) => $call->response->isOK());
            $this->api->call(new Request('GET', "$hidden_path/Timeline/$subtype"), fn($call) => $call->response->isNotFoundError());
            $this->api->call(new Request('GET', "$hidden_path/Timeline/$subtype/$hidden_subitem_id"), fn($call) => $call->response->isNotFoundError());

            // Same boundary for the searches that are not done through the parent
            $schema = $subtype === 'Task' ? $itil_type::getTaskClass() : $subtype;
            $this->graphql->call("query { $schema(limit: 1000) { id } }", function ($call) use ($schema, $readable_subitem_id, $hidden_subitem_id) {
                $call->response->isOK()->data($schema, function ($items) use ($readable_subitem_id, $hidden_subitem_id) {
                    $ids = array_column($items, 'id');
                    $this->assertContains($readable_subitem_id, $ids);
                    $this->assertNotContains($hidden_subitem_id, $ids);
                });
            });
        }
    }

    /**
     * Check that a timeline item is readable, or not, both with its timeline route and with GraphQL.
     */
    private function checkTimelineItemReadability(string $path, string $schema, int $subitem_id, bool $is_readable): void
    {
        $this->api->call(new Request('GET', $path), function ($call) use ($is_readable) {
            $is_readable ? $call->response->isOK() : $call->response->isNotFoundError();
        });
        $this->graphql->call("query { $schema(limit: 1000) { id } }", function ($call) use ($schema, $subitem_id, $is_readable) {
            $call->response->isOK()->data($schema, function ($items) use ($subitem_id, $is_readable) {
                $this->assertSame($is_readable, in_array($subitem_id, array_column($items, 'id'), true));
            });
        });
    }

    public static function restrictedTimelineReaderProvider(): iterable
    {
        yield 'approver without any ticket right' => [
            'ticket_right' => 0,
            'validation_right' => TicketValidation::VALIDATEREQUEST,
            'is_approver' => true,
            'is_readable' => true,
        ];
        yield 'approver of another ticket' => [
            'ticket_right' => 0,
            'validation_right' => TicketValidation::VALIDATEREQUEST,
            'is_approver' => false,
            'is_readable' => false,
        ];
        yield 'not assigned technician without group' => [
            'ticket_right' => Ticket::READASSIGN,
            'validation_right' => 0,
            'is_approver' => false,
            'is_readable' => false,
        ];
    }

    #[DataProvider('restrictedTimelineReaderProvider')]
    public function testTimelineReadableByRestrictedUsers(int $ticket_right, int $validation_right, bool $is_approver, bool $is_readable): void
    {
        global $DB;

        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $other_users_id = getItemByTypeName('User', 'normal', true);
        $tickets_id = $this->createItem(Ticket::class, [
            'name' => __FUNCTION__,
            'content' => 'test',
            'entities_id' => $this->getTestRootEntity(true),
            'users_id_recipient' => $other_users_id,
            '_users_id_requester' => $other_users_id,
            '_skip_auto_assign' => 1,
        ])->getID();
        $this->assertTrue($DB->insert(ITILFollowup::getTable(), [
            'itemtype' => Ticket::class,
            'items_id' => $tickets_id,
            'content' => 'test',
        ]));
        $followups_id = $DB->insertId();
        $this->assertTrue($DB->insert(TicketValidation::getTable(), [
            'entities_id' => $this->getTestRootEntity(true),
            'tickets_id' => $tickets_id,
            'itemtype_target' => 'User',
            'items_id_target' => $is_approver ? $_SESSION['glpiID'] : $other_users_id,
        ]));

        $_SESSION['glpigroups'] = [];
        $_SESSION['glpiactiveprofile'][Ticket::$rightname] = $ticket_right;
        $_SESSION['glpiactiveprofile'][TicketValidation::$rightname] = $validation_right;

        $this->checkTimelineItemReadability("/Assistance/Ticket/$tickets_id/Timeline/Followup/$followups_id", 'Followup', $followups_id, $is_readable);
    }

    public static function privateTimelineItemReaderProvider(): iterable
    {
        foreach ([Ticket::class, Change::class, Problem::class] as $itil_type) {
            foreach (['Followup', 'Task'] as $subitem_type) {
                yield "$itil_type $subitem_type of the author" => [$itil_type, $subitem_type, 'author', 'central', 0, true];
                yield "$itil_type $subitem_type of the author in helpdesk" => [$itil_type, $subitem_type, 'author', 'helpdesk', 0, false];
                yield "$itil_type $subitem_type of others" => [$itil_type, $subitem_type, 'none', 'central', 0, false];
                yield "$itil_type $subitem_type of others in helpdesk" => [$itil_type, $subitem_type, 'none', 'helpdesk', 0, false];
            }
            $groups_right = CommonITILTask::SEEPRIVATEGROUPS;
            yield "$itil_type Followup of a group member" => [$itil_type, 'Followup', 'group', 'central', $groups_right, true];
            yield "$itil_type Followup of a group member without the right" => [$itil_type, 'Followup', 'group', 'central', 0, false];
            yield "$itil_type Followup of a group member in helpdesk" => [$itil_type, 'Followup', 'group', 'helpdesk', $groups_right, true];
            yield "$itil_type Followup of a member of another group" => [$itil_type, 'Followup', 'other_group', 'central', $groups_right, false];
            yield "$itil_type Task assigned to the user" => [$itil_type, 'Task', 'tech', 'central', 0, true];
            yield "$itil_type Task assigned to the user in helpdesk" => [$itil_type, 'Task', 'tech', 'helpdesk', 0, false];
            yield "$itil_type Task assigned to a group of the user" => [$itil_type, 'Task', 'group', 'central', $groups_right, true];
            yield "$itil_type Task assigned to a group of the user without the right" => [$itil_type, 'Task', 'group', 'central', 0, false];
            yield "$itil_type Task assigned to a group of the user in helpdesk" => [$itil_type, 'Task', 'group', 'helpdesk', $groups_right, false];
            yield "$itil_type Task assigned to another group" => [$itil_type, 'Task', 'other_group', 'central', $groups_right, false];
        }
    }

    #[DataProvider('privateTimelineItemReaderProvider')]
    public function testPrivateTimelineItemReadableByRelatedUsers(
        string $itil_type,
        string $subitem_type,
        string $reader_role,
        string $interface,
        int $groups_right,
        bool $is_readable
    ): void {
        global $DB;

        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $parent_id = $this->createItem($itil_type, [
            'name' => __FUNCTION__,
            'content' => 'test',
            'entities_id' => $this->getTestRootEntity(true),
        ])->getID();
        $groups_id = getItemByTypeName('Group', '_test_group_1', true);
        $users_id = $_SESSION['glpiID'];

        $input = [
            'content' => 'test',
            'is_private' => 1,
            'users_id' => $reader_role === 'author' ? $users_id : getItemByTypeName('User', 'normal', true),
        ];
        if ($subitem_type === 'Followup') {
            $class = ITILFollowup::class;
            $schema = 'Followup';
            $input += ['itemtype' => $itil_type, 'items_id' => $parent_id];
            if (in_array($reader_role, ['group', 'other_group'], true)) {
                $author = $this->createItem(User::class, ['name' => __FUNCTION__]);
                $this->createItem(Group_User::class, [
                    'users_id' => $author->getID(),
                    'groups_id' => $reader_role === 'group' ? $groups_id : getItemByTypeName('Group', '_test_group_2', true),
                ]);
                $input['users_id'] = $author->getID();
            }
        } else {
            $class = $schema = $itil_type::getTaskClass();
            $input += [
                $itil_type::getForeignKeyField() => $parent_id,
                'users_id_tech' => $reader_role === 'tech' ? $users_id : 0,
                'groups_id_tech' => match ($reader_role) {
                    'group' => $groups_id,
                    'other_group' => getItemByTypeName('Group', '_test_group_2', true),
                    default => 0,
                },
            ];
        }
        $this->assertTrue($DB->insert($class::getTable(), $input));
        $subitem_id = $DB->insertId();

        $_SESSION['glpigroups'] = [$groups_id];
        $_SESSION['glpiactiveprofile']['interface'] = $interface;
        $_SESSION['glpiactiveprofile'][$class::$rightname] = $class::SEEPUBLIC | $groups_right;

        $this->checkTimelineItemReadability("/Assistance/$itil_type/$parent_id/Timeline/$subitem_type/$subitem_id", $schema, $subitem_id, $is_readable);
    }

    public function testTimelineItemsSearchWithoutRight(): void
    {
        global $DB;

        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        foreach ([Ticket::class, Change::class, Problem::class] as $itil_type) {
            $parent_id = $this->createItem($itil_type, [
                'name' => __FUNCTION__,
                'content' => 'test',
                'entities_id' => $this->getTestRootEntity(true),
            ])->getID();
            $task_class = $itil_type::getTaskClass();
            $links = [
                'Followup' => [ITILFollowup::class, ['itemtype' => $itil_type, 'items_id' => $parent_id]],
                $task_class => [$task_class, [$itil_type::getForeignKeyField() => $parent_id]],
            ];

            foreach ($links as $schema => [$class, $link]) {
                $this->assertTrue($DB->insert($class::getTable(), $link + ['content' => 'test']));
                $query = "query { $schema(limit: 1000) { id content } }";

                $_SESSION['glpiactiveprofile'][$class::$rightname] = $class::SEEPUBLIC;
                $this->graphql->call($query, function ($call) use ($schema) {
                    $call->response->isOK()->data($schema, fn($items) => $this->assertNotEmpty($items));
                });

                $_SESSION['glpiactiveprofile'][$class::$rightname] = 0;
                $this->graphql->call($query, function ($call) {
                    $call->response->isCompletelyError();
                });
            }
        }
    }

    public function testCRUDTeamMembers()
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $original_ticket_rights = $_SESSION['glpiactiveprofile'][Ticket::$rightname];

        $ticket = $this->createItem(Ticket::class, [
            'name' => __FUNCTION__,
            'content' => 'test',
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);

        // Add team members
        $members = [
            ['type' => 'User', 'id' => 3, 'role' => 'requester'],
            ['type' => 'User', 'id' => 2, 'role' => 'observer'],
            ['type' => 'User', 'id' => 4, 'role' => 'assigned'],
        ];

        $_SESSION['glpiactiveprofile'][Ticket::$rightname] = 0;
        $request = new Request('POST', "/Assistance/Ticket/{$ticket->getID()}/TeamMember");
        $request->setParameter('type', $members[0]['type']);
        $request->setParameter('id', $members[0]['id']);
        $request->setParameter('role', $members[0]['role']);
        $this->api->call($request, function ($call) {
            $call->response->isAccessDenied();
        });

        $_SESSION['glpiactiveprofile'][Ticket::$rightname] = $original_ticket_rights;
        foreach ($members as $member) {
            $request = new Request('POST', "/Assistance/Ticket/{$ticket->getID()}/TeamMember");
            $request->setParameter('type', $member['type']);
            $request->setParameter('id', $member['id']);
            $request->setParameter('role', $member['role']);
            $this->api->call($request, function ($call) {
                $call->response->isOK();
            });
        }

        // Get all members
        $_SESSION['glpiactiveprofile'][Ticket::$rightname] = 0;
        $this->api->call(new Request('GET', "/Assistance/Ticket/{$ticket->getID()}/TeamMember"), function ($call) use ($members) {
            $call->response->isAccessDenied();
        });
        $_SESSION['glpiactiveprofile'][Ticket::$rightname] = $original_ticket_rights;
        $this->api->call(new Request('GET', "/Assistance/Ticket/{$ticket->getID()}/TeamMember"), function ($call) use ($members) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($members) {
                    $this->assertCount(count($members), $content);
                    $member_ids = array_column($members, 'id');
                    foreach ($content as $member) {
                        $this->assertContains($member['id'], $member_ids);
                    }
                });
        });

        // Get by role
        $_SESSION['glpiactiveprofile'][Ticket::$rightname] = 0;
        $this->api->call(new Request('GET', "/Assistance/Ticket/{$ticket->getID()}/TeamMember/requester"), function ($call) {
            $call->response->isAccessDenied();
        });
        $this->api->call(new Request('GET', "/Assistance/Ticket/{$ticket->getID()}/TeamMember/observer"), function ($call) {
            $call->response->isAccessDenied();
        });
        $this->api->call(new Request('GET', "/Assistance/Ticket/{$ticket->getID()}/TeamMember/assigned"), function ($call) {
            $call->response->isAccessDenied();
        });

        $_SESSION['glpiactiveprofile'][Ticket::$rightname] = $original_ticket_rights;
        $this->api->call(new Request('GET', "/Assistance/Ticket/{$ticket->getID()}/TeamMember/requester"), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertCount(1, $content);
                    $this->assertEquals(3, array_values($content)[0]['id']);
                });
        });
        $this->api->call(new Request('GET', "/Assistance/Ticket/{$ticket->getID()}/TeamMember/observer"), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertCount(1, $content);
                    $this->assertEquals(2, array_values($content)[0]['id']);
                });
        });
        $this->api->call(new Request('GET', "/Assistance/Ticket/{$ticket->getID()}/TeamMember/assigned"), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertCount(1, $content);
                    $this->assertEquals(4, array_values($content)[0]['id']);
                });
        });

        // Remove members
        $_SESSION['glpiactiveprofile'][Ticket::$rightname] = 0;
        $request = new Request('DELETE', "/Assistance/Ticket/{$ticket->getID()}/TeamMember");
        $request->setParameter('type', $members[0]['type']);
        $request->setParameter('id', $members[0]['id']);
        $request->setParameter('role', $members[0]['role']);
        $this->api->call($request, function ($call) {
            $call->response->isAccessDenied();
        });

        $_SESSION['glpiactiveprofile'][Ticket::$rightname] = $original_ticket_rights;
        foreach ($members as $member) {
            $request = new Request('DELETE', "/Assistance/Ticket/{$ticket->getID()}/TeamMember");
            $request->setParameter('type', $member['type']);
            $request->setParameter('id', $member['id']);
            $request->setParameter('role', $member['role']);
            $this->api->call($request, function ($call) {
                $call->response->isOK();
            });
        }

        // Verify removal
        $this->api->call(new Request('GET', "/Assistance/Ticket/{$ticket->getID()}/TeamMember"), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertCount(0, $content);
                });
        });
    }

    public function testCRUDCost()
    {
        $tickets_id = getItemByTypeName(Ticket::class, '_ticket01', true);
        $changes_id = getItemByTypeName(Change::class, '_change01', true);
        $problems_id = getItemByTypeName(Problem::class, '_problem01', true);

        $this->api->autoTestCRUD('/Assistance/Ticket/' . $tickets_id . '/Cost', [
            'name' => __FUNCTION__,
            'cost_fixed' => 100,
        ], [
            'name' => __FUNCTION__ . '2',
            'cost_fixed' => 150,
        ]);

        $this->api->autoTestCRUD('/Assistance/Change/' . $changes_id . '/Cost', [
            'name' => __FUNCTION__,
            'cost_fixed' => 100,
        ], [
            'name' => __FUNCTION__ . '2',
            'cost_fixed' => 150,
        ]);

        $this->api->autoTestCRUD('/Assistance/Problem/' . $problems_id . '/Cost', [
            'name' => __FUNCTION__,
            'cost_fixed' => 100,
        ], [
            'name' => __FUNCTION__ . '2',
            'cost_fixed' => 150,
        ]);
    }

    public function testCRUDExternalEvent(): void
    {
        $entities_id = $this->getTestRootEntity(true);

        $this->api->autoTestCRUD('/Assistance/ExternalEvent', [
            'name' => __FUNCTION__,
            'text' => 'test',
            'entity' => $entities_id,
            'user' => 2,
            'date_begin' => date(\DateTimeInterface::RFC3339, strtotime('+1 day')),
            'date_end' => date(\DateTimeInterface::RFC3339, strtotime('+2 days')),
        ], [
            'name' => __FUNCTION__ . '2',
            'date_begin' => date(\DateTimeInterface::RFC3339, strtotime('+3 days')),
            'date_end' => date(\DateTimeInterface::RFC3339, strtotime('+4 days')),
        ]);
    }

    public function testAcceptSolutionSetsApproverAndDate(): void
    {
        $this->loginWeb();
        $ticket = $this->createItem(Ticket::class, [
            'name'        => __FUNCTION__,
            'content'     => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $solution = $this->createItem(\ITILSolution::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => 'solution',
        ]);
        $endpoint = "/Assistance/Ticket/{$ticket->getID()}/Timeline/Solution/{$solution->getID()}";

        $this->login();
        $request = new Request('PATCH', $endpoint);
        $request->setParameter('status', \CommonITILValidation::ACCEPTED);
        $this->api->call($request, function ($call) {
            $call->response->isOK();
        });

        $this->api->call(new Request('GET', $endpoint), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertSame(\CommonITILValidation::ACCEPTED, $content['status']);
                    $this->assertSame(getItemByTypeName('User', TU_USER, true), $content['approver']['id']);
                    $this->assertNotNull($content['date_approval']);
                });
        });
    }

    public function testAnswerValidationIgnoresApproverFromRequest(): void
    {
        $this->loginWeb();
        $user_id = getItemByTypeName('User', TU_USER, true);
        $ticket = $this->createItem(Ticket::class, [
            'name'        => __FUNCTION__,
            'content'     => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $validation = $this->createItem(TicketValidation::class, [
            'tickets_id'         => $ticket->getID(),
            'itemtype_target'    => 'User',
            'items_id_target'    => $user_id,
            'comment_submission' => 'request',
        ]);
        $endpoint = "/Assistance/Ticket/{$ticket->getID()}/Timeline/Validation/{$validation->getID()}";

        $this->login();
        $request = new Request('PATCH', $endpoint);
        $request->setParameter('status', \CommonITILValidation::ACCEPTED);
        $request->setParameter('approver', ['id' => getItemByTypeName('User', 'tech', true)]);
        $this->api->call($request, function ($call) {
            $call->response->isOK();
        });

        $this->api->call(new Request('GET', $endpoint), function ($call) use ($user_id) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($user_id) {
                    $this->assertSame(\CommonITILValidation::ACCEPTED, $content['status']);
                    $this->assertSame($user_id, $content['approver']['id']);
                    $this->assertNotNull($content['approval_date']);
                });
        });
    }
}
