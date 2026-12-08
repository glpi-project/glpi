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
import { getWorkerEntityId } from "../../../utils/WorkerEntities";
import { BubbleMenuCommand } from "../../../utils/BubbleMenuHelper";

test.describe('Knowledge Base Editor - Bubble Menu', () => {
    test.describe('Text Formatting', () => {

        test('Can apply bold formatting via bubble menu', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bold formatting',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to format</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();

            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.clickButton('Bold');
            await kb.editor.save();

            await kb.editor.assertHasBold('Text to format');
        });

        test('Can apply italic formatting via bubble menu', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test italic formatting',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to format</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();

            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.clickButton('Italic');
            await kb.editor.save();

            await kb.editor.assertHasItalic('Text to format');
        });

        test('Can apply strikethrough formatting via bubble menu', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test strikethrough formatting',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to format</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();

            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.clickButton('Strikethrough');
            await kb.editor.save();

            await kb.editor.assertHasStrikethrough('Text to format');
        });

        test('Can apply code formatting via bubble menu', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test code formatting',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to format</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();

            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.clickButton('Code');
            await kb.editor.save();

            await kb.editor.assertHasCode('Text to format');
        });
    });

    test.describe('Headings', () => {

        test('Can convert text to heading via bubble menu', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test heading conversion',
                entities_id: getWorkerEntityId(),
                answer: '<p>My heading text</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();

            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.clickButton('Heading 1');
            await kb.editor.save();

            await kb.editor.assertHasHeading(1, 'My heading text');
        });

    });

    test.describe('Lists', () => {

        test('Can convert text to bullet list via bubble menu', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bullet list',
                entities_id: getWorkerEntityId(),
                answer: '<p>List item content</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();

            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.clickButton('Bullet List');
            await kb.editor.save();

            await kb.editor.assertHasListItem('List item content');
        });

        test('Can convert text to numbered list via bubble menu', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test numbered list',
                entities_id: getWorkerEntityId(),
                answer: '<p>Numbered item</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();

            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.clickButton('Numbered List');
            await kb.editor.save();

            await kb.editor.assertHasListItem('Numbered item');
        });
    });

    test.describe('Links', () => {

        test('Can add link via bubble menu', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test add link',
                entities_id: getWorkerEntityId(),
                answer: '<p>Link text</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();

            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.setLink('https://example.com');
            await kb.editor.save();

            await kb.editor.assertHasLink('Link text', 'https://example.com');
        });

        test('Can remove link via bubble menu', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test remove link',
                entities_id: getWorkerEntityId(),
                answer: '<p><a href="https://example.com">Linked text</a></p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();

            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.removeLink();
            await kb.editor.save();

            await kb.editor.assertContainsText('Linked text');
            const link = kb.editor.contentContainer.getByRole('link');
            await link.waitFor({ state: 'hidden', timeout: 5000 });
        });

        test('Remove link button only visible when link exists', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test remove link visibility',
                entities_id: getWorkerEntityId(),
                answer: '<p>Plain text</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();

            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.assertButtonHidden('Remove link');
            await kb.bubbleMenu.assertButtonVisible('Link');

            await kb.editor.cancel();
        });
    });

    test.describe('Button State Management', () => {

        test('Buttons show active state when formatting applied', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test button states',
                entities_id: getWorkerEntityId(),
                answer: '<p><strong>Bold text</strong></p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();

            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.assertButtonActive('Bold');
            await kb.bubbleMenu.assertButtonInactive('Italic');

            await kb.editor.cancel();
        });
    });

    test.describe('Visibility', () => {

        test('Visible when selecting text in edit mode', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bubble menu visible in edit mode',
                entities_id: getWorkerEntityId(),
                answer: '<p>Selectable content</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();

            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.assertVisible();

            await kb.editor.cancel();
        });

        test('Hidden after clicking a formatting button then clicking outside the editor', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bubble menu ghost toolbar',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to format</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();

            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.clickButton('Bold');

            // The Documents tab shares the bubble menu's appendTo ancestor
            // (.kb-article) — that's what used to fool Tiptap's own blur
            // handling into treating this as "still inside the menu".
            await page.getByRole('tab', { name: /Documents/ }).click();
            await kb.bubbleMenu.assertHidden();

            await kb.editor.save();
            await kb.editor.assertHasBold('Text to format');
        });

        test('Hidden when selecting text without entering edit mode', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bubble menu hidden in readonly',
                entities_id: getWorkerEntityId(),
                answer: '<p>Selectable content</p>',
            });

            await kb.goto(id);

            await kb.editor.contentContainer
                .getByText('Selectable content')
                .click({ clickCount: 3 });

            await kb.bubbleMenu.assertHidden();
        });

        test('Hidden when selecting text after exiting edit mode', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bubble menu hidden after exit',
                entities_id: getWorkerEntityId(),
                answer: '<p>Selectable content</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.editor.cancel();

            await kb.editor.contentContainer
                .getByText('Selectable content')
                .click({ clickCount: 3 });

            await kb.bubbleMenu.assertHidden();
        });
    });

    test.describe('Comments', () => {

        test('Can comment on a selection via the bubble menu', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test comment via bubble menu',
                entities_id: getWorkerEntityId(),
                answer: '<p>Some text to comment on</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();

            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.clickButton('Comment');

            await expect(kb.getPendingAnchorQuote()).toBeVisible();
            await kb.getNewCommentTextarea().fill('Commenting on this passage');
            await page.getByRole('button', { name: 'Add comment' }).click();

            await expect(kb.getComment('Commenting on this passage')).toBeVisible();
            await kb.editor.cancel();
        });

        test('Comment button is disabled for a selection longer than the anchor limit', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test oversized selection in editor',
                // Over KnowbaseItem_Comment::MAX_ANCHOR_LENGTH.
                answer: `<p>${'a'.repeat(1001)}</p>`,
                entities_id: getWorkerEntityId(),
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();

            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.assertButtonDisabled('Comment');

            await kb.editor.cancel();
        });
    });

    test.describe('Keyboard navigation', () => {

        test('Toolbar has correct ARIA semantics', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bubble menu aria semantics',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to format</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();

            const menu = await kb.bubbleMenu.assertVisible();
            await expect(menu).toHaveAttribute('role', 'toolbar');
            await expect(menu).toHaveAttribute('aria-orientation', 'horizontal');
            await expect(menu).toHaveAttribute('aria-label', 'Text formatting');

            await kb.editor.cancel();
        });

        test('Arrow keys move focus between visible buttons with wraparound', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bubble menu arrow navigation',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to format</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();

            const bold = kb.bubbleMenu.getButton('Bold');
            const italic = kb.bubbleMenu.getButton('Italic');
            const comment = kb.bubbleMenu.getButton('Comment');

            await bold.focus();
            await expect(bold).toHaveAttribute('tabindex', '0');
            await expect(italic).toHaveAttribute('tabindex', '-1');

            await page.keyboard.press('ArrowRight');
            await expect(italic).toBeFocused();
            await expect(italic).toHaveAttribute('tabindex', '0');
            await expect(bold).toHaveAttribute('tabindex', '-1');

            await page.keyboard.press('ArrowLeft');
            await expect(bold).toBeFocused();

            // Wrap backward from the first button to the last visible one.
            await page.keyboard.press('ArrowLeft');
            await expect(comment).toBeFocused();

            // Wrap forward from the last button back to the first.
            await page.keyboard.press('ArrowRight');
            await expect(bold).toBeFocused();

            await kb.editor.cancel();
        });

        test('Home and End jump to the first and last visible buttons', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bubble menu home end navigation',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to format</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();

            const bold = kb.bubbleMenu.getButton('Bold');
            const comment = kb.bubbleMenu.getButton('Comment');
            const italic = kb.bubbleMenu.getButton('Italic');

            await italic.focus();
            await page.keyboard.press('Home');
            await expect(bold).toBeFocused();

            await page.keyboard.press('End');
            await expect(comment).toBeFocused();

            await kb.editor.cancel();
        });

        test('Hidden buttons are skipped during arrow navigation', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bubble menu skips hidden buttons',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to format</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();

            // No link on this selection, so "Remove link" stays hidden between
            // "Link" and "Comment" — arrow navigation must skip over it.
            const link = kb.bubbleMenu.getButton('Link');
            const comment = kb.bubbleMenu.getButton('Comment');
            await kb.bubbleMenu.assertButtonHidden('Remove link');

            await link.focus();
            await page.keyboard.press('ArrowRight');
            await expect(comment).toBeFocused();

            await kb.editor.cancel();
        });

        test('Tab from a text selection focuses the bubble menu directly', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bubble menu tab entry',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to format</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();

            await page.keyboard.press('Tab');
            await expect(kb.bubbleMenu.getButton('Bold')).toBeFocused();

            await kb.editor.cancel();
        });

        test('Shift+Tab from a text selection does not jump into the bubble menu', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bubble menu shift tab entry',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to format</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();

            // Shift+Tab isn't special-cased like Tab: it moves focus out to
            // whatever precedes the editor in page tab order, a genuine
            // focus-leave that closes the menu (same as clicking away).
            await page.keyboard.press('Shift+Tab');
            await kb.bubbleMenu.assertHidden();

            await kb.editor.cancel();
        });

        test('Focus stays in the toolbar after activating a command via keyboard, allowing chained actions', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bubble menu focus retention',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to format</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();

            await page.keyboard.press('Tab');
            await expect(kb.bubbleMenu.getButton('Bold')).toBeFocused();

            await page.keyboard.press('Enter');
            await expect(kb.bubbleMenu.getButton('Bold')).toBeFocused();
            await kb.bubbleMenu.assertButtonActive('Bold');

            // Chain a second action without leaving the toolbar.
            await page.keyboard.press('ArrowRight');
            await expect(kb.bubbleMenu.getButton('Italic')).toBeFocused();
            await page.keyboard.press('Enter');
            await kb.bubbleMenu.assertButtonActive('Italic');

            await kb.editor.save();
            await kb.editor.assertHasBold('Text to format');
            await kb.editor.assertHasItalic('Text to format');
        });

        test('Escape closes the bubble menu and returns focus to the editor', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bubble menu escape',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to format</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();

            await page.keyboard.press('Tab');
            await expect(kb.bubbleMenu.getButton('Bold')).toBeFocused();

            await page.keyboard.press('Escape');
            await expect(kb.editor.getEditor()).toBeFocused();
            await kb.bubbleMenu.assertHidden();

            await kb.editor.cancel();
        });

        test('Escape closes the bubble menu even when focus never left the editor', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bubble menu escape without tabbing in',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to format</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();

            await page.keyboard.press('Escape');
            await expect(kb.editor.getEditor()).toBeFocused();
            await kb.bubbleMenu.assertHidden();

            await kb.editor.cancel();
        });

        test('Bubble menu does not reopen right after Escape closes it', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bubble menu stays closed after escape',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to format</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();

            await page.keyboard.press('Tab');
            await expect(kb.bubbleMenu.getButton('Bold')).toBeFocused();
            await page.keyboard.press('Escape');

            // The menu's own visibility recompute is debounced by 250ms; the old bug reopened it once that debounce fired.
            // eslint-disable-next-line playwright/no-wait-for-timeout -- asserts absence
            await page.waitForTimeout(400);
            await kb.bubbleMenu.assertHidden();

            await kb.editor.cancel();
        });

        test('Tab cycles forward through all buttons and wraps back to the first', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bubble menu tab cycling',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to format</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();

            const button = (command: BubbleMenuCommand) => kb.bubbleMenu.getButton(command);
            const order = [
                button('Bold'), button('Italic'), button('Strikethrough'), button('Code'),
                kb.bubbleMenu.getTextColorButton(), button('Text color menu'),
                kb.bubbleMenu.getBackgroundColorButton(), button('Background color menu'),
                button('Heading 1'), button('Heading 2'), button('Heading 3'),
                button('Bullet List'), button('Numbered List'), button('Quote'),
                button('Link'), button('Comment'),
            ];

            await page.keyboard.press('Tab');
            for (const locator of order) {
                await expect(locator).toBeFocused();
                await page.keyboard.press('Tab');
            }
            // Wrapped past "Comment" back to the first button.
            await expect(kb.bubbleMenu.getButton('Bold')).toBeFocused();

            await kb.editor.cancel();
        });

        test('Shift+Tab cycles backward through buttons and wraps to the last', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bubble menu shift tab cycling',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to format</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();

            await page.keyboard.press('Tab');
            await expect(kb.bubbleMenu.getButton('Bold')).toBeFocused();

            // Wrap backward from the first button to the last visible one.
            await page.keyboard.press('Shift+Tab');
            await expect(kb.bubbleMenu.getButton('Comment')).toBeFocused();

            await page.keyboard.press('Shift+Tab');
            await expect(kb.bubbleMenu.getButton('Link')).toBeFocused();

            await kb.editor.cancel();
        });
    });

    test.describe('Text color', () => {

        test('Can color text from the palette, and the button re-applies the last color', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test text color',
                entities_id: getWorkerEntityId(),
                answer: '<p>First words</p><p>Second words</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();

            // Same default as TinyMCE before any pick.
            await kb.selectTextInEditMode('First words');
            await expect(kb.bubbleMenu.getTextColorButton()).toHaveAccessibleName('Text color Black');

            await kb.bubbleMenu.pickColor('Text color', 'Red');
            await expect(kb.bubbleMenu.getTextColorButton()).toHaveAccessibleName('Text color Red');
            await expect(kb.bubbleMenu.getTextColorButton()).toHaveAttribute('title', 'Text color Red');

            await kb.selectTextInEditMode('Second words');
            await kb.bubbleMenu.getTextColorButton().click();
            await kb.editor.save();

            await page.reload();
            await expect(page.getByText('First words', { exact: true })).toHaveCSS('color', 'rgb(224, 62, 45)');
            await expect(page.getByText('Second words', { exact: true })).toHaveCSS('color', 'rgb(224, 62, 45)');
        });

        test('Palette offers the TinyMCE colors and checks the current one, in any stored format', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test text color palette',
                entities_id: getWorkerEntityId(),
                answer: '<p><span style="color: rgb(53, 152, 219);">Blue text</span></p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.clickButton('Text color menu');
            await expect(kb.bubbleMenu.getButton('Text color menu')).toHaveAttribute('aria-expanded', 'true');

            const swatches = kb.bubbleMenu.getColorPalette('Text color').getByRole('button');
            await expect(swatches).toHaveCount(24);
            await expect(swatches.first()).toHaveAccessibleName('Light Green');
            await expect(swatches.nth(21)).toHaveAccessibleName('White');
            await expect(swatches.nth(22)).toHaveAccessibleName('Remove color');
            await expect(swatches.last()).toHaveAccessibleName('Custom color');
            // eslint-disable-next-line playwright/no-raw-locators
            await expect(kb.bubbleMenu.getColorPalette('Text color').locator('[aria-pressed="true"]')).toHaveAccessibleName('Blue');

            await kb.editor.cancel();
        });

        test('Can remove the text color', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test remove text color',
                entities_id: getWorkerEntityId(),
                answer: '<p><span style="color: #E03E2D;">Red text</span></p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.pickColor('Text color', 'Remove color');
            await kb.editor.save();

            await page.reload();
            await expect(page.getByText('Red text', { exact: true })).not.toHaveCSS('color', 'rgb(224, 62, 45)');
        });

        test('Palette is usable with the keyboard', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test text color keyboard',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to color</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();

            const menu_button = kb.bubbleMenu.getButton('Text color menu');
            const palette = kb.bubbleMenu.getColorPalette('Text color');
            await menu_button.focus();

            // Escape closes the grid only, back on its button.
            await page.keyboard.press('Enter');
            await expect(palette.getByRole('button', { name: 'Light Green', exact: true })).toBeFocused();
            await page.keyboard.press('Escape');
            await expect(palette).toBeHidden();
            await expect(menu_button).toBeFocused();
            await kb.bubbleMenu.assertVisible();

            // 5 columns, like TinyMCE: down from "Light Green" is "Green".
            await page.keyboard.press('Enter');
            await page.keyboard.press('ArrowDown');
            await expect(palette.getByRole('button', { name: 'Green', exact: true })).toBeFocused();
            await page.keyboard.press('Enter');
            await expect(palette).toBeHidden();
            await expect(menu_button).toBeFocused();
            await expect(kb.bubbleMenu.getTextColorButton()).toHaveAccessibleName('Text color Green');

            await kb.editor.save();
            await expect(page.getByText('Text to color', { exact: true })).toHaveCSS('color', 'rgb(45, 194, 107)');
        });

        test('Color buttons are disabled inside inline code', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test text color in code',
                entities_id: getWorkerEntityId(),
                answer: '<p><code>some_code</code></p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();

            await expect(kb.bubbleMenu.getTextColorButton()).toBeDisabled();
            await kb.bubbleMenu.assertButtonDisabled('Text color menu');
            await expect(kb.bubbleMenu.getBackgroundColorButton()).toBeDisabled();
            await kb.bubbleMenu.assertButtonDisabled('Background color menu');

            await kb.editor.cancel();
        });
    });

    test.describe('Background color', () => {

        test('Can set a background color, combined with a text color, and the button re-applies the last one', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test background color',
                entities_id: getWorkerEntityId(),
                answer: '<p>First words</p><p>Second words</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();

            await kb.selectTextInEditMode('First words');
            await expect(kb.bubbleMenu.getBackgroundColorButton()).toHaveAccessibleName('Background color Black');
            await kb.bubbleMenu.pickColor('Background color', 'Light Yellow');
            await kb.bubbleMenu.pickColor('Text color', 'Red');
            await expect(kb.bubbleMenu.getBackgroundColorButton()).toHaveAccessibleName('Background color Light Yellow');

            await kb.selectTextInEditMode('Second words');
            await kb.bubbleMenu.getBackgroundColorButton().click();
            await kb.editor.save();

            await page.reload();
            const first = page.getByText('First words', { exact: true });
            await expect(first).toHaveCSS('background-color', 'rgb(251, 238, 184)');
            await expect(first).toHaveCSS('color', 'rgb(224, 62, 45)');
            await expect(page.getByText('Second words', { exact: true })).toHaveCSS('background-color', 'rgb(251, 238, 184)');
        });

        test('Removing the background color keeps the text color', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test remove background color',
                entities_id: getWorkerEntityId(),
                answer: '<p><span style="color: rgb(224, 62, 45); background-color: rgb(251, 238, 184);">Colored text</span></p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();

            await kb.bubbleMenu.clickButton('Background color menu');
            // eslint-disable-next-line playwright/no-raw-locators
            await expect(kb.bubbleMenu.getColorPalette('Background color').locator('[aria-pressed="true"]')).toHaveAccessibleName('Light Yellow');
            await kb.bubbleMenu.getColorPalette('Background color').getByRole('button', { name: 'Remove color', exact: true }).click();
            await kb.editor.save();

            await page.reload();
            const text = page.getByText('Colored text', { exact: true });
            await expect(text).toHaveCSS('color', 'rgb(224, 62, 45)');
            await expect(text).not.toHaveCSS('background-color', 'rgb(251, 238, 184)');
        });

        test('Only one color grid is open at a time', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test single color grid',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to color</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();

            await kb.bubbleMenu.clickButton('Text color menu');
            await expect(kb.bubbleMenu.getColorPalette('Text color')).toBeVisible();
            await kb.bubbleMenu.clickButton('Background color menu');
            await expect(kb.bubbleMenu.getColorPalette('Background color')).toBeVisible();
            await expect(kb.bubbleMenu.getColorPalette('Text color')).toBeHidden();
            await expect(kb.bubbleMenu.getButton('Text color menu')).toHaveAttribute('aria-expanded', 'false');

            await kb.editor.cancel();
        });

        test('A passage with a background color can still be commented on', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test comment on background color',
                entities_id: getWorkerEntityId(),
                answer: '<p><span style="background-color: #FBEEB8;">Highlighted passage</span></p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.clickButton('Comment');

            await expect(kb.getPendingAnchorQuote()).toBeVisible();
            await kb.getNewCommentTextarea().fill('Comment on a colored passage');
            await page.getByRole('button', { name: 'Add comment' }).click();
            await expect(kb.getComment('Comment on a colored passage')).toBeVisible();

            await expect(kb.getCommentHighlights()).toHaveCount(1);
            await expect(kb.getCommentHighlights().first()).toHaveCSS('text-decoration-thickness', '2px');
            // eslint-disable-next-line playwright/no-raw-locators -- the color span itself, not the comment decoration nested with it
            await expect(kb.editor.getEditor().locator('span[style*="background-color"]')).toHaveCSS('background-color', 'rgb(251, 238, 184)');

            await kb.editor.cancel();
        });
    });

    test.describe('Custom color', () => {

        test('Can apply a custom color, which is then listed in the palette, even after reload', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test custom color',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to color</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.pickColor('Text color', 'Custom color');

            const dialog = page.getByRole('dialog', { name: 'Custom color' });
            await expect(dialog).toBeVisible();
            const hex = dialog.getByLabel('Hex color code');
            // Starts from the current color, TinyMCE's default when there is none.
            await expect(hex).toHaveValue('#000000');

            // The native picker and the hex field stay in sync.
            await dialog.getByLabel('Color', { exact: true }).fill('#ff0000');
            await expect(hex).toHaveValue('#FF0000');

            await hex.fill('123456');
            await dialog.getByRole('button', { name: 'Save' }).click();
            await expect(dialog).toBeHidden();
            await kb.editor.save();
            await expect(page.getByText('Text to color', { exact: true })).toHaveCSS('color', 'rgb(18, 52, 86)');

            await page.reload();
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.clickButton('Text color menu');
            const palette = kb.bubbleMenu.getColorPalette('Text color');
            await expect(palette.getByRole('button', { name: '#123456', exact: true })).toHaveAttribute('aria-pressed', 'true');

            // Text and background keep separate histories, as in TinyMCE.
            await kb.bubbleMenu.clickButton('Background color menu');
            await expect(kb.bubbleMenu.getColorPalette('Background color').getByRole('button', { name: '#123456', exact: true })).toHaveCount(0);

            await kb.editor.cancel();
        });

        test('An invalid hex code is refused', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test invalid custom color',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to color</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();
            await kb.bubbleMenu.pickColor('Background color', 'Custom color');

            const dialog = page.getByRole('dialog', { name: 'Custom color' });
            const hex = dialog.getByLabel('Hex color code');
            await hex.fill('zzz');
            await hex.press('Enter');

            await expect(dialog.getByRole('alert')).toHaveText('Invalid hex color code: zzz');
            await expect(hex).toHaveAttribute('aria-invalid', 'true');
            await expect(dialog).toBeVisible();

            await dialog.getByRole('button', { name: 'Cancel' }).click();
            await expect(dialog).toBeHidden();
            // eslint-disable-next-line playwright/no-raw-locators -- no color span may have been created
            await expect(kb.editor.getEditor().locator('span[style]')).toHaveCount(0);

            await kb.editor.cancel();
        });
    });

    test.describe('Shortcut discoverability', () => {

        test('Buttons with a default Tiptap shortcut expose it in their tooltip and aria-keyshortcuts', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bubble menu shortcut hints',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to format</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();

            const bold = kb.bubbleMenu.getButton('Bold');
            await expect(bold).toHaveAttribute('aria-keyshortcuts', 'Control+b');
            await expect(bold).toHaveAttribute('title', /^Bold \((Ctrl\+B|⌘B)\)$/);

            const heading1 = kb.bubbleMenu.getButton('Heading 1');
            await expect(heading1).toHaveAttribute('aria-keyshortcuts', 'Control+Alt+1');
            await expect(heading1).toHaveAttribute('title', /^Heading 1 \((Ctrl\+Alt\+1|⌘⌥1)\)$/);

            await kb.editor.cancel();
        });

        test('Buttons without a default shortcut keep a plain tooltip', async ({ page, profile, api }) => {
            await profile.set(Profiles.SuperAdmin);
            const kb = new KnowbaseItemPage(page);

            const id = await api.createItem('KnowbaseItem', {
                name: 'Test bubble menu no shortcut for link',
                entities_id: getWorkerEntityId(),
                answer: '<p>Text to format</p>',
            });

            await kb.goto(id);
            await kb.editor.enterEditMode();
            await kb.bubbleMenu.selectAllContent();

            const link = kb.bubbleMenu.getButton('Link');
            await expect(link).toHaveAttribute('title', 'Link');
            await expect(link).not.toHaveAttribute('aria-keyshortcuts');

            await kb.editor.cancel();
        });
    });
});
