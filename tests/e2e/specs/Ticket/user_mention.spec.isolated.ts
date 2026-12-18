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

test.describe('User mention', () => {
    // User mentions are only available when notifications are enabled
    test.beforeEach(async ({ profile, general_config }) => {
        await profile.set(Profiles.SuperAdmin);
        await general_config.set({'use_notifications': '1'});
    });

    test.afterEach(async ({ profile, general_config }) => {
        await profile.set(Profiles.SuperAdmin);
        await general_config.set({'use_notifications': '0'}); // Value set by the installer
    });

    test('Autocompleter only displays results of the last search', async ({ page }) => {
        // Shorter searches answer later, as on a large users database
        const searched_terms: string[] = [];
        await page.route('**/ajax/getDropdownUsers.php', async (route) => {
            const term = new URLSearchParams(route.request().postData() ?? '').get('searchText') ?? '';
            searched_terms.push(term);
            await new Promise((resolve) => setTimeout(resolve, 2000 - term.length * 400));
            await route.fulfill({
                json: {results: [{id: term.length + 1, text: `result for "${term}"`}], count: 1},
            }).catch(() => {
                // Request aborted by the autocompleter
            });
        });

        const ticket = new TicketPage(page);
        await ticket.gotoCreationPage();
        const description = ticket.getRichTextByLabel('Description');
        await description.click();
        await description.pressSequentially('@milh', {delay: 100});

        await expect(page.getByRole('menuitem', {name: 'result for "milh"'})).toBeVisible();
        expect(searched_terms).toEqual(['milh']);
    });
});
