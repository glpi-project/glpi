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

// P0.2 spike: does an article survive the trip editor -> server sanitizer -> stored HTML ->
// rendered page -> editor? The answer decides what "canonical" can mean for a collaborative save.
// Three cases assert a defect that exists today, outside any collaboration.

import { expect, test } from "../../fixtures/glpi_fixture";
import { KnowbaseItemPage } from "../../pages/KnowbaseItemPage";
import { Profiles } from "../../utils/Profiles";

const CASES: Record<string, string> = {
    'inline formatting': '<p>Plain <strong>bold</strong> <em>italic</em> <s>strike</s> <code>code</code> <u>underline</u> <strong><em>both</em></strong></p><p>Line one<br>line two</p>',
    'special characters': '<p>a = b &amp; c &lt; d &gt; e "quoted" \'single\' caf\u00e9 \u00a0nbsp \ud83d\ude00 a  two  spaces</p><p>x=1&amp;y=2; 100% {curly} [square] `tick` ~tilde~ #hash</p>',
    'headings and blocks': '<h1>One</h1><h2>Two = 2</h2><h3>Three</h3><h4>Four</h4><h5>Five</h5><h6>Six</h6><blockquote><p>Quote</p><p>Second</p></blockquote><hr><p></p><p>After empty</p>',
    'lists': '<ul><li><p>One</p><ul><li><p>Nested</p><ol><li><p>Deep</p></li></ol></li></ul></li><li><p>Two</p></li></ul><ol start="3"><li><p>Three</p></li><li><p>Four</p><p>Second paragraph</p></li></ol>',
    'code block': '<pre><code class="language-php">&lt;?php\n$a = "b" &amp;&amp; $c;\n    indented();\n</code></pre><pre><code>no language\n\ntwo blank</code></pre>',
    'links': '<p><a href="https://example.org/path?a=1&amp;b=two words#frag">query</a> <a href="/front/ticket.form.php?id=1">relative</a> <a href="mailto:a@example.org">mail</a> <a href="https://example.org" target="_blank" title="T">target</a></p>',
    'table': '<table style="min-width: 75px;"><colgroup><col style="width: 120px;"><col style="min-width: 25px;"><col style="min-width: 25px;"></colgroup><tbody><tr><th colspan="1" rowspan="1" colwidth="120"><p>H1</p></th><th colspan="2" rowspan="1"><p>H2</p></th></tr><tr><td colspan="1" rowspan="2"><p>A</p></td><td colspan="1" rowspan="1"><p><strong>B</strong></p></td><td colspan="1" rowspan="1"><ul><li><p>in cell</p></li></ul></td></tr><tr><td colspan="1" rowspan="1"><p>C</p></td><td colspan="1" rowspan="1"><p></p></td></tr></tbody></table>',
    'images': '<img src="/pics/logos/logo-GLPI-250-black.png" alt="Logo &amp; co" title="A = title" width="120" height="40"><p>between</p><img src="https://example.org/a.png?x=1&amp;y=2" alt="external">',
    'videos': '<div class="video-embed" data-video-provider="youtube" data-video-id="dQw4w9WgXcQ"></div><div class="video-embed" data-video-provider="video" data-video-src="https://example.org/v.mp4?x=1&amp;y=2"></div>',
    'notices': '<div class="kb-notice kb-notice-info"><div class="kb-notice-content"><p>Info</p></div></div><div class="kb-notice kb-notice-warning"><div class="kb-notice-content"><h3>Title</h3><ul><li><p>item</p></li></ul><pre><code>code = 1</code></pre></div></div><div class="kb-notice kb-notice-danger"><div class="kb-notice-content"><p>Danger</p></div></div><div class="kb-notice kb-notice-success"><div class="kb-notice-content"><p>OK</p></div></div>',
    'mermaid': '<pre><code class="language-mermaid">flowchart TD\n    A[Start = 1] --&gt; B{"x &amp; y"}\n    B --&gt;|yes| C</code></pre><p>after</p>',
};

const UNSTABLE: Record<string, string> = {
    // The server encodes the space of the address as %20: one change, then stable.
    'links': 'normalised once',
    // The sanitizer drops the `colwidth` attribute: a resized column loses its width on reload.
    'table': 'loses data once',
    // VideoEmbedRenderer reads the address without decoding it, then encodes it again:
    // an address with a query string is corrupted a little more at every save.
    'videos': 'changes at every save',
};

for (const [name, html] of Object.entries(CASES)) {
    test(`Editor and server round trip: ${name}`, async ({ page, profile, api }) => {
        await profile.set(Profiles.SuperAdmin);
        const kb = new KnowbaseItemPage(page);
        const id = await api.knowbase.createArticle({ name: `Canonical ${name}` });
        const read = () => kb.editor.getEditor().evaluate((el) => {
            const editor = (el as any).editor;
            return { json: JSON.stringify(editor.getJSON()), html: editor.getHTML() as string };
        });
        const stored = async () => (await api.getItem('KnowbaseItem', id)).answer as string;
        const revisions = async () => (await api.getSubItems('KnowbaseItem', id, 'KnowbaseItem_Revision')).length;

        await kb.goto(id);
        await kb.editor.enterEditMode();
        await kb.editor.getEditor().evaluate((el, content) => (el as any).editor.commands.setContent(content), html);
        const d0 = await read();
        await kb.editor.save();
        const s1 = await stored();
        const r1 = await revisions();

        await page.reload();
        await kb.editor.enterEditMode();
        const d1 = await read();
        await kb.editor.save();
        const s2 = await stored();
        const r2 = await revisions();

        await page.reload();
        await kb.editor.enterEditMode();
        const d2 = await read();

        const unstable = UNSTABLE[name] ?? null;

        // The stored HTML is almost never the HTML that was sent: the sanitizer rewrites it
        // (`=` becomes `&#61;`, `<br>` becomes `<br />`), so comparing the two texts proves nothing.
        if (name !== 'lists') {
            expect(s1).not.toBe(d0.html);
        }

        // What matters is the document the editor rebuilds from the stored article.
        expect(d1.json === d0.json).toBe(unstable === null);

        // Saving again without any change stores the same HTML and creates no revision,
        // unless the first trip changed the document.
        expect(s2 === s1).toBe(unstable !== 'changes at every save' && unstable !== 'loses data once');
        expect(r2 - r1).toBe(s2 === s1 ? 0 : 1);
        expect(d2.json === d1.json).toBe(unstable !== 'changes at every save');
    });
}
