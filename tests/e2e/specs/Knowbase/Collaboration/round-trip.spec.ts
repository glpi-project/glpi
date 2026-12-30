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

import { expect, test } from "../../../fixtures/glpi_fixture";
import { KnowbaseItemPage } from "../../../pages/KnowbaseItemPage";
import { Profiles } from "../../../utils/Profiles";

// An article must survive the trip editor -> server sanitizer -> stored HTML -> editor: the
// server is the only authority for the stored form, so a collaborative save relies on that trip
// being stable. One case per kind of block the editor can produce.
const CORPUS: Record<string, string> = {
    'inline formatting': '<p>Plain <strong>bold</strong> <em>italic</em> <s>strike</s> <code>code</code> <u>underline</u> <strong><em>both</em></strong></p><p>Line one<br>line two</p>',
    'special characters': '<p>a = b &amp; c &lt; d &gt; e "quoted" \'single\' caf\u00e9 \u00a0nbsp \ud83d\ude00 a  two  spaces</p><p>x=1&amp;y=2; 100% {curly} [square] `tick` ~tilde~ #hash</p>',
    'headings and blocks': '<h1>One</h1><h2>Two = 2</h2><h3>Three</h3><h4>Four</h4><h5>Five</h5><h6>Six</h6><blockquote><p>Quote</p><p>Second</p></blockquote><hr><p></p><p>After empty</p>',
    'lists': '<ul><li><p>One</p><ul><li><p>Nested</p><ol><li><p>Deep</p></li></ol></li></ul></li><li><p>Two</p></li></ul><ol start="3"><li><p>Three</p></li><li><p>Four</p><p>Second paragraph</p></li></ol>',
    'code block': '<pre><code class="language-php">&lt;?php\n$a = "b" &amp;&amp; $c;\n    indented();\n</code></pre><pre><code>no language\n\ntwo blank</code></pre>',
    'links': '<p><a href="https://example.org/path?a=1&amp;b=two#frag">query</a> <a href="/front/ticket.form.php?id=1">relative</a> <a href="mailto:a@example.org">mail</a> <a href="https://example.org" target="_blank" title="T">target</a></p>',
    'table': '<table><tbody><tr><th colspan="1" rowspan="1"><p>H1</p></th><th colspan="2" rowspan="1"><p>H2</p></th></tr><tr><td colspan="1" rowspan="2"><p>A</p></td><td colspan="1" rowspan="1"><p><strong>B</strong></p></td><td colspan="1" rowspan="1"><ul><li><p>in cell</p></li></ul></td></tr><tr><td colspan="1" rowspan="1"><p>C</p></td><td colspan="1" rowspan="1"><p></p></td></tr></tbody></table>',
    'images': '<img src="/pics/logos/logo-GLPI-250-black.png" alt="Logo &amp; co" title="A = title" width="120" height="40"><p>between</p><img src="https://example.org/a.png?x=1&amp;y=2" alt="external">',
    'videos': '<div class="video-embed" data-video-provider="youtube" data-video-id="dQw4w9WgXcQ"></div><div class="video-embed" data-video-provider="video" data-video-src="https://example.org/v.mp4"></div>',
    'notices': '<div class="kb-notice kb-notice-info"><div class="kb-notice-content"><p>Info</p></div></div><div class="kb-notice kb-notice-warning"><div class="kb-notice-content"><h3>Title</h3><ul><li><p>item</p></li></ul><pre><code>code = 1</code></pre></div></div><div class="kb-notice kb-notice-danger"><div class="kb-notice-content"><p>Danger</p></div></div><div class="kb-notice kb-notice-success"><div class="kb-notice-content"><p>OK</p></div></div>',
    'mermaid': '<pre><code class="language-mermaid">flowchart TD\n    A[Start = 1] --&gt; B{"x &amp; y"}\n    B --&gt;|yes| C</code></pre><p>after</p>',
};

// Content that does not survive the trip today, because of defects that exist without any
// collaboration. Each case is expected to fail; once its defect is fixed the case fails for
// being green, and moves to the corpus above.
const KNOWN_DEFECTS: Record<string, string> = {
    // The sanitizer drops the `colwidth` attribute.
    'resized table column': '<table><tbody><tr><th colspan="1" rowspan="1" colwidth="120"><p>H1</p></th><th colspan="1" rowspan="1"><p>H2</p></th></tr><tr><td colspan="1" rowspan="1" colwidth="120"><p>A</p></td><td colspan="1" rowspan="1"><p>B</p></td></tr></tbody></table>',
    // The address is read without being decoded, then encoded again.
    'video with a query string': '<div class="video-embed" data-video-provider="video" data-video-src="https://example.org/v.mp4?x=1&amp;y=2"></div>',
};

type Reading = { document: string, stored: string, revisions: number };

for (const [name, html] of Object.entries({ ...CORPUS, ...KNOWN_DEFECTS })) {
    test(`Editor and server round trip: ${name}`, async ({ page, profile, api }) => {
        test.fail(name in KNOWN_DEFECTS, 'Known defect of the editor or of the sanitizer, outside collaboration');

        await profile.set(Profiles.SuperAdmin);
        const kb = new KnowbaseItemPage(page);
        const id = await api.knowbase.createArticle({ name: `Round trip: ${name}` });

        const read = async (): Promise<Reading> => ({
            document: await kb.editor.getEditor().evaluate((element) => JSON.stringify((element as any).editor.getJSON())),
            stored: (await api.getItem('KnowbaseItem', id)).answer as string,
            revisions: (await api.getSubItems('KnowbaseItem', id, 'KnowbaseItem_Revision')).length,
        });
        const reopen = async (): Promise<void> => {
            await kb.goto(id);
            await kb.editor.enterEditMode();
        };

        try {
            await reopen();
            await kb.editor.getEditor().evaluate((element, content) => (element as any).editor.commands.setContent(content), html);
            const typed = await read();
            await kb.editor.save();

            await reopen();
            const first_trip = await read();
            await kb.editor.save();

            await reopen();
            const second_trip = await read();

            // The editor rebuilds the document that was typed.
            expect(first_trip.document).toBe(typed.document);
            // Saving again without any change stores the same HTML and creates no revision.
            expect(second_trip.stored).toBe(first_trip.stored);
            expect(second_trip.revisions).toBe(first_trip.revisions);
            expect(second_trip.document).toBe(first_trip.document);
        } finally {
            await api.purgeItem('KnowbaseItem', id, true);
        }
    });
}
