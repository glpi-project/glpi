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

import { createEditorDialog, createDialogField, createDialogError } from '/js/modules/TipTap/EditorDialog.js';
import { parseHexColor } from '/js/modules/TipTap/ColorPalette.js';

/**
 * "Custom color" dialog, TinyMCE's color picker counterpart: the browser's
 * native picker, kept in sync with a hex code field for exact values.
 *
 * @param {object} editor - Tiptap editor instance.
 * @param {string} initial - Uppercase `#RRGGBB` the fields start with.
 * @param {function(string): void} onConfirm - Called with the uppercase `#RRGGBB` color.
 */
export function showColorDialog(editor, initial, onConfirm) {
    const uid = Math.random().toString(36).slice(2, 9);

    const picker_group = createDialogField(__('Color'), 'color', `color-picker-${uid}`, initial);
    const picker_input = picker_group.querySelector('input');
    picker_input.classList.add('form-control-color');

    const hex_group = createDialogField(__('Hex color code'), 'text', `color-hex-${uid}`, initial);
    const hex_input = hex_group.querySelector('input');
    hex_input.spellcheck = false;

    picker_input.addEventListener('input', () => {
        hex_input.value = picker_input.value.toUpperCase();
        // Programmatic value changes don't fire `input`: clear a stale error by hand.
        hex_input.dispatchEvent(new Event('input'));
    });
    hex_input.addEventListener('input', () => {
        const color = parseHexColor(hex_input.value);
        if (color !== null) {
            picker_input.value = color.toLowerCase();
        }
    });

    const error = createDialogError(hex_input, `color-error-${uid}`);

    const { body } = createEditorDialog({
        editor,
        title: __('Custom color'),
        confirmLabel: __('Save'),
        onConfirm: ({ close }) => {
            const color = parseHexColor(hex_input.value);
            if (color === null) {
                error.show(__('Invalid hex color code: %s').replace('%s', hex_input.value.trim()));
                hex_input.focus();
                return;
            }
            close();
            onConfirm(color);
        },
    });

    body.appendChild(picker_group);
    body.appendChild(hex_group);
    body.appendChild(error.element);

    hex_input.focus();
    hex_input.select();
}
