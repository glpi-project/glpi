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

/** Palette keys, in display order; each names a CSS variable per kind, defined for every theme. */
const PALETTE_KEYS = ['grey', 'red', 'orange', 'yellow', 'green', 'turquoise', 'blue', 'purple'];

/**
 * Palette entries store a theme variable, not a fixed color, so each theme shows its own tone.
 * The fallback is the light theme color, for content shown without GLPI's CSS (e.g. notifications).
 * Built on each call: `__()` must be loaded.
 * @param {string} kind - `text` or `background`
 * @param {string[]} fallbacks - Light theme colors, in PALETTE_KEYS order: keep in sync with `--glpi-kb-*` in _base.scss
 * @returns {Array<{value: string, name: string}>}
 */
function buildPalette(kind, fallbacks) {
    const names = {
        grey: __('Grey'),
        red: __('Red'),
        orange: __('Orange'),
        yellow: __('Yellow'),
        green: __('Green'),
        turquoise: __('Turquoise'),
        blue: __('Blue'),
        purple: __('Purple'),
    };
    return PALETTE_KEYS.map((key, i) => ({ value: `var(--glpi-kb-${kind}-${key}, ${fallbacks[i]})`, name: names[key] }));
}

/** @returns {Array<{value: string, name: string}>} */
export function getTextPaletteColors() {
    return buildPalette('text', ['#576075', '#A82D2E', '#924A03', '#7A5B01', '#037434', '#076D76', '#295AB9', '#6847B0']);
}

/** @returns {Array<{value: string, name: string}>} */
export function getBackgroundPaletteColors() {
    return buildPalette('background', ['#DEE5F2', '#FEDBD8', '#FFDDC7', '#FEE1A4', '#BDF5C7', '#A0F5FF', '#D7E5FE', '#E5E0FE']);
}

/**
 * Normalizes a CSS color to uppercase `#RRGGBB`, since browsers report inline
 * colors as `rgb(...)` whatever format was stored.
 * @param {string|null|undefined} value
 * @returns {string|null} null for empty, invalid or colorless values (e.g. `transparent`)
 */
