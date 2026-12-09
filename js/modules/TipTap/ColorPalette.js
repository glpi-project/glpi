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

// Same size as TinyMCE's custom color history.
const HISTORY_SIZE = 10;

/**
 * TinyMCE's default `color_map` (GLPI never overrides it), in the same order,
 * so articles keep the palette they were written with.
 * @returns {Array<{value: string, name: string}>}
 */
export function getPaletteColors() {
    return [
        { value: '#BFEDD2', name: __('Light Green') },
        { value: '#FBEEB8', name: __('Light Yellow') },
        { value: '#F8CAC6', name: __('Light Red') },
        { value: '#ECCAFA', name: __('Light Purple') },
        { value: '#C2E0F4', name: __('Light Blue') },
        { value: '#2DC26B', name: __('Green') },
        { value: '#F1C40F', name: __('Yellow') },
        { value: '#E03E2D', name: __('Red') },
        { value: '#B96AD9', name: __('Purple') },
        { value: '#3598DB', name: __('Blue') },
        { value: '#169179', name: __('Dark Turquoise') },
        { value: '#E67E23', name: __('Orange') },
        { value: '#BA372A', name: __('Dark Red') },
        { value: '#843FA1', name: __('Dark Purple') },
        { value: '#236FA1', name: __('Dark Blue') },
        { value: '#ECF0F1', name: __('Light Gray') },
        { value: '#CED4D9', name: __('Medium Gray') },
        { value: '#95A5A6', name: __('Gray') },
        { value: '#7E8C8D', name: __('Dark Gray') },
        { value: '#34495E', name: __('Navy Blue') },
        { value: '#000000', name: __('Black') },
        { value: '#FFFFFF', name: __('White') },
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
 * @returns {string}
 */
export function getColorName(value) {
    const normalized = normalizeColor(value);
    return getPaletteColors().find((color) => color.value === normalized)?.name ?? normalized ?? value;
}

/**
 * Parses what an author types as a hex code: 3 or 6 digits, `#` optional (as TinyMCE accepts).
 * @param {string} value
 * @returns {string|null} Uppercase `#RRGGBB`, or null if invalid
 */
export function parseHexColor(value) {
    const color = value.trim();
    return /^#?([0-9a-f]{3}|[0-9a-f]{6})$/i.test(color)
        ? normalizeColor(color.startsWith('#') ? color : `#${color}`)
        : null;
}

/**
 * localStorage key TinyMCE uses, so authors keep the custom colors they picked there.
 * @param {string} history_id - 'forecolor' or 'hilitecolor', as in TinyMCE
 * @returns {string}
 */
function getHistoryKey(history_id) {
    return `tinymce-custom-colors-${history_id}`;
}

/**
 * Last custom colors, most recent first.
 * @param {string} history_id - 'forecolor' or 'hilitecolor'
 * @returns {string[]}
 */
export function getCustomColors(history_id) {
    let stored;
    try {
        // Older TinyMCE versions shared a single key between both buttons.
        const raw = localStorage.getItem(getHistoryKey(history_id)) ?? localStorage.getItem('tinymce-custom-colors');
        stored = JSON.parse(raw ?? '[]');
    } catch {
        // Unavailable storage (strict privacy settings) or corrupted value: no history.
        return [];
    }
    if (!Array.isArray(stored)) {
        return [];
    }
    const colors = stored.map(normalizeColor).filter((color) => color !== null);
    return [...new Set(colors)].slice(0, HISTORY_SIZE);
}

/**
 * @param {string} history_id - 'forecolor' or 'hilitecolor'
 * @param {string} color
 */
export function addCustomColor(history_id, color) {
    const colors = [color, ...getCustomColors(history_id).filter((existing) => existing !== color)];
    try {
        localStorage.setItem(getHistoryKey(history_id), JSON.stringify(colors.slice(0, HISTORY_SIZE)));
    } catch {
        // Storage full or unavailable: the color is applied anyway, only the history is lost.
    }
}

/**
 * Swatch grid opened from a bubble menu button: palette colors, recent custom
 * colors, "remove" and "custom color", in TinyMCE's order.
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

    /** @type {function(): string[]} */
    #getRecent;

    /** @type {HTMLButtonElement} */
    #removeSwatch;

    /**
     * @param {object} options
     * @param {string} options.label - Accessible name of the grid
     * @param {string} options.removeLabel - Label of the "remove color" swatch
     * @param {function(string|null, boolean): void} options.onSelect - Called with the color (null = remove) and whether the keyboard was used
     * @param {function(): void} options.onDismiss - Called on Escape
     * @param {function(): (string|null|undefined)} options.getCurrent - Color of the current selection
     * @param {string} options.customLabel - Label of the "custom color" swatch
     * @param {function(boolean): void} options.onCustom - Called with whether the keyboard was used
     * @param {function(): string[]} options.getRecent - Recent custom colors, listed after the palette
     */
    constructor({ label, removeLabel, onSelect, onDismiss, getCurrent, customLabel, onCustom, getRecent }) {
        this.#onSelect = onSelect;
        this.#onDismiss = onDismiss;
        this.#getCurrent = getCurrent;
        this.#getRecent = getRecent;

        const element = document.createElement('div');
        element.classList.add('kb-color-palette');
        element.setAttribute('role', 'group');
        element.setAttribute('aria-label', label);
        element.style.setProperty('--kb-color-palette-columns', String(COLUMNS));
        element.hidden = true;
        element.addEventListener('keydown', (e) => this.#handleKeyDown(e));

        for (const { value, name } of getPaletteColors()) {
            element.appendChild(this.#createSwatch(value, name));
        }
        this.#removeSwatch = this.#createActionSwatch('ti ti-droplet-off', removeLabel, (via_keyboard) => this.#onSelect(null, via_keyboard));
        element.appendChild(this.#removeSwatch);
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
     */
    open(anchor, focus) {
        this.#anchor = anchor;

        // History may have changed since the last opening (other editor, other tab).
        this.#element.querySelectorAll('.kb-color-swatch-recent').forEach((swatch) => swatch.remove());
        for (const color of this.#getRecent()) {
            const swatch = this.#createSwatch(color, getColorName(color));
            swatch.classList.add('kb-color-swatch-recent');
            this.#element.insertBefore(swatch, this.#removeSwatch);
        }

        const current = normalizeColor(this.#getCurrent());
        this.#getSwatches().forEach((swatch) => {
            const active = swatch.dataset.color !== undefined && swatch.dataset.color === current;
            swatch.classList.toggle('is-active', active);
            swatch.setAttribute('aria-pressed', String(active));
        });

        this.#element.style.left = `${anchor.offsetLeft}px`;
        this.#element.hidden = false;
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
