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

use Glpi\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/*
 * Test for src/CommonITILObject_CommonITILObject.php
 * */
class CommonITILObject_CommonITILObjectTest extends DbTestCase
{
    public function testCountAllLinks()
    {
        $this->login();

        // Create a Ticket
        $ticket = new \Ticket();
        $tickets_id = $ticket->add([
            'name' => 'test',
            'content' => 'test',
            'status' => \Ticket::INCOMING,
        ]);
        $this->assertGreaterThan(0, $tickets_id);

        // Create a Change
        $change = new \Change();
        $changes_id = $change->add([
            'name' => 'test',
            'content' => 'test',
            'status' => \Change::INCOMING,
        ]);
        $this->assertGreaterThan(0, $changes_id);

        // Link the Ticket to the Change
        $itil_itil = new \Change_Ticket();
        $itil_itil_id = $itil_itil->add([
            'tickets_id' => $tickets_id,
            'changes_id' => $changes_id,
            'link' => \CommonITILObject_CommonITILObject::LINK_TO,
        ]);
        $this->assertGreaterThan(0, $itil_itil_id);

        // Check the number of links
        $this->assertEquals(1, \CommonITILObject_CommonITILObject::countAllLinks('Ticket', $tickets_id));

        // Create a Problem
        $problem = new \Problem();
        $problems_id = $problem->add([
            'name' => 'test',
            'content' => 'test',
            'status' => \Problem::INCOMING,
        ]);
        $this->assertGreaterThan(0, $problems_id);

        // Link the Ticket to the Problem
        $itil_itil = new \Problem_Ticket();
        $itil_itil_id = $itil_itil->add([
            'tickets_id' => $tickets_id,
            'problems_id' => $problems_id,
            'link' => \CommonITILObject_CommonITILObject::DUPLICATE_WITH,
        ]);
        $this->assertGreaterThan(0, $itil_itil_id);

        $this->assertEquals(2, \CommonITILObject_CommonITILObject::countAllLinks('Ticket', $tickets_id));

        // Add another ticket
        $tickets_id2 = $ticket->add([
            'name' => 'test2',
            'content' => 'test2',
            'status' => \Ticket::INCOMING,
        ]);
        $this->assertGreaterThan(0, $tickets_id2);

        // Link the second Ticket to the original ticket
        $ticket_ticket = new \Ticket_Ticket();
        $ticket_ticket_id = $ticket_ticket->add([
            'tickets_id_1' => $tickets_id2,
            'tickets_id_2' => $tickets_id,
            'link' => \CommonITILObject_CommonITILObject::LINK_TO,
        ]);
        $this->assertGreaterThan(0, $ticket_ticket_id);

        // Count links for both tickets
        $this->assertEquals(3, \CommonITILObject_CommonITILObject::countAllLinks('Ticket', $tickets_id));
        $this->assertEquals(1, \CommonITILObject_CommonITILObject::countAllLinks('Ticket', $tickets_id2));
    }

