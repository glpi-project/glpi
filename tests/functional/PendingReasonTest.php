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

use Central;
use Change;
use ChangeTask;
use CommonITILObject;
use Config;
use Glpi\Debug\Profile;
use Glpi\Tests\DbTestCase;
use ITILFollowup;
use ITILFollowupTemplate;
use MassiveAction;
use Notification;
use Notification_NotificationTemplate;
use NotificationTemplate;
use NotificationTemplateTranslation;
use PendingReason;
use PendingReason_Item;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Problem;
use ProblemTask;
use SolutionTemplate;
use Symfony\Component\DomCrawler\Crawler;
use Ticket;
use TicketTask;

class PendingReasonTest extends DbTestCase
{
    public static function getNextFollowupDateProvider(): array
    {
        return [
            [
                // Case 1: no auto bump
                'fields' => [
                    'pendingreason' => [
                        'calendars_id' => 1,
                    ],
                    'pendingreason_item' => [
                        'followup_frequency' => 0,
                    ],
                ],
                'expected' => false,
            ],
            [
                // Case 2: max bump reached
                'fields' => [
                    'pendingreason' => [
                        'calendars_id' => 1,
                    ],
                    'pendingreason_item' => [
                        'followup_frequency'          => 60,
                        'followups_before_resolution' => 2,
                        'bump_count'                  => 2,
                    ],
                ],
                'expected' => false,
            ],
            [
                // Case 3: first bump
                'fields' => [
                    'pendingreason' => [
                        'calendars_id' => 1,
                    ],
                    'pendingreason_item' => [
                        'followup_frequency'          => 60,
                        'followups_before_resolution' => 2,
                        'bump_count'                  => 0,
                        'last_bump_date'              => '2021-02-25 12:00:00',
                    ],
                ],
                'expected' => date('2021-02-25 12:01:00'),
            ],
            [
                // Case 4: second or more bump
                'fields' => [
                    'pendingreason' => [
                        'calendars_id' => 1,
                    ],
                    'pendingreason_item' => [
                        'followup_frequency'          => 60,
                        'followups_before_resolution' => 7,
                        'bump_count'                  => 5,
                        'last_bump_date'              => '2021-02-25 13:00:00',
                    ],
                ],
                'expected' => '2021-02-25 13:01:00',
            ],
            [
                // Case 5: first with weekend
                'fields' => [
                    'pendingreason' => [
                        'calendars_id' => 1,
                    ],
                    'pendingreason_item' => [
                        'followup_frequency'          => 86400,
                        'followups_before_resolution' => 7,
                        'bump_count'                  => 0,
                        'last_bump_date'              => '2023-04-07 13:00:00',
                    ],
                ],
                'expected' => '2023-04-10 13:00:00',
            ],
            [
                // Case 6: first with xmas holidays
                'fields' => [
                    'calendar_holiday' => [
                        'calendars_id' => 1,
                        'holidays_id'  => 1,
                    ],
                    'pendingreason' => [
                        'calendars_id' => 1,
                    ],
                    'pendingreason_item' => [
                        'followup_frequency'          => 86400,
                        'followups_before_resolution' => 7,
                        'bump_count'                  => 0,
                        'last_bump_date'              => '2018-12-28 13:00:00',
                    ],
                ],
                'expected' => '2019-01-07 13:00:00',
            ],
            [
                // Case 7: no followup
                'fields' => [
                    'pendingreason' => [
                        'calendars_id' => 1,
                    ],
                    'pendingreason_item' => [
                        'followup_frequency'          => 86400,
                        'followups_before_resolution' => -1,
                        'bump_count'                  => 0,
                        'last_bump_date'              => '2018-12-28 13:00:00',
                    ],
                ],
                'expected' => false,
            ],
        ];
    }

    #[DataProvider('getNextFollowupDateProvider')]
    public function testGetNextFollowupDate(array $fields, $expected)
    {
        if (isset($fields['calendar_holiday'])) {
            $this->createItem('Calendar_Holiday', $fields['calendar_holiday']);
        }

        $pending_reason = $this->createItem('PendingReason', $fields['pendingreason']);
        $fields['pendingreason_item']['pendingreasons_id'] = $pending_reason->getID();

        $pending_reason_item = new PendingReason_Item();
        $pending_reason_item->fields = $fields['pendingreason_item'];

        $this->assertEquals($expected, $pending_reason_item->getNextFollowupDate());
    }

    public static function getAutoResolvedateProvider(): array
    {
        return [
            [
                // Case 1: no auto bump
                'fields' => [
                    'pendingreason' => [
                        'calendars_id' => 1,
                    ],
                    'pendingreason_item' => [
                        'followup_frequency'          => 0,
                        'followups_before_resolution' => 2,
                    ],
                ],
                'expected' => false,
            ],
            [
                // Case 2: no auto solve
                'fields' => [
                    'pendingreason' => [
                        'calendars_id' => 1,
                    ],
                    'pendingreason_item' => [
                        'followup_frequency'          => 60,
                        'followups_before_resolution' => 0,
                    ],
                ],
                'expected' => false,
            ],
            [
                // Case 3: 0/5 bump occurred yet
                'fields' => [
                    'pendingreason' => [
                        'calendars_id' => 1,
                    ],
                    'pendingreason_item' => [
                        'followup_frequency'          => 60,
                        'followups_before_resolution' => 5,
                        'bump_count'                  => 0,
                        'last_bump_date'              => '2021-02-25 14:00:00',
                    ],
                ],
                'expected' => '2021-02-25 14:06:00',
            ],
            [
                // Case 4: 1/5 bump occurred
                'fields' => [
                    'pendingreason' => [
                        'calendars_id' => 1,
                    ],
                    'pendingreason_item' => [
                        'followup_frequency'          => 60,
                        'followups_before_resolution' => 5,
                        'bump_count'                  => 1,
                        'last_bump_date'              => '2021-02-25 15:00:00',
                    ],
                ],
                'expected' => '2021-02-25 15:05:00',
            ],
            [
                // Case 5: 2/5 bump occurred
                'fields' => [
                    'pendingreason' => [
                        'calendars_id' => 1,
                    ],
                    'pendingreason_item' => [
                        'followup_frequency'          => 60,
                        'followups_before_resolution' => 5,
                        'bump_count'                  => 2,
                        'last_bump_date'              => '2021-02-25 16:00:00',
                    ],
                ],
                'expected' => '2021-02-25 16:04:00',
            ],
            [
                // Case 5: 3/5 bump occurred
                'fields' => [
                    'pendingreason' => [
                        'calendars_id' => 1,
                    ],
                    'pendingreason_item' => [
                        'followup_frequency'          => 60,
                        'followups_before_resolution' => 5,
                        'bump_count'                  => 3,
                        'last_bump_date'              => '2021-02-25 17:00:00',
                    ],
                ],
                'expected' => '2021-02-25 17:03:00',
            ],
            [
                // Case 5: 4/5 bump occurred
                'fields' => [
                    'pendingreason' => [
                        'calendars_id' => 1,
                    ],
                    'pendingreason_item' => [
                        'followup_frequency'          => 60,
                        'followups_before_resolution' => 5,
                        'bump_count'                  => 4,
                        'last_bump_date'              => '2021-02-25 18:00:00',
                    ],
                ],
                'expected' => '2021-02-25 18:02:00',
            ],
            [
                // Case 5: 5/5 bump occurred
                'fields' => [
                    'pendingreason' => [
                        'calendars_id' => 1,
                    ],
                    'pendingreason_item' => [
                        'followup_frequency'          => 60,
                        'followups_before_resolution' => 5,
                        'bump_count'                  => 5,
                        'last_bump_date'              => '2021-02-25 19:00:00',
                    ],
                ],
                'expected' => '2021-02-25 19:01:00',
            ],
            [
                // Case 6: 0/8 bump occurred with weekend between
                'fields' => [
                    'pendingreason' => [
                        'calendars_id' => 1,
                    ],
                    'pendingreason_item' => [
                        'followup_frequency'          => 86400,
                        'followups_before_resolution' => 8,
                        'bump_count'                  => 0,
                        'last_bump_date'              => '2023-04-07 13:00:00',
                    ],
                ],
                'expected' => '2023-04-20 13:00:00',
            ],
            // Case 7: 0/8 bump occurred with xmas holidays between
            [
                'fields' => [
                    'calendar_holiday' => [
                        'calendars_id' => 1,
                        'holidays_id'  => 1,
                    ],
                    'pendingreason' => [
                        'calendars_id' => 1,
                    ],
                    'pendingreason_item' => [
                        'followup_frequency'          => 86400,
                        'followups_before_resolution' => 8,
                        'bump_count'                  => 0,
                        'last_bump_date'              => '2018-12-21 13:00:00',
                    ],
                ],
                'expected' => '2019-01-10 13:00:00',
            ],
            [
                // Case 8: no bumps before resolution
                'fields' => [
                    'pendingreason' => [
                        'calendars_id' => 1,
                    ],
                    'pendingreason_item' => [
                        'followup_frequency'          => 86400,
                        'followups_before_resolution' => -1,
                        'bump_count'                  => 0,
                        'last_bump_date'              => '2023-05-12 19:00:00',
                    ],
                ],
                'expected' => '2023-05-15 19:00:00',
            ],
        ];
    }

