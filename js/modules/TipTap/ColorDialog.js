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

import { createEditorDialog, createDialogField } from '/js/modules/TipTap/EditorDialog.js';
import { normalizeColor } from '/js/modules/TipTap/ColorPalette.js';

/**
 * "Custom color" dialog, TinyMCE's color picker counterpart: the browser's native picker,
 * which also accepts exact hex values.
 *
 * @param {object} editor - Tiptap editor instance.
 * @param {string} initial - `#RRGGBB` the picker starts with.
 * @param {function(string): void} onConfirm - Called with the uppercase `#RRGGBB` color.
 */
export function showColorDialog(editor, initial, onConfirm) {
    const uid = Math.random().toString(36).slice(2, 9);

    const picker_group = createDialogField(__('Color'), 'color', `color-picker-${uid}`, initial.toLowerCase());
    const picker_input = picker_group.querySelector('input');
    picker_input.classList.add('form-control-color');

    const { body } = createEditorDialog({
        editor,
        title: __('Custom color'),
        confirmLabel: __('Save'),
        onConfirm: ({ close }) => {
            close();
            // A color input always holds a valid lowercase `#rrggbb`.
            onConfirm(normalizeColor(picker_input.value));
        },
    });

    body.appendChild(picker_group);
    picker_input.focus();
}
