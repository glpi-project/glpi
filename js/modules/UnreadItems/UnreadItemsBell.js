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

import { get, post } from '/js/modules/Ajax.js';
import { notifyCount, onMessage } from '/js/modules/UnreadItems/UnreadItemsChannel.js';

/** Delay between two refreshes of the badge, in milliseconds */
const REFRESH_DELAY = 60 * 1000;

class UnreadItemsBell {
    /** @type {HTMLElement} */
    #element;
    /** @type {HTMLElement} */
    #list;
    /** @type {?number} id of the last item displayed, the next page starts after it */
    #last_id = null;
    #has_more = false;
    #loading = false;
    /** @type {number} increased by each loading: the response of an older one is dropped */
    #request = 0;
    /** @type {?Object[]} messages received while a page is loading, applied again to its items */
    #pending_messages = null;

    constructor(element) {
        this.#element = element;
        this.#list = element.querySelector('[data-glpi-unread-bell-list]');

        // the list is loaded again on each opening, it may have changed since the last one
        element.addEventListener('show.bs.dropdown', () => this.#loadPage(true));
        this.#list.addEventListener('scroll', () => {
            const near_bottom = this.#list.scrollTop + this.#list.clientHeight >= this.#list.scrollHeight - 50;
            if (near_bottom && this.#has_more) {
                this.#loadPage(false);
            }
        });
        this.#list.addEventListener('click', (event) => {
            const button = event.target.closest('[data-glpi-unread-bell-toggle]');
            if (button !== null) {
                this.#toggle(button.closest('[data-glpi-unread-bell-entry]'));
            }
        });
        element.querySelector('[data-glpi-unread-bell-read-all]').addEventListener('click', () => this.#readAll());
    }

    /**
     * Update the displayed items with a message of this tab or of another one.
     *
     * @param {{itemtype?: string, items_id?: number, ids?: number[], is_read?: boolean, all_read?: boolean}} message
     */
    applyMessage(message) {
        this.#pending_messages?.push(message);
        this.#list.querySelectorAll('[data-glpi-unread-bell-entry]').forEach((entry) => {
            if (
                message.all_read
                // a parent opened in a tab: all its items have been read
                || (
                    message.itemtype !== undefined
                    && entry.dataset.glpiUnreadBellParentItemtype === message.itemtype
                    && entry.dataset.glpiUnreadBellParentItemsId === String(message.items_id)
                )
            ) {
                this.#displayAsRead(entry, true);
            } else if (message.ids?.includes(Number(entry.dataset.glpiUnreadBellEntry))) {
                this.#displayAsRead(entry, message.is_read);
            }
        });
    }

    /**
     * @param {number} count
     * @param {number} max_count Above it, the server stops counting and the badge shows "99+"
     */
    displayCount(count, max_count) {
        const badge = this.#element.querySelector('[data-glpi-unread-bell-count]');
        badge.textContent = count > max_count ? `${max_count}+` : String(count);
        badge.classList.toggle('d-none', count === 0);
    }

    /**
     * @param {boolean} first_page
     */
    async #loadPage(first_page) {
        // a first page replaces a loading in progress, a next page is not asked twice
        if (this.#loading && !first_page) {
            return;
        }
        const request = ++this.#request;
        this.#loading = true;
        this.#pending_messages = [];
        let data;
        try {
            const query = first_page || this.#last_id === null ? '' : `?before=${this.#last_id}`;
            data = await (await get(`UnreadItem/Bell/Entries${query}`)).json();
        } catch (error) {
            if (request === this.#request) {
                this.#pending_messages = null;
            }
            throw error;
        } finally {
            if (request === this.#request) {
                this.#loading = false;
            }
        }
        if (request !== this.#request) {
            return;
        }

        if (first_page) {
            this.#list.innerHTML = '';
            this.#list.scrollTop = 0;
        }
        this.#list.insertAdjacentHTML('beforeend', data.html);
        this.#last_id = data.last_id;
        this.#has_more = data.has_more;

        // the changes made meanwhile, in this tab or another one, are not in the response
        const pending_messages = this.#pending_messages;
        this.#pending_messages = null;
        pending_messages.forEach((message) => this.applyMessage(message));
        if (pending_messages.length === 0) {
            notifyCount(data.count);
        }

        // an open list that cannot scroll would never ask for the next page
        const menu_open = this.#element.querySelector('.dropdown-menu').classList.contains('show');
        if (this.#has_more && menu_open && this.#list.scrollHeight <= this.#list.clientHeight) {
            this.#loadPage(false);
            return;
        }
        this.#element.querySelector('[data-glpi-unread-bell-empty]')
            .classList.toggle('d-none', this.#list.children.length > 0 || this.#has_more);
    }

    /**
     * @param {HTMLElement} entry
     */
    async #toggle(entry) {
        const is_read = entry.dataset.glpiUnreadBellRead === '1';
        const action = is_read ? 'Unread' : 'Read';
        const response = await post(`UnreadItem/${entry.dataset.glpiUnreadBellEntry}/${action}`);
        const data = await response.json();
        const changes = {ids: [Number(entry.dataset.glpiUnreadBellEntry)], is_read: !is_read};
        if (data.parent) {
            // nothing left unread in the parent: the lists remove its indicator
            changes.itemtype = data.parent.itemtype;
            changes.items_id = data.parent.items_id;
        }
        notifyCount(data.count, changes);
    }

    async #readAll() {
        const response = await post('UnreadItem/ReadAll');
        notifyCount((await response.json()).count, {all_read: true});
    }

    /**
     * @param {HTMLElement} entry
     * @param {boolean} is_read
     */
    #displayAsRead(entry, is_read) {
        entry.dataset.glpiUnreadBellRead = is_read ? '1' : '0';
        entry.classList.toggle('opacity-50', is_read);
        const button = entry.querySelector('[data-glpi-unread-bell-toggle]');
        button.title = is_read ? __('Mark as unread') : __('Mark as read');
        button.querySelector('i').classList.toggle('ti-mail', is_read);
        button.querySelector('i').classList.toggle('ti-mail-opened', !is_read);
    }
}