    #[DataProvider('getAutoResolvedateProvider')]
    public function testGetAutoResolvedate(array $fields, $expected)
    {
        if (isset($fields['calendar_holiday'])) {
            $this->createItem('Calendar_Holiday', $fields['calendar_holiday']);
        }

        $pending_reason = $this->createItem('PendingReason', $fields['pendingreason']);
        $fields['pendingreason_item']['pendingreasons_id'] = $pending_reason->getID();

        $pending_reason_item = new PendingReason_Item();
        $pending_reason_item->fields = $fields['pendingreason_item'];

        $this->assertEquals($expected, $pending_reason_item->getAutoResolvedate());
    }


    public static function itemtypeProvider(): array
    {
        return [
            ['itemtype' => Ticket::class],
            ['itemtype' => Change::class],
            ['itemtype' => Problem::class],
        ];
    }

    public static function itemtypeAndActionProvider(): array
    {
        $array = [];
        $itemtypes = [Ticket::class, Change::class, Problem::class];
        foreach ($itemtypes as $itemtype) {
            $array[] = [
                'itemtype' => $itemtype,
                'action_itemtype' => ITILFollowup::class,
            ];
            $array[] = [
                'itemtype' => $itemtype,
                'action_itemtype' => $itemtype::getTaskClass(),
            ];
        }

        return $array;
    }

    protected static function getBaseActionAddInput($action_item, $item)
    {
        if ($action_item instanceof ITILFollowup) {
            return [
                'items_id' => $item->getID(),
                'itemtype' => $item::getType(),
            ];
        } elseif ($action_item instanceof TicketTask) {
            return ['tickets_id' => $item->getID()];
        } elseif ($action_item instanceof ChangeTask) {
            return ['changes_id' => $item->getID()];
        } elseif ($action_item instanceof ProblemTask) {
            return ['problems_id' => $item->getID()];
        }

        return [];
    }

    /**
     * Test that a PendingReason_Item object is created when an item is marked as
     * pending
     */
    #[DataProvider('itemtypeAndActionProvider')]
    public function testPendingItemCreation($itemtype, $action_itemtype)
    {
        $this->login();

        $item = new $itemtype();
        $action_item = new $action_itemtype();

        // Create test item
        $items_id = $item->add([
            'name'    => 'test',
            'content' => 'test',
        ]);
        $this->assertGreaterThan(0, $items_id);
        $this->assertTrue($item->getFromDB($items_id));

        // Check that no pending item exist
        $this->assertFalse(PendingReason_Item::getForItem($item));

        // Add a new action with the "pending" flag set
        $actions_id = $action_item->add([
            'content' => 'test',
            'pending' => true,
            'pendingreasons_id' => 0,
        ] + self::getBaseActionAddInput($action_item, $item));
        $this->assertGreaterThan(0, $actions_id);

        // Check that pending item have been created
        $this->assertNotFalse(PendingReason_Item::getForItem($item));

        // Check that parent item status was set to pending
        $this->assertTrue($item->getFromDB($items_id));
        $this->assertEquals(CommonITILObject::WAITING, $item->fields['status']);
    }

    /**
     * A status change from pending to any other should delete any linked
     * PendingReason_Item objects
     */
    #[DataProvider('itemtypeProvider')]
    public function testStatusChangeNoLongerPending($itemtype)
    {
        $this->login();

        $item = new $itemtype();

        // Create test item
        $items_id = $item->add([
            'name'    => 'test',
            'content' => 'test',
            'status'  => CommonITILObject::WAITING,
        ]);
        $this->assertGreaterThan(0, $items_id);
        $this->assertTrue($item->getFromDB($items_id));

        // Check item is pending
        $this->assertEquals(CommonITILObject::WAITING, $item->fields['status']);

        // Attach pending item
        $this->assertTrue(PendingReason_Item::createForItem($item, []));

        // Check pending item
        $this->assertNotFalse(PendingReason_Item::getForItem($item));

        // Change ticket status
        $this->assertTrue(
            $item->update([
                'id' => $items_id,
                'status' => CommonITILObject::ASSIGNED,
            ])
        );

        // Check pending item again
        $this->assertFalse(PendingReason_Item::getForItem($item));
    }

