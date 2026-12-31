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
import { PlanningPage } from '../../pages/PlanningPage';
import { Profiles } from '../../utils/Profiles';
import { getWorkerEntityId, getWorkerUserId } from '../../utils/WorkerEntities';

test.describe('Planning event click', () => {
    test('clicking a read only event opens its item', async ({ page, profile, api }) => {
        await profile.set(Profiles.SuperAdmin);

        // The task of a closed ticket cannot be updated.
        const name = `e2e_planning_closed_ticket_${Date.now()}_${test.info().parallelIndex}`;
        const tickets_id = await api.createItem('Ticket', {
            name: name,
            content: name,
            entities_id: getWorkerEntityId(),
        });

        const today = new Date();
        const day = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
        await api.createItem('TicketTask', {
            tickets_id: tickets_id,
            content: name,
            users_id_tech: getWorkerUserId(),
            state: 1,
            begin: `${day} 10:00:00`,
            end: `${day} 11:00:00`,
        });
        await api.updateItem('Ticket', tickets_id, { status: 6 });

        const planning_page = new PlanningPage(page);
        await planning_page.goto();
        await planning_page.gotoView('month');
        await planning_page.doOpenEvent(name);

        await expect(page).toHaveURL(new RegExp(`/front/ticket\\.form\\.php\\?id=${tickets_id}$`));
    });
});