    public function testCountLinksByStatus()
    {
        $this->login(); // Required to be able to update a Change

        // Create a Ticket
        $ticket = new \Ticket();
        $tickets_id = $ticket->add([
            'name' => 'test',
            'content' => 'test',
            'status' => \Ticket::INCOMING,
        ]);
        $this->assertGreaterThan(0, $tickets_id);

        // Create a Change
        $change = new \Change();
        $changes_id = $change->add([
            'name' => 'test',
            'content' => 'test',
            'status' => \Change::INCOMING,
        ]);
        $this->assertGreaterThan(0, $changes_id);

        // Link the Ticket to the Change
        $itil_itil = new \Change_Ticket();
        $itil_itil_id = $itil_itil->add([
            'tickets_id' => $tickets_id,
            'changes_id' => $changes_id,
            'link' => \CommonITILObject_CommonITILObject::LINK_TO,
        ]);
        $this->assertGreaterThan(0, $itil_itil_id);

        // Check the number of links by status
        $this->assertEquals(1, \Change_Ticket::countLinksByStatus('Ticket', $tickets_id, [\Change::INCOMING]));
        $this->assertEquals(1, \Change_Ticket::countLinksByStatus('Change', $changes_id, [\Ticket::INCOMING]));

        // Create a Problem
        $problem = new \Problem();
        $problems_id = $problem->add([
            'name' => 'test',
            'content' => 'test',
            'status' => \Problem::INCOMING,
        ]);
        $this->assertGreaterThan(0, $problems_id);

        // Link the Ticket to the Problem
        $itil_itil = new \Problem_Ticket();
        $itil_itil_id = $itil_itil->add([
            'tickets_id' => $tickets_id,
            'problems_id' => $problems_id,
            'link' => \CommonITILObject_CommonITILObject::DUPLICATE_WITH,
        ]);
        $this->assertGreaterThan(0, $itil_itil_id);

        $this->assertEquals(1, \Problem_Ticket::countLinksByStatus('Ticket', $tickets_id, [\Problem::INCOMING]));
        $this->assertEquals(1, \Change_Ticket::countLinksByStatus('Change', $changes_id, [\Ticket::INCOMING]));
        $this->assertEquals(1, \Problem_Ticket::countLinksByStatus('Problem', $problems_id, [\Ticket::INCOMING]));
        $this->assertEquals(0, \Problem_Ticket::countLinksByStatus('Problem', $problems_id, [\Ticket::INCOMING], [\CommonITILObject_CommonITILObject::LINK_TO]));
        $this->assertEquals(1, \Problem_Ticket::countLinksByStatus('Problem', $problems_id, [\Ticket::INCOMING], [\CommonITILObject_CommonITILObject::DUPLICATE_WITH]));

        // Update Change status
        $this->assertTrue($change->update([
            'id' => $changes_id,
            'status' => \Change::PLANNED,
        ]));

        $this->assertEquals(1, \Problem_Ticket::countLinksByStatus('Ticket', $tickets_id, [\Problem::INCOMING]));
        $this->assertEquals(0, \Change_Ticket::countLinksByStatus('Ticket', $tickets_id, [\Change::INCOMING]));
        $this->assertEquals(1, \Change_Ticket::countLinksByStatus('Ticket', $tickets_id, [\Change::PLANNED]));
        $this->assertEquals(1, \Problem_Ticket::countLinksByStatus('Ticket', $tickets_id, [\Problem::INCOMING]));
    }

    public function testGetLinkedTo()
    {
        // Create a Ticket
        $ticket = new \Ticket();
        $tickets_id = $ticket->add([
            'name' => 'test',
            'content' => 'test',
            'status' => \Ticket::INCOMING,
        ]);
        $this->assertGreaterThan(0, $tickets_id);

        // Create a Change
        $change = new \Change();
        $changes_id = $change->add([
            'name' => 'test',
            'content' => 'test',
            'status' => \Change::INCOMING,
        ]);
        $this->assertGreaterThan(0, $changes_id);

        // Link the Ticket to the Change
        $itil_itil = new \Change_Ticket();
        $itil_itil_id = $itil_itil->add([
            'tickets_id' => $tickets_id,
            'changes_id' => $changes_id,
            'link' => \CommonITILObject_CommonITILObject::LINK_TO,
        ]);
        $this->assertGreaterThan(0, $itil_itil_id);

        // Create a Problem
        $problem = new \Problem();
        $problems_id = $problem->add([
            'name' => 'test',
            'content' => 'test',
            'status' => \Problem::INCOMING,
        ]);
        $this->assertGreaterThan(0, $changes_id);

        // Link the Ticket to the Problem
        $itil_itil = new \Problem_Ticket();
        $itil_itil_id = $itil_itil->add([
            'tickets_id' => $tickets_id,
            'problems_id' => $problems_id,
            'link' => \CommonITILObject_CommonITILObject::LINK_TO,
        ]);
        $this->assertGreaterThan(0, $itil_itil_id);

        $this->assertCount(0, \Ticket_Ticket::getLinkedTo('Ticket', $tickets_id));
        $this->assertCount(1, \Change_Ticket::getLinkedTo('Ticket', $tickets_id));
        $this->assertCount(1, \Problem_Ticket::getLinkedTo('Ticket', $tickets_id));
    }

