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
import { UnreadItemsBellPage } from '../../pages/UnreadItemsBellPage';
import { Profiles } from '../../utils/Profiles';
import { getWorkerEntityId, getWorkerUserId } from '../../utils/WorkerEntities';
import { Api } from '../../utils/Api';

/**
 * Create a ticket with a followup added by the API account: unread for the assigned user.
 */
async function createTicketWithUnreadFollowup(api: Api, name: string): Promise<number> {
    const id = await api.createItem('Ticket', {
        name: name,
        content: 'Content',
        entities_id: getWorkerEntityId(),
        _users_id_assign: getWorkerUserId(),
    });
    await api.createItem('ITILFollowup', {
        itemtype: 'Ticket',
        items_id: id,
        content: 'Followup',
    });

    return id;
}

test.describe('Unread items bell', () => {
    test('Marking items as read, unread then all as read updates the badge', async ({
        profile,
        page,
        api,
    }) => {
        await profile.set(Profiles.SuperAdmin);
        const bell = new UnreadItemsBellPage(page);

        // The worker user may keep unread items of previous runs
        await bell.goto();
        await bell.doOpen();
        await bell.doMarkAllAsRead();
        await expect(bell.badge).toBeHidden();

        const ticket_a = await createTicketWithUnreadFollowup(api, `Unread bell A ${Date.now()}`);
        const ticket_b = await createTicketWithUnreadFollowup(api, `Unread bell B ${Date.now()}`);

        await bell.goto();
        await expect(bell.badge).toHaveText('2');
        await bell.doOpen();
        await expect(bell.getTicketEntries(ticket_a)).toHaveCount(1);
        await expect(bell.getTicketEntries(ticket_b)).toHaveCount(1);

        // Only the item of ticket A is read
        await bell.doToggleRead(ticket_a);
        await expect(bell.badge).toHaveText('1');
        await expect(bell.getTicketEntries(ticket_b)).toHaveAttribute('data-glpi-unread-bell-read', '0');

        await bell.doToggleRead(ticket_a);
        await expect(bell.badge).toHaveText('2');

        await bell.doMarkAllAsRead();
        await expect(bell.badge).toBeHidden();
        await expect(bell.getTicketEntries(ticket_b)).toHaveAttribute('data-glpi-unread-bell-read', '1');
    });

    test('Reading a ticket in a browser tab updates the bell of the other tabs', async ({
        profile,
        page,
        api,
    }) => {
        await profile.set(Profiles.SuperAdmin);

        const bell = new UnreadItemsBellPage(await page.context().newPage());
        await bell.goto();
        await bell.doOpen();
        await bell.doMarkAllAsRead();
        await expect(bell.badge).toBeHidden();

        const ticket_id = await createTicketWithUnreadFollowup(api, `Unread bell tabs ${Date.now()}`);
        await bell.goto();
        await expect(bell.badge).toHaveText('1');
        await bell.doOpen();
        await expect(bell.getTicketEntries(ticket_id)).toHaveAttribute('data-glpi-unread-bell-read', '0');

        // Opening the ticket in another tab updates the badge and the open list without reloading
        await new TicketPage(page).goto(ticket_id);
        await expect(bell.badge).toBeHidden();
        await expect(bell.getTicketEntries(ticket_id)).toHaveAttribute('data-glpi-unread-bell-read', '1');
    });
});
