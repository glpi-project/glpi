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

import flatpickr from 'flatpickr';
import '/js/flatpickr_buttons_plugin.js';

describe('CustomFlatpickrButtons', () => {
    let picker;

    beforeEach(() => {
        document.body.innerHTML = `
            <div class="modal">
                <div class="modal-body">
                    <input type="text">
                    <div class="other"></div>
                </div>
            </div>
        `;
        picker = flatpickr(document.querySelector('input'), {
            altInput: true,
            plugins: [window.CustomFlatpickrButtons()],
        });
    });

    afterEach(() => {
        picker?.destroy();
        document.body.innerHTML = '';
    });

    it.each(['.modal', '.modal-body'])('keeps the calendar next to the field when %s scrolls', (selector) => {
        let top = 200;
        picker.altInput.getBoundingClientRect = () => ({top, left: 0, width: 100});
        picker.open();
        const original = parseFloat(picker.calendarContainer.style.top);
        top -= 70;
        document.querySelector(selector).dispatchEvent(new Event('scroll'));
        expect(parseFloat(picker.calendarContainer.style.top)).toBe(original - 70);
    });

    it('only tracks ancestors while the picker is open', () => {
        const reposition = vi.spyOn(picker, '_positionCalendar');
        const modal = document.querySelector('.modal');
        picker.open();
        document.querySelector('.other').dispatchEvent(new Event('scroll'));
        picker.close();
        modal.dispatchEvent(new Event('scroll'));
        expect(reposition).not.toHaveBeenCalled();
        picker.open();
        modal.dispatchEvent(new Event('scroll'));
        expect(reposition).toHaveBeenCalledTimes(1);
    });

    it('stops tracking if the dialog destroys an open picker', () => {
        const reposition = vi.spyOn(picker, '_positionCalendar');
        picker.open();
        picker.destroy();
        picker = null;
        document.querySelector('.modal').dispatchEvent(new Event('scroll'));
        expect(reposition).not.toHaveBeenCalled();
    });
});
