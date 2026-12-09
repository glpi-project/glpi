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

import {
    ColorPalette,
    addCustomColor,
    getColorName,
    getCustomColors,
    getPaletteColors,
    normalizeColor,
    parseHexColor,
} from '/js/modules/TipTap/ColorPalette.js';

describe('normalizeColor', () => {
    test.each([
        ['#e03e2d', '#E03E2D'],
        ['#FFF', '#FFFFFF'],
        ['rgb(224, 62, 45)', '#E03E2D'],
        ['rgba(224,62,45,0.5)', '#E03E2D'],
        ['  RGB(0, 0, 0)  ', '#000000'],
        ['white', '#FFFFFF'],
        ['Red', '#FF0000'],
        ['hsl(0, 100%, 50%)', '#FF0000'],
    ])('%s -> %s', (input, expected) => {
        expect(normalizeColor(input)).toBe(expected);
    });

    test.each([[null], [undefined], [''], ['bogus'], ['transparent'], ['currentColor'], ['inherit'], ['#12345'], ['rgb(1, 2)']])('%s is unsupported', (input) => {
        expect(normalizeColor(input)).toBeNull();
    });
});

describe('getColorName', () => {
    test('names palette colors whatever their format', () => {
        expect(getColorName('rgb(224, 62, 45)')).toBe('Red');
        expect(getColorName('#ffffff')).toBe('White');
    });

    test('falls back to the hex value for other colors', () => {
        expect(getColorName('rgb(1, 2, 3)')).toBe('#010203');
    });
});

describe('parseHexColor', () => {
    test.each([
        ['#abc', '#AABBCC'],
        ['abc', '#AABBCC'],
        [' 12ab9F ', '#12AB9F'],
    ])('%s -> %s', (input, expected) => {
        expect(parseHexColor(input)).toBe(expected);
    });

    test.each([[''], ['#12345'], ['red'], ['rgb(1, 2, 3)'], ['#ggg']])('%s is invalid', (input) => {
        expect(parseHexColor(input)).toBeNull();
    });
});

describe('custom color history', () => {
    beforeEach(() => localStorage.clear());

    test('keeps the 10 most recent colors, without duplicates, per button', () => {
        for (let i = 0; i < 12; i++) {
            addCustomColor('forecolor', `#00000${i.toString(16)}`.slice(-7).toUpperCase());
        }
        addCustomColor('forecolor', '#000005');

        const colors = getCustomColors('forecolor');
        expect(colors).toHaveLength(10);
        expect(colors[0]).toBe('#000005');
        expect(colors.filter((color) => color === '#000005')).toHaveLength(1);
        expect(getCustomColors('hilitecolor')).toEqual([]);
    });

    test('reads the history TinyMCE stored, including its older shared key', () => {
        localStorage.setItem('tinymce-custom-colors-forecolor', JSON.stringify(['#e03e2d', 'rgb(0, 0, 255)']));
        expect(getCustomColors('forecolor')).toEqual(['#E03E2D', '#0000FF']);

        localStorage.setItem('tinymce-custom-colors', JSON.stringify(['#123456']));
        expect(getCustomColors('hilitecolor')).toEqual(['#123456']);
    });

    test('ignores corrupted values', () => {
        localStorage.setItem('tinymce-custom-colors-forecolor', '{not json');
        expect(getCustomColors('forecolor')).toEqual([]);

        localStorage.setItem('tinymce-custom-colors-forecolor', JSON.stringify(['nope', 42, '#ABCDEF']));
        expect(getCustomColors('forecolor')).toEqual(['#ABCDEF']);
    });
});