    public function testGetAllLinkedTo()
    {
        $this->login();

        // Create a Ticket
        $ticket = new \Ticket();
        $tickets_id = $ticket->add([
            'name' => 'test',
            'content' => 'test',
            'status' => \Ticket::INCOMING,
        ]);
        $this->assertGreaterThan(0, $tickets_id);

        // Create a Change
        $change = new \Change();
        $changes_id = $change->add([
            'name' => 'test',
            'content' => 'test',
            'status' => \Change::INCOMING,
        ]);
        $this->assertGreaterThan(0, $changes_id);

        // Link the Ticket to the Change
        $itil_itil = new \Change_Ticket();
        $itil_itil_id = $itil_itil->add([
            'tickets_id' => $tickets_id,
            'changes_id' => $changes_id,
            'link' => \CommonITILObject_CommonITILObject::LINK_TO,
        ]);
        $this->assertGreaterThan(0, $itil_itil_id);

        // Create a Problem
        $problem = new \Problem();
        $problems_id = $problem->add([
            'name' => 'test',
            'content' => 'test',
            'status' => \Problem::INCOMING,
        ]);
        $this->assertGreaterThan(0, $changes_id);

        // Link the Ticket to the Problem
        $itil_itil = new \Problem_Ticket();
        $itil_itil_id = $itil_itil->add([
            'tickets_id' => $tickets_id,
            'problems_id' => $problems_id,
            'link' => \CommonITILObject_CommonITILObject::LINK_TO,
        ]);
        $this->assertGreaterThan(0, $itil_itil_id);

        $this->assertCount(2, \CommonITILObject_CommonITILObject::getAllLinkedTo('Ticket', $tickets_id));
        $this->assertCount(1, \CommonITILObject_CommonITILObject::getAllLinkedTo('Change', $changes_id));
        $this->assertCount(1, \CommonITILObject_CommonITILObject::getAllLinkedTo('Problem', $problems_id));
    }

    public function testGetLinkName()
    {
        $link_types = [
            \CommonITILObject_CommonITILObject::LINK_TO,
            \CommonITILObject_CommonITILObject::DUPLICATE_WITH,
            \CommonITILObject_CommonITILObject::SON_OF,
            \CommonITILObject_CommonITILObject::PARENT_OF,
        ];
        foreach ($link_types as $link_type) {
            $normal = \CommonITILObject_CommonITILObject::getLinkName($link_type, false, false);
            $inverted = \CommonITILObject_CommonITILObject::getLinkName($link_type, true, false);
            $with_icon = \CommonITILObject_CommonITILObject::getLinkName($link_type, false, true);

            $this->assertTrue(is_string($normal));
            $this->assertTrue(is_string($inverted));
            $this->assertTrue(is_string($with_icon));

            if ($link_type !== \CommonITILObject_CommonITILObject::LINK_TO) {
                $this->assertNotEquals($inverted, $normal);
            }
            $this->assertStringContainsString('<i class', $with_icon);
        }

        // Test invalid link type
        $invalid_link_type = -1;
        $normal = \CommonITILObject_CommonITILObject::getLinkName($invalid_link_type, false, false);
        $inverted = \CommonITILObject_CommonITILObject::getLinkName($invalid_link_type, true, false);
        $with_icon = \CommonITILObject_CommonITILObject::getLinkName($invalid_link_type, false, true);
        $this->assertEquals(NOT_AVAILABLE, $normal);
        $this->assertEquals(NOT_AVAILABLE, $inverted);
        $this->assertEquals(NOT_AVAILABLE, $with_icon);
    }

    public static function getLinkClassProvider()
    {
        return [
            ['Ticket', 'Ticket', \Ticket_Ticket::class],
            ['Ticket', 'Change', \Change_Ticket::class],
            ['Ticket', 'Problem', \Problem_Ticket::class],
            ['Change', 'Ticket', \Change_Ticket::class],
            ['Change', 'Change', \Change_Change::class],
            ['Change', 'Problem', \Change_Problem::class],
            ['Problem', 'Ticket', \Problem_Ticket::class],
            ['Problem', 'Change', \Change_Problem::class],
            ['Problem', 'Problem', \Problem_Problem::class],
        ];
    }

