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
use CommonITILActor;
use CommonITILObject;
use CommonITILTask;
use Computer;
use Document;
use Document_Item;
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
                            // As in `canViewItem()`, being the writer (1) is not enough for changes and problems
                            $this->assertCount(4, $readable_names);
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
                            // As in `canViewItem()`, this right alone does not allow to read the assigned tickets
                            $this->assertSame([], $readable_names);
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

    public static function itilTypeProvider(): iterable
    {
        foreach ([Ticket::class, Change::class, Problem::class] as $itil_type) {
            yield $itil_type => [$itil_type];
        }
    }

    #[DataProvider('itilTypeProvider')]
    public function testTimelineItemsNotReadableInAnotherEntity(string $itil_type): void
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $parents = [];
        $subitems = [];
        foreach (['readable' => '_test_child_1', 'hidden' => '_test_child_2'] as $case => $entity) {
            $parent_id = $this->createItem($itil_type, [
                'name' => $case,
                'content' => 'test',
                'entities_id' => getItemByTypeName('Entity', $entity, true),
            ])->getID();
            $parents[$case] = $parent_id;

            $polymorphic_link = ['itemtype' => $itil_type, 'items_id' => $parent_id];
            $inputs = [
                'Followup' => [ITILFollowup::class, $polymorphic_link],
                'Task' => [$itil_type::getTaskClass(), [$itil_type::getForeignKeyField() => $parent_id]],
                'Solution' => [ITILSolution::class, $polymorphic_link],
            ];
            foreach ($inputs as $subtype => [$subitem_class, $link]) {
                $subitems[$case][$subtype] = $this->createItem($subitem_class, $link + ['content' => 'test', '_disable_auto_assign' => true])->getID();
            }
        }

        $this->setEntity('_test_child_1', false);
        $_SESSION['glpiactiveprofile'][$itil_type::$rightname] = CommonITILObject::READALL;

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
            $readable_ids = $this->getGraphQLIds($schema);
            $this->assertContains($readable_subitem_id, $readable_ids);
            $this->assertNotContains($hidden_subitem_id, $readable_ids);
        }
    }

    #[DataProvider('itilTypeProvider')]
    public function testTimelineItemsSearchWithoutRight(string $itil_type): void
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $task_class = $itil_type::getTaskClass();
        $parent_id = $this->createLinkedITILItem($itil_type, 'requester');
        $this->createFollowup($itil_type, $parent_id, $_SESSION['glpiID'], 0);
        $this->createTask($itil_type, $parent_id, []);

        $_SESSION['glpiactiveprofile'][ITILFollowup::$rightname] = 0;
        $_SESSION['glpiactiveprofile'][$task_class::$rightname] = 0;

        foreach (['Followup', $task_class] as $schema) {
            $this->graphql->call("query { $schema { id } }", fn($call) => $call->response->isCompletelyError());
        }
    }

    public static function parentLinkProvider(): iterable
    {
        $links = ['none', 'recipient', 'new', 'requester', 'observer', 'assigned', 'requester group', 'assigned group'];
        foreach ([Ticket::class, Change::class, Problem::class] as $itil_type) {
            foreach ($links as $link) {
                yield "$itil_type - $link" => [$itil_type, $link];
            }
        }
        foreach ([Ticket::class, Change::class] as $itil_type) {
            yield "$itil_type - approver" => [$itil_type, 'approver'];
            yield "$itil_type - another approver" => [$itil_type, 'another approver'];
        }
    }

    /**
     * The timeline is readable through the API only if the user can open the parent item on the web.
     */
    #[DataProvider('parentLinkProvider')]
    public function testTimelineMatchesWebForParentLink(string $itil_type, string $link): void
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $parent_id = $this->createLinkedITILItem($itil_type, $link);
        $this->createFollowup($itil_type, $parent_id, $_SESSION['glpiID'], 0);
        $this->createTask($itil_type, $parent_id, ['users_id' => $_SESSION['glpiID']]);
        $this->createItem(ITILSolution::class, [
            'itemtype' => $itil_type,
            'items_id' => $parent_id,
            'content' => 'test',
            '_disable_auto_assign' => true,
        ]);
        if ($link === 'new') {
            // The solution has changed the status
            $this->updateItem($itil_type, $parent_id, ['status' => CommonITILObject::INCOMING]);
        }

        $_SESSION['glpigroups'] = [getItemByTypeName('Group', '_test_group_1', true)];
        $_SESSION['glpiactiveprofile'][TicketValidation::$rightname] = TicketValidation::VALIDATEREQUEST;
        $_SESSION['glpiactiveprofile'][ChangeValidation::$rightname] = ChangeValidation::VALIDATE;

        $rights = [0, CommonITILObject::READMY, CommonITILObject::READALL];
        if ($itil_type === Ticket::class) {
            array_push($rights, Ticket::READGROUP, Ticket::READASSIGN, Ticket::OWN, Ticket::READNEWTICKET);
        }
        foreach ($rights as $right) {
            $_SESSION['glpiactiveprofile'][$itil_type::$rightname] = $right;
            $this->assertTimelineMatchesWeb($itil_type, $parent_id, "right $right");
        }
    }

    public function testTimelineMatchesWebForUserWithoutGroup(): void
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $tickets_id = $this->createLinkedITILItem(Ticket::class, 'assigned group');
        $this->createFollowup(Ticket::class, $tickets_id, $_SESSION['glpiID'], 0);

        $_SESSION['glpigroups'] = [];
        $_SESSION['glpiactiveprofile'][Ticket::$rightname] = Ticket::READGROUP | Ticket::READASSIGN;

        $this->assertTimelineMatchesWeb(Ticket::class, $tickets_id);
    }

    public static function privateItemsRightsProvider(): iterable
    {
        $parent_rights = ['READMY' => CommonITILObject::READMY, 'READALL' => CommonITILObject::READALL];
        $subitem_rights = [
            'SEEPUBLIC' => CommonITILTask::SEEPUBLIC,
            'SEEPRIVATEGROUPS' => CommonITILTask::SEEPUBLIC | CommonITILTask::SEEPRIVATEGROUPS,
            'SEEPRIVATE' => CommonITILTask::SEEPUBLIC | CommonITILTask::SEEPRIVATE,
        ];
        foreach ([Ticket::class, Change::class, Problem::class] as $itil_type) {
            foreach ($parent_rights as $parent_right_name => $parent_right) {
                foreach (['central', 'helpdesk'] as $interface) {
                    foreach ($subitem_rights as $subitem_right_name => $subitem_right) {
                        yield "$itil_type - $parent_right_name - $interface - $subitem_right_name" => [
                            $itil_type, $parent_right, $interface, $subitem_right,
                        ];
                    }
                }
            }
        }
    }

    #[DataProvider('privateItemsRightsProvider')]
    public function testPrivateFollowupsMatchWeb(string $itil_type, int $parent_right, string $interface, int $followup_right): void
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $users_id = $_SESSION['glpiID'];
        $groups_id = getItemByTypeName('Group', '_test_group_1', true);
        $group_member_id = $this->createItem(User::class, ['name' => __FUNCTION__ . '_member'])->getID();
        $other_users_id = $this->createItem(User::class, ['name' => __FUNCTION__ . '_other'])->getID();
        $this->createItem(Group_User::class, ['users_id' => $users_id, 'groups_id' => $groups_id]);
        $this->createItem(Group_User::class, ['users_id' => $group_member_id, 'groups_id' => $groups_id]);
        $this->createItem(Group_User::class, ['users_id' => $other_users_id, 'groups_id' => getItemByTypeName('Group', '_test_group_2', true)]);

        $parent_id = $this->createLinkedITILItem($itil_type, 'requester');
        $this->createFollowup($itil_type, $parent_id, $other_users_id, 0);
        $this->createFollowup($itil_type, $parent_id, $users_id, 1);
        $this->createFollowup($itil_type, $parent_id, $group_member_id, 1);
        $this->createFollowup($itil_type, $parent_id, $other_users_id, 1);

        $_SESSION['glpigroups'] = [$groups_id];
        $_SESSION['glpiactiveprofile']['interface'] = $interface;
        $_SESSION['glpiactiveprofile'][$itil_type::$rightname] = $parent_right;
        $_SESSION['glpiactiveprofile'][ITILFollowup::$rightname] = $followup_right;

        $this->assertNotEmpty($this->getWebTimelineItemKeys($itil_type, $parent_id));
        $this->assertTimelineMatchesWeb($itil_type, $parent_id);
    }

    #[DataProvider('privateItemsRightsProvider')]
    public function testPrivateTasksMatchWeb(string $itil_type, int $parent_right, string $interface, int $task_right): void
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $users_id = $_SESSION['glpiID'];
        $groups_id = getItemByTypeName('Group', '_test_group_1', true);
        $other_users_id = getItemByTypeName('User', 'normal', true);
        $this->createItem(Group_User::class, ['users_id' => $users_id, 'groups_id' => $groups_id]);
        $others_task = ['users_id' => $other_users_id, 'users_id_tech' => $other_users_id];

        $parent_id = $this->createLinkedITILItem($itil_type, 'requester');
        $this->createTask($itil_type, $parent_id, $others_task);
        $this->createTask($itil_type, $parent_id, ['is_private' => 1] + $others_task);
        $this->createTask($itil_type, $parent_id, ['is_private' => 1, 'users_id' => $users_id] + $others_task);
        $this->createTask($itil_type, $parent_id, ['is_private' => 1, 'users_id_tech' => $users_id] + $others_task);
        $this->createTask($itil_type, $parent_id, ['is_private' => 1, 'groups_id_tech' => $groups_id] + $others_task);
        $this->createTask($itil_type, $parent_id, ['is_private' => 1, 'groups_id_tech' => getItemByTypeName('Group', '_test_group_2', true)] + $others_task);

        $_SESSION['glpigroups'] = [$groups_id];
        $_SESSION['glpiactiveprofile']['interface'] = $interface;
        $_SESSION['glpiactiveprofile'][$itil_type::$rightname] = $parent_right;
        $_SESSION['glpiactiveprofile'][$itil_type::getTaskClass()::$rightname] = $task_right;

        $this->assertNotEmpty($this->getWebTimelineItemKeys($itil_type, $parent_id));
        $this->assertTimelineMatchesWeb($itil_type, $parent_id);
    }

    #[DataProvider('validatedTypeProvider')]
    public function testValidationsReadableOnlyWithParent(string $itil_type): void
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $validation_class = $itil_type::getValidationClassName();
        $validations = [];
        foreach (['requester', 'none'] as $link) {
            $validations[$link] = $this->createItem($validation_class, [
                $itil_type::getForeignKeyField() => $this->createLinkedITILItem($itil_type, $link),
                'itemtype_target' => User::class,
                'items_id_target' => getItemByTypeName('User', 'normal', true),
            ])->getID();
        }

        $_SESSION['glpiactiveprofile'][$itil_type::$rightname] = CommonITILObject::READMY;

        $readable_ids = $this->getGraphQLIds($validation_class);
        $this->assertContains($validations['requester'], $readable_ids);
        $this->assertNotContains($validations['none'], $readable_ids);
    }

    public static function validatedTypeProvider(): iterable
    {
        yield Ticket::class => [Ticket::class];
        yield Change::class => [Change::class];
    }

    public static function documentLinkProvider(): iterable
    {
        foreach ([Ticket::class, Change::class, Problem::class] as $itil_type) {
            yield "$itil_type - readable" => [$itil_type, 'requester', $itil_type, 0, true];
            yield "$itil_type - not readable" => [$itil_type, 'none', $itil_type, 0, false];
            yield "$itil_type - public followup" => [$itil_type, 'requester', ITILFollowup::class, 0, true];
            yield "$itil_type - private followup" => [$itil_type, 'requester', ITILFollowup::class, 1, false];
            yield "$itil_type - followup of a not readable parent" => [$itil_type, 'none', ITILFollowup::class, 0, false];
        }
    }

    #[DataProvider('documentLinkProvider')]
    public function testDocumentLinksReadableOnlyWithLinkedItem(string $itil_type, string $link, string $linked_type, int $is_private, bool $is_readable): void
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $linked_id = $this->createLinkedITILItem($itil_type, $link);
        if ($linked_type === ITILFollowup::class) {
            $linked_id = $this->createFollowup($itil_type, $linked_id, getItemByTypeName('User', 'normal', true), $is_private);
        }
        $document_item_id = $this->createDocumentLink($linked_type, $linked_id);

        $_SESSION['glpiactiveprofile'][$itil_type::$rightname] = CommonITILObject::READMY;
        $_SESSION['glpiactiveprofile'][ITILFollowup::$rightname] = ITILFollowup::SEEPUBLIC;

        $this->assertSame($is_readable, in_array($document_item_id, $this->getGraphQLIds('Document_Item'), true));
    }

    public function testDocumentLinkNotReadableForItemInAnotherEntity(): void
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $tickets_id = $this->createItem(Ticket::class, [
            'name' => __FUNCTION__,
            'content' => 'test',
            'entities_id' => getItemByTypeName('Entity', '_test_child_2', true),
        ])->getID();
        $document_item_id = $this->createDocumentLink(Ticket::class, $tickets_id, '_test_child_1');

        $this->setEntity('_test_child_1', false);

        $this->assertNotContains($document_item_id, $this->getGraphQLIds('Document_Item'));
    }

    public function testDocumentLinksOfOtherItemsStayReadable(): void
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $document_item_id = $this->createDocumentLink(Computer::class, getItemByTypeName(Computer::class, '_test_pc01', true));

        $this->assertContains($document_item_id, $this->getGraphQLIds('Document_Item'));
    }

    /**
     * An item that the user can update but not read must not be changed.
     */
    #[DataProvider('itilTypeProvider')]
    public function testUpdateItemNotReadable(string $itil_type): void
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $unreadable_id = $this->createLinkedITILItem($itil_type, 'none');
        $readable_id = $this->createLinkedITILItem($itil_type, 'requester');
        $_SESSION['glpiactiveprofile'][$itil_type::$rightname] = CommonITILObject::READMY | UPDATE;
        $this->assertTrue($itil_type::getById($unreadable_id)->can($unreadable_id, UPDATE));

        $request = new Request('PATCH', "/Assistance/$itil_type/$unreadable_id");
        $request->setParameter('name', 'updated');
        $this->api->call($request, fn($call) => $call->response->isNotFoundError());
        $this->assertSame('createLinkedITILItem', $itil_type::getById($unreadable_id)->fields['name']);

        $request = new Request('PATCH', "/Assistance/$itil_type/$readable_id");
        $request->setParameter('name', 'updated');
        $this->api->call($request, fn($call) => $call->response->isOK());
        $this->assertSame('updated', $itil_type::getById($readable_id)->fields['name']);
    }

    private function createDocumentLink(string $itemtype, int $items_id, string $document_entity = '_test_root_entity'): int
    {
        $document = $this->createItem(Document::class, [
            'name' => __FUNCTION__,
            'entities_id' => getItemByTypeName('Entity', $document_entity, true),
        ]);
        return $this->createItem(Document_Item::class, [
            'documents_id' => $document->getID(),
            'itemtype' => $itemtype,
            'items_id' => $items_id,
        ])->getID();
    }

    /**
     * @return int[] The IDs of all the items returned by GraphQL for a schema
     */
    private function getGraphQLIds(string $schema): array
    {
        $response = $this->api->getRouter()->handleRequest(new Request('POST', '/GraphQL', [], "query { $schema(limit: 5000) { id } }"));
        $content = json_decode((string) $response->getBody(), true);
        return array_column($content['data'][$schema], 'id');
    }

    /**
     * Create an ITIL item having only the given link with the current user.
     */
    private function createLinkedITILItem(string $itil_type, string $link): int
    {
        $users_id = $_SESSION['glpiID'];
        $groups_id = getItemByTypeName('Group', '_test_group_1', true);
        $other_users_id = getItemByTypeName('User', 'normal', true);
        $item = $this->createItem($itil_type, [
            'name' => __FUNCTION__,
            'content' => 'test',
            'entities_id' => $this->getTestRootEntity(true),
            'users_id_recipient' => $link === 'recipient' ? $users_id : $other_users_id,
            '_users_id_requester' => $other_users_id,
            '_skip_auto_assign' => 1,
        ]);
        $parent_id = $item->getID();

        $link_item = match ($link) {
            'requester' => [$item->userlinkclass, ['users_id' => $users_id, 'type' => CommonITILActor::REQUESTER]],
            'observer' => [$item->userlinkclass, ['users_id' => $users_id, 'type' => CommonITILActor::OBSERVER]],
            'assigned' => [$item->userlinkclass, ['users_id' => $users_id, 'type' => CommonITILActor::ASSIGN]],
            'requester group' => [$item->grouplinkclass, ['groups_id' => $groups_id, 'type' => CommonITILActor::REQUESTER]],
            'assigned group' => [$item->grouplinkclass, ['groups_id' => $groups_id, 'type' => CommonITILActor::ASSIGN]],
            'approver' => [$itil_type::getValidationClassName(), ['itemtype_target' => User::class, 'items_id_target' => $users_id]],
            'another approver' => [$itil_type::getValidationClassName(), ['itemtype_target' => User::class, 'items_id_target' => $other_users_id]],
            default => null,
        };
        if ($link_item !== null) {
            [$link_class, $input] = $link_item;
            $this->createItem($link_class, $input + [$itil_type::getForeignKeyField() => $parent_id]);
        }
        return $parent_id;
    }

    private function createFollowup(string $itil_type, int $parent_id, int $author_id, int $is_private): int
    {
        return $this->createItem(ITILFollowup::class, [
            'itemtype' => $itil_type,
            'items_id' => $parent_id,
            'content' => 'test',
            'users_id' => $author_id,
            'is_private' => $is_private,
        ])->getID();
    }

    private function createTask(string $itil_type, int $parent_id, array $input): void
    {
        $this->createItem($itil_type::getTaskClass(), $input + [
            $itil_type::getForeignKeyField() => $parent_id,
            'content' => 'test',
        ]);
    }

    /**
     * Check that REST and GraphQL return the followups, tasks and solutions displayed in the web timeline.
     */
    private function assertTimelineMatchesWeb(string $itil_type, int $parent_id, string $context = ''): void
    {
        $all_items = $this->getTimelineItemKeys($itil_type, $parent_id);
        $web_items = $this->getWebTimelineItemKeys($itil_type, $parent_id);

        $rest_items = array_intersect($this->getRestTimelineItemKeys($itil_type, $parent_id), $all_items);
        $this->assertEqualsCanonicalizing($web_items, $rest_items, "REST $context");

        $graphql_items = array_intersect($this->getGraphQLTimelineItemKeys($itil_type), $all_items);
        $this->assertEqualsCanonicalizing($web_items, $graphql_items, "GraphQL $context");

        $response = $this->api->getRouter()->handleRequest(new Request('GET', "/Assistance/$itil_type/$parent_id"));
        $this->assertSame($itil_type::getById($parent_id)->can($parent_id, READ), $response->getStatusCode() === 200, "Parent $context");
    }

    /**
     * @return string[] The keys (type and ID) of the timeline items returned by the REST API
     */
    private function getRestTimelineItemKeys(string $itil_type, int $parent_id): array
    {
        $response = $this->api->getRouter()->handleRequest(new Request('GET', "/Assistance/$itil_type/$parent_id/Timeline"));
        $is_readable = $itil_type::getById($parent_id)->can($parent_id, READ);
        $this->assertSame($is_readable ? 200 : 404, $response->getStatusCode(), "Timeline of $itil_type $parent_id");
        if (!$is_readable) {
            return [];
        }
        return array_map(
            static fn(array $result) => $result['type'] . $result['item']['id'],
            json_decode((string) $response->getBody(), true)
        );
    }

    /**
     * @return string[] The keys (type and ID) of the followups, tasks and solutions of all the parents returned by GraphQL
     */
    private function getGraphQLTimelineItemKeys(string $itil_type): array
    {
        $task_schema = $itil_type::getTaskClass();
        $query = "query { Followup(limit: 5000) { id } $task_schema(limit: 5000) { id } Solution(limit: 5000) { id } }";
        $response = $this->api->getRouter()->handleRequest(new Request('POST', '/GraphQL', [], $query));
        $content = json_decode((string) $response->getBody(), true);

        $keys = [];
        foreach (['Followup' => 'Followup', 'Task' => $task_schema, 'Solution' => 'Solution'] as $type => $schema) {
            foreach ($content['data'][$schema] ?? [] as $result) {
                $keys[] = $type . $result['id'];
            }
        }
        return $keys;
    }

    /**
     * @return string[] The keys (type and ID) of all the followups, tasks and solutions of an ITIL item
     */
    private function getTimelineItemKeys(string $itil_type, int $items_id): array
    {
        $keys = [];
        foreach (['Followup' => ITILFollowup::class, 'Solution' => ITILSolution::class] as $type => $class) {
            foreach ((new $class())->find(['itemtype' => $itil_type, 'items_id' => $items_id]) as $id => $row) {
                $keys[] = $type . $id;
            }
        }
        $task = $itil_type::getTaskClassInstance();
        foreach ($task->find([$itil_type::getForeignKeyField() => $items_id]) as $id => $row) {
            $keys[] = 'Task' . $id;
        }
        return $keys;
    }

    /**
     * @return string[] The keys (type and ID) of the followups, tasks and solutions that the web interface displays
     */
    private function getWebTimelineItemKeys(string $itil_type, int $items_id): array
    {
        $item = $itil_type::getById($items_id);
        if (!$item->can($items_id, READ)) {
            return [];
        }
        $types = [ITILFollowup::class => 'Followup', $itil_type::getTaskClass() => 'Task', ITILSolution::class => 'Solution'];
        $keys = [];
        foreach ($item->getTimelineItems() as $timeline_item) {
            if (isset($types[$timeline_item['type']])) {
                $keys[] = $types[$timeline_item['type']] . $timeline_item['item']['id'];
            }
        }
        return $keys;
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
        $solution = $this->createItem(ITILSolution::class, [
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
