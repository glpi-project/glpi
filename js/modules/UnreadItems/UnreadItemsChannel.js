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

/**
 * Keeps the unread items indicators and the bell of all the browser tabs in sync.
 * A message is sent to the other tabs and also handled by the current one.
 */
const channel = typeof BroadcastChannel === 'undefined' ? null : new BroadcastChannel('glpi-unread-items');

/** @type {function(Object): void[]} */
const listeners = [];

function dispatch(message) {
    listeners.forEach((listener) => listener(message));
}

function send(message) {
    channel?.postMessage(message);
    dispatch(message);
}

/**
 * Run the callback for each message, sent by this tab or by another one.
 *
 * @param {function(Object): void} listener
 */
export function onMessage(listener) {
    listeners.push(listener);
}

/**
 * Tell the browser tabs that the unread items of a parent have been read.
 *
 * @param {string} itemtype
 * @param {number} items_id
 * @param {number} read_count Number of items that have just been read, taken off the bell badges
 */
export function notifyRead(itemtype, items_id, read_count) {
    send({itemtype: itemtype, items_id: items_id, read_count: read_count});
}

/**
 * Tell the browser tabs that the number of unread items of the user has changed.
 *
 * @param {number} count
 * @param {{ids?: number[], is_read?: boolean, all_read?: boolean, itemtype?: string, items_id?: number}} changes
 *        Items whose state has changed, and the parent left without unread items
 */
export function notifyCount(count, changes = {}) {
    send({...changes, count: count});
}

/**
 * @param {?string} itemtype null for all the parents
 * @param {?number} items_id
 */
function removeIndicators(itemtype, items_id) {
    // Compare the data attributes instead of building a CSS selector with the received values
    document.querySelectorAll('[data-glpi-unread-indicator]').forEach((indicator) => {
        if (
            itemtype === null
            || (
                indicator.dataset.glpiUnreadItemtype === itemtype
                && indicator.dataset.glpiUnreadItemsId === String(items_id)
            )
        ) {
            indicator.remove();
        }
    });
}

onMessage((message) => {
    if (message.all_read) {
        removeIndicators(null, null);
    } else if (message.itemtype !== undefined) {
        removeIndicators(message.itemtype, message.items_id);
    }
});
channel?.addEventListener('message', (event) => {
    dispatch(event.data);
});
