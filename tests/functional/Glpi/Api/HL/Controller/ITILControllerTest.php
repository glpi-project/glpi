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
use ChangeTask;
use ChangeValidation;
use CommonDBTM;
use CommonITILObject;
use Contract;
use ContractType;
use Document;
use Document_Item;
use Entity;
use Glpi\Api\HL\Middleware\InternalAuthMiddleware;
use Glpi\Api\HL\Router;
use Glpi\Form\Form;
use Glpi\Http\Request;
use Glpi\Tests\HLAPICallAsserter;
use Glpi\Tests\HLAPITestCase;
use ITILFollowup;
use ITILSolution;
use NotificationEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use Problem;
use ProblemTask;
use Profile;
use ProfileRight;
use State;
use Ticket;
use Ticket_Contract;
use TicketTask;
use TicketValidation;
use User;

use function Safe\file_put_contents;
use function Safe\json_encode;
use function Safe\mkdir;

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
        $task = new TicketTask();
        $solution = new ITILSolution();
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
        $this->assertEqualsCanonicalizing(['image/png', 'text/plain', 'text/plain'], array_column($docs, 'mime'));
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

    /**
     * @param class-string<CommonITILObject> $itil_type
     * @param array<string, mixed> $input
     */
    private function createITILForDocuments(string $itil_type, array $input = []): CommonITILObject
    {
        return $this->createItem($itil_type, $input + [
            'name' => 'Timeline documents',
            'content' => 'test',
            'entities_id' => $this->getTestRootEntity(true),
        ]);
    }

    /**
     * @param class-string<CommonDBTM> $subitem_type
     * @param array<string, mixed> $input
     */
    private function createTimelineSubitem(CommonITILObject $itil, string $subitem_type, array $input = []): CommonDBTM
    {
        $parent = match ($subitem_type) {
            ITILFollowup::class, ITILSolution::class => ['itemtype' => $itil::class, 'items_id' => $itil->getID()],
            default => [$itil::getForeignKeyField() => $itil->getID()],
        };
        $specific = match ($subitem_type) {
            TicketValidation::class, ChangeValidation::class => [
                'itemtype_target' => User::class,
                'items_id_target' => getItemByTypeName(User::class, TU_USER, true),
                'comment_submission' => 'test',
            ],
            default => ['content' => 'test'],
        };
        return $this->createItem($subitem_type, $input + $parent + $specific);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function linkNewDocument(CommonDBTM $item, string $name, array $input = [], int $timeline_position = CommonITILObject::TIMELINE_LEFT): Document
    {
        $document = $this->createItem(Document::class, $input + [
            'name' => $name,
            'filename' => "$name.txt",
            'mime' => 'text/plain',
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->createItem(Document_Item::class, [
            'documents_id' => $document->getID(),
            'itemtype' => $item::class,
            'items_id' => $item->getID(),
            'timeline_position' => $timeline_position,
        ]);
        return $document;
    }

    /**
     * @return array<string, array{class-string<CommonITILObject>, class-string<CommonDBTM>, string}>
     */
    public static function timelineSubitemProvider(): array
    {
        return [
            'ticket followup' => [Ticket::class, ITILFollowup::class, 'Followup'],
            'ticket task' => [Ticket::class, TicketTask::class, 'Task'],
            'ticket solution' => [Ticket::class, ITILSolution::class, 'Solution'],
            'ticket validation' => [Ticket::class, TicketValidation::class, 'Validation'],
            'change followup' => [Change::class, ITILFollowup::class, 'Followup'],
            'change task' => [Change::class, ChangeTask::class, 'Task'],
            'change solution' => [Change::class, ITILSolution::class, 'Solution'],
            'change validation' => [Change::class, ChangeValidation::class, 'Validation'],
            'problem followup' => [Problem::class, ITILFollowup::class, 'Followup'],
            'problem task' => [Problem::class, ProblemTask::class, 'Task'],
            'problem solution' => [Problem::class, ITILSolution::class, 'Solution'],
        ];
    }

    /**
     * @param class-string<CommonITILObject> $itil_type
     * @param class-string<CommonDBTM> $subitem_type
     */
    #[DataProvider('timelineSubitemProvider')]
    public function testTimelineItemDocuments(string $itil_type, string $subitem_type, string $friendly_type): void
    {
        $this->loginWeb();
        $itil = $this->createITILForDocuments($itil_type);
        $subitem = $this->createTimelineSubitem($itil, $subitem_type);
        $this->login();
        $timeline_url = "/Assistance/{$itil_type}/{$itil->getID()}/Timeline";
        $item_url = "{$timeline_url}/{$friendly_type}/{$subitem->getID()}";

        $this->api->call(new Request('GET', $item_url), function ($call) {
            $call->response->isOK()->jsonContent(fn($content) => $this->assertSame([], $content['documents']));
        });

        $first = $this->linkNewDocument($subitem, 'first');
        $inline = $this->linkNewDocument($subitem, 'inline', timeline_position: CommonITILObject::NO_TIMELINE);
        $this->linkNewDocument($subitem, 'trashed', ['is_deleted' => 1]);
        $this->linkNewDocument($itil, 'direct');

        $expected = [];
        foreach ([[$first, 'first', CommonITILObject::TIMELINE_LEFT], [$inline, 'inline', CommonITILObject::NO_TIMELINE]] as [$document, $name, $position]) {
            $expected[] = [
                'id' => $document->getID(),
                'name' => $name,
                'filename' => "$name.txt",
                'mime' => 'text/plain',
                'download_url' => "/Management/Document/{$document->getID()}/Download?itemtype={$subitem_type}&items_id={$subitem->getID()}",
                'timeline_position' => $position,
            ];
        }

        $this->api->call(new Request('GET', $item_url), function ($call) use ($expected) {
            $call->response->isOK()->jsonContent(fn($content) => $this->assertSame($expected, $content['documents']));
        });
        $this->api->call(new Request('GET', $timeline_url), function ($call) use ($expected, $friendly_type, $subitem) {
            $call->response->isOK()->jsonContent(function ($content) use ($expected, $friendly_type, $subitem) {
                $entries = array_values(array_filter(
                    $content,
                    static fn($entry) => $entry['type'] === $friendly_type && $entry['item']['id'] === $subitem->getID()
                ));
                $this->assertCount(1, $entries);
                $this->assertSame($expected, $entries[0]['item']['documents']);
            });
        });
        $schema_name = in_array($friendly_type, ['Followup', 'Solution'], true) ? $friendly_type : $subitem_type;
        $query = "query { {$schema_name}(id: {$subitem->getID()}) { documents { id name filename mime download_url timeline_position } } }";
        $this->graphql->call($query, function ($call) use ($schema_name, $expected) {
            $call->response->isOK()->data($schema_name, function ($items) use ($expected) {
                $this->assertCount(1, $items);
                $this->assertEquals($expected, $items[0]['documents']);
            });
        });
    }

    public function testTimelineDocumentsAreGroupedByItem(): void
    {
        $this->loginWeb();
        $ticket = $this->createITILForDocuments(Ticket::class);
        $first_followup = $this->createTimelineSubitem($ticket, ITILFollowup::class);
        $second_followup = $this->createTimelineSubitem($ticket, ITILFollowup::class);
        $empty_followup = $this->createTimelineSubitem($ticket, ITILFollowup::class);
        $shared = $this->linkNewDocument($first_followup, 'shared');
        $first_only = $this->linkNewDocument($first_followup, 'first_only');
        $this->createItem(Document_Item::class, [
            'documents_id' => $shared->getID(),
            'itemtype' => ITILFollowup::class,
            'items_id' => $second_followup->getID(),
        ]);
        $this->login();

        $url = static fn(Document $document, CommonDBTM $followup): string
            => "/Management/Document/{$document->getID()}/Download?itemtype=ITILFollowup&items_id={$followup->getID()}";
        $expected = [
            $first_followup->getID() => [$url($shared, $first_followup), $url($first_only, $first_followup)],
            $second_followup->getID() => [$url($shared, $second_followup)],
            $empty_followup->getID() => [],
        ];

        $this->api->call(new Request('GET', "/Assistance/Ticket/{$ticket->getID()}/Timeline/Followup"), function ($call) use ($expected) {
            $call->response->isOK()->jsonContent(function ($content) use ($expected) {
                $urls_by_followup = [];
                foreach ($content as $entry) {
                    $urls_by_followup[$entry['item']['id']] = array_column($entry['item']['documents'], 'download_url');
                }
                $this->assertEquals($expected, $urls_by_followup);
            });
        });
    }

    public function testTimelineItemDocumentsAreReadOnly(): void
    {
        $this->loginWeb();
        $itil = $this->createITILForDocuments(Ticket::class);
        $followup = $this->createTimelineSubitem($itil, ITILFollowup::class);
        $linked = $this->linkNewDocument($followup, 'linked');
        $other = $this->linkNewDocument($itil, 'other');
        $this->login();
        $timeline_url = "/Assistance/Ticket/{$itil->getID()}/Timeline/Followup";

        $request = new Request('PATCH', "{$timeline_url}/{$followup->getID()}");
        $request->setParameter('content', 'updated');
        $request->setParameter('documents', [['id' => $other->getID()]]);
        $this->api->call($request, function ($call) use ($linked) {
            $call->response->isOK()->jsonContent(function ($content) use ($linked) {
                $this->assertStringContainsString('updated', $content['content']);
                $this->assertSame([$linked->getID()], array_column($content['documents'], 'id'));
            });
        });

        $request = new Request('POST', $timeline_url);
        $request->setParameter('content', 'created');
        $request->setParameter('documents', [['id' => $other->getID()]]);
        $created_id = null;
        $this->api->call($request, function ($call) use (&$created_id) {
            $call->response->isOK()->jsonContent(function ($content) use (&$created_id) {
                $created_id = $content['id'];
            });
        });
        $this->assertSame(0, countElementsInTable(Document_Item::getTable(), [
            'itemtype' => ITILFollowup::class,
            'items_id' => $created_id,
        ]));
    }

    public function testTimelineItemDocumentsVisibilityForSelfService(): void
    {
        $post_only_id = getItemByTypeName(User::class, 'post-only', true);
        $this->loginWeb();
        $ticket = $this->createITILForDocuments(Ticket::class, ['_users_id_requester' => $post_only_id]);
        $other_ticket = $this->createITILForDocuments(Ticket::class);

        $public_followup = $this->createTimelineSubitem($ticket, ITILFollowup::class);
        $public_document = $this->linkNewDocument($public_followup, 'public');
        $private_followup = $this->createTimelineSubitem($ticket, ITILFollowup::class, ['is_private' => 1]);
        $this->linkNewDocument($private_followup, 'secret_followup');
        $private_task = $this->createTimelineSubitem($ticket, TicketTask::class, ['is_private' => 1]);
        $this->linkNewDocument($private_task, 'secret_task');
        $unreachable_followup = $this->createTimelineSubitem($other_ticket, ITILFollowup::class);
        $this->linkNewDocument($unreachable_followup, 'secret_ticket');

        $this->login('post-only', 'postonly');
        $this->api->call(new Request('GET', "/Assistance/Ticket/{$ticket->getID()}/Timeline"), function ($call) use ($public_document) {
            $call->response->isOK()->jsonContent(function ($content) use ($public_document) {
                $documents = array_merge(...array_map(static fn($entry) => $entry['item']['documents'] ?? [], $content));
                $this->assertSame([$public_document->getID()], array_column($documents, 'id'));
            });
        });
        foreach (["Followup/{$private_followup->getID()}", "Task/{$private_task->getID()}"] as $path) {
            $this->api->call(new Request('GET', "/Assistance/Ticket/{$ticket->getID()}/Timeline/{$path}"), function ($call) {
                $call->response->isNotFoundError();
            });
        }

        $query = 'query {
            Followup(limit: 1000) { id documents { name } }
            TicketTask(limit: 1000) { id documents { name } }
        }';
        $this->graphql->call($query, function ($call) {
            $call->response->isOK()
                ->data('Followup', function ($items) {
                    $encoded = json_encode($items);
                    $this->assertStringContainsString('public', $encoded);
                    $this->assertStringNotContainsString('secret', $encoded);
                })
                ->data('TicketTask', fn($items) => $this->assertStringNotContainsString('secret', json_encode($items)));
        });
    }

    public function testTimelineItemDocumentsAreHiddenFromPrivateItemAuthorWithoutParentAccess(): void
    {
        $post_only_id = getItemByTypeName(User::class, 'post-only', true);
        $this->loginWeb();
        $unreadable_ticket = $this->createITILForDocuments(Ticket::class);
        $private_items = [
            'Followup' => $this->createTimelineSubitem($unreadable_ticket, ITILFollowup::class, ['is_private' => 1, 'users_id' => $post_only_id]),
            'TicketTask' => $this->createTimelineSubitem($unreadable_ticket, TicketTask::class, ['is_private' => 1, 'users_id' => $post_only_id]),
        ];
        foreach ($private_items as $schema_name => $private_item) {
            $this->linkNewDocument($private_item, "secret_{$schema_name}");
        }

        $this->login('post-only', 'postonly');
        foreach ($private_items as $schema_name => $private_item) {
            $this->graphql->call("query { {$schema_name}(id: {$private_item->getID()}) { id documents { name } } }", function ($call) use ($schema_name, $private_item) {
                $call->response->isOK()->data($schema_name, fn($items) => $this->assertSame(
                    [['id' => $private_item->getID(), 'documents' => []]],
                    $items
                ));
            });
        }
    }

    public function testTimelineItemDocumentsAreHiddenWhenParentIsUnreadable(): void
    {
        $this->loginWeb();
        $unreadable_ticket = $this->createITILForDocuments(Ticket::class);
        $followup = $this->createTimelineSubitem($unreadable_ticket, ITILFollowup::class);
        $this->linkNewDocument($followup, 'secret');

        $this->login('post-only', 'postonly');
        $ticket_url = "/Assistance/Ticket/{$unreadable_ticket->getID()}";
        $this->api->call(new Request('GET', $ticket_url), function ($call) {
            $call->response->isNotFoundError();
        });
        foreach (['/Timeline', '/Timeline/Followup', "/Timeline/Followup/{$followup->getID()}"] as $path) {
            $this->api->call(new Request('GET', $ticket_url . $path), function ($call) {
                $call->response->content(fn($content) => $this->assertStringNotContainsString('secret', $content));
            });
        }
    }

    public function testTimelineReturnsErrorOnInvalidFilter(): void
    {
        $this->loginWeb();
        $ticket = $this->createITILForDocuments(Ticket::class);
        $this->login();

        foreach (['', '/Followup', '/Task', '/Solution', '/Validation', '/Document'] as $path) {
            $request = new Request('GET', "/Assistance/Ticket/{$ticket->getID()}/Timeline{$path}");
            $request->setParameter('filter', 'id=invalid=1');
            $this->api->call($request, function ($call) use ($path) {
                $call->response->status(fn($status) => $this->assertSame(400, $status, $path));
            });
        }
    }

    private function linkNewDownloadableDocument(CommonDBTM $item, string $name): Document
    {
        global $DB;

        $filepath = "TXT/hlapi_{$name}.txt";
        if (!is_dir(GLPI_DOC_DIR . '/TXT')) {
            mkdir(GLPI_DOC_DIR . '/TXT');
        }
        file_put_contents(GLPI_DOC_DIR . '/' . $filepath, "content of $name");
        $document = $this->linkNewDocument($item, $name);
        // `Document` ignores the file path outside of an API request
        $DB->update(Document::getTable(), ['filepath' => $filepath], ['id' => $document->getID()]);
        return $document;
    }

    private function assertDownload(string $url, bool $allowed, string $api_version = Router::API_VERSION): void
    {
        $request = new Request('GET', $url);
        parse_str($request->getUri()->getQuery(), $query_params);
        foreach ($query_params as $name => $value) {
            $request->setParameter((string) $name, $value);
        }
        $this->api->withVersion($api_version)->call($request, function ($call) use ($allowed, $url) {
            /** @var HLAPICallAsserter $call */
            if ($allowed) {
                $call->response->isOK()->content(fn($content) => $this->assertStringStartsWith('content of ', $content, $url));
            } else {
                $call->response->isAccessDenied();
            }
        });
    }

    public function testDownloadTimelineDocumentAsSelfService(): void
    {
        $post_only_id = getItemByTypeName(User::class, 'post-only', true);
        $this->loginWeb();
        $ticket = $this->createITILForDocuments(Ticket::class, ['_users_id_requester' => $post_only_id]);
        $other_ticket = $this->createITILForDocuments(Ticket::class);
        $followup = $this->createTimelineSubitem($ticket, ITILFollowup::class);
        $private_followup = $this->createTimelineSubitem($ticket, ITILFollowup::class, ['is_private' => 1]);
        $private_task = $this->createTimelineSubitem($ticket, TicketTask::class, ['is_private' => 1]);
        $other_followup = $this->createTimelineSubitem($other_ticket, ITILFollowup::class);

        $document_id = $this->linkNewDownloadableDocument($followup, 'public')->getID();
        $direct_id = $this->linkNewDownloadableDocument($ticket, 'direct')->getID();
        $private_id = $this->linkNewDownloadableDocument($private_followup, 'private')->getID();
        $private_task_document_id = $this->linkNewDownloadableDocument($private_task, 'private_task')->getID();
        $other_id = $this->linkNewDownloadableDocument($other_followup, 'other')->getID();

        $this->login('post-only', 'postonly');

        $returned_url = null;
        $this->api->call(new Request('GET', "/Assistance/Ticket/{$ticket->getID()}/Timeline/Followup/{$followup->getID()}"), function ($call) use (&$returned_url) {
            $call->response->isOK()->jsonContent(function ($content) use (&$returned_url) {
                $returned_url = $content['documents'][0]['download_url'];
            });
        });
        $this->assertDownload($returned_url, true);
        $this->assertDownload($returned_url, true, '2.3.0');

        $url = static fn(int $id, string $itemtype, int|string $items_id): string => "/Management/Document/{$id}/Download?" . http_build_query([
            'itemtype' => $itemtype,
            'items_id' => $items_id,
        ]);
        $this->assertDownload($url($direct_id, Ticket::class, $ticket->getID()), true);
        $this->assertDownload($url($document_id, Ticket::class, $ticket->getID()), true);

        $refused = [
            'no parent' => "/Management/Document/{$document_id}/Download",
            'itemtype only' => "/Management/Document/{$document_id}/Download?itemtype=ITILFollowup",
            'array parameters' => "/Management/Document/{$document_id}/Download?itemtype[]=ITILFollowup&items_id[]={$followup->getID()}",
            'unlinked item' => $url($other_id, ITILFollowup::class, $followup->getID()),
            'unlinked ticket' => $url($other_id, Ticket::class, $ticket->getID()),
            'item the user cannot see' => $url($other_id, ITILFollowup::class, $other_followup->getID()),
            'ticket the user cannot see' => $url($other_id, Ticket::class, $other_ticket->getID()),
            'private followup' => $url($private_id, ITILFollowup::class, $private_followup->getID()),
            'private followup through its ticket' => $url($private_id, Ticket::class, $ticket->getID()),
            'private task' => $url($private_task_document_id, TicketTask::class, $private_task->getID()),
            'private task through its ticket' => $url($private_task_document_id, Ticket::class, $ticket->getID()),
            'unknown itemtype' => $url($document_id, 'NotAnItemtype', $followup->getID()),
            'not a CommonDBTM' => $url($document_id, \stdClass::class, $followup->getID()),
            'abstract itemtype' => $url($document_id, CommonITILObject::class, $followup->getID()),
            'itemtype without table' => $url($document_id, CommonDBTM::class, $followup->getID()),
            'itemtype with an empty table name' => $url($document_id, NotificationEvent::class, $followup->getID()),
            'missing item' => $url($document_id, ITILFollowup::class, 999999999),
            'text ID' => $url($document_id, ITILFollowup::class, 'abc'),
            'zero ID' => $url($document_id, ITILFollowup::class, 0),
            'negative ID' => $url($document_id, ITILFollowup::class, -1),
        ];
        foreach ($refused as $refused_url) {
            $this->assertDownload($refused_url, false);
        }
    }

    public function testDownloadTimelineDocumentAsTechnicianWithoutDocumentRight(): void
    {
        $this->loginWeb();
        $ticket = $this->createITILForDocuments(Ticket::class);
        $followup = $this->createTimelineSubitem($ticket, ITILFollowup::class, ['is_private' => 1]);
        $document = $this->linkNewDownloadableDocument($followup, 'private');
        ProfileRight::updateProfileRights(getItemByTypeName(Profile::class, 'Technician', true), ['document' => 0]);

        $this->login('tech', 'tech');
        $url = "/Management/Document/{$document->getID()}/Download";
        $this->assertDownload($url . "?itemtype=ITILFollowup&items_id={$followup->getID()}", true);
        $this->assertDownload($url, false);
    }

    public function testDownloadTimelineDocumentAsTechnician(): void
    {
        $this->loginWeb();
        $ticket = $this->createITILForDocuments(Ticket::class);
        $document = $this->linkNewDownloadableDocument($ticket, 'direct');

        $this->login('tech', 'tech');
        $this->api->call(new Request('GET', "/Assistance/Ticket/{$ticket->getID()}/Timeline/Document"), function ($call) use ($document, $ticket) {
            $call->response->isOK()->jsonContent(function ($content) use ($document, $ticket) {
                $this->assertSame(
                    ["/Management/Document/{$document->getID()}/Download?itemtype=Ticket&items_id={$ticket->getID()}"],
                    array_column(array_column($content, 'item'), 'download_url')
                );
            });
        });
        $this->assertDownload("/Management/Document/{$document->getID()}/Download", true);
    }

    public function testDocumentItemDownloadURLEncodesNamespacedItemtype(): void
    {
        $this->loginWeb();
        $form = $this->createItem(Form::class, ['name' => 'test', 'entities_id' => $this->getTestRootEntity(true)]);
        $document = $this->linkNewDocument($form, 'form');

        $this->login();
        $this->graphql->call("query { Document_Item(filter: \"documents_id=={$document->getID()}\") { download_url } }", function ($call) use ($document, $form) {
            $call->response->isOK()->data('Document_Item', fn($items) => $this->assertSame(
                ["/Management/Document/{$document->getID()}/Download?itemtype=Glpi%5CForm%5CForm&items_id={$form->getID()}"],
                array_column($items, 'download_url')
            ));
        });
    }

    /** @param array<string, mixed> $ticket_input */
    private function createContractLink(string $ticket_entity, string $contract_entity, array $ticket_input = []): Ticket_Contract
    {
        $ticket = $this->createItem(Ticket::class, $ticket_input + [
            'name' => 'Ticket with contract',
            'content' => 'test',
            'entities_id' => getItemByTypeName(Entity::class, $ticket_entity, true),
        ]);
        $contract = $this->createItem(Contract::class, [
            'name' => 'Maintenance 2026',
            'num' => 'M-2026',
            'begin_date' => '2026-01-01',
            'duration' => 12,
            'contracttypes_id' => $this->createItem(ContractType::class, ['name' => 'Maintenance'])->getID(),
            'entities_id' => getItemByTypeName(Entity::class, $contract_entity, true),
        ]);
        return $this->createItem(Ticket_Contract::class, [
            'tickets_id' => $ticket->getID(),
            'contracts_id' => $contract->getID(),
        ]);
    }

    /** @param int[] $expected_ids */
    private function assertVisibleContractLinks(int $tickets_id, array $expected_ids): void
    {
        $this->api->call(new Request('GET', "/Assistance/Ticket/$tickets_id/Contract"), function ($call) use ($expected_ids) {
            $call->response->isOK()->jsonContent(fn($content) => $this->assertSame($expected_ids, array_column($content, 'id')));
        });
    }

    /** @param int[] $expected_ids */
    private function assertVisibleTicketContracts(int $tickets_id, array $expected_ids): void
    {
        $this->graphql->call("query { Ticket(id: $tickets_id) { contracts { id } } }", function ($call) use ($expected_ids) {
            $call->response->isOK()->data('Ticket', function ($tickets) use ($expected_ids) {
                $this->assertCount(1, $tickets);
                $this->assertSame($expected_ids, array_map(intval(...), array_column($tickets[0]['contracts'], 'id')));
            });
        });
    }

    /** @param int[] $expected_ids */
    private function assertTicketsMatchingContractFilters(Ticket_Contract $link, array $expected_ids): void
    {
        $filters = [
            "contracts.id=={$link->fields['contracts_id']}",
            'contracts.name=like=Maintenance*',
            'contracts.number==M-2026',
        ];
        foreach ($filters as $filter) {
            $this->graphql->call("query { Ticket(id: {$link->fields['tickets_id']}, filter: \"$filter\") { id } }", function ($call) use ($expected_ids, $filter) {
                $call->response->isOK()->data('Ticket', fn($tickets) => $this->assertSame(
                    $expected_ids,
                    array_map(intval(...), array_column($tickets, 'id')),
                    $filter
                ));
            });
        }
    }

    public function testCreateGetDeleteTicketContractLink(): void
    {
        $this->loginWeb();
        $link = $this->createContractLink('_test_root_entity', '_test_root_entity');
        $contract = $this->createItem(Contract::class, [
            'name' => 'Other contract',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $this->api->autoTestCRUD("/Assistance/Ticket/{$link->fields['tickets_id']}/Contract", [
            'contract' => $contract->getID(),
        ], extra_options: ['skip_update_test' => true]);
    }

    public function testTicketContractLinkContent(): void
    {
        $this->loginWeb();
        $link = $this->createContractLink('_test_root_entity', '_test_root_entity');
        $state = $this->createItem(State::class, ['name' => 'Active', 'entities_id' => $this->getTestRootEntity(true)]);
        $this->updateItem(Contract::class, $link->fields['contracts_id'], ['states_id' => $state->getID()]);

        $this->login();
        $this->api->call(new Request('GET', "/Assistance/Ticket/{$link->fields['tickets_id']}/Contract"), function ($call) use ($link) {
            $call->response->isOK()->jsonContent(function ($content) use ($link) {
                $this->assertCount(1, $content);
                $this->assertSame($link->getID(), $content[0]['id']);
                $this->assertSame($link->fields['contracts_id'], $content[0]['contract']['id']);
                $this->assertSame('Maintenance 2026', $content[0]['contract']['name']);
            });
        });

        $query = "query { Ticket(id: {$link->fields['tickets_id']}) { contracts { id name number date_begin duration type { name } status { name } } } }";
        $this->graphql->call($query, function ($call) {
            $call->response->isOK()->data('Ticket', function ($tickets) {
                $this->assertCount(1, $tickets[0]['contracts']);
                $contract = $tickets[0]['contracts'][0];
                $this->assertSame('Maintenance 2026', $contract['name']);
                $this->assertSame('M-2026', $contract['number']);
                $this->assertEquals(12, $contract['duration']);
                $this->assertStringStartsWith('2026-01-01', $contract['date_begin']);
                $this->assertSame('Maintenance', $contract['type']['name']);
                $this->assertSame('Active', $contract['status']['name']);
            });
        });
    }

    public function testTicketContractLinkIsScopedToItsTicket(): void
    {
        $this->loginWeb();
        $link = $this->createContractLink('_test_root_entity', '_test_root_entity');
        $other_link = $this->createContractLink('_test_root_entity', '_test_root_entity');
        $mismatched_url = "/Assistance/Ticket/{$other_link->fields['tickets_id']}/Contract/{$link->getID()}";

        $this->login();
        $this->api->call(new Request('GET', $mismatched_url), fn($call) => $call->response->isNotFoundError());
        $this->api->call(new Request('DELETE', $mismatched_url), fn($call) => $call->response->isNotFoundError());
        $this->assertTrue($link->getFromDB($link->getID()));
        $this->assertVisibleContractLinks($link->fields['tickets_id'], [$link->getID()]);
    }

    public function testCreateExistingTicketContractLinkIsAConflict(): void
    {
        $this->loginWeb();
        $link = $this->createContractLink('_test_root_entity', '_test_root_entity');
        $create_request = new Request('POST', "/Assistance/Ticket/{$link->fields['tickets_id']}/Contract");
        $create_request->setParameter('contract', $link->fields['contracts_id']);

        $this->login();
        $this->api->call($create_request, function ($call) {
            $call->response
                ->status(fn($status) => $this->assertSame(409, $status))
                ->jsonContent(fn($content) => $this->assertSame('ERROR_ALREADY_EXISTS', $content['status']));
        });
        $this->assertVisibleContractLinks($link->fields['tickets_id'], [$link->getID()]);
    }

    public function testCreateExistingTicketContractLinkDoesNotRevealHiddenContract(): void
    {
        $this->loginWeb();
        $link = $this->createContractLink('_test_child_1', '_test_child_2');
        $create_request = new Request('POST', "/Assistance/Ticket/{$link->fields['tickets_id']}/Contract");
        $create_request->setParameter('contract', $link->fields['contracts_id']);

        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        $this->setEntity('_test_child_1', false);

        $this->api->call($create_request, fn($call) => $call->response->isAccessDenied());
    }

    public function testTicketContractRoutesAreNotAvailableBeforeV24(): void
    {
        $this->loginWeb();
        $link = $this->createContractLink('_test_root_entity', '_test_root_entity');

        $this->login();
        $this->api->withVersion('2.3')->call(
            new Request('GET', "/Assistance/Ticket/{$link->fields['tickets_id']}/Contract"),
            fn($call) => $call->response->isNotFoundError()
        );
    }

    public function testTicketContractLinksOfOtherEntitiesAreHidden(): void
    {
        $this->loginWeb();
        $visible = $this->createContractLink('_test_child_1', '_test_child_1');
        $hidden_ticket = $this->createContractLink('_test_child_2', '_test_child_1');
        $hidden_contract = $this->createContractLink('_test_child_1', '_test_child_2');

        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        $this->setEntity('_test_child_1', false);

        $this->assertVisibleContractLinks($visible->fields['tickets_id'], [$visible->getID()]);
        $this->assertVisibleContractLinks($hidden_ticket->fields['tickets_id'], []);
        $this->assertVisibleContractLinks($hidden_contract->fields['tickets_id'], []);
        $this->assertVisibleTicketContracts($visible->fields['tickets_id'], [$visible->fields['contracts_id']]);
        $this->assertVisibleTicketContracts($hidden_contract->fields['tickets_id'], []);
    }

    public function testTicketFilterDoesNotRevealContractsOfOtherEntities(): void
    {
        $this->loginWeb();
        $visible = $this->createContractLink('_test_child_1', '_test_child_1');
        $hidden = $this->createContractLink('_test_child_1', '_test_child_2');

        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        $this->setEntity('_test_child_1', false);

        $this->assertTicketsMatchingContractFilters($visible, [$visible->fields['tickets_id']]);
        $this->assertTicketsMatchingContractFilters($hidden, []);
    }

    public function testTicketNullContractFilterIgnoresHiddenContracts(): void
    {
        $this->loginWeb();
        $visible = $this->createContractLink('_test_child_1', '_test_child_1');
        $hidden = $this->createContractLink('_test_child_1', '_test_child_2');
        $this->createItem(Ticket_Contract::class, [
            'tickets_id' => $visible->fields['tickets_id'],
            'contracts_id' => $hidden->fields['contracts_id'],
        ]);

        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        $this->setEntity('_test_child_1', false);

        $expected_ids_by_ticket = [
            $visible->fields['tickets_id'] => [],
            $hidden->fields['tickets_id'] => [$hidden->fields['tickets_id']],
        ];
        foreach ($expected_ids_by_ticket as $tickets_id => $expected_ids) {
            $this->graphql->call("query { Ticket(id: $tickets_id, filter: \"contracts.id=isnull=\") { id } }", function ($call) use ($expected_ids) {
                $call->response->isOK()->data('Ticket', fn($tickets) => $this->assertSame(
                    $expected_ids,
                    array_map(intval(...), array_column($tickets, 'id'))
                ));
            });
        }
    }

    public function testTicketFilterDoesNotRevealContractsWithoutContractRight(): void
    {
        $this->loginWeb();
        $link = $this->createContractLink('_test_root_entity', '_test_root_entity');

        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        $this->assertTicketsMatchingContractFilters($link, [$link->fields['tickets_id']]);

        $_SESSION['glpiactiveprofile'][Contract::$rightname] = 0;
        $this->assertTicketsMatchingContractFilters($link, []);
    }

    public function testTicketContractLinksFollowTicketRights(): void
    {
        $this->loginWeb();
        $own = $this->createContractLink('_test_root_entity', '_test_root_entity');
        $other = $this->createContractLink('_test_root_entity', '_test_root_entity', [
            'users_id_recipient' => 1,
            '_users_id_requester' => 1,
            '_skip_auto_assign' => 1,
        ]);

        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        $_SESSION['glpiactiveprofile'][TicketValidation::$rightname] = 0;
        $_SESSION['glpiactiveprofile'][Ticket::$rightname] = CommonITILObject::READMY;

        $this->assertVisibleContractLinks($own->fields['tickets_id'], [$own->getID()]);
        $this->assertVisibleContractLinks($other->fields['tickets_id'], []);
    }

    public function testTicketContractLinksRequireContractRight(): void
    {
        $this->loginWeb();
        $link = $this->createContractLink('_test_root_entity', '_test_root_entity');
        $url = "/Assistance/Ticket/{$link->fields['tickets_id']}/Contract";
        $contract = $this->createItem(Contract::class, [
            'name' => 'Other contract',
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $create_request = new Request('POST', $url);
        $create_request->setParameter('contract', $contract->getID());

        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        $_SESSION['glpiactiveprofile'][Contract::$rightname] = 0;

        $this->api->call(new Request('GET', $url), fn($call) => $call->response->isAccessDenied());
        $this->api->call($create_request, fn($call) => $call->response->isAccessDenied());
        $this->api->call(new Request('DELETE', "$url/{$link->getID()}"), fn($call) => $call->response->isAccessDenied());

        $this->assertVisibleTicketContracts($link->fields['tickets_id'], []);
        $this->graphql->call('query { Ticket_Contract { id ticket { id } contract { id name } } }', function ($call) {
            $call->response->isCompletelyError();
        });
    }
}
