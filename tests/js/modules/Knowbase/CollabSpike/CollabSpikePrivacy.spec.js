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

// P0.4 spike, privacy: what stays in the room after an editor deletes a text.

import { Y, createRoom, positionOf } from './harness.js';

const SECRET = 'IBAN FR76 3000 6000 0112 3456 7890 189';
const has = (bytes, text) => Buffer.from(bytes).includes(Buffer.from(text, 'utf8'));

describe('Knowbase collaboration spike (P0.4): deleted text', () => {
    const typeThenDelete = () => {
        const room = createRoom('<p>Hello world</p>');
        const log = [Y.encodeStateAsUpdate(room.doc_a)];
        room.doc_a.on('update', (update, origin) => origin !== 'remote' && log.push(update));

        room.a.commands.insertContentAt(positionOf(room.a, 'world'), `${SECRET} `);
        room.sync();
        expect(room.b.getText()).toContain(SECRET);

        const from = positionOf(room.a, SECRET);
        room.a.commands.deleteRange({ from, to: from + SECRET.length + 1 });
        room.sync();
        expect(room.a.getText()).toBe('Hello world');
        expect(room.b.getText()).toBe('Hello world');
        return { room, log };
    };

    test('the deleted text stays readable in the stored updates', () => {
        const { log } = typeThenDelete();
        // The room stores every update as received: the one that inserted the text is still there, in clear.
        expect(log.some((update) => has(update, SECRET))).toBe(true);
        // A newcomer receives it, although its editor never shows it.
        const newcomer = new Y.Doc();
        newcomer.transact(() => log.forEach((update) => Y.applyUpdate(newcomer, update)));
        expect(newcomer.getXmlFragment('default').toString()).not.toContain(SECRET);
    });

    test('a browser that only received the deletion forgets the text', () => {
        const { room, log } = typeThenDelete();
        // The other editor did not type it: its copy of the document no longer holds it.
        expect(has(Y.encodeStateAsUpdate(room.doc_b), SECRET)).toBe(false);
        // Neither does a newcomer's, once the log is applied.
        const newcomer = new Y.Doc();
        newcomer.transact(() => log.forEach((update) => Y.applyUpdate(newcomer, update)));
        expect(has(Y.encodeStateAsUpdate(newcomer), SECRET)).toBe(false);
    });

    test('the author keeps it while its undo history can bring it back', () => {
        const { room } = typeThenDelete();
        // The undo history protects the deleted content from Yjs clean-up, in the author's browser only.
        expect(has(Y.encodeStateAsUpdate(room.doc_a), SECRET)).toBe(true);
    });

    test('the saved article does not contain it', () => {
        const { room } = typeThenDelete();
        expect(room.a.getHTML()).toBe('<p>Hello world</p>');
        expect(room.b.getHTML()).toBe('<p>Hello world</p>');
    });

    test('a text typed and deleted between two pushes still reaches the server', () => {
        const room = createRoom('<p>Hello world</p>');
        const pending = [];
        room.doc_a.on('update', (update, origin) => origin !== 'remote' && pending.push(update));
        room.a.commands.insertContentAt(positionOf(room.a, 'world'), `${SECRET} `);
        const from = positionOf(room.a, SECRET);
        room.a.commands.deleteRange({ from, to: from + SECRET.length + 1 });
        // One push in flight: both changes leave in one merged update, which still holds the text.
        expect(has(Y.mergeUpdates(pending), SECRET)).toBe(true);
    });
});
