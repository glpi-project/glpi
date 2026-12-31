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

/* global glpi_toast_info, glpi_toast_error */

import { post } from '/js/modules/Ajax.js';

const show_label = __('Show advanced options');
const hide_label = __('Hide advanced options');

export class GlpiKnowbasePermissionsFormController
{
    /**
     * @type {object}
     */
    #visibilityDropdownParams;

    /**
     * @type {HTMLElement}
     */
    #dropdown;

    /**
     * @type {HTMLElement}
     */
    #visibility;

    #visibilityRequestId = 0;

    /**
     * @type {HTMLElement}
     */
    #visibilityRecursive;

    /**
     * @type {HTMLElement}
     */
    #submitBtn;

    /**
     * @type {HTMLElement}
     */
    #advancedToggle;

    /**
     * @type {HTMLElement}
     */
    #advancedBlock;

    /**
     * @type {HTMLElement}
     */
    #advancedContent;

    /**
     * @type {HTMLElement}
     */
    #advancedVisible = false;

    /**
     * @type {HTMLFormElement}
     */
    #form;

    /**
     * @param {HTMLElement} container
     * @param {string} rand
     * @param {object} visibilityDropdownParams
     */
    constructor(container, rand, visibilityDropdownParams)
    {
        this.#visibilityDropdownParams = visibilityDropdownParams;

        this.#form                = container.closest('form');
        this.#dropdown            = document.getElementById(`dropdown__type${rand}`);
        this.#visibility          = document.getElementById(`visibility${rand}`);
        this.#visibilityRecursive = document.getElementById(`visibility-recursive${rand}`);
        this.#submitBtn           = document.getElementById(`visibility-submit-btn${rand}`);
        this.#advancedToggle      = document.getElementById(`visibility-advanced-toggle${rand}`);
        this.#advancedBlock       = document.getElementById(`visibility-advanced${rand}`);
        this.#advancedContent     = document.getElementById(`visibility-advanced-content${rand}`);

        this.#bindEvents();
    }

    #resetAdvanced()
    {
        this.#advancedVisible = false;
        this.#advancedBlock.classList.add('d-none');
        this.#advancedContent.innerHTML = '';
        this.#advancedToggle.innerHTML = `<i class="ti ti-settings me-1" aria-hidden="true"></i>${show_label}`;
    }

    async #loadVisibility(type)
    {
        const params = new URLSearchParams({
            ...this.#visibilityDropdownParams,
            type,
            nobutton: 1,
        });
        const response = await post('Knowbase/PermissionDropdown', params);
        return response.text();
    }

    async #loadSubvisibility(type)
    {
        const params = new URLSearchParams({ type });
        const response = await post('Knowbase/PermissionSubvisibility', params);
        const html = await response.text();
        $(this.#advancedContent).html(html); // jQuery is needed here to run scripts
    }

    /**
     * Submit the add-access form through AJAX and update the list in place
     * instead of reloading the whole page.
     *
     * @param {SubmitEvent} e
     */
    async #onSubmit(e)
    {
        e.preventDefault();

        const list = document.querySelector('[data-glpi-permissions-list]');
        if (!list) {
            return;
        }

        this.#submitBtn.disabled = true;

        try {
            const formData = new FormData(this.#form);
            // The submit button is not part of FormData when submitted
            // programmatically, so flag the action explicitly.
            formData.set('addvisibility', '1');

            const response = await post('Knowbase/AddPermission', formData);

            const data = await response.json();

            // Drop the "not visible to anyone" placeholder if it is present
            list.querySelector('[data-testid="empty-permissions"]')?.remove();

            // Append the freshly rendered entry and enable its tooltips
            list.insertAdjacentHTML('beforeend', data.html);
            window.initTooltips(list.lastElementChild);

            this.#resetForm();

            glpi_toast_info(__('Access added successfully'));
        } finally {
            this.#submitBtn.disabled = false;
        }
    }

    #resetForm()
    {
        // Resetting the type dropdown triggers the change handler, which hides
        // the item/recursive/submit controls and clears the advanced options.
        $(this.#dropdown).val('0').trigger('change');
    }

    #bindEvents()
    {
        this.#form.addEventListener('submit', (e) => this.#onSubmit(e));

        // Handle itemtype changes
        // Note: select2 events only work with jQuery handlers
        $(this.#dropdown).on('change', async (e) => {
            const requestId = ++this.#visibilityRequestId;
            const type = e.target.value;
            this.#resetAdvanced();

            // No type selected: hide item dropdown
            if (type === '' || type === '0') {
                this.#visibility.innerHTML = '';
                this.#visibility.classList.add('d-none');
                this.#visibilityRecursive.classList.add('d-none');
                this.#submitBtn.classList.add('d-none');
                this.#advancedToggle.classList.add('d-none');
                return;
            }

            const html = await this.#loadVisibility(type);
            if (requestId !== this.#visibilityRequestId) {
                return;
            }

            $(this.#visibility).html(html);
            this.#visibility.classList.remove('d-none');
            this.#submitBtn.classList.remove('d-none');

            if (type === 'Entity') {
                // Specific layout for entities (child entities dropdown)
                this.#visibilityRecursive.classList.remove('d-none');
                this.#advancedToggle.classList.add('d-none');
            } else {
                // Groups and profiles have access to advanced options
                this.#visibilityRecursive.classList.add('d-none');

                if (type === 'Group' || type === 'Profile') {
                    this.#advancedToggle.classList.remove('d-none');
                } else {
                    this.#advancedToggle.classList.add('d-none');
                }
            }
        });

        // Handle advanced options toggle
        this.#advancedToggle.addEventListener('click', async () => {
            this.#advancedVisible = !this.#advancedVisible;

            if (this.#advancedVisible) {
                // Show advanced options
                this.#advancedBlock.classList.remove('d-none');
                await this.#loadSubvisibility(this.#dropdown.value);
                const html = `<i class="ti ti-settings me-1" aria-hidden="true"></i>${hide_label}`;
                this.#advancedToggle.innerHTML = html;
            } else {
                // Hide advanced options
                this.#advancedBlock.classList.add('d-none');
                this.#advancedContent.innerHTML = '';
                const html = `<i class="ti ti-settings me-1" aria-hidden="true"></i>${show_label}`;
                this.#advancedToggle.innerHTML = html;
            }
        });
    }
}
