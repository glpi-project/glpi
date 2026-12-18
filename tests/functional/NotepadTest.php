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

use Computer;
use Glpi\Tests\DbTestCase;
use Notepad;

class NotepadTest extends DbTestCase
{
    public function testCannotMoveNoteToItemInAnotherEntity(): void
    {
        $this->login();

        $own_computer = $this->createItem(Computer::class, [
            'name'        => __FUNCTION__ . ' own',
            'entities_id' => getItemByTypeName('Entity', '_test_child_1', true),
        ]);
        $foreign_computer = $this->createItem(Computer::class, [
            'name'        => __FUNCTION__ . ' foreign',
            'entities_id' => getItemByTypeName('Entity', '_test_child_2', true),
        ]);
        $note = $this->createItem(Notepad::class, [
            'itemtype' => Computer::class,
            'items_id' => $own_computer->getID(),
            'content'  => 'note',
        ]);

        // Restrict the session to the first entity
        $this->setEntity('_test_child_1', false);

        // Updating the note on its own item still works
        $this->updateItem(Notepad::class, $note->getID(), ['content' => 'updated note']);

        // Moving the note to an item of another entity is refused
        $notepad = new Notepad();
        $this->assertFalse($notepad->update([
            'id'       => $note->getID(),
            'items_id' => $foreign_computer->getID(),
        ]));
        $this->hasSessionMessages(INFO, [
            sprintf('Cannot update item Notes #%d: not enough right on the parent(s) item(s)', $note->getID()),
        ]);

        $this->assertTrue($notepad->getFromDB($note->getID()));
        $this->assertSame($own_computer->getID(), $notepad->fields['items_id']);
    }
}
