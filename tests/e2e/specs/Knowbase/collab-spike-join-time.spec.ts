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

// P0.3 spike, capacity: time a real browser needs to join a room that holds a long session.
// The log comes from the same model as the other capacity measurements. Timings are reported
// as annotations and printed; only the equality of the two ways of joining is asserted.
// Merging the updates with Y.mergeUpdates() before applying them was measured too and is not an option:
// 157 s for the 4-hour session (CollabSpikeCapacity.spec.js).

import { expect, test } from "../../fixtures/glpi_fixture";
import { KnowbaseItemPage } from "../../pages/KnowbaseItemPage";
import { Profiles } from "../../utils/Profiles";
import { simulateSession } from "../../utils/CollabCapacityModel";

const SCENARIOS = [
    { label: 'small article, 1 hour, steady typing', hours: 1, article_size: 2_000 },
    { label: 'small article, 4 hours, steady typing', hours: 4, article_size: 2_000 },
    { label: 'large article (200 KB), 1 hour, steady typing', hours: 1, article_size: 200_000 },
    { label: 'large article (200 KB), 4 hours, steady typing', hours: 4, article_size: 200_000 },
];

for (const scenario of SCENARIOS) {
    test(`Join time: ${scenario.label}`, async ({ page, profile, api }) => {
        test.setTimeout(600_000);
        const session = simulateSession({ editors: 5, activity: 0.25, speed: 4, push_interval: 0.25, seed: 7, ...scenario });
        const log = session.log.map((update) => Buffer.from(update).toString('base64'));

        await profile.set(Profiles.SuperAdmin);
        const kb = new KnowbaseItemPage(page);
        await page.addInitScript(() => {
            const win = window as any;
            win.GLPI_KB_COLLAB_SPIKE = () => {
                win.__collabDoc = new win.Yjs.Doc();
                return win.__collabDoc;
            };
        });

        const join = async (in_one_transaction: boolean): Promise<{ ms: number, text_length: number }> => {
            await kb.goto(await api.knowbase.createArticle({ name: `Join time ${scenario.label}` }));
            await kb.editor.enterEditMode();
            return page.evaluate(async ({ encoded, merge }) => {
                const win = window as any;
                const updates = encoded.map((item: string) => Uint8Array.from(atob(item), (char) => char.charCodeAt(0)));
                const start = performance.now();
                if (merge) {
                    // One Yjs transaction: the editor is updated once, at the end.
                    win.__collabDoc.transact(() => {
                        for (const update of updates) {
                            win.Yjs.applyUpdate(win.__collabDoc, update, 'remote');
                        }
                    }, 'remote');
                } else {
                    for (const update of updates) {
                        win.Yjs.applyUpdate(win.__collabDoc, update, 'remote');
                    }
                }
                // Wait for the editor to have painted the result.
                await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                return {
                    ms: Math.round(performance.now() - start),
                    text_length: (document.querySelector('.ProseMirror') as HTMLElement).innerText.length,
                };
            }, { encoded: log, merge: in_one_transaction });
        };

        const merged = await join(true);
        // Applying one by one makes the editor redraw at every update: only measured on the short sessions.
        const one_by_one = scenario.hours === 1 ? await join(false) : null;

        const report = JSON.stringify({
            scenario: scenario.label,
            rows: log.length,
            stored_kb: Math.round(session.bytes / 1024),
            join_ms_one_transaction: merged.ms,
            join_ms_one_by_one: one_by_one?.ms ?? null,
        });
        test.info().annotations.push({ type: 'join time', description: report });
        console.log(`JOINTIME ${report}`);
        expect(merged.text_length).toBeGreaterThan(scenario.article_size / 2);
        if (one_by_one !== null) {
            expect(one_by_one.text_length).toBe(merged.text_length);
        }
    });
}
