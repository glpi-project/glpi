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
 * Keeps the unread items indicators of all the browser tabs in sync: a tab that reads
 * the items of a parent tells the other tabs, which remove the indicators of this parent.
 */
const channel = typeof BroadcastChannel === 'undefined' ? null : new BroadcastChannel('glpi-unread-items');

/**
 * Tell the other browser tabs that the unread items of a parent have been read.
 *
 * @param {string} itemtype
 * @param {number} items_id
 */
export function notifyRead(itemtype, items_id) {
    channel?.postMessage({itemtype: itemtype, items_id: items_id});
}

function removeIndicators(itemtype, items_id) {
    // Compare the data attributes instead of building a CSS selector with the received values
    document.querySelectorAll('[data-glpi-unread-indicator]').forEach((indicator) => {
        if (
            indicator.dataset.glpiUnreadItemtype === itemtype
            && indicator.dataset.glpiUnreadItemsId === String(items_id)
        ) {
            indicator.remove();
        }
    });
}

channel?.addEventListener('message', (event) => {
    removeIndicators(event.data.itemtype, event.data.items_id);
});
