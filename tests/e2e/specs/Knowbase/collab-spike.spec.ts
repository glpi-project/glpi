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

// P0.2 spike, stage 2: two real browser pages on the same article. The test plays the relay:
// it receives every update a page produces, keeps them in order and delivers them to the
// other page. It also plays a hostile participant that writes straight into the shared document.
// Both pages share one session: authentication is the subject of P0.4, not of this spike.

import * as Y from 'yjs';
import { BrowserContext, Page, expect, test } from "../../fixtures/glpi_fixture";
import { KnowbaseItemPage } from "../../pages/KnowbaseItemPage";
import { Api } from "../../utils/Api";
import { ProfileSwitcher } from "../../utils/ProfileSwitcher";
import { Profiles } from "../../utils/Profiles";
import { getWorkerEntityId } from "../../utils/WorkerEntities";

const ORIGINAL = '<p>Original text</p>';
const EVIL_ORIGIN = 'https://evil.example';

type Participant = {
    page: Page,
    kb: KnowbaseItemPage,
    errors: string[],
    violations: string[],
    evil_requests: string[],
};

class Room
{
    /** Every update, in the order the relay received it. */
    public readonly log: string[] = [];
    /** What a server-side copy of the room would hold. */
    public readonly replica = new Y.Doc();
    private readonly participants: Participant[] = [];

    public constructor(private readonly context: BrowserContext, private readonly article_id: number) {}

    public async join(): Promise<Participant>
    {
        const page = await this.context.newPage();
        const participant: Participant = { page, kb: new KnowbaseItemPage(page), errors: [], violations: [], evil_requests: [] };

        page.on('pageerror', (error) => participant.errors.push(error.message));
        page.on('console', (message) => {
            if (message.text().includes('Content Security Policy')) {
                participant.violations.push(message.text());
            }
        });
        await page.route(`${EVIL_ORIGIN}/**`, (route) => {
            participant.evil_requests.push(route.request().url());
            return route.fulfill({ status: 200, contentType: 'image/gif', body: '' });
        });

        await page.exposeFunction('__collabSend', (update: string) => this.receive(update, participant));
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

        await participant.kb.goto(this.article_id);
        await participant.kb.editor.enterEditMode();

        // A joining editor first receives the whole log.
        for (const update of this.log) {
            await this.deliver(update, participant);
        }
        this.participants.push(participant);
        return participant;
    }

    /** The first editor writes the saved article into the empty shared document. */
    public async seed(participant: Participant, html: string): Promise<void>
    {
        await participant.kb.editor.getEditor().evaluate(
            (element, content) => (element as any).editor.commands.setContent(content),
            html
        );
    }

    /** Sends what a hostile participant wrote straight into the shared document. */
    public async attack(build: (fragment: Y.XmlFragment) => void): Promise<void>
    {
        const attacker = new Y.Doc();
        Y.applyUpdate(attacker, Y.encodeStateAsUpdate(this.replica));
        const before = Y.encodeStateVector(attacker);
        build(attacker.getXmlFragment('default'));
        await this.receive(Buffer.from(Y.encodeStateAsUpdate(attacker, before)).toString('base64'), null);
    }

    private async receive(update: string, sender: Participant | null): Promise<void>
    {
        this.log.push(update);
        Y.applyUpdate(this.replica, Buffer.from(update, 'base64'));
        for (const participant of this.participants) {
            if (participant !== sender) {
                await this.deliver(update, participant);
            }
        }
    }

    private async deliver(update: string, participant: Participant): Promise<void>
    {
        await participant.page.evaluate((encoded) => {
            const win = window as any;
            const bytes = Uint8Array.from(atob(encoded), (char) => char.charCodeAt(0));
            try {
                win.Yjs.applyUpdate(win.__collabDoc, bytes, 'remote');
            } catch (error) {
                // Reported like an uncaught error of the page, which is what a real relay client would produce.
                setTimeout(() => {
                    throw error;
                });
            }
        }, update);
    }
}

