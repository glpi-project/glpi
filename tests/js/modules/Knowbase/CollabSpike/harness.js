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

// P0.2 spike harness: the real knowledge base editor extensions bound to a shared Yjs document.
// The globals mirror lib/bundles/tiptap.js, which the editor modules expect.

import * as TiptapCore from '@tiptap/core';
import { StarterKit } from '@tiptap/starter-kit';
import { Image } from '@tiptap/extension-image';
import { TableKit } from '@tiptap/extension-table';
import { Collaboration } from '@tiptap/extension-collaboration';
import * as TiptapPMState from '@tiptap/pm/state';
import * as TiptapPMView from '@tiptap/pm/view';
import * as TiptapPMTables from '@tiptap/pm/tables';
import * as Y from 'yjs';
import { ySyncPluginKey, absolutePositionToRelativePosition, relativePositionToAbsolutePosition } from '@tiptap/y-tiptap';

window.TiptapCore = TiptapCore;
window.TiptapStarterKit = StarterKit;
window.TiptapImage = Image;
window.TableKit = TableKit;
window.TiptapPMState = TiptapPMState;
window.TiptapPMView = TiptapPMView;
window.TiptapPMTables = TiptapPMTables;

const { ResizableImage } = await import('/js/modules/TipTap/ResizableImageExtension.js');
const { Base64ImageHandler } = await import('/js/modules/TipTap/Base64ImageHandlerExtension.js');
const { VideoEmbed } = await import('/js/modules/TipTap/VideoEmbedExtension.js');
const { Notice } = await import('/js/modules/TipTap/NoticeExtension.js');
const { MermaidBlock } = await import('/js/modules/TipTap/MermaidBlockExtension.js');
const { HeadingAnchors } = await import('/js/modules/TipTap/HeadingAnchorsExtension.js');
const { CommentHighlight, getResolvedCommentAnchors } = await import('/js/modules/TipTap/CommentHighlightExtension.js');
const { trackPosition } = await import('/js/modules/TipTap/TrackPosition.js');

const FIELD = 'default';

/**
 * Same extension list as KnowbaseEditor, minus the pointer-only UI (bubble menu, slash menu,
 * table grips, placeholder, file drop), plus the collaboration binding when `ydoc` is given.
 *
 * @param {object} options
 * @param {Y.Doc|null} options.ydoc
 * @param {string} options.content
 * @param {Array} options.anchors
 * @param {Function|null} options.uploadHandler
 * @param {string[]} options.without Names of the editor's own nodes to leave out (schema mismatch).
 * @param {boolean} options.keepLocalHistory Keep StarterKit's own undo (the current production setting).
 * @param {Function|null} options.onUpdate
 * @returns {object} Tiptap editor
 */
function createEditor({
    ydoc = null,
    content = undefined,
    anchors = [],
    uploadHandler = null,
    without = [],
    keepLocalHistory = false,
    onUpdate = null,
} = {}) {
    const element = document.createElement('div');
    document.body.appendChild(element);

    const custom_nodes = [VideoEmbed, Notice, MermaidBlock].filter((ext) => !without.includes(ext.name));

    const extensions = [
        StarterKit.configure({
            heading: { levels: [1, 2, 3, 4, 5, 6] },
            link: {
                openOnClick: false,
                HTMLAttributes: { target: null, rel: 'noopener noreferrer' },
            },
            ...(ydoc !== null && !keepLocalHistory ? { undoRedo: false } : {}),
        }),
        ResizableImage.configure({ inline: false, allowBase64: true }),
        TableKit.configure({ table: { resizable: true } }),
        ...custom_nodes,
        CommentHighlight.configure({ anchors }),
        HeadingAnchors,
    ];
    if (uploadHandler !== null) {
        extensions.push(Base64ImageHandler.configure({ uploadHandler }));
    }
    if (ydoc !== null) {
        extensions.push(Collaboration.configure({ document: ydoc, field: FIELD }));
    }

    return new TiptapCore.Editor({
        element,
        extensions,
        content,
        editable: true,
        ...(onUpdate === null ? {} : { onUpdate: ({ editor }) => onUpdate(editor.getHTML()) }),
    });
}

