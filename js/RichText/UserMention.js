/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @copyright 2003-2014 by the INDEPNET Development Team.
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

/* global tinymce */
/* global _ */

window.GLPI = window.GLPI || {};
window.GLPI.RichText = window.GLPI.RichText || {};

/**
 * User mention rich text autocompleter.
 *
 * @since 10.0.0
 */
window.GLPI.RichText.UserMention = class {

    /**
    * @param {Editor} editor
    * @param {number} activeEntity
    * @param {string} idorToken
    * @param {Array} mentionsOptions
    */
    constructor(editor, activeEntity, idorToken, mentionsOptions) {
        this.editor = editor;
        this.activeEntity = activeEntity;
        this.idorToken = idorToken;
        this.mentionsOptions = mentionsOptions;
        this.fetchTimeout = null;
        this.fetchRequest = null;
    }

    /**
    * Register as autocompleter to editor.
    *
    * @returns {void}
    */
    register() {
        // Register autocompleter
        this.editor.ui.registry.addAutocompleter(
            'user_mention',
            {
                trigger: '@',
                minChars: 0,
                fetch: (pattern) => {
                    return this.fetchItems(pattern);
                },
                onAction: (autocompleteApi, range, value) => {
                    this.mentionUser(autocompleteApi, range, value);
                }
            }
        );
        this.editor.on('AutocompleterEnd', () => this.cancelPendingFetch());
    }

    /**
    * Fetch autocompleter items.
    *
    * @private
    *
    * @param {string} pattern
    *
    * @returns {Promise}
    */
    fetchItems(pattern) {
        // Superseded lookups are left pending so TinyMCE never displays stale results
        this.cancelPendingFetch();

        return new Promise(
            (resolve) => {
                this.fetchTimeout = setTimeout(() => this.sendFetchRequest(pattern, resolve), 500);
            }
        );
    }

    /**
    * Cancel the delayed or running search request, if any.
    *
    * @private
    *
    * @returns {void}
    */
    cancelPendingFetch() {
        clearTimeout(this.fetchTimeout);
        if (this.fetchRequest !== null) {
            this.fetchRequest.abort();
            this.fetchRequest = null;
        }
    }

    /**
    * Send the autocompleter search request.
    *
    * @private
    *
    * @param {string} pattern
    * @param {Function} resolve
    *
    * @returns {void}
    */
    sendFetchRequest(pattern, resolve) {
        const request = $.post(
            `${CFG_GLPI.root_doc}/ajax/getDropdownUsers.php`,
            {
                entity_restrict: this.activeEntity,
                right: 'all',
                display_emptychoice: 0,
                searchText: pattern,
                _idor_token: this.idorToken,
            }
        );
        this.fetchRequest = request;
        request.then(
            (data) => {
                // jQuery runs this callback asynchronously, the request may have been superseded after completing
                if (this.fetchRequest !== request) {
                    return;
                }
                this.fetchRequest = null;
                let results = data.results;

                if (!this.mentionsOptions.full) {
                    const allowedIds = this.mentionsOptions.users;
                    results = results.filter(user => allowedIds.includes(user.id));
                }

                const items = results.map(
                    (user) => {
                        return {
                            type: 'autocompleteitem',
                            value: JSON.stringify({id: user.id, name: user.text}),
                            text: user.text,
                            // TODO user picture icon: ''
                        };
                    }
                );
                resolve(items);
            }
        );
    }

    /**
    * Add mention to selected user in editor.
    *
    * @private
    *
    * @param {AutocompleterInstanceApi} autocompleteApi
    * @param {Range} range
    * @param {string} value
    *
    * @returns {void}
    */
    mentionUser(autocompleteApi, range, value) {
        const user = JSON.parse(value);

        this.editor.selection.setRng(range);
        this.editor.insertContent(this.generateUserMentionHtml(user));

        autocompleteApi.hide();
    }

    /**
    * Generates HTML code to insert in editor.
    *
    * @private
    *
    * @param {Object} user
    *
    * @returns {string}
    */
    generateUserMentionHtml(user) {
        return `<span contenteditable="false"
                    data-user-mention="true"
                    data-user-id="${_.escape(user.id)}">@${_.escape(user.name)}</span>&nbsp;`;
    }
};