    #[DataProvider('getLinkClassProvider')]
    public function testGetLinkClass(string $itemtype_1, string $itemtype_2, string $expected)
    {
        $this->assertEquals($expected, \CommonITILObject_CommonITILObject::getLinkClass($itemtype_1, $itemtype_2));
    }

    public function testGetAllLinkClasses()
    {
        $link_classes = \CommonITILObject_CommonITILObject::getAllLinkClasses();
        $this->assertGreaterThanOrEqual(6, count($link_classes));

        foreach ($link_classes as $link_class) {
            $this->assertTrue(is_subclass_of($link_class, \CommonITILObject_CommonITILObject::class, true));
        }
    }

    public static function normalizeInputProvider()
    {
        return [
            [
                'class' => \Ticket_Ticket::class,
                'input' => [
                    'itemtype_1'    => 'Ticket',
                    'items_id_1'    => 1,
                    'itemtype_2'    => 'Ticket',
                    'items_id_2'    => 2,
                ],
                'expected' => [
                    'tickets_id_1'  => 1,
                    'tickets_id_2'  => 2,
                    'link'          => \CommonITILObject_CommonITILObject::LINK_TO,
                ],
            ],
            [
                'class' => \Ticket_Ticket::class,
                'input' => [
                    'itemtype_1'    => 'Ticket',
                    'items_id_1'    => 1,
                    'itemtype_2'    => 'Ticket',
                    'items_id_2'    => 2,
                    'link'          => \CommonITILObject_CommonITILObject::PARENT_OF,
                ],
                'expected' => [
                    'tickets_id_1'  => 2,
                    'tickets_id_2'  => 1,
                    'link'          => \CommonITILObject_CommonITILObject::SON_OF,
                ],
            ],
            [
                'class' => \Change_Change::class,
                'input' => [
                    'itemtype_1'    => 'Change',
                    'items_id_1'    => 1,
                    'itemtype_2'    => 'Change',
                    'items_id_2'    => 2,
                ],
                'expected' => [
                    'changes_id_1'  => 1,
                    'changes_id_2'  => 2,
                    'link'          => \CommonITILObject_CommonITILObject::LINK_TO,
                ],
            ],
            [
                'class' => \Change_Ticket::class,
                'input' => [
                    'itemtype_1'    => 'Change',
                    'items_id_1'    => 1,
                    'itemtype_2'    => 'Ticket',
                    'items_id_2'    => 2,
                ],
                'expected' => [
                    'changes_id'    => 1,
                    'tickets_id'    => 2,
                    'link'          => \CommonITILObject_CommonITILObject::LINK_TO,
                ],
            ],
            [
                'class' => \Change_Ticket::class,
                'input' => [
                    'itemtype_1'    => 'Ticket',
                    'items_id_1'    => 2,
                    'itemtype_2'    => 'Change',
                    'items_id_2'    => 1,
                ],
                'expected' => [
                    'changes_id'    => 1,
                    'tickets_id'    => 2,
                    'link'          => \CommonITILObject_CommonITILObject::LINK_TO,
                ],
            ],
            [
                'class' => \Change_Ticket::class,
                'input' => [
                    'itemtype_1'    => 'Change',
                    'items_id_1'    => 1,
                    'itemtype_2'    => 'Ticket',
                    'items_id_2'    => 2,
                    'link'          => \CommonITILObject_CommonITILObject::PARENT_OF,
                ],
                'expected' => [
                    'changes_id'    => 1,
                    'tickets_id'    => 2,
                    'link'          => \CommonITILObject_CommonITILObject::PARENT_OF,
                ],
            ],
            [
                'class' => \Change_Ticket::class,
                'input' => [
                    'itemtype_1'    => 'Ticket',
                    'items_id_1'    => 2,
                    'itemtype_2'    => 'Change',
                    'items_id_2'    => 1,
                    'link'          => \CommonITILObject_CommonITILObject::PARENT_OF,
                ],
                'expected' => [
                    'changes_id'    => 1,
                    'tickets_id'    => 2,
                    'link'          => \CommonITILObject_CommonITILObject::SON_OF,
                ],
            ],
            [
                'class' => \Problem_Ticket::class,
                'input' => [
                    'itemtype_1'    => 'Ticket',
                    'items_id_1'    => 2,
                    'itemtype_2'    => 'Problem',
                    'items_id_2'    => 1,
                ],
                'expected' => [
                    'problems_id'   => 1,
                    'tickets_id'    => 2,
                    'link'          => \CommonITILObject_CommonITILObject::LINK_TO,
                ],
            ],
            [
                'class' => \Problem_Ticket::class,
                'input' => [
                    'itemtype_1'    => 'Problem',
                    'items_id_1'    => 1,
                    'itemtype_2'    => 'Ticket',
                    'items_id_2'    => 2,
                    'link'          => \CommonITILObject_CommonITILObject::PARENT_OF,
                ],
                'expected' => [
                    'problems_id'   => 1,
                    'tickets_id'    => 2,
                    'link'          => \CommonITILObject_CommonITILObject::PARENT_OF,
                ],
            ],
            [
                'class' => \Problem_Ticket::class,
                'input' => [
                    'itemtype_1'    => 'Ticket',
                    'items_id_1'    => 2,
                    'itemtype_2'    => 'Problem',
                    'items_id_2'    => 1,
                    'link'          => \CommonITILObject_CommonITILObject::PARENT_OF,
                ],
                'expected' => [
                    'problems_id'   => 1,
                    'tickets_id'    => 2,
                    'link'          => \CommonITILObject_CommonITILObject::SON_OF,
                ],
            ],
        ];
    }

