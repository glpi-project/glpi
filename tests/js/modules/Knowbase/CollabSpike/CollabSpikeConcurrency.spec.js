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

// P0.2 spike, stage 1, second part: one result per kind of content when two editors change it
// at the same time, and reconnection with pending local changes.
// "At the same time" means: both change their copy before any update is delivered.
// Several tests record a loss or a duplication on purpose: they describe the binding as it is.

import { Y, createEditor, createRoom, deliver, positionOf } from './harness.js';

const TABLE = '<table><tbody><tr><th><p>H1</p></th><th><p>H2</p></th></tr><tr><td><p>A1</p></td><td><p>A2</p></td></tr></tbody></table><p>end</p>';
const LIST = '<ul><li><p>one</p></li><li><p>two</p></li><li><p>three</p></li></ul>';

const cursorIn = (editor, text) => editor.commands.setTextSelection(positionOf(editor, text));
const typeBefore = (editor, text, typed) => editor.commands.insertContentAt(positionOf(editor, text), typed);

/** Number of columns of each row. */
const tableShape = (editor) => {
    const rows = [];
    editor.state.doc.descendants((node) => {
        if (node.type.name === 'tableRow') {
            let columns = 0;
            node.forEach((cell) => {
                columns += cell.attrs.colspan;
            });
            rows.push(columns);
        }
    });
    return rows;
};

/** Both editors act on their own copy, then everything is delivered. Returns the common HTML. */
const concurrently = (html, act_a, act_b) => {
    const room = createRoom(html);
    act_a(room.a);
    act_b(room.b);
    room.sync();
    room.sync();
    expect(room.b.getHTML()).toBe(room.a.getHTML());
    return room;
};

