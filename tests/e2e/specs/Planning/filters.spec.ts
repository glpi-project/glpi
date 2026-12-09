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
import { getWorkerEntityId } from '../../utils/WorkerEntities';

test.describe('Planning filters', () => {
    let group_filter_key: string|null = null;

    test.afterEach(async ({ request }) => {
        // The plannings are stored in the preferences of the user shared by all the tests of this worker.
        if (group_filter_key === null) {
            return;
        }
        const response = await request.post('/ajax/planning.php', {
            form: {
                action: 'delete_filter',
                filter: group_filter_key,
                type: 'group_users',
            },
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
            },
        });
        expect(response.ok()).toBe(true);
        group_filter_key = null;
    });

    test('users of a group can be displayed one by one', async ({ page, profile, api, request }) => {
        await profile.set(Profiles.SuperAdmin);

        // Create a group with two users, each of them having an event planned today.
        const suffix = `${Date.now()}_${test.info().parallelIndex}`;
        const group_name = `e2e_planning_group_${suffix}`;
        const groups_id = await api.createItem('Group', {
            name: group_name,
            entities_id: getWorkerEntityId(),
        });

        const today = new Date();
        const day = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
        const users: {name: string, event: string}[] = [];
        for (const index of [1, 2]) {
            const user = {
                name: `e2e_planning_user_${index}_${suffix}`,
                event: `e2e_planning_event_${index}_${suffix}`,
            };
            const users_id = await api.createItem('User', {
                name: user.name,
                realname: user.name,
                entities_id: getWorkerEntityId(),
            });
            await api.createItem('Group_User', {
                groups_id: groups_id,
                users_id: users_id,
            });
            await api.createItem('PlanningExternalEvent', {
                name: user.event,
                text: user.event,
                users_id: users_id,
                entities_id: getWorkerEntityId(),
                state: 1,
                begin: `${day} 10:00:00`,
                end: `${day} 11:00:00`,
            });
            users.push(user);
        }

        // Add the users of the group to the planning.
        const planning_page = new PlanningPage(page);
        await planning_page.goto();
        group_filter_key = `group_${groups_id}_users`;
        const response = await request.post('/front/planning.form.php', {
            form: {
                action: 'send_add_group_users_form',
                groups_id: groups_id,
            },
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
            },
        });
        expect(response.ok()).toBe(true);

        const group_checkbox = page.getByRole('checkbox', { name: group_name });
        const user_1_checkbox = page.getByRole('checkbox', { name: users[0].name });
        const user_2_checkbox = page.getByRole('checkbox', { name: users[1].name });
        const event_1 = page.getByText(users[0].event);
        const event_2 = page.getByText(users[1].event);

        const reload = async () => {
            await planning_page.goto();
            await planning_page.gotoView('month');
            await expect(group_checkbox).toBeVisible();
        };
        const expandGroup = async () => {
            await page.getByRole('listitem')
                .filter({ has: group_checkbox })
                .getByTitle('Toggle filters')
                .click();
            await expect(user_1_checkbox).toBeVisible();
        };

        // All the users of the group are displayed by default.
        await reload();
        await expandGroup();
        await expect(user_1_checkbox).toBeChecked();
        await expect(user_2_checkbox).toBeChecked();
        await expect(event_1).toBeVisible();
        await expect(event_2).toBeVisible();

        // Unchecking the group hides all its users.
        await group_checkbox.uncheck();
        await expect(user_1_checkbox).not.toBeChecked();
        await expect(user_2_checkbox).not.toBeChecked();
        await expect(event_1).toBeHidden();
        await expect(event_2).toBeHidden();

        // A single user can then be displayed without checking the group again.
        await user_1_checkbox.check();
        await expect(event_1).toBeVisible();
        await expect(event_2).toBeHidden();

        // The choice is kept when the planning is displayed again (a partially displayed group is expanded).
        await reload();
        await expect(user_1_checkbox).toBeChecked();
        await expect(user_2_checkbox).not.toBeChecked();
        await expect(event_1).toBeVisible();
        await expect(event_2).toBeHidden();

        // Checking the group displays all its users, and this is kept too.
        await group_checkbox.check();
        await expect(event_2).toBeVisible();
        await reload();
        await expandGroup();
        await expect(user_1_checkbox).toBeChecked();
        await expect(user_2_checkbox).toBeChecked();
        await expect(event_1).toBeVisible();
        await expect(event_2).toBeVisible();
    });
});