    #[DataProvider('normalizeInputProvider')]
    public function testNormalizeInput(string $class, array $input, array $expected)
    {
        $instance = new $class();
        $this->assertSame($expected, $instance->normalizeInput($input));
    }

    /**
     * Test that a ticket cannot be linked to itself (self-link prevention).
     */
    public function testPreventSelfLink()
    {
        $this->login();

        // Create a ticket
        $ticket_id = $this->createItem(
            \Ticket::class,
            [
                'name' => 'Test ticket for self-link prevention',
                'content' => 'Test content',
                'status' => \Ticket::INCOMING,
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ]
        )->getID();

        // Try to link the ticket to itself - should fail
        $ticket_ticket = new \Ticket_Ticket();
        $result = $ticket_ticket->add([
            'tickets_id_1' => $ticket_id,
            'tickets_id_2' => $ticket_id,
            'link' => \CommonITILObject_CommonITILObject::LINK_TO,
        ]);
        $this->assertFalse($result);

        // Try the other way around - should also fail
        $result = $ticket_ticket->add([
            'tickets_id_1' => $ticket_id,
            'tickets_id_2' => $ticket_id,
            'link' => \CommonITILObject_CommonITILObject::DUPLICATE_WITH,
        ]);
        $this->assertFalse($result);

        // Same test for Change
        $change_id = $this->createItem(
            \Change::class,
            [
                'name' => 'Test change for self-link prevention',
                'content' => 'Test content',
                'status' => \Change::INCOMING,
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ]
        )->getID();

        $change_change = new \Change_Change();
        $result = $change_change->add([
            'changes_id_1' => $change_id,
            'changes_id_2' => $change_id,
            'link' => \CommonITILObject_CommonITILObject::LINK_TO,
        ]);
        $this->assertFalse($result);

        // Same test for Problem
        $problem_id = $this->createItem(
            \Problem::class,
            [
                'name' => 'Test problem for self-link prevention',
                'content' => 'Test content',
                'status' => \Problem::INCOMING,
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            ]
        )->getID();

        $problem_problem = new \Problem_Problem();
        $result = $problem_problem->add([
            'problems_id_1' => $problem_id,
            'problems_id_2' => $problem_id,
            'link' => \CommonITILObject_CommonITILObject::LINK_TO,
        ]);
        $this->assertFalse($result);
    }