export function normalizeColor(value) {
    if (typeof value !== 'string') {
        return null;
    }
    const color = value.trim().toLowerCase();

    const hex = color.match(/^#([0-9a-f]{3}|[0-9a-f]{6})$/);
    if (hex) {
        const digits = hex[1].length === 3 ? [...hex[1]].map((c) => c + c).join('') : hex[1];
        return `#${digits.toUpperCase()}`;
    }

    const rgb = color.match(/^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*(?:,\s*[\d.]+%?\s*)?\)$/);
    if (rgb) {
        const digits = rgb.slice(1, 4)
            .map((channel) => Math.min(255, Number(channel)).toString(16).padStart(2, '0'))
            .join('');
        return `#${digits.toUpperCase()}`;
    }

    // Other CSS colors (named, hsl()...): the browser resolves them to rgb(). Keywords without a fixed color are unsupported.
    const probe = document.createElement('span');
    probe.style.color = color;
    if (probe.style.color === '' || /^(transparent|currentcolor|inherit|initial|unset|revert(-layer)?)$/.test(color)) {
        return null;
    }
    document.body.appendChild(probe);
    const resolved = getComputedStyle(probe).color;
    probe.remove();
    return /^rgba?\(/.test(resolved) ? normalizeColor(resolved) : null;
}

/**
 * Human-readable name of a color: the palette name, or the hex value itself.
 * @param {string} value
 * @param {Array<{value: string, name: string}>} colors - Palette the name is looked up in
 * @returns {string}
 */
export function getColorName(value, colors) {
    const normalized = normalizeColor(value);
    return colors.find((color) => normalizeColor(color.value) === normalized)?.name ?? normalized ?? value;
}

/**
 * @typedef {object} ColorMenuPalette
 * @property {string} label - Accessible name and visible heading of the palette
 * @property {'text'|'background'} symbol - How swatches show their color: a colored "A", or a filled square
 * @property {Array<{value: string, name: string}>} colors - Options, in display order
 * @property {function(): (string|null|undefined)} getCurrent - Color of the current selection
 * @property {function(): (string|undefined)} getLast - Last applied color, offered by the "last used" option (disabled while none)
 * @property {string} defaultColor - `#RRGGBB` the color picker starts with when the selection has no color
 * @property {function(string|null): void} onSelect - Called with the color (null = remove)
 */

/**
 * Popup opened from the bubble menu color button, like Notion's: one list per palette, side by side,
 * one named color per row, under a separate "last used" row and followed by "default" and "color picker".
 * "Color picker" opens the browser's native picker on an invisible input inside the menu: focus stays in the
 * bubble menu, so both menus remain open until a color is picked.
 */
export class ColorMenu {
    /** @type {HTMLElement} */
    #element;

    /** @type {HTMLElement|null} */
    #anchor = null;

    /** @type {function(): void} */
    #onDismiss;

    /** @type {string} */
    #lastLabel;

    /** @type {string} */
    #lastUsedLabel;

    /** Closes the menu when the page scrolls, as it's fixed to the viewport, not to its button. */
    #onScroll = (e) => {
        if (!this.#element.contains(e.target)) {
            this.#onDismiss();
        }
    };

    /** @type {Array<{palette: ColorMenuPalette, last: HTMLButtonElement}>} */
    #palettes = [];

    /**
     * @param {object} options
     * @param {ColorMenuPalette[]} options.palettes - In display order, left to right
     * @param {string} options.removeLabel - Label of the "remove color" option
     * @param {string} options.customLabel - Label of the "custom color" option
     * @param {string} options.lastUsedLabel - Visible label of the "last used color" option
     * @param {string} options.lastLabel - Accessible name of the "last used color" option, `%s` being the color name
     * @param {string} options.pickerLabel - Accessible name of the native color picker input
     * @param {function(): void} options.onDismiss - Called on Escape, or when the page scrolls; expected to close the menu
     */
    constructor({ palettes, removeLabel, customLabel, lastUsedLabel, lastLabel, pickerLabel, onDismiss }) {
        this.#onDismiss = onDismiss;
        this.#lastLabel = lastLabel;
        this.#lastUsedLabel = lastUsedLabel;

        const element = document.createElement('div');
        element.classList.add('kb-color-menu');
        element.hidden = true;
        element.addEventListener('keydown', (e) => this.#handleKeyDown(e));

        for (const palette of palettes) {
            const group = document.createElement('div');
            group.classList.add('kb-color-palette');
            group.setAttribute('role', 'group');
            group.setAttribute('aria-label', palette.label);

            const title = document.createElement('div');
            title.classList.add('kb-color-palette-title');
            title.textContent = palette.label;
            // Already the group's name.
            title.setAttribute('aria-hidden', 'true');

            // Painted and named on each opening, as the last color changes.
            const last = this.#createColorOption(palette.symbol, '', lastUsedLabel, () => palette.onSelect(palette.getLast()));
            last.classList.add('kb-color-option-last');

            group.append(title, last);
            for (const { value, name } of palette.colors) {
                const option = this.#createColorOption(palette.symbol, value, name, () => palette.onSelect(value));
                option.dataset.color = value;
                option.setAttribute('aria-pressed', 'false');
                group.appendChild(option);
            }
            const remove = this.#createActionOption('ti ti-droplet-off', removeLabel, () => palette.onSelect(null));
            remove.classList.add('kb-color-option-default');
            group.appendChild(remove);
            const picker = document.createElement('input');
            picker.type = 'color';
            picker.classList.add('kb-color-picker-input');
            picker.tabIndex = -1;
            picker.setAttribute('aria-label', pickerLabel);
            // Fires once the picker closes on a new color, unlike `input` which fires while dragging.
            // A color input always holds a valid lowercase `#rrggbb`.
            picker.addEventListener('change', () => palette.onSelect(normalizeColor(picker.value)));
            group.appendChild(this.#createActionOption('ti ti-color-picker', customLabel, () => {
                picker.value = (normalizeColor(palette.getCurrent()) ?? palette.defaultColor).toLowerCase();
                // Inside the bubble menu: the editor losing focus to it doesn't hide the menus.
                picker.focus({ preventScroll: true });
                // Needs the click's user activation, which the option's click (mouse or keyboard) provides.
                picker.showPicker();
            }));
            // Right after its option, which the native picker opens next to.
            group.appendChild(picker);

            element.appendChild(group);
            this.#palettes.push({ palette, last });
        }

        this.#element = element;
    }

    /** @returns {HTMLElement} */
    get element() {
        return this.#element;
    }

    /** @returns {boolean} */
    get isOpen() {
        return !this.#element.hidden;
    }

    /**
     * @param {HTMLElement} anchor - Button the menu is aligned with and reports its state to
     * @param {boolean} focus - Move focus into the menu (keyboard opening)
     * @param {boolean} upward - Preferred side: above the anchor rather than below
     */
    open(anchor, focus, upward) {
        this.#anchor = anchor;

        for (const { palette, last } of this.#palettes) {
            const last_color = palette.getLast() ?? '';
            this.#paint(last, palette.symbol, last_color);
            // Disabled until a color has been applied, rather than offering one nobody picked.
            last.setAttribute('aria-disabled', String(!last_color));
            // The row only reads "Last used": the name tells which color it applies.
            const name = last_color ? this.#lastLabel.replace('%s', getColorName(last_color, palette.colors)) : this.#lastUsedLabel;
            last.title = name;
            last.setAttribute('aria-label', name);

            const current = normalizeColor(palette.getCurrent());
            last.parentElement.querySelectorAll('[data-color]').forEach((option) => {
                // Compared as resolved colors: palette values are theme variables, older content holds plain colors.
                const active = normalizeColor(option.dataset.color) === current;
                option.classList.toggle('is-active', active);
                option.setAttribute('aria-pressed', String(active));
            });
        }

        this.#element.hidden = false;
        this.#place(anchor, upward);
        anchor.setAttribute('aria-expanded', 'true');
        window.addEventListener('scroll', this.#onScroll, { capture: true, passive: true });

        if (focus) {
            const options = this.#getOptions();
            (options.find((option) => option.classList.contains('is-active'))
                ?? options.find((option) => option.getAttribute('aria-disabled') !== 'true')).focus({ preventScroll: true });
        }
    }

    close() {
        this.#element.hidden = true;
        this.#anchor?.setAttribute('aria-expanded', 'false');
        window.removeEventListener('scroll', this.#onScroll, { capture: true });
    }

    /**
     * Fixed to the viewport, so the article's scroll container (narrower than the toolbar on small screens) can't clip it.
     * Opens on the preferred side if it fits there, else on the roomier one, scrolling if still too short.
     * @param {HTMLElement} anchor
     * @param {boolean} upward - Preferred side: above the anchor rather than below
     */
    #place(anchor, upward) {
        const margin = 8;
        const gap = 4;
        const style = this.#element.style;
        style.maxHeight = '';
        const button = anchor.getBoundingClientRect();
        const { width, height } = this.#element.getBoundingClientRect();
        const above = button.top - gap - margin;
        const below = window.innerHeight - button.bottom - gap - margin;
        const fits = (side_up) => height <= (side_up ? above : below);
        const up = fits(upward) ? upward : (fits(!upward) ? !upward : above > below);

        style.maxHeight = `${up ? above : below}px`;
        style.top = up ? '' : `${button.bottom + gap}px`;
        style.bottom = up ? `${window.innerHeight - button.top + gap}px` : '';
        style.left = `${Math.max(margin, Math.min(button.left, window.innerWidth - width - margin))}px`;
    }

    /**
     * @param {HTMLButtonElement} option
     * @param {'text'|'background'} symbol
     * @param {string} value
     */
    #paint(option, symbol, value) {
        const swatch = option.querySelector('.kb-color-swatch');
        if (symbol === 'text') {
            swatch.style.color = value;
        } else {
            swatch.style.backgroundColor = value;
        }
    }

    /**
     * Color row: a letter in its color for text, a filled square for backgrounds, then its name.
     * @param {'text'|'background'} symbol
     * @param {string} value - Empty to paint later
     * @param {string} name
     * @param {function(): void} onActivate
     * @returns {HTMLButtonElement}
     */
    #createColorOption(symbol, value, name, onActivate) {
        const swatch = document.createElement('span');
        swatch.classList.add(`kb-color-swatch-${symbol}`);
        if (symbol === 'text') {
            swatch.textContent = 'A';
        }
        const option = this.#createOption(swatch, name, onActivate);
        if (value) {
            this.#paint(option, symbol, value);
        }
        return option;
    }

    /**
     * Row for an action rather than a color.
     * @param {string} icon_class
     * @param {string} name
     * @param {function(): void} onActivate
     * @returns {HTMLButtonElement}
     */
    #createActionOption(icon_class, name, onActivate) {
        const swatch = document.createElement('span');
        const icon = document.createElement('i');
        icon.className = icon_class;
        swatch.appendChild(icon);
        return this.#createOption(swatch, name, onActivate);
    }

    /**
     * @param {HTMLElement} swatch - Decorative symbol shown before the name
     * @param {string} name
     * @param {function(): void} onActivate
     * @returns {HTMLButtonElement}
     */
    #createOption(swatch, name, onActivate) {
        const button = document.createElement('button');
        button.type = 'button';
        button.classList.add('kb-color-option');
        button.tabIndex = -1;

        swatch.classList.add('kb-color-swatch');
        swatch.setAttribute('aria-hidden', 'true');
        const label = document.createElement('span');
        label.textContent = name;
        button.append(swatch, label);

        // Keeps a mouse user's focus (and visible selection) in the editor.
        button.addEventListener('mousedown', (e) => e.preventDefault());
        // aria-disabled rather than disabled: the option stays reachable with the arrow keys.
        button.addEventListener('click', () => button.getAttribute('aria-disabled') !== 'true' && onActivate());

        return button;
    }

    /** @returns {HTMLButtonElement[]} All options, palette after palette */
    #getOptions() {
        return Array.from(this.#element.querySelectorAll('.kb-color-option'));
    }

    /**
     * Menu navigation; handled keys don't reach the bubble menu's own toolbar navigation.
     * Up/Down wrap within a palette, Left/Right go to the same row of the other palette,
     * Tab runs through every option, palette after palette.
     * @param {KeyboardEvent} event
     */
    #handleKeyDown(event) {
        const options = this.#getOptions();
        const focused = document.activeElement;
        // Focus left on the picker input (picker closed without a color) navigates from its option.
        const current = options.indexOf(focused?.classList.contains('kb-color-picker-input') ? focused.previousElementSibling : focused);
        // Every palette has as many rows.
        const rows = options.length / this.#palettes.length;
        const row = current % rows;
        const start = current - row;
        const wrap = (index) => (index + options.length) % options.length;

        let target;
        if (current === -1 && event.key !== 'Escape') {
            target = 0;
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            target = start + (row + (event.key === 'ArrowDown' ? 1 : -1) + rows) % rows;
        } else if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
            target = wrap(current + (event.key === 'ArrowRight' ? rows : -rows));
        } else if (event.key === 'Tab') {
            target = wrap(current + (event.shiftKey ? -1 : 1));
        } else if (event.key === 'Home') {
            target = 0;
        } else if (event.key === 'End') {
            target = options.length - 1;
        } else if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            this.#onDismiss();
            return;
        } else {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        options[target].focus();
    }
}
