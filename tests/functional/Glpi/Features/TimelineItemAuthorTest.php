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
use Document;
use Document_Item;
use Glpi\Tests\DbTestCase;
use ITILFollowup;
use ITILSolution;
use Ticket;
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
}