function element(name: string, attrs: Record<string, string> = {}, text: string | null = null): Y.XmlElement
{
    const node = new Y.XmlElement(name);
    for (const [key, value] of Object.entries(attrs)) {
        node.setAttribute(key, value);
    }
    if (text !== null) {
        node.insert(0, [new Y.XmlText(text)]);
    }
    return node;
}

async function openRoom(
    context: BrowserContext,
    profile: ProfileSwitcher,
    api: Api,
    name: string,
): Promise<{ room: Room, a: Participant, b: Participant, id: number }> {
    await profile.set(Profiles.SuperAdmin);
    const id = await api.createItem('KnowbaseItem', {
        name,
        entities_id: getWorkerEntityId(),
        answer: ORIGINAL,
    });
    const room = new Room(context, id);
    const a = await room.join();
    await room.seed(a, ORIGINAL);
    const b = await room.join();
    await expect(b.kb.editor.getEditor()).toHaveText('Original text');
    return { room, a, b, id };
}

test.describe('Knowledge Base collaboration spike (P0.2)', () => {
    test('Two pages edit the same article, undo their own typing and save', async ({ context, profile, api }) => {
        const { a, b } = await openRoom(context, profile, api, 'Collab spike editing');
        const editor_a = a.kb.editor.getEditor();
        const editor_b = b.kb.editor.getEditor();

        await editor_a.press('Control+End');
        await a.kb.editor.typeText(' from A');
        await expect(editor_b).toHaveText('Original text from A');

        await editor_b.press('Control+Home');
        await b.kb.editor.typeText('B says: ');
        await expect(editor_a).toHaveText('B says: Original text from A');

        await a.kb.editor.typeText(' again');
        await expect(editor_b).toHaveText('B says: Original text from A again');

        // B's undo removes B's typing and leaves A's.
        await editor_b.press('Control+z');
        await expect(editor_b).toHaveText('Original text from A again');
        await expect(editor_a).toHaveText('Original text from A again');

        await a.kb.editor.save();
        await a.page.reload();
        await expect(a.kb.article).toContainText('Original text from A again');

        expect(a.errors).toEqual([]);
        expect(b.errors).toEqual([]);
        expect(a.violations).toEqual([]);
    });

    test('An external image or video sent by a participant is requested by the other browsers at once', async ({ context, profile, api }) => {
        const { room, a, b } = await openRoom(context, profile, api, 'Collab spike external media');

        await room.attack((fragment) => fragment.push([
            element('image', { src: `${EVIL_ORIGIN}/track.gif`, alt: 'tracker', onerror: 'window.__xss = 1' }),
            element('videoEmbed', { provider: 'video', src: `${EVIL_ORIGIN}/track.mp4` }),
        ]));

        await expect(b.kb.editor.getImage('tracker')).toBeAttached();
        await expect.poll(() => b.evil_requests).toContain(`${EVIL_ORIGIN}/track.gif`);
        await expect.poll(() => a.evil_requests).toContain(`${EVIL_ORIGIN}/track.gif`);
        await expect.poll(() => b.evil_requests).toContain(`${EVIL_ORIGIN}/track.mp4`);

        expect(await b.page.evaluate(() => (window as any).__xss)).toBeUndefined();
        expect(b.violations).toEqual([]);
    });

    test('A hostile link is displayed without its address and saved without it', async ({ context, profile, api }) => {
        const { room, b } = await openRoom(context, profile, api, 'Collab spike hostile link');

        await room.attack((fragment) => {
            const text = new Y.XmlText();
            text.insert(0, 'click me', { link: { href: 'javascript:window.__xss = 1' } });
            const paragraph = new Y.XmlElement('paragraph');
            paragraph.insert(0, [text]);
            fragment.push([paragraph]);
        });

        const link = b.kb.editor.getEditor().getByRole('link', { name: 'click me' });
        await expect(link).toHaveAttribute('href', '');

        await b.kb.editor.save();
        await b.page.reload();
        await expect(b.kb.article).toContainText('click me');
        await expect(b.kb.article.getByRole('link', { name: 'click me' })).toHaveCount(0);
        expect(await b.page.evaluate(() => (window as any).__xss)).toBeUndefined();
    });

    test('An unknown notice type breaks the editor of every participant', async ({ context, profile, api }) => {
        const { room, a, b } = await openRoom(context, profile, api, 'Collab spike hostile notice');

        await room.attack((fragment) => {
            const notice = element('notice', { type: 'evil' });
            notice.insert(0, [element('paragraph', {}, 'boom')]);
            fragment.push([notice]);
        });

        await expect.poll(() => a.errors.length).toBeGreaterThan(0);
        await expect.poll(() => b.errors.length).toBeGreaterThan(0);
        expect(b.errors[0]).toContain("reading 'label'");

        // The notice is in the document but not on screen.
        const html = (participant: Participant) => participant.kb.editor.getEditor().evaluate(
            (element) => (element as any).editor.getHTML()
        );
        expect(await html(b)).toContain('kb-notice-evil');
        await expect(b.kb.editor.getEditor()).not.toContainText('boom');

        // From then on B sees what it types, but the editor no longer records it and nobody receives it.
        await b.kb.editor.getEditor().press('Control+Home');
        await b.kb.editor.typeText('lost');
        await expect(b.kb.editor.getEditor()).toContainText('lostOriginal text');
        expect(await html(b)).not.toContain('lost');
        expect(await html(a)).not.toContain('lost');
    });

    test('Hostile video attributes reach the server on save and are not rendered', async ({ context, profile, api }) => {
        const { room, b, id } = await openRoom(context, profile, api, 'Collab spike hostile video');

        await room.attack((fragment) => fragment.push([
            element('videoEmbed', { provider: 'evil', videoId: '"><img src=x onerror="window.__xss = 1">' }),
            element('videoEmbed', { provider: 'youtube', videoId: '../../embed/evil?autoplay=1&x=' }),
            element('videoEmbed', { provider: 'video', src: 'javascript:window.__xss = 1' }),
        ]));

        const editor = b.kb.editor.getEditor();
        await expect(editor.getByRole('figure')).toHaveCount(3);
        // eslint-disable-next-line playwright/no-raw-locators
        await expect(editor.locator('iframe, video')).toHaveCount(0);

        await b.kb.editor.save();
        const stored = (await api.getItem('KnowbaseItem', id)).answer as string;
        // Stored as received: only the renderer stands between these values and the reader.
        expect(stored).toContain('data-video-provider="evil"');
        expect(stored).toContain('data-video-src="javascript:');

        await b.page.reload();
        await expect(b.kb.article).toContainText('Original text');
        // eslint-disable-next-line playwright/no-raw-locators
        await expect(b.kb.article.locator('iframe, video')).toHaveCount(0);
        expect(await b.page.evaluate(() => (window as any).__xss)).toBeUndefined();
        expect(b.errors).toEqual([]);
    });

    test('A base64 image inserted while two pages are connected is uploaded by both', async ({ context, profile, api }) => {
        const { a, b } = await openRoom(context, profile, api, 'Collab spike base64 image');
        const uploads = { a: 0, b: 0 };
        a.page.on('request', (request) => uploads.a += Number(request.url().includes('/UploadInlineImage')));
        b.page.on('request', (request) => uploads.b += Number(request.url().includes('/UploadInlineImage')));

        const png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
        await a.kb.editor.getEditor().evaluate(
            (element, src) => (element as any).editor.commands.insertContent({ type: 'image', attrs: { src, alt: 'pasted' } }),
            png
        );

        await expect.poll(() => uploads.a).toBe(1);
        await expect.poll(() => uploads.b).toBe(1);
        await expect(a.kb.editor.getImage('pasted')).toHaveAttribute('src', /document\.send\.php/);
        await expect(b.kb.editor.getImage('pasted')).toHaveAttribute('src', /document\.send\.php/);

        // Both end with one image, and one of the two uploaded documents is left unused.
        await expect(a.kb.editor.getEditor().getByRole('img')).toHaveCount(1);
        await expect(b.kb.editor.getEditor().getByRole('img')).toHaveCount(1);
    });
});
