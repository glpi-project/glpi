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
import { Profiles } from '../../utils/Profiles';

test.describe('Unread items indicators', () => {
    test('Reading a ticket in a tab removes its indicators in the other tabs', async ({
        profile,
        page,
    }) => {
        await profile.set(Profiles.SuperAdmin);

        // Tab B: a list showing the indicators of two tickets, as rendered by the server
        const list_page = await page.context().newPage();
        await list_page.goto('/front/ticket.php');
        await list_page.evaluate(() => {
            for (const items_id of ['1001', '1002']) {
                const indicator = document.createElement('span');
                indicator.dataset.glpiUnreadIndicator = '';
                indicator.dataset.glpiUnreadItemtype = 'Ticket';
                indicator.dataset.glpiUnreadItemsId = items_id;
                indicator.dataset.testid = `unread-${items_id}`;
                document.body.append(indicator);
            }
        });
        await expect(list_page.getByTestId('unread-1001')).toBeAttached();

        // Tab A: the ticket page tells the other tabs that ticket 1001 has been read
        await page.goto('/front/ticket.php');
        await page.evaluate(async () => {
            const { notifyRead } = await import('/js/modules/UnreadItems/UnreadItemsChannel.js');
            notifyRead('Ticket', 1001);
        });

        // Without reloading, only the indicator of ticket 1001 is removed
        await expect(list_page.getByTestId('unread-1001')).not.toBeAttached();
        await expect(list_page.getByTestId('unread-1002')).toBeAttached();
    });
});
