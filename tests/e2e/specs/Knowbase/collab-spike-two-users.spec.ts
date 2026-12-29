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

// P0.6 spike: the two-user browser fixture. Two isolated browser contexts, two distinct users
// logged in through the real login page, the same article in edit mode. The test plays the relay.
// It proves that this environment is reproducible, locally and in CI; it adds no behaviour check
// to those of P0.2.

import { Browser, Page, expect, test } from "../../fixtures/glpi_fixture";
import { KnowbaseItemPage } from "../../pages/KnowbaseItemPage";
import { Profiles } from "../../utils/Profiles";
import { Config } from "../../utils/Config";
import { a11yScan } from "../../utils/Accessibility";

type Editor = { page: Page, kb: KnowbaseItemPage };

async function secondUser(browser: Browser, login: string, password: string): Promise<Page>
{
    // No storage state: nothing is shared with the first user's context.
    const context = await browser.newContext({ storageState: undefined, baseURL: Config.getBaseUrl() });
    const page = await context.newPage();
    await page.goto('/');
    await page.locator('#login_name').fill(login);
    await page.locator('#login_password').fill(password);
    await page.locator('button[name="submit"]').click();
    await expect(page.locator('#login_name')).toHaveCount(0);
    return page;
}

async function join(page: Page, article_id: number, editors: Editor[], log: string[]): Promise<Editor>
{
    const editor = { page, kb: new KnowbaseItemPage(page) };
    await page.exposeFunction('__collabSend', async (update: string) => {
        log.push(update);
        for (const other of editors) {
            if (other !== editor) {
                await deliver(other, update);
            }
        }
    });
    await page.addInitScript(() => {
        const win = window as any;
        win.GLPI_KB_COLLAB_SPIKE = () => {
            const doc = new win.Yjs.Doc();
            win.__collabDoc = doc;
            doc.on('update', (update: Uint8Array, origin: unknown) => {
                if (origin !== 'remote') {
                    win.__collabSend(btoa(String.fromCharCode(...update)));
                }
            });
            return doc;
        };
    });
    await editor.kb.goto(article_id);
    await editor.kb.editor.enterEditMode();
    for (const update of [...log]) {
        await deliver(editor, update);
    }
    editors.push(editor);
    return editor;
}

async function deliver(editor: Editor, update: string): Promise<void>
{
    await editor.page.evaluate((encoded) => {
        const win = window as any;
        win.Yjs.applyUpdate(win.__collabDoc, Uint8Array.from(atob(encoded), (char) => char.charCodeAt(0)), 'remote');
    }, update);
}

const html = (editor: Editor): Promise<string> => editor.kb.editor.getEditor().evaluate((element) => (element as any).editor.getHTML());

test('Two distinct users edit the same article from two isolated browser contexts', async ({ page, browser, profile, api }) => {
    await profile.set(Profiles.SuperAdmin);
    const article_id = await api.knowbase.createArticle({ name: 'Two-user fixture' });

    const other_page = await secondUser(browser, 'glpi', 'glpi');
    try {
        // Two sessions, not one.
        const session = async (target: Page): Promise<string | undefined> => (await target.context().cookies())
            .find((cookie) => cookie.name.startsWith('glpi_') && !cookie.name.endsWith('_rememberme'))?.value;
        expect(await session(page)).toBeDefined();
        expect(await session(other_page)).toBeDefined();
        expect(await session(other_page)).not.toBe(await session(page));

        const editors: Editor[] = [];
        const log: string[] = [];
        const first = await join(page, article_id, editors, log);
        await first.kb.editor.getEditor().evaluate((element) => (element as any).editor.commands.setContent('<p>Written by the first user</p>'));
        const second = await join(other_page, article_id, editors, log);
        await expect.poll(() => html(second)).toBe('<p>Written by the first user</p>');

        await second.kb.editor.getEditor().evaluate((element) => (element as any).editor.commands.insertContentAt(1, 'Second user: '));
        await expect.poll(() => html(first)).toBe('<p>Second user: Written by the first user</p>');
        expect(await html(second)).toBe(await html(first));

        // The accessibility check every new collaboration component will go through.
        // Today's editor already fails one rule: its text area has no accessible name.
        const results = await a11yScan(other_page).include('.ProseMirror').analyze();
        expect(results.violations.map((violation) => violation.id)).toEqual(['aria-input-field-name']);
    } finally {
        await other_page.context().close();
    }
});
