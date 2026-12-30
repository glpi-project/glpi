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

import * as Y from 'yjs';

/** Name of the shared type the editor binding reads and writes. */
const FIELD = 'default';

/** Origin given to updates that come from the relay, so that they are never sent back. */
const REMOTE = 'remote';

/**
 * A collaborating browser tab reduced to its shared document, for tests that need neither PHP,
 * nor a database, nor a browser.
 *
 * It proves what Yjs proves: convergence, idempotence, ordering. It proves nothing about HTTP,
 * database locking, the editor's rendering, or performance: those have their own test layers.
 *
 * The four operations go through a transport object, which each later issue provides:
 * - `seed({ payload })` resolves to `{ sequence }`;
 * - `push({ payload })` resolves to `{ sequence }`;
 * - `pull({ after })` resolves to `{ envelopes: [{ sequence, payload }], last_sequence }`;
 * - `save({ captured_through, payload })` resolves to whatever the save returns.
 * Payloads are opaque bytes (`Uint8Array`), as they are for the server.
 */
class VirtualClient {
    #transport;
    #pending = [];
    #last_sequence = -1;

    constructor(transport) {
        this.#transport = transport;
        this.doc = new Y.Doc();
        this.doc.on('update', (update, origin) => {
            if (origin !== REMOTE) {
                this.#pending.push(update);
            }
        });
    }

    /** Highest sequence this client has applied; -1 before the seed. */
    get lastSequence() {
        return this.#last_sequence;
    }

    /** Whether local changes are waiting to be pushed. */
    get hasPendingChanges() {
        return this.#pending.length > 0;
    }

    /** Appends a paragraph at the end of the document, as a local change. */
    appendParagraph(text) {
        const node = new Y.XmlText();
        node.insert(0, text);
        const paragraph = new Y.XmlElement('paragraph');
        paragraph.insert(0, [node]);
        const fragment = this.doc.getXmlFragment(FIELD);
        fragment.insert(fragment.length, [paragraph]);
    }

    /** Text of each paragraph, in document order. */
    paragraphs() {
        return this.doc.getXmlFragment(FIELD).toArray().map((paragraph) => paragraph.toArray().map((node) => node.toString()).join(''));
    }

    /** The whole document as text, to compare two clients whatever their history. */
    snapshot() {
        return this.doc.getXmlFragment(FIELD).toString();
    }

    /** Sends the current document as the starting document of the room. */
    async seed() {
        const payload = Y.encodeStateAsUpdate(this.doc);
        const sent = this.#pending;
        this.#pending = [];
        try {
            const { sequence } = await this.#transport.seed({ payload });
            this.#last_sequence = Math.max(this.#last_sequence, sequence);
            return sequence;
        } catch (error) {
            this.#pending = [...sent, ...this.#pending];
            throw error;
        }
    }

    /** Sends the pending local changes as one update. Resolves to its sequence, or null if nothing was pending. */
    async push() {
        if (this.#pending.length === 0) {
            return null;
        }
        const sent = this.#pending;
        this.#pending = [];
        try {
            const { sequence } = await this.#transport.push({ payload: Y.mergeUpdates(sent) });
            return sequence;
        } catch (error) {
            this.#pending = [...sent, ...this.#pending];
            throw error;
        }
    }

    /** Applies everything the relay holds after the last sequence seen, inside one Yjs transaction. */
    async pull() {
        const { envelopes, last_sequence } = await this.#transport.pull({ after: this.#last_sequence });
        this.doc.transact(() => {
            for (const envelope of envelopes) {
                Y.applyUpdate(this.doc, envelope.payload, REMOTE);
            }
        }, REMOTE);
        this.#last_sequence = Math.max(this.#last_sequence, last_sequence);
        return envelopes.length;
    }

    /** Submits the document as it is now, with the last sequence it contains. */
    async save() {
        return this.#transport.save({
            captured_through: this.#last_sequence,
            payload: Y.encodeStateAsUpdate(this.doc),
        });
    }
}

/**
 * A relay kept in memory: an append-only list of envelopes, numbered from 0.
 * It only stands in for the real relay in the pure tests of the shared document.
 */
class InMemoryRelay {
    #envelopes = [];
    saves = [];

    get lastSequence() {
        return this.#envelopes.length - 1;
    }

    async seed({ payload }) {
        if (this.#envelopes.length > 0) {
            throw new Error('ROOM_ALREADY_SEEDED');
        }
        return this.#append(payload);
    }

    async push({ payload }) {
        if (this.#envelopes.length === 0) {
            throw new Error('ROOM_NOT_SEEDED');
        }
        return this.#append(payload);
    }

    async pull({ after }) {
        return {
            envelopes: this.#envelopes.filter((envelope) => envelope.sequence > after),
            last_sequence: this.lastSequence,
        };
    }

    async save(request) {
        this.saves.push(request);
        return { saved_through: request.captured_through };
    }

    #append(payload) {
        const envelope = { sequence: this.#envelopes.length, payload };
        this.#envelopes.push(envelope);
        return { sequence: envelope.sequence };
    }
}

export { VirtualClient, InMemoryRelay, FIELD };
