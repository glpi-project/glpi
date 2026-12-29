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
import { getWorkerUserId } from '../../utils/WorkerEntities';

test.describe('Planning calendars', () => {
    test.afterEach(async ({ page }) => {
        // The plannings are stored in the preferences of the user shared by all the tests of this worker.
        await new PlanningPage(page).doAddUserCalendar(getWorkerUserId());
    });

    test('a calendar can be added when there is none left', async ({ page, profile }) => {
        await profile.set(Profiles.SuperAdmin);

        const planning_page = new PlanningPage(page);
        await planning_page.goto();
        await expect(planning_page.add_calendar_button).toBeVisible();

        // Delete the only calendar of the user.
        await planning_page.doDeleteUserCalendar(getWorkerUserId());

        await planning_page.goto();
        await expect(planning_page.add_calendar_button).toBeVisible();
    });
});
