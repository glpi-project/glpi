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
    let group_calendar_key: string|null = null;

    test.afterEach(async ({ page }) => {
        // The plannings are stored in the preferences of the user shared by all the tests of this worker.
        if (group_calendar_key !== null) {
            await new PlanningPage(page).doDeleteCalendar(group_calendar_key, 'group_users');
            group_calendar_key = null;
        }
    });

    test('users of a group can be displayed one by one', async ({ page, profile, api }) => {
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

        const planning_page = new PlanningPage(page);
        const group_checkbox = planning_page.getCalendarCheckbox(group_name);
        const user_1_checkbox = planning_page.getCalendarCheckbox(users[0].name);
        const user_2_checkbox = planning_page.getCalendarCheckbox(users[1].name);
        const event_1 = planning_page.getEvent(users[0].event);
        const event_2 = planning_page.getEvent(users[1].event);

        // All the users of the group are displayed by default.
        await planning_page.goto();
        group_calendar_key = await planning_page.doAddUsersOfGroupCalendar(groups_id);
        await planning_page.goto();
        await planning_page.gotoView('month');
        await planning_page.doExpandUsersOfGroupCalendar(group_name);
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
        await expect(group_checkbox).not.toBeChecked();
        await expect(event_1).toBeVisible();
        await expect(event_2).toBeHidden();

        // The choice is kept when the planning is displayed again.
        await planning_page.goto();
        await planning_page.gotoView('month');
        await expect(user_1_checkbox).toBeChecked();
        await expect(user_2_checkbox).not.toBeChecked();
        await expect(event_1).toBeVisible();
        await expect(event_2).toBeHidden();

        // Checking the group displays all its users, and this is kept too.
        await group_checkbox.check();
        await expect(event_2).toBeVisible();
        await planning_page.goto();
        await planning_page.gotoView('month');
        await planning_page.doExpandUsersOfGroupCalendar(group_name);
        await expect(user_1_checkbox).toBeChecked();
        await expect(user_2_checkbox).toBeChecked();
        await expect(event_1).toBeVisible();
        await expect(event_2).toBeVisible();

        // The checkbox of the group follows its users.
        await user_2_checkbox.uncheck();
        await expect(group_checkbox).not.toBeChecked();
        await user_2_checkbox.check();
        await expect(group_checkbox).toBeChecked();
    });
});
