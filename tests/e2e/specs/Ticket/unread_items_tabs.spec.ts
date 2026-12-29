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

import { expect, test } from '../../fixtures/glpi_fixture';
import { TicketPage } from '../../pages/TicketPage';
import { Profiles } from '../../utils/Profiles';
import { getWorkerEntityId, getWorkerUserId } from '../../utils/WorkerEntities';

test.describe('Unread items indicators', () => {
    test('Reading a ticket in a browser tab removes its indicator in the other tabs', async ({
        profile,
        page,
        api,
    }) => {
        await profile.set(Profiles.SuperAdmin);

        // Followups added by the API account: unread for the assigned user
        const title = `Unread indicator ${Date.now()}`;
        const ids: number[] = [];
        for (const suffix of ['read', 'unread']) {
            const id = await api.createItem('Ticket', {
                name: `${title} ${suffix}`,
                content: 'Content',
                entities_id: getWorkerEntityId(),
                _users_id_assign: getWorkerUserId(),
            });
            await api.createItem('ITILFollowup', {
                itemtype: 'Ticket',
                items_id: id,
                content: 'Followup',
            });
            ids.push(id);
        }
        const [read_id, unread_id] = ids;

        // Tab B: the tickets list shows both indicators
        const list_page = new TicketPage(await page.context().newPage());
        await list_page.gotoList(title);
        await expect(list_page.getUnreadIndicator(read_id)).toBeAttached();
        await expect(list_page.getUnreadIndicator(unread_id)).toBeAttached();

        // Tab A: opening the ticket marks its items as read and tells the other tabs
        const ticket_page = new TicketPage(page);
        await ticket_page.goto(read_id);

        // Without reloading tab B, only the indicator of the opened ticket is removed
        await expect(list_page.getUnreadIndicator(read_id)).not.toBeAttached();
        await expect(list_page.getUnreadIndicator(unread_id)).toBeAttached();
    });
});