// The header is rendered twice (mobile and desktop layouts): the bells share a single refresh
const bells = [...document.querySelectorAll('[data-glpi-unread-bell]')].map((element) => new UnreadItemsBell(element));

if (bells.length > 0) {
    const first_bell = document.querySelector('[data-glpi-unread-bell]');
    const max_count = Number(first_bell.dataset.glpiUnreadBellMax);
    let count = Number(first_bell.dataset.glpiUnreadBellValue);
    let last_refresh = Date.now();
    let timer = null;
    /** number of messages received, a refresh started before the last one is out of date */
    let changes = 0;

    const setCount = (new_count) => {
        count = new_count;
        bells.forEach((bell) => bell.displayCount(count, max_count));
    };

    const refresh = async () => {
        last_refresh = Date.now();
        const changes_before = changes;
        let response;
        try {
            response = await fetch(`${CFG_GLPI.root_doc}/UnreadItem/Bell/Count`, {
                headers: {'X-Requested-With': 'XMLHttpRequest'},
            });
        } catch {
            // network error: the next refresh tries again
            return;
        }
        if (response.status === 401) {
            // the session has expired: stop calling the server until the next page load
            clearInterval(timer);
            return;
        }
        if (!response.ok) {
            return;
        }
        const data = await response.json();
        // a count changed meanwhile is more recent than this response
        if (changes === changes_before) {
            notifyCount(data.count);
        }
    };

    // a hidden tab does not call the server, it refreshes as soon as it is shown again
    timer = setInterval(() => {
        if (document.visibilityState === 'visible') {
            refresh();
        }
    }, REFRESH_DELAY);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible' && Date.now() - last_refresh >= REFRESH_DELAY) {
            refresh();
        }
    });

    // the changes of the other tabs and of the timeline come with the messages, without calling the server
    onMessage((message) => {
        changes++;
        if (message.count !== undefined) {
            setCount(message.count);
        } else if (message.read_count > 0) {
            if (count > max_count) {
                // "99+": the exact number is unknown, ask the server
                refresh();
            } else {
                setCount(Math.max(0, count - message.read_count));
            }
        }
        bells.forEach((bell) => bell.applyMessage(message));
    });
}