    #[DataProvider('itemtypeProvider')]
    #[AllowMockObjectsWithoutExpectations()]
    public function testPendingReasonKeptOnSolveOrCloseAndDeletedOnReopen($itemtype)
    {
        $this->login();

        $item = new $itemtype();

        $items_id = $item->add([
            'name'        => 'test',
            'content'     => 'test',
            'status'      => CommonITILObject::WAITING,
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);
        $this->assertGreaterThan(0, $items_id);

        // Same scenario is expected whether the status change is done through
        // a direct update() call or through a massive action.
        foreach ([false, true] as $via_massive_action) {
            //Covers all Resolve or close status for our current item.
            foreach ([...$item->getClosedStatusArray(), ...$item->getSolvedStatusArray()] as $status) {
                //Must start each loop on Waiting status.
                if ($item->fields["status"] != CommonITILObject::WAITING) {
                    $this->setItemStatus($item, $items_id, CommonITILObject::WAITING, false);
                }

                $this->assertTrue(PendingReason_Item::createForItem($item, []));

                //Close/Resolve the item
                $this->assertTrue(
                    $this->setItemStatus($item, $items_id, $status, $via_massive_action),
                    sprintf('Failed to set status to %d (via massive action: %s)', $status, $via_massive_action ? 'yes' : 'no')
                );

                $this->assertNotFalse(
                    PendingReason_Item::getForItem($item),
                    sprintf('PendingReason_Item should not be deleted when status changes to %d (via massive action: %s)', $status, $via_massive_action ? 'yes' : 'no')
                );

                // Reopen the item.
                // INCOMING is used here (rather than ASSIGNED) because it is a valid
                // status for all three itemtypes covered by this test: Change has no
                // ASSIGNED status, which would make canMassiveAction() reject it.
                $this->assertTrue(
                    $this->setItemStatus($item, $items_id, CommonITILObject::INCOMING, $via_massive_action)
                );
                $this->assertFalse(PendingReason_Item::getForItem($item));
            }
        }
    }

    /**
     * Change the status of an ITIL item, either through a direct update() call
     * or through the same massive action process triggered from the item list.
     */
    private function setItemStatus(CommonITILObject $item, int $items_id, int $status, bool $via_massive_action): bool
    {
        if (!$via_massive_action) {
            return (bool) $item->update([
                'id'     => $items_id,
                'status' => $status,
            ]);
        }

        // canMassiveAction()/isAllowedStatus() reads the item's current status
        // from $item->fields, so make sure it reflects the current DB state.
        $this->assertTrue($item->getFromDB($items_id));

        $success = false;
        $post = [
            'field'          => 'status',
            'status'         => $status,
            // '12' is the "Status" search option shared by all CommonITILObject itemtypes.
            'search_options' => [$item->getType() => 12],
        ];

        $ma = $this->getMockBuilder(MassiveAction::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAction', 'addMessage', 'getInput', 'itemDone'])
            ->getMock();
        $ma->POST = $post;
        $ma->method('getAction')->willReturn('update');
        $ma->method('addMessage')->willReturn(null);
        $ma->method('getInput')->willReturn($post);
        $ma->method('itemDone')->willReturnCallback(
            function ($itemtype, $ids, $res) use (&$success): void {
                $success = ($res === MassiveAction::ACTION_OK);
            }
        );

        MassiveAction::processMassiveActionsForOneItemtype($ma, $item, [$items_id]);

        if ($success) {
            $this->assertTrue($item->getFromDB($items_id));
        }

        return $success;
    }

    public function testAddPendingFollowupOnAlreadyPending(): void
    {
        $this->login();
        $entity = getItemByTypeName('Entity', '_test_root_entity', true);

        $pending_reason = getItemByTypeName(PendingReason::class, 'needupdate_pendingreason');
        $ticket = $this->createItem('Ticket', [
            'name'                => 'Ticket',
            'content'             => 'Ticket',
            '_users_id_requester' => getItemByTypeName('User', 'post-only', true),
            '_users_id_assign'    => getItemByTypeName('User', TU_USER, true),
            'entities_id'         => $entity,
        ]);

        // Set the ticket as pending with a reason
        $this->createItem('ITILFollowup', [
            'itemtype'                   => Ticket::class,
            'items_id'                   => $ticket->getID(),
            'content'                    => 'Followup with pending reason',
            'pending'                    => true,
            'pendingreasons_id'         => $pending_reason->getID(),
            'followup_frequency'         => 604800,
            'followups_before_resolution' => 3,
        ], ['pending', 'pendingreasons_id', 'followup_frequency', 'followups_before_resolution']);

        // Check that pending reason is applied to parent ticket
        $p_item = PendingReason_Item::getForItem($ticket);
        $this->assertEquals($pending_reason->getID(), $p_item->fields['pendingreasons_id']);
        $this->assertEquals(604800, $p_item->fields['followup_frequency']);
        $this->assertEquals(3, $p_item->fields['followups_before_resolution']);

        // Add a new followup, keeping the pending state
        $this->createItem('ITILFollowup', [
            'itemtype'                   => Ticket::class,
            'items_id'                   => $ticket->getID(),
            'content'                    => 'Followup that should not remove the pending reason',
            'pending'                    => true,
        ], ['pending']);

        // Check that pending reason is still active
        $p_item = PendingReason_Item::getForItem($ticket);
        $this->assertEquals($pending_reason->getID(), $p_item->fields['pendingreasons_id']);
        $this->assertEquals(604800, $p_item->fields['followup_frequency']);
        $this->assertEquals(3, $p_item->fields['followups_before_resolution']);

        // Add a new followup, removing the pending state
        $this->createItem('ITILFollowup', [
            'itemtype'                   => Ticket::class,
            'items_id'                   => $ticket->getID(),
            'content'                    => 'Followup that should remove the pending reason',
            'pending'                    => false,
        ], ['pending']);
        $p_item = PendingReason_Item::getForItem($ticket);
        $this->assertFalse($p_item);
    }

    public static function timelineItemTypeProvider(): iterable
    {
        // The UI does not send pendingreasons_id when no reason is selected
        foreach ([ITILFollowup::class, TicketTask::class] as $itemtype) {
            yield "$itemtype, empty reason" => [$itemtype, ['pendingreasons_id' => 0]];
            yield "$itemtype, no reason field" => [$itemtype, []];
        }
    }

    /**
     * Enabling pending without reason when editing a timeline item must set the parent as pending, as on add.
     */
    #[DataProvider('timelineItemTypeProvider')]
    public function testEditTimelineItemSetPendingWithoutReason(string $itemtype, array $reason_input): void
    {
        $this->login();

        $ticket = $this->createItem(Ticket::class, [
            'name'             => 'Ticket',
            'content'          => 'Ticket',
            '_users_id_assign' => getItemByTypeName('User', TU_USER, true),
            'entities_id'      => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);
        $this->assertEquals(CommonITILObject::ASSIGNED, $ticket->fields['status']);

        $parent_fk = $itemtype === ITILFollowup::class
            ? ['itemtype' => Ticket::class, 'items_id' => $ticket->getID()]
            : ['tickets_id' => $ticket->getID()];
        $timeline_item = $this->createItem($itemtype, $parent_fk + [
            'content'    => 'Private item',
            'is_private' => 1,
        ]);
        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertEquals(CommonITILObject::ASSIGNED, $ticket->fields['status']);

        // Same input as the timeline edit form with the pending toggle on and no reason
        $this->updateItem($itemtype, $timeline_item->getID(), $parent_fk + $reason_input + [
            'content'    => 'Public item',
            'is_private' => 0,
            'pending'    => 1,
        ], ['pending', 'pendingreasons_id']);

        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertEquals(CommonITILObject::WAITING, $ticket->fields['status']);

        $p_item = PendingReason_Item::getForItem($ticket);
        $this->assertNotFalse($p_item);
        $this->assertEquals(0, $p_item->fields['pendingreasons_id']);
        $this->assertEquals(CommonITILObject::ASSIGNED, $p_item->fields['previous_status']);
        $this->assertNotFalse(PendingReason_Item::getForItem($timeline_item));

        // Editing again with the toggle still on must keep the existing parent pending data
        $this->updateItem($itemtype, $timeline_item->getID(), $parent_fk + $reason_input + [
            'content' => 'Public item edited again',
            'pending' => 1,
        ], ['pending', 'pendingreasons_id']);
        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertEquals(CommonITILObject::WAITING, $ticket->fields['status']);
        $p_item_after = PendingReason_Item::getForItem($ticket);
        $this->assertEquals($p_item->getID(), $p_item_after->getID());
        $this->assertEquals(CommonITILObject::ASSIGNED, $p_item_after->fields['previous_status']);

        // Disabling the toggle must restore the previous status
        $this->updateItem($itemtype, $timeline_item->getID(), $parent_fk + [
            'content' => 'Public item',
            'pending' => 0,
        ], ['pending']);
        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertEquals(CommonITILObject::ASSIGNED, $ticket->fields['status']);
        $this->assertFalse(PendingReason_Item::getForItem($ticket));
    }

    /**
     * Enabling pending without reason when editing a timeline item must not override an active pending reason.
     */
    public function testEditFollowupSetPendingWithoutReasonKeepsActiveReason(): void
    {
        $this->login();

        $pending_reason = getItemByTypeName(PendingReason::class, 'needupdate_pendingreason', true);
        $ticket = $this->createItem(Ticket::class, [
            'name'             => 'Ticket',
            'content'          => 'Ticket',
            '_users_id_assign' => getItemByTypeName('User', TU_USER, true),
            'entities_id'      => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);
        $followup = $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => 'Followup',
        ]);
        $this->createItem(ITILFollowup::class, [
            'itemtype'                    => Ticket::class,
            'items_id'                    => $ticket->getID(),
            'content'                     => 'Followup with pending reason',
            'pending'                     => 1,
            'pendingreasons_id'           => $pending_reason,
            'followup_frequency'          => 604800,
            'followups_before_resolution' => 3,
        ], ['pending', 'pendingreasons_id', 'followup_frequency', 'followups_before_resolution']);

        $this->updateItem(ITILFollowup::class, $followup->getID(), [
            'content'           => 'Followup',
            'pending'           => 1,
            'pendingreasons_id' => 0,
        ], ['pending', 'pendingreasons_id']);

        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertEquals(CommonITILObject::WAITING, $ticket->fields['status']);
        $p_item = PendingReason_Item::getForItem($ticket);
        $this->assertEquals($pending_reason, $p_item->fields['pendingreasons_id']);
        $this->assertEquals(CommonITILObject::ASSIGNED, $p_item->fields['previous_status']);
    }

    /**
     * A solved parent keeps its pending data: enabling pending without reason on edit must set it pending again.
     */
    public function testEditFollowupSetPendingWithoutReasonOnSolvedParent(): void
    {
        $this->login();

        $ticket = $this->createItem(Ticket::class, [
            'name'             => 'Ticket',
            'content'          => 'Ticket',
            '_users_id_assign' => getItemByTypeName('User', TU_USER, true),
            'entities_id'      => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);
        $followup = $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => 'Followup',
        ]);
        $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => 'Pending followup',
            'pending'  => 1,
        ], ['pending']);
        $this->updateItem(Ticket::class, $ticket->getID(), ['status' => CommonITILObject::SOLVED]);
        $this->assertNotFalse(PendingReason_Item::getForItem($ticket));

