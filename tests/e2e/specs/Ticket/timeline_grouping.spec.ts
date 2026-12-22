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

test('Consecutive entries of the same author are grouped and follow the timeline filter', async ({ profile, page, api }) => {
    await profile.set(Profiles.SuperAdmin);

    // The worker user writes the description and the task, "glpi" (ID 2) the followups.
    // Explicit dates keep the order of the timeline: description, two followups, task, followup.
    const other_author = 2;
    const ticket_id = await api.createItem('Ticket', {
        name: 'Test timeline grouping',
        content: 'Description',
        date: '2025-01-01 09:00:00',
        entities_id: getWorkerEntityId(),
    });
    await api.createItem('ITILFollowup', {
        items_id: ticket_id,
        itemtype: 'Ticket',
        content: 'First followup',
        users_id: other_author,
        date: '2025-01-01 10:00:00',
    });
    await api.createItem('ITILFollowup', {
        items_id: ticket_id,
        itemtype: 'Ticket',
        content: 'Second followup',
        users_id: other_author,
        date: '2025-01-01 11:00:00',
    });
    await api.createItem('TicketTask', {
        tickets_id: ticket_id,
        content: 'Task of the worker',
        users_id: getWorkerUserId(),
        date: '2025-01-01 12:00:00',
    });
    await api.createItem('ITILFollowup', {
        items_id: ticket_id,
        itemtype: 'Ticket',
        content: 'Third followup',
        users_id: other_author,
        date: '2025-01-01 13:00:00',
    });

    const ticket = new TicketPage(page);
    await ticket.goto(ticket_id);

    const followups = page.getByTestId('timeline-ITILFollowup');
    const first_followup = followups.filter({ hasText: 'First followup' });
    const second_followup = followups.filter({ hasText: 'Second followup' });
    const third_followup = followups.filter({ hasText: 'Third followup' });
    const task = page.getByTestId('timeline-TicketTask').filter({ hasText: 'Task of the worker' });

    // Only the second consecutive entry of an author is grouped, not an entry of another author
    await expect(first_followup).not.toHaveClass(/\btimeline-grouped\b/);
    await expect(second_followup).toHaveClass(/\btimeline-grouped\b/);
    await expect(task).not.toHaveClass(/\btimeline-grouped\b/);
    await expect(third_followup).not.toHaveClass(/\btimeline-grouped\b/);

    // Hiding the tasks makes the third followup follow the second one: it joins the group
    await page.getByRole('button', { name: 'Timeline filter' }).click();
    const tasks_filter = page.getByRole('checkbox', { name: 'Tasks', exact: true });
    await tasks_filter.uncheck();
    await expect(task).toBeHidden();
    await expect(third_followup).toHaveClass(/\btimeline-grouped\b/);

    // Showing them again splits the group
    await tasks_filter.check();
    await expect(task).toBeVisible();
    await expect(third_followup).not.toHaveClass(/\btimeline-grouped\b/);
});
