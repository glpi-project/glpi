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

// P0.2 spike, stage 1. These tests record how the current editor code behaves on a shared
// document. Several of them assert a defect on purpose: they must be rewritten, not "fixed",
// when the collaboration feature is built.

import {
    Y,
    createEditor,
    createRoom,
    createAttacker,
    deliver,
    positionOf,
    recordSteps,
    flush,
    sharedPosition,
    relayLive,
    getResolvedCommentAnchors,
    trackPosition,
} from './harness.js';

const ARTICLE = '<p>First paragraph.</p><p>Hello brave new world, hello again.</p><p>Last one.</p>';

describe('Knowbase collaboration spike (P0.2)', () => {
    describe('E3/E4 positions across a remote change', () => {
        test('a remote change replaces every block it touches, whole', () => {
            const room = createRoom(ARTICLE);
            const records = recordSteps(room.b);

            room.a.commands.insertContentAt(positionOf(room.a, 'brave'), 'X');
            room.sync();

            // One typed character arrives as the replacement of the whole second paragraph.
            const second_paragraph_start = positionOf(room.b, 'Hello') - 1;
            expect(records).toHaveLength(1);
            expect(records[0].steps).toEqual([
                { from: second_paragraph_start, to: second_paragraph_start + 37, inserted: 38 },
            ]);
        });

        test('trackPosition survives a remote change in another block', () => {
            const room = createRoom(ARTICLE);
            const tracked = trackPosition(room.b, positionOf(room.b, 'world'));

            room.a.commands.insertContentAt(positionOf(room.a, 'First'), 'XX ');
            room.sync();

            expect(tracked.pos).toBe(positionOf(room.b, 'world'));
            expect(tracked.deleted).toBe(false);
        });

        test('trackPosition is lost by a remote change in the same block', () => {
            const room = createRoom(ARTICLE);
            const tracked = trackPosition(room.b, positionOf(room.b, 'world'));

            room.a.commands.insertContentAt(positionOf(room.a, 'brave'), 'XX ');
            room.sync();

            expect(tracked.pos).not.toBe(positionOf(room.b, 'world'));
            expect(tracked.deleted).toBe(true);
        });

        test('a position expressed against the shared document survives the same change', () => {
            const room = createRoom(ARTICLE);
            const shared = sharedPosition(room.b, positionOf(room.b, 'world'));

            room.a.commands.insertContentAt(positionOf(room.a, 'brave'), 'XX ');
            room.sync();

            expect(shared.pos).toBe(positionOf(room.b, 'world'));
        });

        test('the text cursor of the receiving editor stays on its word', () => {
            const room = createRoom(ARTICLE);
            room.b.commands.setTextSelection(positionOf(room.b, 'again'));

            room.a.commands.insertContentAt(positionOf(room.a, 'brave'), 'XX ');
            room.sync();

            expect(room.b.state.selection.from).toBe(positionOf(room.b, 'again'));
        });

        test('a comment highlight is found again by its quote after a remote change in its block', () => {
            const anchor = { id: 7, prefix: 'Hello ', exact: 'brave new', suffix: ' world', occurrence: 0 };
            const room = createRoom(ARTICLE, {}, { anchors: [anchor] });

            room.a.commands.insertContentAt(positionOf(room.a, 'new'), 'very ');
            room.sync();

            expect(getResolvedCommentAnchors(room.b.state)).toEqual([{ id: '7', text: 'brave very new' }]);
        });

        test('with repeated text, the same change moves the highlight when remote but not when local', () => {
            const html = '<p>beta alpha beta alpha beta alpha beta</p>';
            // The second "alpha".
            const anchor = { id: 7, prefix: 'beta ', exact: 'alpha', suffix: ' beta', occurrence: 1 };
            const highlightStart = (editor) => {
                const element = editor.view.dom.querySelector('.kb-comment-highlight');
                return editor.view.posAtDOM(element.firstChild, 0);
            };

            const local = createEditor({ content: html, anchors: [anchor] });
            local.commands.insertContentAt(1, 'beta alpha ');
            // "beta alpha beta alpha beta [alpha] beta alpha beta": still the same word.
            expect(highlightStart(local)).toBe(1 + 'beta alpha beta alpha beta '.length);

            const room = createRoom(html, {}, { anchors: [anchor] });
            room.a.commands.insertContentAt(1, 'beta alpha ');
            room.sync();
            // The highlight is searched again and lands one "alpha" too early.
            expect(highlightStart(room.b)).toBe(1 + 'beta alpha beta '.length);
        });
    });

    describe('E11 editors with different schemas', () => {
        test('an editor that does not know a node deletes it for everyone, just by receiving it', () => {
            const room = createRoom('<p>Intro</p>', {}, { without: ['notice'] });
            room.a.commands.insertContentAt(
                room.a.state.doc.content.size,
                '<div class="kb-notice kb-notice-warning"><p>Careful</p></div><p>End</p>'
            );
            expect(room.a.getHTML()).toContain('Careful');

            // B types nothing: it only receives, and its answer is delivered back.
            room.sync();

            expect(room.b.getHTML()).toBe('<p>Intro</p><p>End</p>');
            expect(room.a.getHTML()).toBe('<p>Intro</p><p>End</p>');
        });
    });

    describe('E7 hostile notice type', () => {
        test('an unknown notice type throws in every receiving editor and leaves its display stale', () => {
            const room = createRoom('<p>Intro</p>');
            const attacker = createAttacker(room.doc_a);
            attacker.appendElement('notice', { type: 'evil' }, [attacker.paragraph('boom')]);

            expect(() => deliver(attacker.doc, room.doc_a)).toThrow(TypeError);
            expect(() => deliver(attacker.doc, room.doc_b)).toThrow(TypeError);

            // The document holds the notice, the screen does not show it.
            expect(room.a.getHTML()).toContain('kb-notice-evil');
            expect(room.a.view.dom.textContent).not.toContain('boom');

            // Every later change throws again, typing included.
            expect(() => room.a.commands.insertContentAt(1, 'again ')).toThrow(TypeError);
        });
    });

    describe('E6/E8/E9 hostile attributes', () => {
        const receive = (build) => {
            const room = createRoom('<p>Intro</p>');
            const attacker = createAttacker(room.doc_a);
            build(attacker);
            deliver(attacker.doc, room.doc_a);
            return room.a;
        };

        test('E6 video: the preview refuses invalid values, the HTML to save carries them', () => {
            const editor = receive((attacker) => {
                attacker.appendElement('videoEmbed', { provider: 'evil', videoId: '"><script>alert(1)</script>' });
                attacker.appendElement('videoEmbed', { provider: 'youtube', videoId: '../../evil?x=' });
                attacker.appendElement('videoEmbed', { provider: 'video', src: 'javascript:alert(1)' });
            });

            expect(editor.view.dom.querySelectorAll('iframe, video, script')).toHaveLength(0);
            expect(editor.view.dom.querySelectorAll('.video-embed-edit-placeholder')).toHaveLength(3);

            const html = editor.getHTML();
            expect(html).toContain('data-video-provider="evil"');
            expect(html).toContain('data-video-id="../../evil?x="');
            expect(html).toContain('data-video-src="javascript:alert(1)"');
            expect(html).not.toContain('<script');
        });

        test('E6/E8 an external video or image is displayed, so loaded, as soon as it is received', () => {
            const editor = receive((attacker) => {
                attacker.appendElement('videoEmbed', { provider: 'video', src: 'https://evil.example/x.mp4' });
                attacker.appendElement('image', { src: 'https://evil.example/track.gif', onerror: 'alert(1)' });
            });

            expect(editor.view.dom.querySelector('video').getAttribute('src')).toBe('https://evil.example/x.mp4');
            const image = editor.view.dom.querySelector('img');
            expect(image.getAttribute('src')).toBe('https://evil.example/track.gif');
            expect(image.hasAttribute('onerror')).toBe(false);
        });

        test('E9 link: a hostile address is neither displayed nor serialized, but stays in the document', () => {
            const editor = receive((attacker) => {
                attacker.appendMarkedText('click me', { link: { href: 'javascript:alert(1)', onclick: 'alert(1)' } });
            });

            const link = editor.view.dom.querySelector('a');
            expect(link.getAttribute('href')).toBe('');
            expect(link.hasAttribute('onclick')).toBe(false);
            expect(editor.getHTML()).toContain('<a rel="noopener noreferrer" href="">click me</a>');
            expect(JSON.stringify(editor.getJSON())).toContain('javascript:alert(1)');
        });

        test('unknown nodes and attributes are dropped', () => {
            const editor = receive((attacker) => {
                attacker.appendElement('script', {}, []);
                attacker.appendElement('paragraph', { onclick: 'alert(1)', style: 'position:fixed' }, []);
            });

            expect(editor.getHTML()).toBe('<p>Intro</p><p></p>');
            expect(editor.view.dom.querySelector('[onclick], [style], script')).toBeNull();
        });
    });

    describe('E5 pasted base64 image', () => {
        const paste = async (live) => {
            const uploads = { a: 0, b: 0 };
            const uploader = (who) => async () => {
                uploads[who]++;
                await flush(5);
                return `/front/document.send.php?docid=${who}`;
            };
            const room = createRoom('<p>Intro</p>', { uploadHandler: uploader('a') }, { uploadHandler: uploader('b') });
            const sent = live ? relayLive(room.doc_a, room.doc_b) : [];
            const errors = [];
            const on_error = (error) => errors.push(error.message);
            process.on('uncaughtException', on_error);

            room.a.commands.insertContentAt(room.a.state.doc.content.size, {
                type: 'image',
                attrs: { src: 'data:image/png;base64,iVBORw0KGgo=' },
            });
            await flush(30);
            room.sync();
            await flush(30);
            room.sync();
            process.off('uncaughtException', on_error);

            return { room, uploads, sent, errors };
        };

        test('relayed change by change: the raw image and the placeholders are sent, both editors upload', async () => {
            const { room, uploads, sent } = await paste(true);

            expect(sent.some((state) => state.includes('data:image/png'))).toBe(true);
            expect(sent.some((state) => state.includes('about:uploading-'))).toBe(true);
            expect(uploads).toEqual({ a: 1, b: 1 });
            expect(room.a.getHTML()).toBe(room.b.getHTML());
        });

        test('relayed after the upload: one upload only', async () => {
            const { room, uploads } = await paste(false);

            expect(uploads).toEqual({ a: 1, b: 0 });
            expect(room.b.getHTML()).toContain('/front/document.send.php?docid=a');
        });
    });

    describe('E1 undo', () => {
        const typeBoth = (options) => {
            const room = createRoom('<p>Intro</p>', options, options);
            room.b.commands.insertContentAt(1, 'B1 ');
            room.a.commands.insertContentAt(room.a.state.doc.content.size - 1, ' A1');
            room.sync();
            room.b.commands.undo();
            room.sync();
            return room;
        };

        test('with the shared undo, an editor undoes its own typing only', () => {
            const room = typeBoth({});
            expect(room.a.getHTML()).toBe('<p>Intro A1</p>');
            expect(room.b.getHTML()).toBe('<p>Intro A1</p>');
        });

        test('with the current StarterKit setting, undo does nothing', () => {
            const room = typeBoth({ keepLocalHistory: true });
            expect(room.b.getHTML()).toBe('<p>B1 Intro A1</p>');
        });
    });

    describe('E2 content replacement and seeding', () => {
        test('setContent on one editor replaces the article for everyone', () => {
            const room = createRoom('<p>Intro</p>');
            room.a.commands.insertContentAt(1, 'Work of A. ');
            room.sync();

            room.b.commands.setContent('<p>Replaced by B</p>');
            room.sync();

            expect(room.a.getHTML()).toBe('<p>Replaced by B</p>');
        });

        test('the `content` option is ignored on a shared document', () => {
            const editor = createEditor({ ydoc: new Y.Doc(), content: '<p>Saved article</p>' });
            expect(editor.getHTML()).toBe('<p></p>');
        });

        test('two editors seeding the same article produce it twice', () => {
            const doc_a = new Y.Doc();
            const doc_b = new Y.Doc();
            const a = createEditor({ ydoc: doc_a });
            const b = createEditor({ ydoc: doc_b });
            a.commands.setContent('<p>Saved article</p>');
            b.commands.setContent('<p>Saved article</p>');

            deliver(doc_a, doc_b);
            deliver(doc_b, doc_a);

            expect(a.getHTML()).toBe('<p>Saved article</p><p>Saved article</p>');
            expect(b.getHTML()).toBe(a.getHTML());
        });
    });

    describe('E10 change notification', () => {
        test('onUpdate fires when the shared content is first displayed and on every remote change', () => {
            const calls = [];
            const room = createRoom('<p>Intro</p>', {}, { onUpdate: (html) => calls.push(html) });
            expect(calls).toEqual(['<p>Intro</p>']);

            room.a.commands.insertContentAt(1, 'A1 ');
            room.sync();

            expect(calls).toEqual(['<p>Intro</p>', '<p>A1 Intro</p>']);
        });
    });
});
