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

import { expect, test } from "../../../fixtures/glpi_fixture";
import { KnowbaseItemPage } from "../../../pages/KnowbaseItemPage";
import { Profiles } from "../../../utils/Profiles";
import { collaborationA11yScan } from "../../../utils/Accessibility";
import { getSecondWorkerName, getWorkerName } from "../../../utils/WorkerEntities";

test('Two distinct users open and edit the same article from two isolated browser contexts', async ({
    page,
    secondUserPage,
    profile,
    api,
}) => {
    await profile.set(Profiles.SuperAdmin);
    const article_id = await api.knowbase.createArticle({ name: 'Two-user fixture' });

    try {
        const first = new KnowbaseItemPage(page);
        const second = new KnowbaseItemPage(secondUserPage);
        await first.goto(article_id);
        await second.goto(article_id);

        // Two accounts, not one account in two tabs.
        await first.user_menu.click();
        await expect(first.user_menu_dropdown).toContainText(getWorkerName());
        await second.user_menu.click();
        await expect(second.user_menu_dropdown).toContainText(getSecondWorkerName());
        await first.user_menu.click();
        await second.user_menu.click();
        await expect(first.subject).toHaveText('Two-user fixture');
        await expect(second.subject).toHaveText('Two-user fixture');

        // What one saves, the other gets: both work on the same article.
        await first.editor.enterEditMode();
        await first.editor.setContent('Written by the first user');
        await first.editor.save();

        await second.goto(article_id);
        await second.editor.enterEditMode();
        await expect(second.editor.getEditor()).toHaveText('Written by the first user');

        // The accessibility scan every collaboration component goes through.
        const results = await collaborationA11yScan(secondUserPage).include('[data-glpi-kb-content]').analyze();
        expect(results.violations).toEqual([]);
    } finally {
        await api.purgeItem('KnowbaseItem', article_id, true);
    }
});