describe('Knowbase collaboration spike (P0.2): concurrent changes per content type', () => {
    describe('Tables always stay rectangular', () => {
        test('a new row and typing in another cell are both kept', () => {
            const room = concurrently(
                TABLE,
                (a) => {
                    cursorIn(a, 'A1');
                    a.commands.addRowAfter();
                },
                (b) => typeBefore(b, 'A2', 'B-')
            );
            expect(tableShape(room.a)).toEqual([2, 2, 2]);
            expect(room.a.getHTML()).toContain('B-A2');
        });

        test('a new column and a new row give a full grid', () => {
            const room = concurrently(
                TABLE,
                (a) => {
                    cursorIn(a, 'A1');
                    a.commands.addColumnAfter();
                },
                (b) => {
                    cursorIn(b, 'A2');
                    b.commands.addRowAfter();
                }
            );
            expect(tableShape(room.a)).toEqual([3, 3, 3]);
        });

        test('a deleted column and a column added next to it give a full grid, the deleted cells stay deleted', () => {
            const room = concurrently(
                TABLE,
                (a) => {
                    cursorIn(a, 'A1');
                    a.commands.deleteColumn();
                },
                (b) => {
                    cursorIn(b, 'A1');
                    b.commands.addColumnAfter();
                }
            );
            expect(tableShape(room.a)).toEqual([2, 2]);
            expect(room.a.getHTML()).not.toContain('A1');
        });

        test('typing in a row or a table that someone deletes is lost', () => {
            const row = concurrently(
                TABLE,
                (a) => {
                    cursorIn(a, 'A1');
                    a.commands.deleteRow();
                },
                (b) => typeBefore(b, 'A2', 'typed ')
            );
            expect(tableShape(row.a)).toEqual([2]);
            expect(row.a.getHTML()).not.toContain('typed');

            const table = concurrently(
                TABLE,
                (a) => {
                    cursorIn(a, 'A1');
                    a.commands.deleteTable();
                },
                (b) => typeBefore(b, 'A2', 'typed ')
            );
            expect(table.a.getHTML()).toBe('<p>end</p>');
        });

        test('typing in a cell that someone merges is lost', () => {
            const room = concurrently(
                TABLE,
                (a) => {
                    a.commands.setCellSelection({ anchorCell: positionOf(a, 'H1') - 2, headCell: positionOf(a, 'H2') - 2 });
                    a.commands.mergeCells();
                },
                (b) => typeBefore(b, 'H2', 'typed ')
            );
            expect(tableShape(room.a)).toEqual([2, 2]);
            expect(room.a.getHTML()).toContain('<th colspan="2"><p>H1</p><p>H2</p></th>');
        });
    });

    describe('Lists', () => {
        test('typing in an item that someone indents is lost', () => {
            const room = concurrently(
                LIST,
                (a) => {
                    cursorIn(a, 'two');
                    a.commands.sinkListItem('listItem');
                },
                (b) => typeBefore(b, 'two', 'B-')
            );
            expect(room.a.getHTML()).toBe('<ul><li><p>one</p><ul><li><p>two</p></li></ul></li><li><p>three</p></li></ul><p></p>');
        });

        test('two editors indenting the same item duplicate it', () => {
            const indent = (editor) => {
                cursorIn(editor, 'two');
                editor.commands.sinkListItem('listItem');
            };
            const room = concurrently(LIST, indent, indent);
            expect(room.a.getHTML()).toBe(
                '<ul><li><p>one</p><ul><li><p>two</p></li></ul><ul><li><p>two</p></li></ul></li><li><p>three</p></li></ul><p></p>'
            );
        });

        test('typing in an item that someone takes out of the list is lost', () => {
            const room = concurrently(
                LIST,
                (a) => {
                    cursorIn(a, 'two');
                    a.commands.liftListItem('listItem');
                },
                (b) => typeBefore(b, 'two', 'B-')
            );
            expect(room.a.getHTML()).toBe('<ul><li><p>one</p></li></ul><p>two</p><ul><li><p>three</p></li></ul><p></p>');
        });
    });

    describe('Text and blocks', () => {
        const TEXT = '<p>Hello brave new world</p>';

        test('overlapping bold and italic are both kept', () => {
            const room = concurrently(
                TEXT,
                (a) => {
                    a.commands.setTextSelection({ from: positionOf(a, 'brave'), to: positionOf(a, 'new') + 3 });
                    a.commands.toggleBold();
                },
                (b) => {
                    b.commands.setTextSelection({ from: positionOf(b, 'new'), to: positionOf(b, 'world') + 5 });
                    b.commands.toggleItalic();
                }
            );
            expect(room.a.getHTML()).toBe('<p>Hello <strong>brave <em>new</em></strong><em> world</em></p>');
        });

        test('typing in a paragraph that someone turns into a heading ends up in a separate paragraph', () => {
            const room = concurrently(
                TEXT,
                (a) => {
                    cursorIn(a, 'brave');
                    a.commands.setHeading({ level: 2 });
                },
                (b) => typeBefore(b, 'new', 'B-')
            );
            expect(room.a.getHTML()).toBe('<h2>Hello brave new world</h2><p>B-</p>');
        });

        test('a paragraph turned into a heading by one and into a list by the other is duplicated', () => {
            const room = concurrently(
                TEXT,
                (a) => {
                    cursorIn(a, 'brave');
                    a.commands.setHeading({ level: 2 });
                },
                (b) => {
                    cursorIn(b, 'new');
                    b.commands.toggleBulletList();
                }
            );
            // Which of the two comes first depends on the editors' random identifiers.
            expect(room.a.getHTML()).toContain('<ul><li><p>Hello brave new world</p></li></ul>');
            expect(room.a.getHTML()).toContain('<h2>Hello brave new world</h2>');
        });

        test('typing after the point where someone splits the paragraph lands at the end of the first half', () => {
            const room = concurrently(
                TEXT,
                (a) => {
                    cursorIn(a, 'new');
                    a.commands.splitBlock();
                },
                (b) => typeBefore(b, 'world', 'B-')
            );
            expect(room.a.getHTML()).toBe('<p>Hello brave B-</p><p>new world</p>');
        });
    });

    describe('Custom blocks', () => {
        test('Mermaid: two edits of the same source are both kept', () => {
            const room = concurrently(
                '<pre><code class="language-mermaid">flowchart TD\n    A --> B</code></pre><p>end</p>',
                (a) => typeBefore(a, 'A -->', 'X'),
                (b) => b.commands.insertContentAt(positionOf(b, 'B') + 1, 'Y')
            );
            expect(room.a.getHTML()).toContain('XA --&gt; BY');
        });

        test('Notice: a type change and typing inside are both kept', () => {
            const room = concurrently(
                '<div class="kb-notice kb-notice-info"><p>Careful here</p></div><p>end</p>',
                (a) => {
                    cursorIn(a, 'Careful');
                    a.commands.updateAttributes('notice', { type: 'danger' });
                },
                (b) => typeBefore(b, 'here', 'B-')
            );
            expect(room.a.getHTML()).toContain('kb-notice-danger');
            expect(room.a.getHTML()).toContain('Careful B-here');
        });

        test('Image: changes of different attributes are both kept, the same attribute takes one of the two values', () => {
            const IMAGE = '<img src="/a.png" alt="a" width="100" height="50"><p>end</p>';
            const update = (attrs) => (editor) => {
                editor.commands.setNodeSelection(0);
                editor.commands.updateAttributes('image', attrs);
            };

            const different = concurrently(IMAGE, update({ width: 200, height: 100 }), update({ alt: 'changed' }));
            expect(different.a.getHTML()).toBe('<img src="/a.png" alt="changed" width="200" height="100"><p>end</p>');

            const same = concurrently(IMAGE, update({ width: 200, height: 100 }), update({ width: 300, height: 150 }));
            expect(same.a.getHTML()).toMatch(/width="(200" height="100|300" height="150)"/);
        });

        test('Heading anchors follow remote changes', () => {
            const room = concurrently(
                '<h2>Title one</h2><p>text</p>',
                (a) => typeBefore(a, 'Title one', 'A '),
                (b) => b.commands.insertContentAt(b.state.doc.content.size, '<h3>New heading</h3>')
            );
            expect(room.b.view.dom.querySelector('h2').id).toBe('h-a-title-one');
            expect(room.b.view.dom.querySelector('h3').id).toBe('h-new-heading');
        });
    });

    describe('Reconnection with pending local changes', () => {
        const offline = () => {
            const room = createRoom('<p>Hello world</p><p>Second</p>');
            const queue_a = [];
            const queue_b = [];
            room.doc_a.on('update', (update, origin) => origin !== 'remote' && queue_a.push(update));
            room.doc_b.on('update', (update, origin) => origin !== 'remote' && queue_b.push(update));

            typeBefore(room.b, 'world', 'offline ');
            typeBefore(room.b, 'Second', 'B2 ');
            typeBefore(room.a, 'Hello', 'A1 ');
            room.a.commands.insertContentAt(positionOf(room.a, 'Second') + 6, ' A2');
            return { room, queue_a, queue_b };
        };

        test('work typed offline is merged in one push and kept, with the work of the others', () => {
            const { room, queue_a, queue_b } = offline();

            Y.applyUpdate(room.doc_a, Y.mergeUpdates(queue_b), 'remote');
            queue_a.forEach((update) => Y.applyUpdate(room.doc_b, update, 'remote'));

            expect(room.a.getHTML()).toBe('<p>A1 Hello offline world</p><p>B2 Second A2</p>');
            expect(room.b.getHTML()).toBe(room.a.getHTML());
        });

        test('an update received twice or out of order has no extra effect', () => {
            const { room, queue_a, queue_b } = offline();
            const merged = Y.mergeUpdates(queue_b);

            Y.applyUpdate(room.doc_a, merged, 'remote');
            Y.applyUpdate(room.doc_a, merged, 'remote');
            [...queue_a].reverse().forEach((update) => Y.applyUpdate(room.doc_b, update, 'remote'));
            queue_a.forEach((update) => Y.applyUpdate(room.doc_b, update, 'remote'));

            expect(room.a.getHTML()).toBe('<p>A1 Hello offline world</p><p>B2 Second A2</p>');
            expect(room.b.getHTML()).toBe(room.a.getHTML());
        });

        test('work typed offline in a paragraph that someone deleted is lost, and undo does not bring it back', () => {
            const room = createRoom('<p>Keep</p><p>Doomed paragraph</p><p>End</p>');
            typeBefore(room.b, 'paragraph', 'important offline work ');
            const from = positionOf(room.a, 'Doomed') - 1;
            room.a.commands.deleteRange({ from, to: from + room.a.state.doc.nodeAt(from).nodeSize });
            room.sync();

            expect(room.b.getHTML()).toBe('<p>Keep</p><p>End</p>');
            room.b.commands.undo();
            expect(room.b.getHTML()).toBe('<p>Keep</p><p>End</p>');
        });

        test('pending work sent to a new generation of the room duplicates the article', () => {
            const room = createRoom('<p>Hello world</p>');
            typeBefore(room.b, 'world', 'pending ');

            // After a reset the room is a new document seeded again from the saved article.
            const new_generation = new Y.Doc();
            const editor = createEditor({ ydoc: new_generation });
            editor.commands.setContent('<p>Hello world</p>');
            deliver(room.doc_b, new_generation);

            // Both copies are there; their order depends on the editors' random identifiers.
            expect(editor.getHTML()).toContain('<p>Hello pending world</p>');
            expect(editor.getHTML()).toContain('<p>Hello world</p>');
        });
    });
});