        $this->updateItem(ITILFollowup::class, $followup->getID(), [
            'content' => 'Followup edited',
            'pending' => 1,
        ], ['pending']);

        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertEquals(CommonITILObject::WAITING, $ticket->fields['status']);
        $p_item = PendingReason_Item::getForItem($ticket);
        $this->assertEquals(CommonITILObject::SOLVED, $p_item->fields['previous_status']);
        $this->assertNotFalse(PendingReason_Item::getForItem($followup));
    }

    /**
     * Editing a followup on a manually waiting parent (toggle checked by default) must not attach pending data.
     */
    public function testEditFollowupOnManuallyWaitingParentDoesNotAddPendingData(): void
    {
        $this->login();

        $ticket = $this->createItem(Ticket::class, [
            'name'             => 'Ticket',
            'content'          => 'Ticket',
            '_users_id_assign' => getItemByTypeName('User', TU_USER, true),
            'entities_id'      => getItemByTypeName('Entity', '_test_root_entity', true),
        ]);
        $followup = $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => 'Followup',
        ]);
        $this->updateItem(Ticket::class, $ticket->getID(), ['status' => CommonITILObject::WAITING]);

        $this->updateItem(ITILFollowup::class, $followup->getID(), [
            'content' => 'Followup typo fix',
            'pending' => 1,
        ], ['pending']);

        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertEquals(CommonITILObject::WAITING, $ticket->fields['status']);
        $this->assertFalse(PendingReason_Item::getForItem($ticket));
        $this->assertFalse(PendingReason_Item::getForItem($followup));
    }

    /**
     * @param class-string<CommonITILObject> $itemtype
     */
    #[DataProvider('itemtypeProvider')]
    public function testGetLastPendingTimelineItemDataForItem(string $itemtype): void
    {
        $this->login();

        $pending_reason = getItemByTypeName(PendingReason::class, 'needupdate_pendingreason');
        $task_class     = $itemtype::getTaskClass();
        $this->assertNotNull($task_class);

        $item       = $this->createItem($itemtype, ['name' => 'item', 'content' => 'item']);
        $other_item = $this->createItem($itemtype, ['name' => 'other item', 'content' => 'other item']);

        $followup_1 = $this->createItem(ITILFollowup::class, [
            'itemtype' => $itemtype,
            'items_id' => $item->getID(),
            'content'  => 'first followup',
        ]);
        $task = $this->createItem($task_class, [
            $itemtype::getForeignKeyField() => $item->getID(),
            'content'                       => 'task',
        ]);
        $followup_2 = $this->createItem(ITILFollowup::class, [
            'itemtype' => $itemtype,
            'items_id' => $item->getID(),
            'content'  => 'second followup',
        ]);
        $other_followup = $this->createItem(ITILFollowup::class, [
            'itemtype' => $itemtype,
            'items_id' => $other_item->getID(),
            'content'  => 'followup of another item',
        ]);

        $this->assertFalse(PendingReason_Item::getLastPendingTimelineItemDataForItem($item));

        // The last pending action is searched among both the followups and the tasks of the item,
        // and pending actions of other items are ignored.
        foreach ([$followup_1, $task, $followup_2, $other_followup] as $timeline_item) {
            $this->assertTrue(PendingReason_Item::createForItem($timeline_item, [
                'pendingreasons_id' => $pending_reason->getID(),
            ]));

            $expected = $timeline_item === $other_followup ? $followup_2 : $timeline_item;
            $last_pending = PendingReason_Item::getLastPendingTimelineItemDataForItem($item);
            $this->assertInstanceOf(PendingReason_Item::class, $last_pending);
            $this->assertEquals($expected::class, $last_pending->fields['itemtype']);
            $this->assertEquals($expected->getID(), $last_pending->fields['items_id']);
        }
    }

    /**
     * Remove pending from timeline item should delete any linked
     * PendingReason_Item objects and restore previous status
     */
    public function testRemovePendingAndRevertStatus(): void
    {
        $this->login();
        $entity = getItemByTypeName('Entity', '_test_root_entity', true);

        $pending_reason = getItemByTypeName(PendingReason::class, 'needupdate_pendingreason', true);

        foreach (
            [
                Ticket::class => CommonITILObject::ASSIGNED,
                Change::class => Change::EVALUATION,
                Problem::class => CommonITILObject::OBSERVED,
            ] as $itemtype => $status
        ) {
            $item = $this->createItem($itemtype, [
                'name'                =>  $itemtype,
                'content'             => "test " . $itemtype,
                'status'              => $status,
                '_users_id_requester' => getItemByTypeName('User', 'post-only', true),
                '_users_id_assign'    => getItemByTypeName('User', TU_USER, true),
                'entities_id'         => $entity,
            ]);

            // Set the item as pending with a reason
            $followup = $this->createItem('ITILFollowup', [
                'itemtype'                      => $item->getType(),
                'items_id'                      => $item->getID(),
                'content'                       => 'Followup with pending reason',
                'pending'                       => true,
                'pendingreasons_id'             => $pending_reason,
                'followup_frequency'            => 604800,
                'followups_before_resolution'   => 3,
            ], ['pending', 'pendingreasons_id', 'followup_frequency', 'followups_before_resolution']);

            // Check that pending reason is applied to parent item
            $p_item = PendingReason_Item::getForItem($item);
            $this->assertEquals($pending_reason, $p_item->fields['pendingreasons_id']);
            $this->assertEquals(604800, $p_item->fields['followup_frequency']);
            $this->assertEquals(3, $p_item->fields['followups_before_resolution']);
            $this->assertEquals($status, $p_item->fields['previous_status']);

            // Update followup and unset pending
            $this->assertTrue(
                $followup->update([
                    'id' => $followup->getID(),
                    'content'                    => $followup->fields['content'],
                    'pending'                    => false,
                ])
            );

            // Check that pending reason no longer exist
            $p_item = PendingReason_Item::getForItem($item);
            $this->assertFalse($p_item);

            // Reload / Check that original status is set
            $this->assertTrue($item->getFromDB($item->getID()));
            $this->assertEquals($status, $item->fields['status']);
        }
    }

    /**
     * Data provider for testHandlePendingReasonUpdateFromNewTimelineItem
     *
     * @return iterable
     */
    protected function testUpdatesFromNewTimelineItemProvider(): iterable
    {
        $this->login();
        $entity = getItemByTypeName('Entity', '_test_root_entity', true);

        $current_date = '2025-01-31 12:00:00';
        $date2 = '2025-01-31 13:00:00';

        $_SESSION['glpi_currenttime'] = $current_date;
        // Create a set of pending reasons that will be reused in our test cases
        [
            $pending_reason1,
            $pending_reason2
        ] = $this->createItems(PendingReason::class, [
            ['entities_id' => $entity, 'is_recursive' => true, 'name' => 'Pending 1'],
            ['entities_id' => $entity, 'is_recursive' => true, 'name' => 'Pending 2'],
        ]);

        // Case 1: ticket without any pending data
        yield [
            'timeline' => [
                ['type' => ITILFollowup::class, 'pending' => 0],
                ['type' => TicketTask::class, 'pending' => 0],
            ],
            'expected' => [
                'status' => CommonITILObject::INCOMING,
            ],
        ];

        // Case 2: ticket with a single pending data
        yield [
            'timeline' => [
                [
                    'type'                        => ITILFollowup::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason1->getID(),
                    'followup_frequency'          => 3 * DAY_TIMESTAMP,
                    'followups_before_resolution' => 2,
                    'last_bump_date'              => $current_date,
                ],
            ],
            'expected' => [
                'status'                      => CommonITILObject::WAITING,
                'pendingreasons_id'           => $pending_reason1->getID(),
                'followup_frequency'          => 3 * DAY_TIMESTAMP,
                'followups_before_resolution' => 2,
                // Pending reason is attached to the last followup
                'pending_timeline_index'      => 0,
                'last_bump_date'              => $current_date,
            ],
        ];

        // Case 3: ticket with two tasks (of which the first is pending)
        yield [
            'timeline' => [
                [
                    'type'                        => TicketTask::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason1->getID(),
                    'followup_frequency'          => 3 * DAY_TIMESTAMP,
                    'followups_before_resolution' => 2,
                    'last_bump_date'              => $current_date,
                ],
                [
                    'type'           => TicketTask::class,
                ],

            ],
            'expected' => [
                'status'                      => CommonITILObject::WAITING,
                'pendingreasons_id'           => $pending_reason1->getID(),
                'followup_frequency'          => 3 * DAY_TIMESTAMP,
                'followups_before_resolution' => 2,
                // Pending reason is attached to the last task
                'pending_timeline_index'      => 0,
                'last_bump_date'              => $current_date,
            ],
        ];

        // Case 4: ticket with two followups
        // The first set the pending data and the second change the pending data
        yield [
            'timeline' => [
                [
                    'type'                        => ITILFollowup::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason1->getID(),
                    'followup_frequency'          => 3 * DAY_TIMESTAMP,
                    'followups_before_resolution' => 2,
                    'last_bump_date'              => $current_date,
                ],
                [
                    'type'                        => ITILFollowup::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason2->getID(),
                    'followup_frequency'          => 2 * DAY_TIMESTAMP,
                    'followups_before_resolution' => 1,
                    'last_bump_date'              => $date2,
                ],

            ],
            'expected' => [
                'status'                      => CommonITILObject::WAITING,
                'pendingreasons_id'           => $pending_reason2->getID(),
                'followup_frequency'          => 2 * DAY_TIMESTAMP,
                'followups_before_resolution' => 1,
                // The pending reason is always attached to the last follow-up, the second one changes the value of the first one
                'pending_timeline_index'      => 1,
                'last_bump_date'              => $date2,
            ],
        ];

        // Case 5: ticket with two followups
        // The first set the pending data and the second remove it
        yield [
            'timeline' => [
                [
                    'type'                        => ITILFollowup::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason1->getID(),
                    'followup_frequency'          => 3 * DAY_TIMESTAMP,
                    'followups_before_resolution' => 2,
                ],
                [
                    'type'    => ITILFollowup::class,
                    'pending' => 0,
                ],

            ],
            'expected' => [
                'status' => CommonITILObject::INCOMING,
            ],
        ];

        // Case 6: ticket with 3 timeline items
        // The first set the pending data, the second remove it and the third add a new pending reason
        yield [
            'timeline' => [
                [
                    'type'                        => ITILFollowup::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason1->getID(),
                    'followup_frequency'          => 3 * DAY_TIMESTAMP,
                    'followups_before_resolution' => 2,
                    'last_bump_date'              => $current_date,
                ],
                [
                    'type'    => TicketTask::class,
                    'pending' => 0,
                ],
                [
                    'type'                        => ITILFollowup::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason2->getID(),
                    'followup_frequency'          => 0,
                    'followups_before_resolution' => 0,
                    'last_bump_date'              => $date2,
                ],
            ],
            'expected' => [
                'status'                      => CommonITILObject::WAITING,
                'pendingreasons_id'           => $pending_reason2->getID(),
                'followup_frequency'          => 0 * DAY_TIMESTAMP,
                'followups_before_resolution' => 0,
                // Pending reason is attached to the third timeline item
                'pending_timeline_index'      => 2,
                'last_bump_date'              => $date2,
            ],
        ];

        // Case 7: ticket with 2 timeline items
        // The first set the pending data and the second send the same data
        // This simulate what will be sent if the user does not edit the displayed values
        yield [
            'timeline' => [
                [
                    'type'                        => ITILFollowup::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason1->getID(),
                    'followup_frequency'          => 3 * DAY_TIMESTAMP,
                    'followups_before_resolution' => 2,
                    'last_bump_date'              => $current_date,
                ],
                [
                    'type'                        => ITILFollowup::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason1->getID(),
                    'followup_frequency'          => 3 * DAY_TIMESTAMP,
                    'followups_before_resolution' => 2,
                    'last_bump_date'              => $date2,
                ],
            ],
            'expected' => [
                'status'                      => CommonITILObject::WAITING,
                'pendingreasons_id'           => $pending_reason1->getID(),
                'followup_frequency'          => 3 * DAY_TIMESTAMP,
                'followups_before_resolution' => 2,
                // Pending reason is attached to the first timeline item
                'pending_timeline_index'      => 0,
                'last_bump_date'              => $current_date,
            ],
        ];

        // Case 8: ticket with 2 timeline items
        // This simulates what will be sent if a pending task is sent after a follow-up with retry
        yield [
            'timeline' => [
                [
                    'type'                        => ITILFollowup::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason1->getID(),
                    'followup_frequency'          => 3 * DAY_TIMESTAMP,
                    'followups_before_resolution' => 2,
                    'last_bump_date'              => $current_date,
                ],
                [
                    'type'                        => TicketTask::class,
                    'pending'                     => 1,
                    'last_bump_date'              => $date2,
                ],
            ],
            'expected' => [
                'status'                      => CommonITILObject::WAITING,
                'pendingreasons_id'           => $pending_reason1->getID(),
                'followup_frequency'          => 3 * DAY_TIMESTAMP,
                'followups_before_resolution' => 2,
                // Pending reason is attached to the last followup
                'pending_timeline_index'      => 0,
                'last_bump_date'              => $current_date,
            ],
        ];

        // Case 9: ticket with 2 timeline items
        // This simulate what will be sent if a pending followup with relauch added after the pending followup without relauch
        yield [
            'timeline' => [
                [
                    'type'                        => ITILFollowup::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => 0,
                    'last_bump_date'              => $current_date,
                ],
                [
                    'type'                        => ITILFollowup::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason1->getID(),
                    'followup_frequency'          => 3 * DAY_TIMESTAMP,
                    'followups_before_resolution' => 2,
                    'last_bump_date'              => $date2,
                ],
            ],
            'expected' => [
                'status'                      => CommonITILObject::WAITING,
                'pendingreasons_id'           => $pending_reason1->getID(),
                'followup_frequency'          => 3 * DAY_TIMESTAMP,
                'followups_before_resolution' => 2,
                // Pending reason is attached to the last timeline item
                'pending_timeline_index'      => 1,
                'last_bump_date'              => $date2,
            ],
        ];

        // Case 10: ticket with 2 timeline items
        // This simulates what will be sent if a pending follow up without retry is added after a task with waiting
        yield [
            'timeline' => [
                [
                    'type'                        => TicketTask::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason1->getID(),
                    'followup_frequency'          => 3 * DAY_TIMESTAMP,
                    'followups_before_resolution' => 2,
                    'last_bump_date'              => $current_date,
                ],
                [
                    'type'                        => ITILFollowup::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => 0,
                    'followup_frequency'          => 0,
                    'followups_before_resolution' => 0,
                    'last_bump_date'              => $date2,
                ],
            ],
            'expected' => [
                'status'                      => CommonITILObject::WAITING,
                'pendingreasons_id'           => 0,
                'followup_frequency'          => 0,
                'followups_before_resolution' => 0,
                // Pending reason is attached to the last timeline item
                'pending_timeline_index'      => 1,
                'last_bump_date'              => $date2,
            ],
        ];

        // Case 11: ticket with 2 timeline items
        // This simulates what will be sent if a pending follow with prompt is added after a pending task
        yield [
            'timeline' => [
                [
                    'type'                        => TicketTask::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason1->getID(),
                    'followup_frequency'          => 3 * DAY_TIMESTAMP,
                    'followups_before_resolution' => 2,
                    'last_bump_date'              => $current_date,
                ],
                [
                    'type'                        => ITILFollowup::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason2->getID(),
                    'followup_frequency'          => 2 * DAY_TIMESTAMP,
                    'followups_before_resolution' => 1,
                    'last_bump_date'              => $date2,
                ],
            ],
            'expected' => [
                'status'                      => CommonITILObject::WAITING,
                'pendingreasons_id'           => $pending_reason2->getID(),
                'followup_frequency'          => 2 * DAY_TIMESTAMP,
                'followups_before_resolution' => 1,
                // Pending reason is attached to the last timeline item
                'pending_timeline_index'      => 1,
                'last_bump_date'              => $date2,
            ],
        ];
    }

    /**
     * Test that updates on pending reason data done through new timeline items
     * are handled as expected
     *
     * This validate the "testHandlePendingReasonUpdateFromNewTimelineItem" method
     * and its references in ITILFollowup's and CommonITILTask's post_addItem() method
     *
     * @return void
     */
    public function testHandlePendingReasonUpdateFromNewTimelineItem(): void
    {
        $provider = $this->testUpdatesFromNewTimelineItemProvider();
        foreach ($provider as $row) {
            $timeline = $row['timeline'];
            $expected = $row['expected'];

            // Create test ticket
            $ticket = $this->createItem(Ticket::class, [
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                'name' => 'test',
                'content' => 'test',
            ]);

            // Insert timeline
            $items = [];
            foreach ($timeline as $timeline_item) {
                // Insert fake content
                $timeline_item['content'] = 'test';

                // Read and prepare itemtype (task or followup)
                $itemtype = $timeline_item['type'];
                unset($timeline_item['type']);

                if ($itemtype == ITILFollowup::class) {
                    $timeline_item['itemtype'] = Ticket::class;
                    $timeline_item['items_id'] = $ticket->getID();
                } else {
                    $timeline_item['tickets_id'] = $ticket->getID();
                }
                $items[] = $this->createItem($itemtype, $timeline_item, [
                    'pending',
                    'pendingreasons_id',
                    'followup_frequency',
                    'followups_before_resolution',
                    'last_bump_date',
                ]);
            }

            // Reload ticket
            $this->assertTrue($ticket->getFromDB($ticket->getID()));

            // Compare final ticket state with expected state
            $this->assertEquals($expected['status'], $ticket->fields['status']);
            if ($ticket->fields['status'] == CommonITILObject::WAITING) {
                // Compute ticket pending data
                $last_timeline_item_pending_data = PendingReason_Item::getLastPendingTimelineItemDataForItem($ticket);
                $ticket_pending_data = PendingReason_Item::getForItem($ticket);

                // Validate pending data
                $keys = ['pendingreasons_id', 'followup_frequency', 'followups_before_resolution'];
                foreach ($keys as $key) {
                    $this->assertEquals(
                        $expected[$key],
                        $last_timeline_item_pending_data->fields[$key]
                    );
                    $this->assertEquals(
                        $expected[$key],
                        $ticket_pending_data->fields[$key]
                    );
                }

                // Check that pending data is attached to the correct followup
                $correct_timeline_item = $items[$expected['pending_timeline_index']];
                $this->assertEquals(
                    $correct_timeline_item::getType(),
                    $last_timeline_item_pending_data->fields['itemtype']
                );
                $this->assertEquals(
                    $correct_timeline_item->getID(),
                    $last_timeline_item_pending_data->fields['items_id']
                );
                $this->assertEquals(
                    $last_timeline_item_pending_data->fields['last_bump_date'],
                    $ticket_pending_data->fields['last_bump_date']
                );
            }
        }
    }

    protected function testCronPendingReasonAutobumpAutosolveProvider()
    {
        $this->login();

        $entity = getItemByTypeName('Entity', '_test_root_entity', true);

        $followup_frequency = 3 * DAY_TIMESTAMP;

        $current_date = '2025-01-31 12:00:00';
        $date_before_bump = '2025-01-28 12:00:00';
        $date_to_bump = '2025-01-28 11:59:59';

        $_SESSION['glpi_currenttime'] = $current_date;

        $itilfollowuptemplate = $this->createItem(ITILFollowupTemplate::class, [
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            'name' => 'test',
            'content' => 'test',
        ]);

        $itilsolutiontemplate = $this->createItem(SolutionTemplate::class, [
            'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
            'name' => 'test',
            'content' => 'test',
        ]);

        // Create a set of pending reasons that will be reused in our test cases
        [
            $pending_reason1,
        ] = $this->createItems(PendingReason::class, [
            ['entities_id' => $entity, 'is_recursive' => true, 'name' => 'Pending 1', 'itilfollowuptemplates_id' => $itilfollowuptemplate->getID(), 'solutiontemplates_id' => $itilsolutiontemplate->getID()],
        ]);

        // Case 1: followup just published
        yield [
            'timeline' => [
                [
                    'type'                        => ITILFollowup::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason1->getID(),
                    'followup_frequency'          => $followup_frequency,
                    'followups_before_resolution' => 2,
                    'last_bump_date'              => $current_date,
                    'bump_count'                  => 0,
                ],
            ],
            'expected' => [
                'status'                      => CommonITILObject::WAITING,
                'pendingreasons_id'           => $pending_reason1->getID(),
                'followup_frequency'          => $followup_frequency,
                'followups_before_resolution' => 2,
                'last_bump_date'              => $current_date,
                'bump_count'                  => 0,
            ],
        ];

        // Case 2: task just published
        yield [
            'timeline' => [
                [
                    'type'                        => TicketTask::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason1->getID(),
                    'followup_frequency'          => $followup_frequency,
                    'followups_before_resolution' => 2,
                    'last_bump_date'              => $current_date,
                    'bump_count'                  => 0,
                ],
            ],
            'expected' => [
                'status'                      => CommonITILObject::WAITING,
                'pendingreasons_id'           => $pending_reason1->getID(),
                'followup_frequency'          => $followup_frequency,
                'followups_before_resolution' => 2,
                'last_bump_date'              => $current_date,
                'bump_count'                  => 0,
            ],
        ];

        // Case 3: follow up published just before the bump date
        yield [
            'timeline' => [
                [
                    'type'                        => ITILFollowup::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason1->getID(),
                    'followup_frequency'          => $followup_frequency,
                    'followups_before_resolution' => 2,
                    'last_bump_date'              => $date_before_bump,
                    'bump_count'                  => 0,
                ],
            ],
            'expected' => [
                'status'                      => CommonITILObject::WAITING,
                'pendingreasons_id'           => $pending_reason1->getID(),
                'followup_frequency'          => $followup_frequency,
                'followups_before_resolution' => 2,
                'last_bump_date'              => $date_before_bump,
                'bump_count'                  => 0,
            ],
        ];

        // Case 4: follow up that will be bumped one time
        yield [
            'timeline' => [
                [
                    'type'                        => ITILFollowup::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason1->getID(),
                    'followup_frequency'          => $followup_frequency,
                    'followups_before_resolution' => 2,
                    'last_bump_date'              => $date_to_bump,
                    'bump_count'                  => 0,
                ],
            ],
            'expected' => [
                'status'                      => CommonITILObject::WAITING,
                'pendingreasons_id'           => $pending_reason1->getID(),
                'followup_frequency'          => $followup_frequency,
                'followups_before_resolution' => 2,
                'last_bump_date'              => $current_date,
                'bump_count'                  => 1,
            ],
        ];

        // Case 5: follow up that will be bumped two times
        yield [
            'timeline' => [
                [
                    'type'                        => ITILFollowup::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason1->getID(),
                    'followup_frequency'          => $followup_frequency,
                    'followups_before_resolution' => 2,
                    'last_bump_date'              => $date_to_bump,
                    'bump_count'                  => 1,
                ],
            ],
            'expected' => [
                'status'                      => CommonITILObject::WAITING,
                'pendingreasons_id'           => $pending_reason1->getID(),
                'followup_frequency'          => $followup_frequency,
                'followups_before_resolution' => 2,
                'last_bump_date'              => $current_date,
                'bump_count'                  => 2,
            ],
        ];

        // Case 6: follow up that will be bumped three times. Close the ticket
        yield [
            'timeline' => [
                [
                    'type'                        => ITILFollowup::class,
                    'pending'                     => 1,
                    'pendingreasons_id'           => $pending_reason1->getID(),
                    'followup_frequency'          => $followup_frequency,
                    'followups_before_resolution' => 2,
                    'last_bump_date'              => $date_to_bump,
                    'bump_count'                  => 2,
                ],
            ],
            'expected' => [
                'status'                      => CommonITILObject::SOLVED,
                'pendingreasons_id'           => $pending_reason1->getID(),
                'followup_frequency'          => $followup_frequency,
                'followups_before_resolution' => 2,
                'last_bump_date'              => $date_to_bump,
                'bump_count'                  => 2,
            ],
        ];
    }

    public function testCronPendingReasonAutobumpAutosolve()
    {
        $provider = $this->testCronPendingReasonAutobumpAutosolveProvider();
        foreach ($provider as $row) {
            $timeline = $row['timeline'];
            $expected = $row['expected'];

            // Create test ticket
            $ticket = $this->createItem(Ticket::class, [
                'entities_id' => getItemByTypeName('Entity', '_test_root_entity', true),
                'name' => 'test',
                'content' => 'test',
            ]);

            // Insert timeline
            $items = [];
            foreach ($timeline as $timeline_item) {
                // Insert fake content
                $timeline_item['content'] = 'test';

                // Read and prepare itemtype (task or followup)
                $itemtype = $timeline_item['type'];
                unset($timeline_item['type']);

                if ($itemtype == ITILFollowup::class) {
                    $timeline_item['itemtype'] = Ticket::class;
                    $timeline_item['items_id'] = $ticket->getID();
                } else {
                    $timeline_item['tickets_id'] = $ticket->getID();
                }
                $items[] = $this->createItem($itemtype, $timeline_item, [
                    'pending',
                    'pendingreasons_id',
                    'followup_frequency',
                    'followups_before_resolution',
                    'last_bump_date',
                    'bump_count',
                ]);
            }

            // launch Cron for closing tickets
            $mode = - \CronTask::MODE_EXTERNAL; // force
            \CronTask::launch($mode, 1, 'pendingreason_autobump_autosolve');

            // Reload ticket
            $this->assertTrue($ticket->getFromDB($ticket->getID()));

            /** @var Ticket $ticket */
            $timeline = $ticket->getTimelineItems();

            $ticket_pending_data = PendingReason_Item::getForItem($ticket);
            $this->assertEquals($expected['status'], $ticket->fields['status']);
            $this->assertNotFalse($ticket_pending_data);
            $this->assertEquals($expected['pendingreasons_id'], $ticket_pending_data->fields['pendingreasons_id']);
            $this->assertEquals($expected['followup_frequency'], $ticket_pending_data->fields['followup_frequency']);
            $this->assertEquals($expected['followups_before_resolution'], $ticket_pending_data->fields['followups_before_resolution']);
            $this->assertEquals($expected['last_bump_date'], $ticket_pending_data->fields['last_bump_date']);
            $this->assertEquals($expected['bump_count'], $ticket_pending_data->fields['bump_count']);
        }
    }

    public function testCronDeletePendingItemRaisesPendingReasonDelNotification(): void
    {
        global $CFG_GLPI;

        $this->login();

        $entities_id = $this->getTestRootEntity(true);

        $notification = new Notification();
        $del_notifications_id = $notification->add([
            'name'        => 'Remove PendingReason (cron)',
            'entities_id' => $entities_id,
            'itemtype'    => 'Ticket',
            'event'       => 'pendingreason_del',
            'is_active'   => 1,
        ]);

        $notification_template = new NotificationTemplate();
        $del_template_id = $notification_template->add([
            'name'     => 'PendingReason Remove (cron)',
            'itemtype' => 'Ticket',
        ]);

        (new Notification_NotificationTemplate())->add([
            'notifications_id'         => $del_notifications_id,
            'mode'                     => 'mailing',
            'notificationtemplates_id' => $del_template_id,
        ]);

        (new NotificationTemplateTranslation())->add([
            'notificationtemplates_id' => $del_template_id,
            'language'                 => '',
            'subject'                  => 'PendingReason Remove',
            'content_text'             => 'PendingReason Remove',
            'content_html'             => 'PendingReason Remove',
        ]);

        (new \NotificationTarget())->add([
            'notifications_id' => $del_notifications_id,
            'type'              => 1, // User
            'items_id'          => 7, // Writer
        ]);

        $CFG_GLPI['use_notifications'] = 1;
        $CFG_GLPI['notifications_mailing'] = 1;

        $pending_reason = getItemByTypeName(PendingReason::class, 'needupdate_pendingreason');

        $ticket = $this->createItem(Ticket::class, [
            'name'        => __FUNCTION__,
            'content'     => __FUNCTION__,
            'entities_id' => $entities_id,
            'status'      => CommonITILObject::WAITING,
        ]);

        $this->assertTrue(PendingReason_Item::createForItem($ticket, [
            'pendingreasons_id'  => $pending_reason->getID(),
            'followup_frequency' => 0,
        ]));

        $this->assertTrue($ticket->update([
            'id'     => $ticket->getID(),
            'status' => CommonITILObject::SOLVED,
        ]));
        $this->assertNotFalse(PendingReason_Item::getForItem($ticket));

        $this->assertCount(0, getAllDataFromTable('glpi_queuednotifications', ['notificationtemplates_id' => $del_template_id]));

        \PendingReasonCron::cronPendingreason_autobump_autosolve(new \CronTask());

        //Pending reason is to be removed by the cron following ticket resolution
        $this->assertFalse(PendingReason_Item::getForItem($ticket));
        $this->assertCount(1, getAllDataFromTable('glpi_queuednotifications', ['notificationtemplates_id' => $del_template_id]));
    }

    public function testNotificationEvents(): void
    {
        global $CFG_GLPI;

        $notification = new Notification();
        $entities_id = $this->getTestRootEntity(true);

        $add_notifications_id = $notification->add([
            'name' => 'Add PendingReason',
            'entities_id' => $entities_id,
            'itemtype' => 'Ticket',
            'event' => 'pendingreason_add',
            'is_active' => 1,
        ]);

        $remove_notifications_id = $notification->add([
            'name' => 'Remove PendingReason',
            'entities_id' => $entities_id,
            'itemtype' => 'Ticket',
            'event' => 'pendingreason_del',
            'is_active' => 1,
        ]);

        $autoclose_notifications_id = $notification->add([
            'name' => 'Auto close PendingReason',
            'entities_id' => $entities_id,
            'itemtype' => 'Ticket',
            'event' => 'pendingreason_resolve',
            'is_active' => 1,
        ]);

        $notification_template = new NotificationTemplate();
        $notification_notification_template = new Notification_NotificationTemplate();

        $add_template_id = $notification_template->add([
            'name' => 'PendingReason Add',
            'itemtype' => 'Ticket',
        ]);

        $remove_template_id = $notification_template->add([
            'name' => 'PendingReason Remove',
            'itemtype' => 'Ticket',
        ]);

        $autoclose_template_id = $notification_template->add([
            'name' => 'PendingReason Auto close',
            'itemtype' => 'Ticket',
        ]);

        $notification_notification_template->add([
            'notifications_id' => $add_notifications_id,
            'mode' => 'mailing',
            'notificationtemplates_id' => $add_template_id,
        ]);
        $notification_notification_template->add([
            'notifications_id' => $remove_notifications_id,
            'mode' => 'mailing',
            'notificationtemplates_id' => $remove_template_id,
        ]);
        $notification_notification_template->add([
            'notifications_id' => $autoclose_notifications_id,
            'mode' => 'mailing',
            'notificationtemplates_id' => $autoclose_template_id,
        ]);

        $translation = new NotificationTemplateTranslation();
        $translation->add([
            'notificationtemplates_id' => $add_template_id,
            'language' => '',
            'subject' => 'PendingReason Add',
            'content_text' => 'PendingReason Add',
            'content_html' => 'PendingReason Add',
        ]);
        $translation->add([
            'notificationtemplates_id' => $remove_template_id,
            'language' => '',
            'subject' => 'PendingReason Remove',
            'content_text' => 'PendingReason Remove',
            'content_html' => 'PendingReason Remove',
        ]);
        $translation->add([
            'notificationtemplates_id' => $autoclose_template_id,
            'language' => '',
            'subject' => 'PendingReason Auto close',
            'content_text' => 'PendingReason Auto close',
            'content_html' => 'PendingReason Auto close',
        ]);

        $target = new \NotificationTarget();
        $target->add([
            'notifications_id' => $add_notifications_id,
            'type' => 1, // User
            'items_id' => 7, // Writer
        ]);
        $target->add([
            'notifications_id' => $remove_notifications_id,
            'type' => 1, // User
            'items_id' => 7, // Writer
        ]);
        $target->add([
            'notifications_id' => $autoclose_notifications_id,
            'type' => 1, // User
            'items_id' => 7, // Writer
        ]);

        $pending_reason = getItemByTypeName(PendingReason::class, 'needupdate_pendingreason');

        $this->login();
        $ticket = new Ticket();

        $ticket->add([
            'name' => __FUNCTION__,
            'content' => __FUNCTION__,
            'entities_id' => $entities_id,
            'status' => CommonITILObject::WAITING,
        ]);

        $CFG_GLPI['use_notifications'] = 1;
        $CFG_GLPI['notifications_mailing'] = 1;

        $this->assertTrue(PendingReason_Item::createForItem($ticket, [
            'pendingreasons_id' => $pending_reason->getID(),
            'followup_frequency' => DAY_TIMESTAMP,
            'followups_before_resolution' => 3,
        ]));
        $this->assertCount(1, getAllDataFromTable('glpi_queuednotifications', ['notificationtemplates_id' => $add_template_id]));

        $pri = new PendingReason_Item();
        $this->assertTrue($pri->getFromDBByCrit([
            'items_id' => $ticket->getID(),
            'itemtype' => $ticket::getType(),
        ]));
        $this->assertTrue($pri->update([
            'id' => $pri->getID(),
            'bump_count' => 3,
            'last_bump_date' => date('Y-m-d H:i:s', time() - (2 * DAY_TIMESTAMP)),
        ]));

        \PendingReasonCron::cronPendingreason_autobump_autosolve(new \CronTask());
        $this->assertCount(1, getAllDataFromTable('glpi_queuednotifications', ['notificationtemplates_id' => $autoclose_template_id]));

        PendingReason_Item::deleteForItem($ticket);
        $this->assertCount(1, getAllDataFromTable('glpi_queuednotifications', ['notificationtemplates_id' => $remove_template_id]));
    }

    public function testPendingReasonsMessages()
    {
        $this->login();

        $ticket = getItemByTypeName(Ticket::class, '_ticket01');
        $this->createItem(TicketTask::class, [
            'tickets_id' => $ticket->getID(),
            'content' => 'Test task content',
            'pending' => 1,
            'pendingreasons_id' => getItemByTypeName(PendingReason::class, 'needupdate_pendingreason', true),
            'followup_frequency' => DAY_TIMESTAMP,
            'followups_before_resolution' => 3,
        ], ['pending', 'pendingreasons_id', 'followup_frequency', 'followups_before_resolution']);
        $ticket->getFromDB($ticket->getID());
        $this->assertEquals(CommonITILObject::WAITING, $ticket->fields['status']);
        ob_start();
        $ticket->showForm($ticket->getID());
        $content = ob_get_clean();
        $crawler = new Crawler($content);
        $badges_text = $crawler->filter('.timeline-item.ITILTask:not(#new-TicketTask-block) .bg-blue-lt')->innerText();
        $this->assertStringContainsString('Pending:', $badges_text);
        $ticket->update([
            'id' => $ticket->getID(),
            'status' => CommonITILObject::INCOMING,
        ]);
        $this->assertEquals(CommonITILObject::INCOMING, $ticket->fields['status']);
        ob_start();
        $ticket->showForm($ticket->getID());
        $content = ob_get_clean();
        $crawler = new Crawler($content);
        $badges_text = $crawler->filter('.timeline-item.ITILTask:not(#new-TicketTask-block) .bg-transparent')->innerText();
        $this->assertStringContainsString('Done:', $badges_text);
    }

    public function testPendingReasonsMessagesOfSeveralTimelineItems(): void
    {
        $this->login();

        $ticket = getItemByTypeName(Ticket::class, '_ticket01');
        $pending_input = [
            'pending'                     => 1,
            'pendingreasons_id'           => getItemByTypeName(PendingReason::class, 'needupdate_pendingreason', true),
            'followup_frequency'          => DAY_TIMESTAMP,
            'followups_before_resolution' => 3,
        ];

        $plain_followup = $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => 'Followup without a pending reason',
        ]);
        $pending_followup = $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => 'Pending followup',
        ] + $pending_input, array_keys($pending_input));
        // A pending action added to an item that is already pending replaces the previous one only if it changes it
        $other_pending_reason = $this->createItem(PendingReason::class, [
            'name'        => 'Other pending reason',
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);
        $pending_input['pendingreasons_id'] = $other_pending_reason->getID();
        $pending_task = $this->createItem(TicketTask::class, [
            'tickets_id' => $ticket->getID(),
            'content'    => 'Pending task',
        ] + $pending_input, array_keys($pending_input));

        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertEquals(CommonITILObject::WAITING, $ticket->fields['status']);

        ob_start();
        $ticket->showForm($ticket->getID());
        $crawler = new Crawler(ob_get_clean());

        // Only the last pending action is displayed as pending
        $badges = static fn(string $anchor): string => $crawler->filter('#' . $anchor . ' .timeline-badges')->text();

        $task_badges = $badges('TicketTask_' . $pending_task->getID());
        $this->assertStringContainsString('Pending: Other pending reason', $task_badges);
        $this->assertStringNotContainsString('Done:', $task_badges);

        $followup_badges = $badges('ITILFollowup_' . $pending_followup->getID());
        $this->assertStringContainsString('Done: needupdate_pendingreason', $followup_badges);
        $this->assertStringNotContainsString('Pending:', $followup_badges);

        $plain_badges = $badges('ITILFollowup_' . $plain_followup->getID());
        $this->assertStringNotContainsString('Done:', $plain_badges);
        $this->assertStringNotContainsString('Pending:', $plain_badges);
    }

    public function testTimelineQueriesOnPendingReasonsDoNotDependOnEntriesCount(): void
    {
        $this->login();

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Timeline queries',
            'content'     => 'Timeline queries',
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);
        $add_followup = function () use ($ticket): void {
            $this->createItem(ITILFollowup::class, [
                'itemtype' => Ticket::class,
                'items_id' => $ticket->getID(),
                'content'  => 'Followup',
            ]);
        };

        $count_queries = static function () use ($ticket): array {
            $_SESSION['glpi_use_mode'] = \Session::DEBUG_MODE;
            $before = count(Profile::getCurrent()->getDebugInfo()['sql']['queries'] ?? []);
            ob_start();
            $ticket->showForm($ticket->getID());
            ob_end_clean();
            $queries = array_slice(Profile::getCurrent()->getDebugInfo()['sql']['queries'], $before);
            $_SESSION['glpi_use_mode'] = \Session::NORMAL_MODE;

            $count = static function (string ...$needles) use ($queries): int {
                $matching = 0;
                foreach ($queries as $query) {
                    foreach ($needles as $needle) {
                        if (!str_contains($query['query'], $needle)) {
                            continue 2;
                        }
                    }
                    $matching++;
                }
                return $matching;
            };

            return [
                // Pending reason of the ticket
                'parent'    => $count('`glpi_pendingreasons_items`', "'Ticket'"),
                // Default pending reason, only used by the followup form
                'default'   => $count('FROM `glpi_pendingreasons`'),
                // Followups, already loaded with the timeline
                'followups' => $count('FROM `glpi_itilfollowups`'),
            ];
        };

        $add_followup();
        $count_queries(); // The first display fills the caches
        $expected = $count_queries();
        $this->assertGreaterThan(0, $expected['parent']);
        $this->assertGreaterThan(0, $expected['followups']);

        for ($i = 0; $i < 5; $i++) {
            $add_followup();
        }

        $this->assertSame($expected, $count_queries());
    }

    /**
     * Test that PendingReason_Item is deleted when the status is changed by a rule
     * This test verifies that business rules can properly remove pending reasons
     */
    public function testPendingReasonDeletedWhenStatusChangedByRule(): void
    {
        $this->login();

        // Clean rule singleton to avoid interference from other tests
        \SingletonRuleList::getInstance("RuleTicket", 0)->load = 0;
        \SingletonRuleList::getInstance("RuleTicket", 0)->list = [];

        // Create a business rule that changes status when priority is set to 5
        $ruleticket = new \RuleTicket();
        $rulecrit   = new \RuleCriteria();
        $ruleaction = new \RuleAction();

        $ruletid = $ruleticket->add([
            'name'         => 'Test rule to change status from waiting to assigned',
            'match'        => 'AND',
            'is_active'    => 1,
            'sub_type'     => 'RuleTicket',
            'condition'    => \RuleTicket::ONUPDATE,
            'is_recursive' => 1,
        ]);
        $this->assertGreaterThan(0, $ruletid);

        // Add criterion: priority is 5 (very high)
        $crit_id = $rulecrit->add([
            'rules_id'  => $ruletid,
            'criteria'  => 'priority',
            'condition' => \Rule::PATTERN_IS,
            'pattern'   => 5,
        ]);
        $this->assertGreaterThan(0, $crit_id);

        // Add action: change status to ASSIGNED
        $action_id = $ruleaction->add([
            'rules_id'    => $ruletid,
            'action_type' => 'assign',
            'field'       => 'status',
            'value'       => CommonITILObject::ASSIGNED,
        ]);
        $this->assertGreaterThan(0, $action_id);

        // Create a ticket with WAITING status
        $ticket = new Ticket();
        $tickets_id = $ticket->add([
            'name'    => 'Test ticket for rule-based status change',
            'content' => 'This ticket will have its status changed by a rule',
            'status'  => CommonITILObject::WAITING,
        ]);
        $this->assertGreaterThan(0, $tickets_id);
        $this->assertTrue($ticket->getFromDB($tickets_id));

        // Attach a pending reason to the ticket
        $this->assertTrue(PendingReason_Item::createForItem($ticket, [
            'pendingreasons_id'           => getItemByTypeName(PendingReason::class, 'needupdate_pendingreason', true),
            'followup_frequency'          => DAY_TIMESTAMP,
            'followups_before_resolution' => 3,
        ]));

        // Verify that pending reason exists
        $pending_item = PendingReason_Item::getForItem($ticket);
        $this->assertNotFalse($pending_item);
        $this->assertEquals(CommonITILObject::WAITING, $ticket->fields['status']);

        // Update the ticket priority to trigger the rule
        // The rule should change status from WAITING to ASSIGNED
        $this->assertTrue(
            $ticket->update([
                'id'       => $tickets_id,
                'priority' => 5,
            ])
        );

        // Reload ticket to get updated data
        $this->assertTrue($ticket->getFromDB($tickets_id));

        // Verify that the status was changed by the rule
        $this->assertEquals(CommonITILObject::ASSIGNED, $ticket->fields['status']);

        // Verify that the pending reason was deleted
        $pending_item = PendingReason_Item::getForItem($ticket);
        $this->assertFalse($pending_item, 'PendingReason_Item should be deleted when status is changed by a rule');
    }

    public function testPendingReasonWarningMessage(): void
    {
        $this->login();

        // Arrange: Enable notifications
        Config::setConfigurationValues('core', ['use_notifications' => 1]);

        // Arrange: Create a ticket
        $ticket = new Ticket();
        $tickets_id = $ticket->add([
            'name'    => 'Test ticket for pending reason warning',
            'content' => 'This ticket tests the pending reason warning system',
        ]);
        $this->assertGreaterThan(0, $tickets_id);
        $this->assertTrue($ticket->getFromDB($tickets_id));

        // Arrange: Add a followup to the ticket with "Pending" status but no pending reason
        $this->createItem(ITILFollowup::class, [
            'itemtype'           => Ticket::class,
            'items_id'          => $ticket->getID(),
            'content'           => 'This is a followup that sets the ticket to pending without a reason',
            'pending'           => 1,
        ], ['pending']);

        // Act: Reload ticket to get updated data
        $this->assertTrue($ticket->getFromDB($tickets_id));

        // Assert: Verify that the ticket status is "Waiting"
        $this->assertEquals(CommonITILObject::WAITING, $ticket->fields['status']);

        // Assert: Verify that NO warning is displayed when no pending reason is defined
        $messages = $this->callPrivateMethod(new Central(), 'getMessages');
        $this->assertArrayHasKey('warnings', $messages);

        $warning_found = false;
        foreach ($messages['warnings'] as $warning) {
            if (strpos($warning, 'You have defined pending reasons without any respective active') !== false) {
                $warning_found = true;
                break;
            }
        }
        $this->assertFalse($warning_found, 'Warning should not be displayed when no pending reason is defined');

        // Arrange: Now create a pending reason
        $pending_reason = $this->createItem(PendingReason::class, [
            'name' => 'Test Pending Reason for Warning',
        ]);

        // Arrange: Add a followup to the ticket with "Pending" status and pending reason
        $this->createItem(ITILFollowup::class, [
            'itemtype'                    => Ticket::class,
            'items_id'                    => $ticket->getID(),
            'content'                     => 'This is a followup that sets the ticket to pending without a reason',
            'pending'                     => 1,
            'pendingreasons_id'           => $pending_reason->getID(),
            'followup_frequency'          => 604800,
            'followups_before_resolution' => 3,
        ], ['pending', 'pendingreasons_id', 'followup_frequency', 'followups_before_resolution']);

        // Act: Get messages again
        $messages = $this->callPrivateMethod(new Central(), 'getMessages');
        $this->assertArrayHasKey('warnings', $messages);

        // Assert: Verify that the warning IS displayed when a pending reason exists without active tickets
        $warning_found = false;
        foreach ($messages['warnings'] as $warning) {
            if (strpos($warning, 'You have defined pending reasons without any respective active') !== false) {
                $warning_found = true;
                break;
            }
        }
        $this->assertTrue($warning_found, 'Expected warning about missing pending reason not found');
    }

}