    /**
     * Duplicate detection must distinguish linked objects using both `itemtype`
     * and `items_id`, not `items_id` alone (see GLPI issue #25161).
     */
    public function testSameIdWithDifferentItemtypesIsNotConsideredDuplicate(): void
    {
        global $DB;

        $this->login();

        $entities_id = getItemByTypeName('Entity', '_test_root_entity', true);

        $changes_id = $this->createItem(\Change::class, [
            'name'        => 'Change #25161',
            'content'     => 'test',
            'status'      => \Change::INCOMING,
            'entities_id' => $entities_id,
        ])->getID();

        // Create two tickets with consecutive ids so at least one is guaranteed to
        // differ from the Change id, without forcing an auto-increment value.
        $ticket_a = $this->createItem(\Ticket::class, [
            'name'        => 'Ticket A #25161',
            'content'     => 'test',
            'status'      => \Ticket::INCOMING,
            'entities_id' => $entities_id,
        ])->getID();

        $ticket_b = $this->createItem(\Ticket::class, [
            'name'        => 'Ticket B #25161',
            'content'     => 'test',
            'status'      => \Ticket::INCOMING,
            'entities_id' => $entities_id,
        ])->getID();

        $other_ticket_id = $ticket_a === $changes_id ? $ticket_b : $ticket_a;

        $this->assertNotSame($changes_id, $other_ticket_id);

        // Reproduce the existing link returned by `getLinkedTo()` for the regression:
        // a Ticket relation with the same numeric id as the Change.
        // The linked Ticket does not need to exist for this test.
        $this->assertNotFalse($DB->insert('glpi_changes_tickets', [
            'changes_id' => $changes_id,
            'tickets_id' => $changes_id,
            'link'       => \CommonITILObject_CommonITILObject::LINK_TO,
        ]));

        $change_ticket = new \Change_Ticket();

        // A genuine duplicate of that exact pair is still rejected.
        $this->assertFalse($change_ticket->add([
            'changes_id' => $changes_id,
            'tickets_id' => $changes_id,
            'link'       => \CommonITILObject_CommonITILObject::LINK_TO,
        ]));

        // A different Ticket must not be considered a duplicate just because
        // its ID is compared with the Change ID from the existing relation.
        $allowed_link_id = $change_ticket->add([
            'changes_id' => $changes_id,
            'tickets_id' => $other_ticket_id,
            'link'       => \CommonITILObject_CommonITILObject::LINK_TO,
        ]);
        $this->assertGreaterThan(0, $allowed_link_id);
    }

    public static function massiveActionSubFormProvider(): iterable
    {
        yield 'add' => ['add'];
        yield 'delete' => ['delete'];
    }

    #[DataProvider('massiveActionSubFormProvider')]
    public function testMassiveActionSubFormProposesItemsFromSubEntities(string $action): void
    {
        $this->login();
        $this->setEntity('_test_root_entity', true);

        $target = $this->createItem(\Ticket::class, [
            'name'        => 'Ticket in child entity for massive link',
            'content'     => 'content',
            'entities_id' => getItemByTypeName('Entity', '_test_child_1', true),
        ]);

        $massive_action = new \MassiveAction(
            [
                'action'      => $action,
                'action_name' => $action,
                'items'       => [\Ticket::class => [1 => 1]],
                'processor'   => \CommonITILObject_CommonITILObject::class,
            ],
            [],
            'specialize'
        );
        ob_start();
        $this->assertTrue(\CommonITILObject_CommonITILObject::showMassiveActionsSubForm($massive_action));
        $html = ob_get_clean();

        // Retrieve the entity restriction sent to the items dropdown
        $this->assertSame(1, preg_match('/[{,]entity_restrict:(-?\d+|\[[^\]]*\])/', $html, $matches));
        $entity_restrict = json_decode($matches[1], true);

        $post = [
            'itemtype'        => \Ticket::class,
            'entity_restrict' => is_array($entity_restrict) ? json_encode($entity_restrict) : $entity_restrict,
            'searchText'      => 'Ticket in child entity for massive link',
        ];
        $post['_idor_token'] = \Session::getNewIDORToken(\Ticket::class, ['entity_restrict' => $post['entity_restrict']]);
        $result = \Dropdown::getDropdownValue($post, false);

        $found_ids = [];
        array_walk_recursive($result['results'], function ($value, $key) use (&$found_ids) {
            if ($key === 'id') {
                $found_ids[] = $value;
            }
        });
        $this->assertContains($target->getID(), $found_ids);
    }

