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

// P0.3 spike: model of a long editing session, used by the capacity measurements.
// It produces the real Yjs updates that five editors typing in the same article would push.

import * as Y from 'yjs';

export type Session = {
    /** The seed, then one entry per push, in the order the relay would store them. */
    log: Uint8Array[],
    pushes: number,
    bytes: number,
    largest: number,
    characters: number,
};

export type SessionOptions = {
    editors: number,
    hours: number,
    /** Share of the time each editor spends typing. */
    activity: number,
    /** Characters per second while typing. */
    speed: number,
    /** Seconds between two pushes of a typing editor (the active polling interval). */
    push_interval: number,
    /** Size of the article at the start, in characters. */
    article_size: number,
    seed: number,
};

function random(seed: number): () => number {
    let state = seed >>> 0;
    return () => {
        state = (Math.imul(state, 1664525) + 1013904223) >>> 0;
        return state / 0x100000000;
    };
}

const WORDS = ['ticket', 'printer', 'network', 'restart', 'the', 'service', 'user', 'password', 'check', 'configuration', 'then', 'open', 'and'];

function paragraph(text: string): Y.XmlElement {
    const element = new Y.XmlElement('paragraph');
    element.insert(0, [new Y.XmlText(text)]);
    return element;
}

export function simulateSession(options: SessionOptions): Session {
    const next = random(options.seed);
    const word = () => WORDS[Math.floor(next() * WORDS.length)];

    // The saved article, seeded once.
    const seed_doc = new Y.Doc();
    const paragraphs = Math.max(1, Math.round(options.article_size / 500));
    seed_doc.transact(() => {
        const fragment = seed_doc.getXmlFragment('default');
        for (let i = 0; i < paragraphs; i++) {
            let text = '';
            while (text.length < Math.min(500, options.article_size)) {
                text += `${word()} `;
            }
            fragment.push([paragraph(text)]);
        }
    });
    const log: Uint8Array[] = [Y.encodeStateAsUpdate(seed_doc)];

    const editors = Array.from({ length: options.editors }, () => {
        const doc = new Y.Doc();
        Y.applyUpdate(doc, log[0]);
        const pending: Uint8Array[] = [];
        doc.on('update', (update: Uint8Array, origin: unknown) => {
            if (origin !== 'remote') {
                pending.push(update);
            }
        });
        return { doc, pending, typing: false, paragraph: 0, received: 1 };
    });

    let pushes = 0;
    let bytes = log[0].length;
    let largest = 0;
    let characters = 0;
    const ticks = Math.round(options.hours * 3600 / options.push_interval);
    const per_tick = options.speed * options.push_interval;
    // Typing comes in bursts of about one minute.
    const burst = 60 / options.push_interval;

    for (let tick = 0; tick < ticks; tick++) {
        for (const editor of editors) {
            if (next() < 1 / burst) {
                editor.typing = next() < options.activity;
                const fragment = editor.doc.getXmlFragment('default');
                editor.paragraph = Math.floor(next() * fragment.length);
            }
            // Everyone pulls what the others pushed.
            while (editor.received < log.length) {
                Y.applyUpdate(editor.doc, log[editor.received++], 'remote');
            }
            if (!editor.typing) {
                continue;
            }
            const fragment = editor.doc.getXmlFragment('default');
            let count = Math.floor(per_tick) + (next() < per_tick % 1 ? 1 : 0);
            while (count-- > 0) {
                const index = Math.min(editor.paragraph, fragment.length - 1);
                const text = (fragment.get(index) as Y.XmlElement).get(0) as Y.XmlText;
                const dice = next();
                if (dice < 0.01) {
                    fragment.insert(index + 1, [paragraph('')]);
                    editor.paragraph = index + 1;
                } else if (dice < 0.06 && text.length > 0) {
                    text.delete(text.length - 1, 1);
                } else {
                    text.insert(text.length, dice < 0.2 ? ' ' : String.fromCharCode(97 + Math.floor(next() * 26)));
                }
                characters++;
            }
            if (editor.pending.length > 0) {
                // One push in flight: everything typed since the last push goes in one update.
                const push = Y.mergeUpdates(editor.pending.splice(0));
                log.push(push);
                pushes++;
                bytes += push.length;
                largest = Math.max(largest, push.length);
            }
        }
    }

    return { log, pushes, bytes, largest, characters };
}