describe('ColorPalette', () => {
    let anchor;
    let palette;
    let onSelect;
    let onDismiss;
    let current;
    let recent;
    let onCustom;

    beforeEach(() => {
        document.body.innerHTML = '';
        anchor = document.createElement('button');
        document.body.appendChild(anchor);
        onSelect = vi.fn();
        onDismiss = vi.fn();
        current = undefined;
        recent = [];
        onCustom = vi.fn();
        palette = new ColorPalette({
            label: 'Text color',
            removeLabel: 'Remove color',
            onSelect,
            onDismiss,
            getCurrent: () => current,
            customLabel: 'Custom color',
            onCustom,
            getRecent: () => recent,
        });
        document.body.appendChild(palette.element);
    });

    const swatches = () => Array.from(palette.element.querySelectorAll('button'));
    const press = (key, options = {}) => document.activeElement.dispatchEvent(
        new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...options })
    );

    test('lists the TinyMCE palette in order, then "remove" and "custom"', () => {
        const labels = swatches().map((swatch) => swatch.getAttribute('aria-label'));
        expect(labels).toEqual([...getPaletteColors().map((color) => color.name), 'Remove color', 'Custom color']);
        expect(labels).toHaveLength(24);
    });

    test('lists recent custom colors before "remove", refreshed at each opening', () => {
        recent = ['#123456', '#ABCDEF'];
        palette.open(anchor, false);
        let labels = swatches().map((swatch) => swatch.getAttribute('aria-label'));
        expect(labels.slice(22)).toEqual(['#123456', '#ABCDEF', 'Remove color', 'Custom color']);

        recent = ['#654321'];
        palette.close();
        palette.open(anchor, false);
        labels = swatches().map((swatch) => swatch.getAttribute('aria-label'));
        expect(labels.slice(22)).toEqual(['#654321', 'Remove color', 'Custom color']);

        swatches()[22].click();
        expect(onSelect).toHaveBeenLastCalledWith('#654321', true);
    });

    test('"custom" asks for a custom color', () => {
        palette.open(anchor, false);
        swatches().at(-1).dispatchEvent(new MouseEvent('click', { bubbles: true, detail: 1 }));
        expect(onCustom).toHaveBeenCalledWith(false);
        expect(onSelect).not.toHaveBeenCalled();
    });

    test('opens hidden by default, then marks the current color and reports expansion', () => {
        expect(palette.isOpen).toBe(false);
        current = 'rgb(224, 62, 45)';

        palette.open(anchor, false);

        expect(palette.isOpen).toBe(true);
        expect(anchor.getAttribute('aria-expanded')).toBe('true');
        const pressed = swatches().filter((swatch) => swatch.getAttribute('aria-pressed') === 'true');
        expect(pressed.map((swatch) => swatch.getAttribute('aria-label'))).toEqual(['Red']);
        expect(document.activeElement).toBe(anchor.ownerDocument.body);

        palette.close();
        expect(palette.isOpen).toBe(false);
        expect(anchor.getAttribute('aria-expanded')).toBe('false');
    });

    test('keyboard opening focuses the current color, or the first one', () => {
        palette.open(anchor, true);
        expect(document.activeElement).toBe(swatches()[0]);

        current = '#3598DB';
        palette.open(anchor, true);
        expect(document.activeElement.getAttribute('aria-label')).toBe('Blue');
    });

    test('arrows move in a 5-column grid and wrap', () => {
        palette.open(anchor, true);
        const all = swatches();

        press('ArrowRight');
        expect(document.activeElement).toBe(all[1]);
        press('ArrowDown');
        expect(document.activeElement).toBe(all[6]);
        press('ArrowUp');
        press('ArrowLeft');
        press('ArrowLeft');
        expect(document.activeElement).toBe(all[all.length - 1]);
        press('Home');
        expect(document.activeElement).toBe(all[0]);
        press('End');
        expect(document.activeElement).toBe(all[23]);
        press('Tab', { shiftKey: true });
        expect(document.activeElement).toBe(all[22]);
    });

    test.each([
        // 24 swatches: last row is 20-23.
        [[], 0, 'ArrowUp', 20],
        [[], 4, 'ArrowUp', 19],
        [[], 19, 'ArrowDown', 4],
        [[], 23, 'ArrowDown', 3],
        // 26 swatches: last row is 25 alone.
        [['#123456', '#ABCDEF'], 0, 'ArrowUp', 25],
        [['#123456', '#ABCDEF'], 1, 'ArrowUp', 21],
        [['#123456', '#ABCDEF'], 25, 'ArrowDown', 0],
    ])('vertical arrows wrap within the column (recent: %j, %i %s -> %i)', (colors, from, key, expected) => {
        recent = colors;
        palette.open(anchor, true);
        const all = swatches();
        all[from].focus();

        press(key);
        expect(document.activeElement).toBe(all[expected]);
    });

    test('handled keys do not reach the toolbar', () => {
        const toolbarHandler = vi.fn();
        document.body.addEventListener('keydown', toolbarHandler);
        palette.open(anchor, true);

        press('ArrowRight');
        press('Escape');

        expect(toolbarHandler).not.toHaveBeenCalled();
        expect(onDismiss).toHaveBeenCalledOnce();
    });

    test('clicking a swatch selects its color, "remove" selects null', () => {
        palette.open(anchor, false);
        const all = swatches();

        all[7].dispatchEvent(new MouseEvent('click', { bubbles: true, detail: 1 }));
        expect(onSelect).toHaveBeenLastCalledWith('#E03E2D', false);

        all[22].click(); // detail 0, as with Enter/Space
        expect(onSelect).toHaveBeenLastCalledWith(null, true);
    });
});
