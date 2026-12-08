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
import { KnowbaseApi } from '../../../utils/KnowbaseApi';
import { Profiles } from "../../../utils/Profiles";
import { getWorkerEntityId } from "../../../utils/WorkerEntities";
import { getUniqueName } from "../../../utils/Random";

test.describe('Knowledge Base Editor - Core', () => {
    test('Can enter edit mode', async ({ page, profile, api }) => {
        await profile.set(Profiles.SuperAdmin);
        const kb = new KnowbaseItemPage(page);

        const id = await api.createItem('KnowbaseItem', {
            name: 'Test enter edit mode',
            entities_id: getWorkerEntityId(),
            answer: '<p>Initial content</p>',
        });

        await kb.goto(id);
        await kb.editor.assertContainsText('Initial content');

        await kb.editor.enterEditMode();

        await expect(page.getByTestId('save-button')).toBeVisible();
        await expect(page.getByTestId('cancel-button')).toBeVisible();
        await expect(page.getByTestId('edit-button')).toBeHidden();
    });

    test('Can save content and persist after reload', async ({ page, profile, api }) => {
        await profile.set(Profiles.SuperAdmin);
        const kb = new KnowbaseItemPage(page);

        const id = await api.createItem('KnowbaseItem', {
            name: 'Test save and persist',
            entities_id: getWorkerEntityId(),
            answer: '<p>Original</p>',
        });

        await kb.goto(id);
        await kb.editor.enterEditMode();
        await kb.editor.setContent('Updated content');
        await kb.editor.save();

        await kb.editor.assertContainsText('Updated content');

        await page.reload();
        await kb.editor.assertContainsText('Updated content');
    });

    test('Cancel discards changes', async ({ page, profile, api }) => {
        await profile.set(Profiles.SuperAdmin);
        const kb = new KnowbaseItemPage(page);

        const id = await api.createItem('KnowbaseItem', {
            name: 'Test cancel',
            entities_id: getWorkerEntityId(),
            answer: '<p>Original content</p>',
        });

        await kb.goto(id);
        await kb.editor.enterEditMode();
        await kb.editor.setContent('This should be discarded');
        await kb.editor.cancel();

        await kb.editor.assertContainsText('Original content');
    });

    test('Text and background colors from existing content are kept after edit and save', async ({ page, profile, api }) => {
        await profile.set(Profiles.SuperAdmin);
        const kb = new KnowbaseItemPage(page);

        // Both formats TinyMCE may have stored: rgb() and hex.
        const id = await api.createItem('KnowbaseItem', {
            name: 'Test colors kept on edit',
            entities_id: getWorkerEntityId(),
            answer: '<p><span style="color: rgb(224, 62, 45);">Red text</span> and <span style="background-color: #FBEEB8;">yellow background</span>.</p>',
        });

        await kb.goto(id);
        await kb.editor.enterEditMode();
        // Same rendering while editing as in read mode.
        const editor = kb.editor.getEditor();
        await expect(editor.getByText('Red text', { exact: true })).toHaveCSS('color', 'rgb(224, 62, 45)');
        await expect(editor.getByText('yellow background', { exact: true })).toHaveCSS('background-color', 'rgb(251, 238, 184)');
        await kb.editor.pressKey('Control+End');
        await kb.editor.typeText(' edited');
        await kb.editor.save();

        await page.reload();
        await kb.editor.assertContainsText('edited');
        await expect(page.getByText('Red text', { exact: true })).toHaveCSS('color', 'rgb(224, 62, 45)');
        await expect(page.getByText('yellow background', { exact: true })).toHaveCSS('background-color', 'rgb(251, 238, 184)');
    });

    test('Can edit title inline', async ({ page, profile, api }) => {
        await profile.set(Profiles.SuperAdmin);
        const kb = new KnowbaseItemPage(page);

        const id = await api.createItem('KnowbaseItem', {
            name: 'Original Title',
            entities_id: getWorkerEntityId(),
            answer: '<p>Some content</p>',
        });

        await kb.goto(id);
        await expect(kb.subject).toHaveText('Original Title');

        await kb.editor.enterEditMode();

        // Title should be contenteditable
        await expect(kb.subject).toHaveAttribute('contenteditable', 'true');

        // Clear and type new title
        await kb.subject.click();
        await page.keyboard.press('Control+a');
        await page.keyboard.type('Updated Title');

        await kb.editor.save();

        await expect(kb.subject).toHaveText('Updated Title');

        // Verify persistence after reload
        await page.reload();
        await expect(kb.subject).toHaveText('Updated Title');
    });

    test('Enter in title moves focus to editor', async ({ page, profile, api }) => {
        await profile.set(Profiles.SuperAdmin);
        const kb = new KnowbaseItemPage(page);

        const id = await api.createItem('KnowbaseItem', {
            name: 'Focus Test Title',
            entities_id: getWorkerEntityId(),
            answer: '<p>Editor content</p>',
        });

        await kb.goto(id);
        await kb.editor.enterEditMode();

        await kb.subject.click();
        await page.keyboard.press('Enter');

        // The ProseMirror editor should now be focused
        await expect(kb.editor.getEditor()).toBeFocused();
    });

    test('Cancel restores original title', async ({ page, profile, api }) => {
        await profile.set(Profiles.SuperAdmin);
        const kb = new KnowbaseItemPage(page);

        const id = await api.createItem('KnowbaseItem', {
            name: 'Title Before Cancel',
            entities_id: getWorkerEntityId(),
            answer: '<p>Content</p>',
        });

        await kb.goto(id);
        await expect(kb.subject).toHaveText('Title Before Cancel');

        await kb.editor.enterEditMode();

        // Modify the title
        await kb.subject.click();
        await page.keyboard.press('Control+a');
        await page.keyboard.type('Modified Title');
        await expect(kb.subject).toHaveText('Modified Title');

        // Cancel should restore
        await kb.editor.cancel();
        await expect(kb.subject).toHaveText('Title Before Cancel');
        await expect(kb.subject).toHaveAttribute('contenteditable', 'false');
    });

    test('Renaming an article updates its name in the aside tree', async ({
        page,
        profile,
        api,
    }) => {
        await profile.set(Profiles.SuperAdmin);
        const kb = new KnowbaseItemPage(page);

        const parent_name   = getUniqueName(`E2E Parent`);
        const original_name = getUniqueName(`Original article`);
        const renamed_name  = getUniqueName(`Renamed article`);

        const parent_id = await api.createItem('KnowbaseItem', {
            name: parent_name,
            answer: '<p>Parent content</p>',
            entities_id: getWorkerEntityId(),
        });
        const article_id = await api.createItem('KnowbaseItem', {
            name: original_name,
            answer: '<p>Some content</p>',
            entities_id: getWorkerEntityId(),
            _parents: [parent_id],
        });

        await kb.goto(article_id);

        // The aside tree shows the original name.
        await expect(kb.getAsideCategoryArticle(parent_name, original_name)).toBeVisible();

        // Rename the article inline.
        await kb.editor.enterEditMode();
        await kb.subject.click();
        await page.keyboard.press('Control+a');
        await page.keyboard.type(renamed_name);
        await kb.editor.save();

        await expect(kb.subject).toHaveText(renamed_name);

        // The aside tree reflects the new name without a page reload.
        await expect(kb.getAsideCategoryArticle(parent_name, renamed_name)).toBeVisible();
        await expect(kb.getAsideCategoryArticle(parent_name, original_name)).toBeHidden();
    });

    test('Renaming a favorited article updates its name in the favorites section', async ({
        page,
        profile,
        api,
    }) => {
        await profile.set(Profiles.SuperAdmin);
        const kb = new KnowbaseItemPage(page);
        const kb_api = new KnowbaseApi(api);

        const original_name = getUniqueName(`Original favorite`);
        const renamed_name  = getUniqueName(`Renamed favorite`);

        const article_id = await kb_api.createArticle({ name: original_name });
        await kb_api.addFavorite(article_id);

        await kb.goto(article_id);

        // The favorites section shows the original name.
        await expect(kb.getFavoriteArticle(original_name)).toBeVisible();

        // Rename the article inline.
        await kb.editor.enterEditMode();
        await kb.subject.click();
        await page.keyboard.press('Control+a');
        await page.keyboard.type(renamed_name);
        await kb.editor.save();

        // The favorites entry reflects the new name without a page reload.
        await expect(kb.getFavoriteArticle(renamed_name)).toBeVisible();
        await expect(kb.getFavoriteArticle(original_name)).toBeHidden();
    });

    test('Changing an article illustration updates it in the aside tree', async ({
        page,
        profile,
        api,
    }) => {
        // Arrange: create an article and set is as a favorite
        await profile.set(Profiles.SuperAdmin);
        const kb = new KnowbaseItemPage(page);
        const kb_api = new KnowbaseApi(api);

        const article_id = await kb_api.createArticle({
            name: getUniqueName(`Illustrated favorite`),
        });
        await kb_api.addFavorite(article_id);

        await kb.goto(article_id);

        // The article has no illustration yet, so the aside slots are empty.
        await expect(kb.getAsideTreeArticleIllustration(article_id)).toBeHidden();
        await expect(kb.getFavoriteArticleIllustration(article_id)).toBeHidden();

        // Act: pick a native illustration and save.
        await kb.editor.enterEditMode();
        await page.getByRole('button', { name: 'Select an illustration' }).click();
        const modal = page.getByTestId('illustration-picker-modal');
        await expect(modal).toBeVisible();
        await modal.getByRole('button', { name: 'Antivirus', exact: true }).click();
        await expect(modal).toBeHidden();
        await kb.editor.save();

        // Assert: the aside is updated with the illustration.
        await expect(kb.getFavoriteArticleIllustration(article_id))
            .toHaveAttribute('xlink:href', /#antivirus$/);
        await expect(kb.getAsideTreeArticleIllustration(article_id))
            .toHaveAttribute('xlink:href', /#antivirus$/);
    });
});
