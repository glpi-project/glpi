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
use Change_Item;
use ChangeValidation;
use CommonITILObject;
use Computer;
use Document;
use Document_Item;
use Entity;
use Glpi\Api\HL\Middleware\InternalAuthMiddleware;
use Glpi\Api\HL\Router;
use Glpi\Api\HL\Schemas;
use Glpi\Http\Request;
use Glpi\Tests\HLAPITestCase;
use Item_Problem;
use Item_Ticket;
use ITILFollowup;
use Monitor;
use PHPUnit\Framework\Attributes\DataProvider;
use Printer;
use Problem;
use Profile;
use ProfileRight;
use Ticket;
use TicketValidation;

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

    public function testUpdateWithIfUnmodifiedSinceReturnsUpdatedResource(): void
    {
        $this->login();
        $updated_name = __FUNCTION__ . '_updated';

        $create_request = new Request('POST', '/Assistance/Ticket');
        $create_request->setParameter('name', __FUNCTION__);
        $create_request->setParameter('content', 'test');
        $create_request->setParameter('entity', getItemByTypeName('Entity', '_test_root_entity', true));

        $ticket_location = null;
        $this->api->call($create_request, function ($call) use (&$ticket_location) {
            $call->response
                ->isOK()
                ->headers(function ($headers) use (&$ticket_location) {
                    $ticket_location = $headers['Location'];
                });
        });

        $ticket_date_mod = null;
        $this->api->call(new Request('GET', $ticket_location), function ($call) use (&$ticket_date_mod) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use (&$ticket_date_mod) {
                    $ticket_date_mod = $content['date_mod'];
                });
        });

        $update_request = new Request('PATCH', $ticket_location, [
            'If-Unmodified-Since' => $ticket_date_mod,
        ]);
        $update_request->setParameter('name', $updated_name);
        $this->api->call($update_request, function ($call) use ($updated_name) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($updated_name) {
                    $this->assertEquals($updated_name, $content['name']);
                });
        });
    }

    public function testConditionalHeadersValidation(): void
    {
        $this->login();

        $create_request = new Request('POST', '/Assistance/Ticket');
        $create_request->setParameter('name', __FUNCTION__);
        $create_request->setParameter('content', 'test');
        $create_request->setParameter('entity', getItemByTypeName('Entity', '_test_root_entity', true));

        $ticket_location = null;
        $this->api->call($create_request, function ($call) use (&$ticket_location) {
            $call->response
                ->isOK()
                ->headers(function ($headers) use (&$ticket_location) {
                    $ticket_location = $headers['Location'];
                });
        });

        $this->api->call(new Request('GET', $ticket_location, [
            'If-Modified-Since' => 'not-a-date',
        ]), function ($call) {
            $call->response
                ->isNotOK()
                ->status(function ($status) {
                    $this->assertEquals(400, $status);
                })
                ->jsonContent(function ($content) {
                    $this->assertEquals('ERROR_INVALID_PARAMETER', $content['status']);
                    $this->assertEquals('Invalid value for If-Modified-Since header.', $content['title']);
                });
        });

        $this->api->call(new Request('GET', $ticket_location, [
            'If-Modified-Since' => '2026-09-01 12:00:00',
            'If-Unmodified-Since' => '2026-09-01 12:00:00',
        ]), function ($call) {
            $call->response
                ->isNotOK()
                ->status(function ($status) {
                    $this->assertEquals(400, $status);
                })
                ->jsonContent(function ($content) {
                    $this->assertEquals('ERROR_INVALID_PARAMETER', $content['status']);
                    $this->assertEquals('If-Modified-Since and If-Unmodified-Since headers cannot be used together.', $content['title']);
                });
        });
    }

    public function testConditionalGetPreservesFormatterStatus(): void
    {
        $this->login();

        $create_request = new Request('POST', '/Assistance/Ticket');
        $create_request->setParameter('name', __FUNCTION__);
        $create_request->setParameter('content', 'test');
        $create_request->setParameter('entity', getItemByTypeName('Entity', '_test_root_entity', true));

        $ticket_location = null;
        $this->api->call($create_request, function ($call) use (&$ticket_location) {
            $call->response
                ->isOK()
                ->headers(function ($headers) use (&$ticket_location) {
                    $ticket_location = $headers['Location'];
                });
        });

        $ticket_date_mod = null;
        $this->api->call(new Request('GET', $ticket_location), function ($call) use (&$ticket_date_mod) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use (&$ticket_date_mod) {
                    $ticket_date_mod = $content['date_mod'];
                });
        });

        $this->api->call(new Request('GET', $ticket_location, [
            'Accept' => 'text/csv',
            'If-Modified-Since' => $ticket_date_mod,
        ]), function ($call) {
            $call->response
                ->isNotOK()
                ->status(function ($status) {
                    $this->assertEquals(304, $status);
                })
                ->headers(function ($headers) {
                    $this->assertEquals('application/json', $headers['Content-Type']);
                })
                ->jsonContent(function ($content) {
                    $this->assertEquals('ERROR_PRECONDITION_FAILED', $content['status']);
                });
        });

        $this->api->call(new Request('GET', $ticket_location, [
            'Accept' => 'text/csv',
            'If-Unmodified-Since' => '2000-01-01 00:00:00',
        ]), function ($call) {
            $call->response
                ->isNotOK()
                ->status(function ($status) {
                    $this->assertEquals(412, $status);
                })
                ->headers(function ($headers) {
                    $this->assertEquals('application/json', $headers['Content-Type']);
                })
                ->jsonContent(function ($content) {
                    $this->assertEquals('ERROR_PRECONDITION_FAILED', $content['status']);
                });
        });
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
        $solution = new \ITILSolution();
        $validation = new TicketValidation();
        $document = new Document();
        $document_item = new Document_Item();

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

    public static function graphQLAssociatedItemsProvider(): iterable
    {
        yield [Ticket::class, Item_Ticket::class];
        yield [Change::class, Change_Item::class];
        yield [Problem::class, Item_Problem::class];
    }

    #[DataProvider('graphQLAssociatedItemsProvider')]
    public function testGraphQLAssociatedItems(string $itil_type, string $link_type)
    {
        $this->login();
        $entities_id = getItemByTypeName('Entity', '_test_root_entity', true);

        $itil = $this->createItem($itil_type, [
            'name' => __FUNCTION__,
            'content' => 'test',
            'entities_id' => $entities_id,
        ]);
        $computer = $this->createItem(Computer::class, ['name' => __FUNCTION__ . ' computer', 'entities_id' => $entities_id]);
        $monitor = $this->createItem(Monitor::class, ['name' => __FUNCTION__ . ' monitor', 'entities_id' => $entities_id]);
        $printer = $this->createItem(Printer::class, ['name' => __FUNCTION__ . ' printer', 'entities_id' => $entities_id]);
        foreach ([$computer, $monitor, $printer] as $item) {
            $this->createItem($link_type, [
                $itil_type::getForeignKeyField() => $itil->getID(),
                'itemtype' => $item::class,
                'items_id' => $item->getID(),
            ]);
        }

        // Printers are not allowed to be associated with ITIL items for this profile
        $this->assertTrue((new Profile())->update([
            'id' => getItemByTypeName(Profile::class, 'Super-Admin', true),
            'helpdesk_item_type' => [Computer::class, Monitor::class],
        ]));

        $schema_name = $itil_type;
        $query = <<<GRAPHQL
            query {
                {$schema_name}(id: {$itil->getID()}) {
                    id
                    associated_items {
                        _type
                        data {
                            ... on Computer { id name }
                            ... on Monitor { id name }
                        }
                    }
                }
            }
        GRAPHQL;
        $this->graphql->call($query, function ($call) use ($schema_name, $computer, $monitor) {
            $call->response
                ->isOK()
                ->data($schema_name, function ($items) use ($computer, $monitor) {
                    $this->assertCount(1, $items);
                    $associated_items = $items[0]['associated_items'];
                    usort($associated_items, static fn($a, $b) => strcmp($a['_type'], $b['_type']));
                    $this->assertEquals([
                        ['_type' => 'Computer', 'data' => ['id' => $computer->getID(), 'name' => $computer->fields['name']]],
                        ['_type' => 'Monitor', 'data' => ['id' => $monitor->getID(), 'name' => $monitor->fields['name']]],
                    ], $associated_items);
                });
        });
    }

    #[DataProvider('graphQLAssociatedItemsProvider')]
    public function testGraphQLAssociatedItemsHidesUnreadableItems(string $itil_type, string $link_type)
    {
        $this->login();
        $child_1 = getItemByTypeName('Entity', '_test_child_1', true);
        $child_2 = getItemByTypeName('Entity', '_test_child_2', true);

        $itil = $this->createItem($itil_type, [
            'name' => __FUNCTION__,
            'content' => 'test',
            'entities_id' => $child_1,
        ]);
        $visible_computer = $this->createItem(Computer::class, ['name' => __FUNCTION__ . ' visible', 'entities_id' => $child_1]);
        $hidden_computer = $this->createItem(Computer::class, ['name' => __FUNCTION__ . ' hidden', 'entities_id' => $child_2]);
        $monitor = $this->createItem(Monitor::class, ['name' => __FUNCTION__ . ' monitor', 'entities_id' => $child_1]);
        foreach ([$visible_computer, $hidden_computer, $monitor] as $item) {
            $this->createItem($link_type, [
                $itil_type::getForeignKeyField() => $itil->getID(),
                'itemtype' => $item::class,
                'items_id' => $item->getID(),
            ]);
        }

        // Cannot read monitors at all
        ProfileRight::updateProfileRights(getItemByTypeName(Profile::class, 'Super-Admin', true), ['monitor' => 0]);

        $schema_name = $itil_type;
        $query = <<<GRAPHQL
            query {
                {$schema_name}(id: {$itil->getID()}) {
                    id
                    associated_items {
                        _type
                        data {... on Computer { id name } }
                    }
                }
            }
        GRAPHQL;
        // Only the child 1 entity is active, so the computer in child 2 cannot be read
        $this->graphql->call($query, function ($call) use ($schema_name, $visible_computer) {
            $call->response
                ->isOK()
                ->data($schema_name, function ($items) use ($visible_computer) {
                    $this->assertCount(1, $items);
                    $this->assertEquals([
                        ['_type' => 'Computer', 'data' => ['id' => $visible_computer->getID(), 'name' => $visible_computer->fields['name']]],
                    ], $items[0]['associated_items']);
                });
        }, headers: ['GLPI-Entity' => (string) $child_1]);
    }

    #[DataProvider('graphQLAssociatedItemsProvider')]
    public function testGraphQLAssociatedItemsCustomAsset(string $itil_type, string $link_type)
    {
        $this->login();
        $entities_id = getItemByTypeName('Entity', '_test_root_entity', true);
        $asset_class = 'Glpi\\CustomAsset\\Test01Asset';

        $itil = $this->createItem($itil_type, [
            'name' => __FUNCTION__,
            'content' => 'test',
            'entities_id' => $entities_id,
        ]);
        $computer = $this->createItem(Computer::class, ['name' => __FUNCTION__ . ' computer', 'entities_id' => $entities_id]);
        $asset = $this->createItem($asset_class, ['name' => __FUNCTION__ . ' asset', 'entities_id' => $entities_id]);
        foreach ([$computer, $asset] as $item) {
            $this->createItem($link_type, [
                $itil_type::getForeignKeyField() => $itil->getID(),
                'itemtype' => $item::class,
                'items_id' => $item->getID(),
            ]);
        }

        $this->assertTrue((new Profile())->update([
            'id' => getItemByTypeName(Profile::class, 'Super-Admin', true),
            'helpdesk_item_type' => [Computer::class, $asset_class],
        ]));

        $schema_name = $itil_type;
        $query = <<<GRAPHQL
            query {
                {$schema_name}(id: {$itil->getID()}) {
                    id
                    associated_items {
                        _type
                        data {
                            ... on Computer { id name }
                            ... on CustomAsset_Test01 { id name }
                        }
                    }
                }
            }
        GRAPHQL;
        $this->graphql->call($query, function ($call) use ($schema_name, $computer, $asset) {
            $call->response
                ->isOK()
                ->data($schema_name, function ($items) use ($computer, $asset) {
                    $this->assertCount(1, $items);
                    $associated_items = $items[0]['associated_items'];
                    usort($associated_items, static fn($a, $b) => strcmp($a['_type'], $b['_type']));
                    $this->assertEquals([
                        ['_type' => 'Computer', 'data' => ['id' => $computer->getID(), 'name' => $computer->fields['name']]],
                        ['_type' => 'CustomAsset_Test01', 'data' => ['id' => $asset->getID(), 'name' => $asset->fields['name']]],
                    ], $associated_items);
                });
        });
    }

    #[DataProvider('graphQLAssociatedItemsProvider')]
    public function testGraphQLAssociatedItemsCustomAssetRestrictedByProfile(string $itil_type, string $link_type)
    {
        $this->login();
        $entities_id = getItemByTypeName('Entity', '_test_root_entity', true);
        $asset_class = 'Glpi\\CustomAsset\\Test01Asset';

        $itil = $this->createItem($itil_type, [
            'name' => __FUNCTION__,
            'content' => 'test',
            'entities_id' => $entities_id,
        ]);
        $computer = $this->createItem(Computer::class, ['name' => __FUNCTION__ . ' computer', 'entities_id' => $entities_id]);
        $asset = $this->createItem($asset_class, ['name' => __FUNCTION__ . ' asset', 'entities_id' => $entities_id]);
        foreach ([$computer, $asset] as $item) {
            $this->createItem($link_type, [
                $itil_type::getForeignKeyField() => $itil->getID(),
                'itemtype' => $item::class,
                'items_id' => $item->getID(),
            ]);
        }

        // Only custom assets are allowed for this profile, the computer link must be hidden
        $this->assertTrue((new Profile())->update([
            'id' => getItemByTypeName(Profile::class, 'Super-Admin', true),
            'helpdesk_item_type' => [$asset_class],
        ]));

        $schema_name = $itil_type;
        $query = <<<GRAPHQL
            query {
                {$schema_name}(id: {$itil->getID()}) {
                    id
                    associated_items { _type data {... on CustomAsset_Test01 { id name } } }
                }
            }
        GRAPHQL;
        $this->graphql->call($query, function ($call) use ($schema_name, $asset) {
            $call->response
                ->isOK()
                ->data($schema_name, function ($items) use ($asset) {
                    $this->assertCount(1, $items);
                    $this->assertEquals([
                        ['_type' => 'CustomAsset_Test01', 'data' => ['id' => $asset->getID(), 'name' => $asset->fields['name']]],
                    ], $items[0]['associated_items']);
                });
        });
    }

    #[DataProvider('graphQLAssociatedItemsProvider')]
    public function testGraphQLAssociatedItemsCustomAssetHidesUnreadableItems(string $itil_type, string $link_type)
    {
        $this->login();
        $child_1 = getItemByTypeName('Entity', '_test_child_1', true);
        $child_2 = getItemByTypeName('Entity', '_test_child_2', true);
        $asset_class = 'Glpi\\CustomAsset\\Test01Asset';

        $itil = $this->createItem($itil_type, [
            'name' => __FUNCTION__,
            'content' => 'test',
            'entities_id' => $child_1,
        ]);
        $visible_asset = $this->createItem($asset_class, ['name' => __FUNCTION__ . ' visible', 'entities_id' => $child_1]);
        $hidden_asset = $this->createItem($asset_class, ['name' => __FUNCTION__ . ' hidden', 'entities_id' => $child_2]);
        foreach ([$visible_asset, $hidden_asset] as $item) {
            $this->createItem($link_type, [
                $itil_type::getForeignKeyField() => $itil->getID(),
                'itemtype' => $item::class,
                'items_id' => $item->getID(),
            ]);
        }

        $this->assertTrue((new Profile())->update([
            'id' => getItemByTypeName(Profile::class, 'Super-Admin', true),
            'helpdesk_item_type' => [Computer::class, $asset_class],
        ]));

        $schema_name = $itil_type;
        $query = <<<GRAPHQL
            query {
                {$schema_name}(id: {$itil->getID()}) {
                    id
                    associated_items {
                        _type
                        data {
                            ... on CustomAsset_Test01 { id name }
                        }
                    }
                }
            }
        GRAPHQL;
        // Only the child 1 entity is active, so the asset in child 2 cannot be read
        $this->graphql->call($query, function ($call) use ($schema_name, $visible_asset) {
            $call->response
                ->isOK()
                ->data($schema_name, function ($items) use ($visible_asset) {
                    $this->assertCount(1, $items);
                    $this->assertEquals([
                        ['_type' => 'CustomAsset_Test01', 'data' => ['id' => $visible_asset->getID(), 'name' => $visible_asset->fields['name']]],
                    ], $items[0]['associated_items']);
                });
        }, headers: ['GLPI-Entity' => (string) $child_1]);
    }

    public function testAssociatedItemSchemaIncludesCustomAssets(): void
    {
        $schemas = Schemas::getInstance(Router::API_VERSION);
        $all_schemas = $schemas->getAllSchemas();
        $associated_item_schema = $all_schemas['Assistance_AssociatedItem'];

        $this->assertContains('CustomAsset_Test01', $associated_item_schema['properties']['_type']['enum']);
        $this->assertContains('CustomAsset_Test02', $associated_item_schema['properties']['_type']['enum']);
        $this->assertArrayHasKey('CustomAsset_Test01', $associated_item_schema['discriminator']['mapping']);
        $this->assertEquals(
            '#/components/schemas/CustomAsset_Test01',
            $associated_item_schema['discriminator']['mapping']['CustomAsset_Test01']
        );

        // Every type referenced by the associated item schema must correspond to an existing schema
        foreach ($associated_item_schema['properties']['_type']['enum'] as $type) {
            $this->assertArrayHasKey($type, $all_schemas, "Schema '$type' referenced by Assistance_AssociatedItem does not exist");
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

    public function testAddFollowupWithFiles(): void
    {
        $this->login();
        $ticket_id = getItemByTypeName(Ticket::class, '_ticket03', true);

        $foo_txt = file_get_contents(GLPI_ROOT . '/tests/fixtures/uploads/foo.txt');
        $foo_img = file_get_contents(GLPI_ROOT . '/tests/fixtures/uploads/foo.png');
        $foo_img_base64 = base64_encode($foo_img);
        $bar_txt = file_get_contents(GLPI_ROOT . '/tests/fixtures/uploads/bar.txt');

        // Request with the img in the content as a base64 data uri, and the other files on the "file" field
        $multipart_body = <<<EOT
-----boundary
Content-Disposition: form-data; name="content"

This is a test followup with an image: <img src="data:image/png;base64,{$foo_img_base64}" alt="foo.png" />
-----boundary
Content-Disposition: form-data; name="file"; filename="foo.txt"

{$foo_txt}
-----boundary
Content-Disposition: form-data; name="file"; filename="bar.txt"

{$bar_txt}
-----boundary--
EOT;

        $child_entities_id = getItemByTypeName(Entity::class, '_test_child_1', true);
        $request = new Request('POST', "/Assistance/Ticket/{$ticket_id}/Timeline/Followup", [
            'Content-Type' => 'multipart/form-data; boundary=---boundary',
            'GLPI-Entity' => $child_entities_id,
        ], $multipart_body);
        $followup_id = null;
        $this->api->call($request, function ($call) use (&$followup_id) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use (&$followup_id) {
                    $followup_id = $content['id'];
                });
        });

        $linked_documents = getAllDataFromTable(
            Document_Item::getTable(),
            [
                'itemtype' => 'ITILFollowup',
                'items_id' => $followup_id,
            ]
        );
        $this->assertCount(3, $linked_documents);
        $this->assertCount(2, array_filter($linked_documents, static function ($doc) {
            return $doc['timeline_position'] === 0;
        }));
        $this->assertCount(1, array_filter($linked_documents, static function ($doc) {
            return $doc['timeline_position'] === -1;
        }));

        $docs = getAllDataFromTable(Document::getTable(), ['id' => array_column($linked_documents, 'documents_id')]);
        $this->assertCount(3, $docs);
        $this->assertCount(3, array_filter($docs, static function ($doc) use ($child_entities_id) {
            return $doc['entities_id'] === $child_entities_id;
        }));

        // confirm the content of the followup has the image src replaced with the document item URL
        $this->api->call(new Request('GET', "/Assistance/Ticket/{$ticket_id}/Timeline/Followup/{$followup_id}", [
            'GLPI-Entity' => $child_entities_id,
        ]), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertStringContainsString("document.send.php?docid=", $content['content']);
                });
        });
    }

    public function testUpdateFollowupWithInlineImage(): void
    {
        // Ensure updating a followup with a new inline image links the created Document with the followup
        $this->loginWeb();

        $ticket_id = getItemByTypeName(Ticket::class, '_ticket03', true);
        $fup = $this->createItem(ITILFollowup::class, [
            'content' => 'test',
            'itemtype' => 'Ticket',
            'items_id' => $ticket_id,
        ]);

        $foo_img = file_get_contents(GLPI_ROOT . '/tests/fixtures/uploads/foo.png');
        $foo_img_base64 = base64_encode($foo_img);

        $this->login();
        $request = new Request('PATCH', "/Assistance/Ticket/{$ticket_id}/Timeline/Followup/{$fup->getID()}", [
            'Content-Type' => 'application/json',
        ], json_encode([
            'content' => 'Updated content with an image: <img src="data:image/png;base64,' . $foo_img_base64 . '" alt="foo.png" />',
        ]));
        $this->api->call($request, function ($call) {
            $call->response->isOK();
        });

        $this->assertEquals(1, countElementsInTable(Document_Item::getTable(), ['itemtype' => 'ITILFollowup', 'items_id' => $fup->getID()]));
    }
}
