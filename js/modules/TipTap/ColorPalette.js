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

// Same grid width as TinyMCE's color menu.
const COLUMNS = 5;

/**
 * Built on first use: `__()` must be loaded, and the list is reused afterwards.
 * @type {Array<{value: string, name: string}>|null}
 */
let text_palette_colors = null;

/**
 * Built on first use: `__()` must be loaded, and the list is reused afterwards.
 * @type {Array<{value: string, name: string}>|null}
 */
let highlight_palette_colors = null;

/** @returns {Array<{value: string, name: string}>} */
export function getTextPaletteColors() {
    // Uppercase `#RRGGBB`, the form normalizeColor() returns, so swatches and names match.
    return text_palette_colors ??= [
        { value: '#576075', name: __('Grey') },
        { value: '#A82D2E', name: __('Red') },
        { value: '#924A03', name: __('Orange') },
        { value: '#7A5B01', name: __('Yellow') },
        { value: '#037434', name: __('Green') },
        { value: '#076D76', name: __('Turquoise') },
        { value: '#295AB9', name: __('Blue') },
        { value: '#6847B0', name: __('Purple') },
    ];
}

/** @returns {Array<{value: string, name: string}>} */
export function getBackgroundPaletteColors() {
    // Uppercase `#RRGGBB`, the form normalizeColor() returns, so swatches and names match.
    return highlight_palette_colors ??= [
        { value: '#DEE5F2', name: __('Grey') },
        { value: '#FEDBD8', name: __('Red') },
        { value: '#FFDDC7', name: __('Orange') },
        { value: '#FEE1A4', name: __('Yellow') },
        { value: '#BDF5C7', name: __('Green') },
        { value: '#A0F5FF', name: __('Turquoise') },
        { value: '#D7E5FE', name: __('Blue') },
        { value: '#E5E0FE', name: __('Purple') },
    ];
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
    return colors.find((color) => color.value === normalized)?.name ?? normalized ?? value;
}

/**
 * Swatch grid opened from a bubble menu button: palette colors, "remove" and "custom color", in TinyMCE's order.
 */
export class ColorPalette {
    /** @type {HTMLElement} */
    #element;

    /** @type {HTMLElement|null} */
    #anchor = null;

    /** @type {function(string|null, boolean): void} */
    #onSelect;

    /** @type {function(): void} */
    #onDismiss;

    /** @type {function(): (string|null|undefined)} */
    #getCurrent;