    public static function crossEntityLinkProvider(): iterable
    {
        yield [\Change_Ticket::class];
        yield [\Problem_Ticket::class];
        yield [\Change_Problem::class];
        yield [\Change_Change::class];
        yield [\Problem_Problem::class];
        yield [\Ticket_Ticket::class];
    }

    #[DataProvider('crossEntityLinkProvider')]
    public function testLinkAcrossEntities(string $link_class): void
    {
        $this->login();

        $item_1 = $this->createItem($link_class::$itemtype_1, [
            'name'        => 'Item in parent entity',
            'content'     => 'content',
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);
        $item_2 = $this->createItem($link_class::$itemtype_2, [
            'name'        => 'Item in child entity',
            'content'     => 'content',
            'entities_id' => getItemByTypeName('Entity', '_test_child_1', true),
        ]);

        $input = [
            $link_class::$items_id_1 => $item_1->getID(),
            $link_class::$items_id_2 => $item_2->getID(),
            'link'                   => \CommonITILObject_CommonITILObject::LINK_TO,
        ];
        $link = new $link_class();

        // Without access to the parent entity, the view right check on both sides must refuse the link
        $this->setEntity('_test_child_1', false);
        $this->assertFalse($link->can(-1, CREATE, $input));

        $this->setEntity('_test_root_entity', true);
        $this->assertTrue($link->can(-1, CREATE, $input));
        $this->assertGreaterThan(0, $link->add($input));
    }

    public static function tabDropdownAcrossEntitiesProvider(): iterable
    {
        foreach (['_test_root_entity' => '_test_child_1', '_test_child_1' => '_test_root_entity'] as $source_entity => $target_entity) {
            yield [\Change_Ticket::class, 'showForChange', \Change::class, \Ticket::class, $source_entity, $target_entity];
            yield [\Change_Ticket::class, 'showForTicket', \Ticket::class, \Change::class, $source_entity, $target_entity];
            yield [\Problem_Ticket::class, 'showForProblem', \Problem::class, \Ticket::class, $source_entity, $target_entity];
            yield [\Problem_Ticket::class, 'showForTicket', \Ticket::class, \Problem::class, $source_entity, $target_entity];
            yield [\Change_Problem::class, 'showForChange', \Change::class, \Problem::class, $source_entity, $target_entity];
            yield [\Change_Problem::class, 'showForProblem', \Problem::class, \Change::class, $source_entity, $target_entity];
        }
    }

    #[DataProvider('tabDropdownAcrossEntitiesProvider')]
    public function testTabDropdownProposesItemsFromOtherEntities(
        string $link_class,
        string $method,
        string $source_itemtype,
        string $target_itemtype,
        string $source_entity,
        string $target_entity
    ): void {
        $this->login();
        $this->setEntity('_test_root_entity', true);

        $source = $this->createItem($source_itemtype, [
            'name'        => 'Source item for tab dropdown',
            'content'     => 'content',
            'entities_id' => getItemByTypeName('Entity', $source_entity, true),
        ]);
        $target_name = 'Target item for tab dropdown ' . $method . ' ' . $target_entity;
        $target = $this->createItem($target_itemtype, [
            'name'        => $target_name,
            'content'     => 'content',
            'entities_id' => getItemByTypeName('Entity', $target_entity, true),
        ]);

        ob_start();
        $link_class::$method($source);
        $html = ob_get_clean();

        // Retrieve the entity restriction sent to the items dropdown
        $this->assertSame(1, preg_match('/"entity_restrict":(-?\d+|\[[^\]]*\])/', $html, $matches));
        $entity_restrict = json_decode($matches[1], true);

        $post = [
            'itemtype'        => $target_itemtype,
            'entity_restrict' => is_array($entity_restrict) ? json_encode($entity_restrict) : $entity_restrict,
            'searchText'      => $target_name,
        ];
        $post['_idor_token'] = \Session::getNewIDORToken($target_itemtype, ['entity_restrict' => $post['entity_restrict']]);
        $result = \Dropdown::getDropdownValue($post, false);

        $found_ids = [];
        array_walk_recursive($result['results'], function ($value, $key) use (&$found_ids) {
            if ($key === 'id') {
                $found_ids[] = $value;
            }
        });
        $this->assertContains($target->getID(), $found_ids);
    }
}
