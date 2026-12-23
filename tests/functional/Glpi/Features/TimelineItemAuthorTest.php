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

namespace tests\units\Glpi\Features;

use CommonITILObject;
use CommonITILObject_CommonITILObject;
use CommonITILValidation;
use Config;
use CronTask;
use Document;
use Document_Item;
use Glpi\Tests\DbTestCase;
use ITILFollowup;
use ITILSolution;
use PendingReason;
use PendingReason_Item;
use PendingReasonCron;
use SolutionTemplate;
use Ticket;
use Ticket_Ticket;
use TicketTask;
use User;

class TimelineItemAuthorTest extends DbTestCase
{
    public function testFollowupAuthorIsLoggedInUser(): void
    {
        $this->login('post-only', 'postonly');
        $current_user_id = getItemByTypeName('User', 'post-only', true);
        $other_user_id = getItemByTypeName('User', 'glpi', true);

        $ticket = $this->createItem(Ticket::class, [
            'name'        => __FUNCTION__,
            'content'     => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $fup = new ITILFollowup();
        $fup_id = $fup->add([
            'itemtype'          => Ticket::class,
            'items_id'          => $ticket->getID(),
            'content'           => 'test',
            'users_id'          => $other_user_id,
            'users_id_editor'   => $other_user_id,
            'date'              => '2020-01-01 09:00:00',
            'date_creation'     => '2020-01-01 09:00:00',
            'timeline_position' => CommonITILObject::TIMELINE_RIGHT,
        ]);
        $this->assertGreaterThan(0, $fup_id);
        $this->assertTrue($fup->getFromDB($fup_id));
        $this->assertSame($current_user_id, $fup->fields['users_id']);
        $this->assertSame(0, $fup->fields['users_id_editor']);
        $this->assertSame($_SESSION['glpi_currenttime'], $fup->fields['date']);
        $this->assertSame($_SESSION['glpi_currenttime'], $fup->fields['date_creation']);
        $this->assertSame(CommonITILObject::TIMELINE_LEFT, $fup->fields['timeline_position']);

        // Author cannot be changed on update either
        $this->assertTrue($fup->update([
            'id'       => $fup_id,
            'users_id' => $other_user_id,
            'date'     => '2020-01-01 09:00:00',
        ]));
        $this->assertTrue($fup->getFromDB($fup_id));
        $this->assertSame($current_user_id, $fup->fields['users_id']);
        $this->assertSame($_SESSION['glpi_currenttime'], $fup->fields['date']);

        // Trusted server-side callers can still set another author
        $fup = new ITILFollowup();
        $fup->keep_input_author = true;
        $fup_id = $fup->add([
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => 'trusted',
            'users_id' => $other_user_id,
            'date'     => '2020-01-01 09:00:00',
        ]);
        $this->assertTrue($fup->getFromDB($fup_id));
        $this->assertSame($other_user_id, $fup->fields['users_id']);
        $this->assertSame('2020-01-01 09:00:00', $fup->fields['date']);
    }

    public function testTaskSolutionAndDocumentAuthorIsLoggedInUser(): void
    {
        $this->login('tech', 'tech');
        $current_user_id = getItemByTypeName('User', 'tech', true);
        $other_user_id = getItemByTypeName('User', 'glpi', true);

        $ticket = $this->createItem(Ticket::class, [
            'name'        => __FUNCTION__,
            'content'     => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $task = new TicketTask();
        $task_id = $task->add([
            'tickets_id'      => $ticket->getID(),
            'content'         => 'test',
            'users_id'        => $other_user_id,
            'users_id_editor' => $other_user_id,
        ]);
        $this->assertTrue($task->getFromDB($task_id));
        $this->assertSame($current_user_id, $task->fields['users_id']);
        $this->assertSame(0, $task->fields['users_id_editor']);

        $this->assertTrue($task->update(['id' => $task_id, 'users_id' => $other_user_id]));
        $this->assertTrue($task->getFromDB($task_id));
        $this->assertSame($current_user_id, $task->fields['users_id']);

        $document = $this->createItem(Document::class, [
            'name'        => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $document_item = new Document_Item();
        $document_item_id = $document_item->add([
            'documents_id' => $document->getID(),
            'itemtype'     => Ticket::class,
            'items_id'     => $ticket->getID(),
            'users_id'     => $other_user_id,
            'date'         => '2020-01-01 09:00:00',
        ]);
        $this->assertTrue($document_item->getFromDB($document_item_id));
        $this->assertSame($current_user_id, $document_item->fields['users_id']);
        $this->assertNull($document_item->fields['date']);

        $this->assertTrue($document_item->update(['id' => $document_item_id, 'users_id' => $other_user_id]));
        $this->assertTrue($document_item->getFromDB($document_item_id));
        $this->assertSame($current_user_id, $document_item->fields['users_id']);

        $solution = new ITILSolution();
        $solution_id = $solution->add([
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => 'test',
            'users_id' => $other_user_id,
        ]);
        $this->assertTrue($solution->getFromDB($solution_id));
        $this->assertSame($current_user_id, $solution->fields['users_id']);

        $this->assertTrue($solution->update(['id' => $solution_id, 'users_id' => $other_user_id]));
        $this->assertTrue($solution->getFromDB($solution_id));
        $this->assertSame($current_user_id, $solution->fields['users_id']);
    }

    public function testAuthorIsResetWhenUserIsPurged(): void
    {
        $this->login();

        $user = $this->createItem(User::class, ['name' => __FUNCTION__]);
        $ticket = $this->createItem(Ticket::class, [
            'name'        => __FUNCTION__,
            'content'     => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $fup = $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => 'test',
            'users_id' => $user->getID(),
        ]);

        $this->assertTrue($user->delete(['id' => $user->getID()], true));

        $this->assertTrue($fup->getFromDB($fup->getID()));
        $this->assertSame(0, $fup->fields['users_id']);
    }

    public function testSolutionApproverCannotBeSetFromInput(): void
    {
        $this->login('tech', 'tech');

        $ticket = $this->createItem(Ticket::class, [
            'name'        => __FUNCTION__,
            'content'     => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $approval = [
            'users_id_approval' => getItemByTypeName('User', 'glpi', true),
            'date_approval'     => '2020-01-01 09:00:00',
        ];

        $solution = new ITILSolution();
        $solution_id = $solution->add([
            'itemtype'               => Ticket::class,
            'items_id'               => $ticket->getID(),
            'content'                => 'test',
            'status'                 => CommonITILValidation::ACCEPTED,
            '_do_not_compute_status' => 1,
        ] + $approval);
        $this->assertGreaterThan(0, $solution_id);
        $this->assertTrue($solution->getFromDB($solution_id));
        $this->assertSame(0, $solution->fields['users_id_approval']);
        $this->assertNull($solution->fields['date_approval']);

        $this->assertTrue($solution->update(['id' => $solution_id] + $approval));
        $this->assertTrue($solution->getFromDB($solution_id));
        $this->assertSame(0, $solution->fields['users_id_approval']);
        $this->assertNull($solution->fields['date_approval']);
    }

    public function testMergeKeepsAuthorAndDate(): void
    {
        $this->login();

        $target_id = $this->createItem(Ticket::class, [
            'name'        => 'target',
            'content'     => 'target',
            'entities_id' => $this->getTestRootEntity(true),
        ])->getID();
        $source_id = $this->createItem(Ticket::class, [
            'name'        => 'source',
            'content'     => 'source',
            'entities_id' => $this->getTestRootEntity(true),
        ])->getID();

        // Items existing before the merge are copied by `Ticket::merge()`
        $this->createItemsFromAnotherAuthor($source_id, 'before merge');
        $status = [];
        Ticket::merge($target_id, [$source_id], $status, [
            'linktypes' => ['ITILFollowup', 'TicketTask', 'Document'],
            'link_type' => CommonITILObject_CommonITILObject::SON_OF,
        ]);
        $this->assertSame([$source_id => 0], $status);
        $this->checkItemsFromAnotherAuthor($target_id, 'before merge');

        // Items added to the merged ticket are copied to the target by `addToMergedTickets()`
        $this->createItemsFromAnotherAuthor($source_id, 'after merge');
        $this->checkItemsFromAnotherAuthor($target_id, 'after merge');
    }

    public function testFileAddedToOldFollowupKeepsFollowupDate(): void
    {
        $this->login();

        $ticket = $this->createItem(Ticket::class, [
            'name'        => __FUNCTION__,
            'content'     => __FUNCTION__,
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $fup_id = $this->createItem(ITILFollowup::class, [
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
            'content'  => 'test',
            'date'     => '2020-01-01 09:00:00',
        ])->getID();

        $prefix   = '5e5e92ffd9bd91.11111111';
        $filename = $prefix . 'foo.txt';
        copy(FIXTURE_DIR . '/uploads/foo.txt', GLPI_TMP_DIR . '/' . $filename);

        // Use a new object, as done when the followup is edited from the UI
        $fup = new ITILFollowup();
        $this->assertTrue($fup->update([
            'id'               => $fup_id,
            'content'          => 'test with a file',
            '_filename'        => [$filename],
            '_tag_filename'    => ['3e29dffe-0237ea21-5e5e7034b1ffff.00000000'],
            '_prefix_filename' => [$prefix],
        ]));

        $document_item = new Document_Item();
        $this->assertTrue($document_item->getFromDBByCrit([
            'itemtype' => ITILFollowup::class,
            'items_id' => $fup_id,
        ]));
        $this->assertSame('2020-01-01 09:00:00', $document_item->fields['date']);
        $this->assertSame(getItemByTypeName('User', TU_USER, true), $document_item->fields['users_id']);
    }

    public function testSolutionCopiedToDuplicateKeepsAuthor(): void
    {
        $this->login();

        $tickets_id = [];
        foreach (['solved', 'duplicate'] as $name) {
            $tickets_id[$name] = $this->createItem(Ticket::class, [
                'name'        => $name,
                'content'     => $name,
                'entities_id' => $this->getTestRootEntity(true),
            ])->getID();
        }
        $this->createItem(Ticket_Ticket::class, [
            'tickets_id_1' => $tickets_id['solved'],
            'tickets_id_2' => $tickets_id['duplicate'],
            'link'         => CommonITILObject_CommonITILObject::DUPLICATE_WITH,
        ]);

        $author_id = getItemByTypeName('User', 'tech', true);
        $this->createItem(ITILSolution::class, [
            'itemtype' => Ticket::class,
            'items_id' => $tickets_id['solved'],
            'content'  => 'test',
            'users_id' => $author_id,
        ]);

        $solution = new ITILSolution();
        $this->assertTrue($solution->getFromDBByCrit([
            'itemtype' => Ticket::class,
            'items_id' => $tickets_id['duplicate'],
        ]));
        $this->assertSame($author_id, $solution->fields['users_id']);
    }

    public function testAutosolveSolutionIsAuthoredBySystemUser(): void
    {
        // The cron task can be run from the UI, by a logged-in user
        $this->login();

        $entity_id = $this->getTestRootEntity(true);
        $template  = $this->createItem(SolutionTemplate::class, [
            'name'        => __FUNCTION__,
            'content'     => __FUNCTION__,
            'entities_id' => $entity_id,
        ]);
        $pending_reason = $this->createItem(PendingReason::class, [
            'name'                 => __FUNCTION__,
            'entities_id'          => $entity_id,
            'solutiontemplates_id' => $template->getID(),
        ]);
        $ticket = $this->createItem(Ticket::class, [
            'name'        => __FUNCTION__,
            'content'     => __FUNCTION__,
            'entities_id' => $entity_id,
            'status'      => CommonITILObject::WAITING,
        ]);
        $this->assertTrue(PendingReason_Item::createForItem($ticket, [
            'pendingreasons_id'           => $pending_reason->getID(),
            'followup_frequency'          => DAY_TIMESTAMP,
            'followups_before_resolution' => -1, // solve without sending any reminder
            'last_bump_date'              => date('Y-m-d H:i:s', strtotime('-2 days', strtotime($_SESSION['glpi_currenttime']))),
        ]));

        PendingReasonCron::cronPendingreason_autobump_autosolve(new CronTask());

        $solution = new ITILSolution();
        $this->assertTrue($solution->getFromDBByCrit([
            'itemtype' => Ticket::class,
            'items_id' => $ticket->getID(),
        ]));
        $system_user_id = (int) Config::getConfigurationValue('core', 'system_user');
        $this->assertNotSame(getItemByTypeName('User', TU_USER, true), $system_user_id);
        $this->assertSame($system_user_id, $solution->fields['users_id']);
    }

    private function createItemsFromAnotherAuthor(int $tickets_id, string $content): void
    {
        $author = [
            'users_id' => getItemByTypeName('User', 'tech', true),
            'date'     => '2020-01-01 09:00:00',
        ];
        $parent = ['itemtype' => Ticket::class, 'items_id' => $tickets_id];

        $this->createItem(ITILFollowup::class, $parent + $author + ['content' => $content]);
        $this->createItem(TicketTask::class, $author + ['tickets_id' => $tickets_id, 'content' => $content]);
        $document = $this->createItem(Document::class, [
            'name'        => $content,
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->createItem(Document_Item::class, $parent + $author + ['documents_id' => $document->getID()]);
    }

    private function checkItemsFromAnotherAuthor(int $tickets_id, string $content): void
    {
        $parent = ['itemtype' => Ticket::class, 'items_id' => $tickets_id];
        $items  = [
            [new ITILFollowup(), $parent + ['content' => $content]],
            [new TicketTask(), ['tickets_id' => $tickets_id, 'content' => $content]],
            [new Document_Item(), $parent + ['documents_id' => getItemByTypeName(Document::class, $content, true)]],
        ];
        foreach ($items as [$item, $criteria]) {
            $message = $item::class . ' ' . $content;
            $this->assertTrue($item->getFromDBByCrit($criteria), $message);
            $this->assertSame(getItemByTypeName('User', 'tech', true), $item->fields['users_id'], $message);
            $this->assertSame('2020-01-01 09:00:00', $item->fields['date'], $message);
        }
    }
}