    /**
     * @param {object} options
     * @param {string} options.label - Accessible name of the grid
     * @param {Array<{value: string, name: string}>} options.colors - Swatches, in display order
     * @param {string} options.removeLabel - Label of the "remove color" swatch
     * @param {function(string|null, boolean): void} options.onSelect - Called with the color (null = remove) and whether the keyboard was used
     * @param {function(): void} options.onDismiss - Called on Escape
     * @param {function(): (string|null|undefined)} options.getCurrent - Color of the current selection
     * @param {string} options.customLabel - Label of the "custom color" swatch
     * @param {function(boolean): void} options.onCustom - Called with whether the keyboard was used
     */
    constructor({ label, colors, removeLabel, onSelect, onDismiss, getCurrent, customLabel, onCustom }) {
        this.#onSelect = onSelect;
        this.#onDismiss = onDismiss;
        this.#getCurrent = getCurrent;

        const element = document.createElement('div');
        element.classList.add('kb-color-palette');
        element.setAttribute('role', 'group');
        element.setAttribute('aria-label', label);
        element.style.setProperty('--kb-color-palette-columns', String(COLUMNS));
        element.hidden = true;
        element.addEventListener('keydown', (e) => this.#handleKeyDown(e));

        for (const { value, name } of colors) {
            element.appendChild(this.#createSwatch(value, name));
        }
        element.appendChild(this.#createActionSwatch('ti ti-droplet-off', removeLabel, (via_keyboard) => this.#onSelect(null, via_keyboard)));
        element.appendChild(this.#createActionSwatch('ti ti-color-picker', customLabel, onCustom));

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
     * @param {HTMLElement} anchor - Button the grid is aligned with and reports its state to
     * @param {boolean} focus - Move focus into the grid (keyboard opening)
     * @param {boolean} upward - Preferred side: above the anchor rather than below
     */
    open(anchor, focus, upward) {
        this.#anchor = anchor;

        const current = normalizeColor(this.#getCurrent());
        this.#getSwatches().forEach((swatch) => {
            const active = swatch.dataset.color !== undefined && swatch.dataset.color === current;
            swatch.classList.toggle('is-active', active);
            swatch.setAttribute('aria-pressed', String(active));
        });

        this.#element.style.left = `${anchor.offsetLeft}px`;
        this.#element.classList.toggle('opens-up', upward);
        this.#element.hidden = false;
        // Other side if the preferred one is cut off (viewport edge, sticky page header).
        const rect = this.#element.getBoundingClientRect();
        // Middle of the edge: rounded corners aren't hit-testable.
        const edge = document.elementFromPoint(rect.left + rect.width / 2, upward ? rect.top + 1 : rect.bottom - 1);
        if (!this.#element.contains(edge)) {
            this.#element.classList.toggle('opens-up', !upward);
        }
        anchor.setAttribute('aria-expanded', 'true');

        if (focus) {
            const swatches = this.#getSwatches();
            (swatches.find((swatch) => swatch.classList.contains('is-active')) ?? swatches[0]).focus();
        }
    }

    close() {
        this.#element.hidden = true;
        this.#anchor?.setAttribute('aria-expanded', 'false');
    }

    /**
     * @param {string} value
     * @param {string} name
     * @returns {HTMLButtonElement}
     */
    #createSwatch(value, name) {
        const swatch = this.#createButton(name, (via_keyboard) => this.#onSelect(value, via_keyboard));
        swatch.dataset.color = value;
        swatch.setAttribute('aria-pressed', 'false');
        swatch.style.backgroundColor = value;
        return swatch;
    }

    /**
     * Icon-only grid entry for an action rather than a color.
     * @param {string} icon_class
     * @param {string} name
     * @param {function(boolean): void} onActivate
     * @returns {HTMLButtonElement}
     */
    #createActionSwatch(icon_class, name, onActivate) {
        const swatch = this.#createButton(name, onActivate);
        swatch.classList.add('kb-color-swatch-action');
        const icon = document.createElement('i');
        icon.className = icon_class;
        icon.setAttribute('aria-hidden', 'true');
        swatch.appendChild(icon);
        return swatch;
    }

    /**
     * @param {string} name
     * @param {function(boolean): void} onActivate - Called with whether the keyboard was used
     * @returns {HTMLButtonElement}
     */
    #createButton(name, onActivate) {
        const button = document.createElement('button');
        button.type = 'button';
        button.classList.add('kb-color-swatch');
        button.tabIndex = -1;
        button.title = name;
        button.setAttribute('aria-label', name);

        // Keeps a mouse user's focus (and visible selection) in the editor.
        button.addEventListener('mousedown', (e) => e.preventDefault());
        // detail === 0: activated with Enter/Space rather than a pointer.
        button.addEventListener('click', (e) => onActivate(e.detail === 0));

        return button;
    }

    /** @returns {HTMLButtonElement[]} */
    #getSwatches() {
        return Array.from(this.#element.querySelectorAll('.kb-color-swatch'));
    }

    /**
     * Grid navigation; handled keys don't reach the bubble menu's own toolbar navigation.
     * @param {KeyboardEvent} event
     */
    #handleKeyDown(event) {
        const swatches = this.#getSwatches();
        const index = swatches.indexOf(document.activeElement);
        const moves = {
            ArrowRight: 1,
            ArrowLeft: -1,
            Tab: event.shiftKey ? -1 : 1,
        };

        let target = null;
        if (event.key in moves) {
            target = index === -1 ? 0 : (index + moves[event.key] + swatches.length) % swatches.length;
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            // Vertical moves wrap within the column, whose last row may be incomplete.
            const column = index % COLUMNS;
            const next = index + (event.key === 'ArrowDown' ? COLUMNS : -COLUMNS);
            if (index === -1) {
                target = 0;
            } else if (next >= swatches.length) {
                target = column;
            } else if (next < 0) {
                target = column + COLUMNS * Math.floor((swatches.length - 1 - column) / COLUMNS);
            } else {
                target = next;
            }
        } else if (event.key === 'Home') {
            target = 0;
        } else if (event.key === 'End') {
            target = swatches.length - 1;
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
        swatches[target].focus();
    }
}
