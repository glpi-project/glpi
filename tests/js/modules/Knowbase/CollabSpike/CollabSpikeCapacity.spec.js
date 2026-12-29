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

// P0.3 spike, capacity: how many rows and bytes does a long session put in a room, and how long
// does a newcomer need to rebuild the document from them? Numbers are printed, not asserted,
// except the two properties the design relies on.

import * as Y from 'yjs';
import { simulateSession } from '../../../../e2e/utils/CollabCapacityModel.ts';

const BASE = { editors: 5, speed: 4, push_interval: 0.25, seed: 7 };
const SCENARIOS = [
    { label: 'small article, 1 hour, light typing (10 % of the time)', hours: 1, article_size: 2_000, activity: 0.1 },
    { label: 'small article, 1 hour, steady typing (25 %)', hours: 1, article_size: 2_000, activity: 0.25 },
    { label: 'small article, 4 hours, steady typing (25 %)', hours: 4, article_size: 2_000, activity: 0.25 },
    { label: 'small article, 1 hour, everyone types all the time', hours: 1, article_size: 2_000, activity: 1 },
    { label: 'large article (200 KB), 1 hour, steady typing (25 %)', hours: 1, article_size: 200_000, activity: 0.25 },
    { label: 'small article, 1 hour, steady typing, one push per second', hours: 1, article_size: 2_000, activity: 0.25, push_interval: 1 },
    { label: 'small article, 4 hours, steady typing, one push per second', hours: 4, article_size: 2_000, activity: 0.25, push_interval: 1 },
];

const time = (callable) => {
    const start = performance.now();
    callable();
    return Math.round(performance.now() - start);
};

describe('Knowbase collaboration spike (P0.3): capacity', () => {
    test.each(SCENARIOS)('$label', (scenario) => {
        let session;
        const simulation_ms = time(() => {
            session = simulateSession({ ...BASE, ...scenario });
        });

        // Three ways of rebuilding the document from the log, without any editor attached.
        const one_by_one = new Y.Doc();
        const join_one_by_one = time(() => session.log.forEach((update) => Y.applyUpdate(one_by_one, update)));
        const in_one_transaction = new Y.Doc();
        const join_one_transaction = time(() => in_one_transaction.transact(
            () => session.log.forEach((update) => Y.applyUpdate(in_one_transaction, update))
        ));
        // Y.mergeUpdates() is far from linear: 2.8 s for 19,000 updates, 157 s for 78,000.
        // It is only measured on the short sessions so that this file stays fast.
        const from_merged = new Y.Doc();
        let merged = null;
        let merge = null;
        if (session.log.length < 25_000) {
            merge = time(() => {
                merged = Y.mergeUpdates(session.log);
            });
            Y.applyUpdate(from_merged, merged);
        }
        const compact = Y.encodeStateAsUpdate(one_by_one);

        // eslint-disable-next-line no-console -- this file exists to report these numbers
        console.log(`CAPACITY ${JSON.stringify({
            scenario: scenario.label,
            rows: session.pushes + 1,
            stored_kb: Math.round(session.bytes / 1024),
            average_push_bytes: Math.round((session.bytes - session.log[0].length) / session.pushes),
            largest_push_bytes: session.largest,
            seed_kb: Math.round(session.log[0].length / 1024),
            characters_typed: session.characters,
            merged_kb: merged === null ? null : Math.round(merged.length / 1024),
            compact_document_kb: Math.round(compact.length / 1024),
            join_ms_one_by_one: join_one_by_one,
            join_ms_one_transaction: join_one_transaction,
            merge_ms: merge,
            simulation_ms,
        })}`);

        const text = one_by_one.getXmlFragment('default').toString();
        expect(in_one_transaction.getXmlFragment('default').toString()).toBe(text);
        if (merged !== null) {
            expect(from_merged.getXmlFragment('default').toString()).toBe(text);
        }
        // The full history costs more than the document it describes.
        expect(session.bytes).toBeGreaterThan(compact.length);
    }, 900_000);
});
