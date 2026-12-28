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

test.describe('Planning on mobile', () => {
    const portrait = { width: 390, height: 664 };
    const landscape = { width: 750, height: 340 };

    for (const [orientation, viewport] of Object.entries({ portrait, landscape })) {
        test(`the whole day is displayed by scrolling the page in ${orientation}`, async ({ page, profile }) => {
            await profile.set(Profiles.SuperAdmin);
            await page.setViewportSize(viewport);

            const planning_page = new PlanningPage(page);
            await planning_page.goto();
            await planning_page.gotoView('week');
            await expect(planning_page.getTimeSlot('8am')).toBeVisible();

            await planning_page.doScrollToBottom();
            await expect(planning_page.getTimeSlot('7pm')).toBeInViewport();
        });
    }

    test('the whole day is displayed after the screen becomes small', async ({ page, profile }) => {
        await profile.set(Profiles.SuperAdmin);

        const planning_page = new PlanningPage(page);
        await planning_page.goto();
        await planning_page.gotoView('week');
        await expect(planning_page.getTimeSlot('8am')).toBeVisible();

        await page.setViewportSize(portrait);
        await planning_page.doScrollToBottom();
        await expect(planning_page.getTimeSlot('7pm')).toBeInViewport();
    });
});