/** Copies everything `from` knows into `to`, as a relay delivering pending updates would. */
function deliver(from, to) {
    Y.applyUpdate(to, Y.encodeStateAsUpdate(from, Y.encodeStateVector(to)), 'remote');
}

/** Delivers pending updates in both directions. */
function sync(...docs) {
    for (const from of docs) {
        for (const to of docs) {
            if (from !== to) {
                deliver(from, to);
            }
        }
    }
}

/**
 * Two editors on the same article, each with its own Yjs document, seeded once from `html`.
 * Nothing is delivered automatically: tests call `sync()` to play the relay.
 */
function createRoom(html, options_a = {}, options_b = {}) {
    const doc_a = new Y.Doc();
    const doc_b = new Y.Doc();

    const a = createEditor({ ...options_a, ydoc: doc_a });
    a.commands.setContent(html);
    deliver(doc_a, doc_b);
    const b = createEditor({ ...options_b, ydoc: doc_b });

    return { a, b, doc_a, doc_b, sync: () => sync(doc_a, doc_b) };
}

/**
 * A participant that has no editor and writes straight into the shared document:
 * what a modified client or a hand-crafted request can send.
 */
function createAttacker(doc) {
    const attacker = new Y.Doc();
    deliver(doc, attacker);
    return {
        doc: attacker,
        fragment: attacker.getXmlFragment(FIELD),
        /** Appends a block element with arbitrary attributes at the end of the article. */
        appendElement(name, attrs = {}, children = []) {
            const element = new Y.XmlElement(name);
            for (const [key, value] of Object.entries(attrs)) {
                element.setAttribute(key, value);
            }
            if (children.length > 0) {
                element.insert(0, children);
            }
            this.fragment.insert(this.fragment.length, [element]);
            return element;
        },
        /** Appends a paragraph whose text carries arbitrary marks. */
        appendMarkedText(text, marks) {
            const node = new Y.XmlText();
            node.insert(0, text, marks);
            return this.appendElement('paragraph', {}, [node]);
        },
        paragraph(text) {
            const node = new Y.XmlText();
            node.insert(0, text);
            const paragraph = new Y.XmlElement('paragraph');
            paragraph.insert(0, [node]);
            return paragraph;
        },
    };
}

/** Position of the first occurrence of `text` in the editor document. */
function positionOf(editor, text) {
    let found = null;
    editor.state.doc.descendants((node, pos) => {
        if (found === null && node.isText && node.text.includes(text)) {
            found = pos + node.text.indexOf(text);
        }
        return found === null;
    });
    if (found === null) {
        throw new Error(`"${text}" not found in the document`);
    }
    return found;
}

/** Describes each step of the transactions an editor receives, to see how remote changes are applied. */
function recordSteps(editor) {
    const records = [];
    editor.on('transaction', ({ transaction }) => {
        if (!transaction.docChanged) {
            return;
        }
        records.push({
            doc_size: transaction.before.content.size,
            steps: transaction.steps.map((step) => ({
                from: step.from,
                to: step.to,
                inserted: step.slice?.size ?? null,
            })),
        });
    });
    return records;
}

const flush = (delay = 0) => new Promise((resolve) => setTimeout(resolve, delay));

/** A position expressed against the shared document instead of the local one. */
function sharedPosition(editor, pos) {
    const { type, binding } = ySyncPluginKey.getState(editor.state);
    const relative = absolutePositionToRelativePosition(pos, type, binding.mapping);
    return {
        get pos() {
            const state = ySyncPluginKey.getState(editor.state);
            return relativePositionToAbsolutePosition(state.doc, state.type, relative, state.binding.mapping);
        },
    };
}

/** Relays every local change to the other document at once, like the resident mode. */
function relayLive(doc_a, doc_b) {
    const sent = [];
    const forward = (from, to) => from.on('update', (update, origin) => {
        if (origin === 'remote') {
            return;
        }
        sent.push(from.getXmlFragment(FIELD).toString());
        Y.applyUpdate(to, update, 'remote');
    });
    forward(doc_a, doc_b);
    forward(doc_b, doc_a);
    return sent;
}

export {
    Y,
    createEditor,
    createRoom,
    createAttacker,
    deliver,
    sync,
    positionOf,
    recordSteps,
    flush,
    sharedPosition,
    relayLive,
    getResolvedCommentAnchors,
    trackPosition,
};
