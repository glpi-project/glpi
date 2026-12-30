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

import { describe, expect, test } from 'vitest';
import { InMemoryRelay, VirtualClient } from './VirtualClient.js';

/** A relay whose pull answers are altered before the client sees them. */
function alteredRelay(relay, alter) {
    return {
        seed: (request) => relay.seed(request),
        push: (request) => relay.push(request),
        save: (request) => relay.save(request),
        pull: async (request) => {
            const answer = await relay.pull(request);
            return { ...answer, envelopes: alter(answer.envelopes) };
        },
    };
}

async function seededRoom(relay, ...transports) {
    const first = new VirtualClient(transports[0] ?? relay);
    first.appendParagraph('Starting text');
    await first.seed();

    const others = [];
    for (const transport of transports.slice(1)) {
        const client = new VirtualClient(transport ?? relay);
        await client.pull();
        others.push(client);
    }
    return [first, ...others];
}

describe('Knowledge base collaboration: virtual client', () => {
    test('two clients exchange an update and converge', async () => {
        const relay = new InMemoryRelay();
        const [alice, bob] = await seededRoom(relay, null, null);
        expect(bob.paragraphs()).toEqual(['Starting text']);

        alice.appendParagraph('From Alice');
        expect(await alice.push()).toBe(1);
        expect(await bob.pull()).toBe(1);

        expect(bob.paragraphs()).toEqual(['Starting text', 'From Alice']);
        expect(bob.snapshot()).toBe(alice.snapshot());
        expect(bob.lastSequence).toBe(1);
    });

    test('concurrent changes converge whatever the order of the pulls', async () => {
        const relay = new InMemoryRelay();
        const [alice, bob] = await seededRoom(relay, null, null);

        alice.appendParagraph('From Alice');
        bob.appendParagraph('From Bob');
        await bob.push();
        await alice.push();
        await alice.pull();
        await bob.pull();

        expect(alice.paragraphs()).toHaveLength(3);
        expect(alice.paragraphs()).toEqual(expect.arrayContaining(['Starting text', 'From Alice', 'From Bob']));
        expect(bob.snapshot()).toBe(alice.snapshot());
    });

    test('an update delivered twice has no additional effect', async () => {
        const relay = new InMemoryRelay();
        const twice = alteredRelay(relay, (envelopes) => [...envelopes, ...envelopes]);
        const [alice, bob] = await seededRoom(relay, null, twice);

        alice.appendParagraph('From Alice');
        await alice.push();
        await bob.pull();

        expect(bob.paragraphs()).toEqual(['Starting text', 'From Alice']);
        expect(bob.snapshot()).toBe(alice.snapshot());
    });

    test('updates delivered out of order give the same document', async () => {
        const relay = new InMemoryRelay();
        const reversed = alteredRelay(relay, (envelopes) => [...envelopes].reverse());
        const [alice, bob] = await seededRoom(relay, null, reversed);

        alice.appendParagraph('First');
        await alice.push();
        alice.appendParagraph('Second');
        await alice.push();
        await bob.pull();

        expect(bob.paragraphs()).toEqual(['Starting text', 'First', 'Second']);
        expect(bob.snapshot()).toBe(alice.snapshot());
    });

    test('a client never pushes back what it received', async () => {
        const relay = new InMemoryRelay();
        const [alice, bob] = await seededRoom(relay, null, null);

        alice.appendParagraph('From Alice');
        await alice.push();
        await bob.pull();

        expect(bob.hasPendingChanges).toBe(false);
        expect(await bob.push()).toBeNull();
        expect(relay.lastSequence).toBe(1);
    });

    test('a failed push keeps the changes for the next attempt', async () => {
        const relay = new InMemoryRelay();
        let failing = true;
        const flaky = {
            ...alteredRelay(relay, (envelopes) => envelopes),
            push: (request) => (failing ? Promise.reject(new Error('network')) : relay.push(request)),
        };
        const [alice, bob] = await seededRoom(relay, flaky, null);

        alice.appendParagraph('Typed while offline');
        await expect(alice.push()).rejects.toThrow('network');
        expect(alice.hasPendingChanges).toBe(true);
        alice.appendParagraph('Typed afterwards');

        failing = false;
        await alice.push();
        await bob.pull();

        expect(bob.paragraphs()).toEqual(['Starting text', 'Typed while offline', 'Typed afterwards']);
    });

    test('a room is seeded only once', async () => {
        const relay = new InMemoryRelay();
        const [, bob] = await seededRoom(relay, null, null);

        await expect(bob.seed()).rejects.toThrow('ROOM_ALREADY_SEEDED');
    });

    test('a refused seed keeps the local changes', async () => {
        const relay = new InMemoryRelay();
        const [, bob] = await seededRoom(relay, null, null);

        bob.appendParagraph('Typed before the refused seed');
        await expect(bob.seed()).rejects.toThrow('ROOM_ALREADY_SEEDED');

        expect(bob.hasPendingChanges).toBe(true);
    });

    test('a save carries the last sequence the saved document contains', async () => {
        const relay = new InMemoryRelay();
        const [alice, bob] = await seededRoom(relay, null, null);

        bob.appendParagraph('Not received by Alice yet');
        await bob.push();
        await alice.save();

        expect(relay.saves).toHaveLength(1);
        expect(relay.saves[0].captured_through).toBe(0);
        expect(relay.lastSequence).toBe(1);
    });
});
