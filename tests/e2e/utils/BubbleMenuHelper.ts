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

import { Page, Locator, expect } from '@playwright/test';
import { TipTapEditorHelper } from './TipTapEditorHelper';

export type BubbleMenuCommand =
    | 'Bold'
    | 'Italic'
    | 'Strikethrough'
    | 'Code'
    | 'Color'
    | 'Heading 1'
    | 'Heading 2'
    | 'Heading 3'
    | 'Bullet List'
    | 'Numbered List'
    | 'Quote'
    | 'Link'
    | 'Remove link'
    | 'Comment';

export type ColorPaletteName = 'Text color' | 'Background color';

export class BubbleMenuHelper {
    private readonly page: Page;
    private readonly editorHelper: TipTapEditorHelper;

    constructor(page: Page, editorHelper: TipTapEditorHelper) {
        this.page = page;
        this.editorHelper = editorHelper;
    }

    private getMenu(): Locator {
        // eslint-disable-next-line playwright/no-raw-locators
        return this.page.locator('.bubble-menu');
    }

    getButton(command: BubbleMenuCommand): Locator {
        return this.getMenu().getByRole('button', { name: command, exact: true });
    }

    async selectAllContent(): Promise<void> {
        const editor = this.editorHelper.getEditor();
        await editor.click();
        await this.page.keyboard.press('Control+a');
        await expect(this.getMenu()).toBeVisible();
    }

    async assertVisible(): Promise<Locator> {
        const menu = this.getMenu();
        await expect(menu).toBeVisible();
        return menu;
    }

    async assertHidden(): Promise<void> {
        await expect(this.getMenu()).toBeHidden();
    }

    async clickButton(command: BubbleMenuCommand): Promise<void> {
        await this.assertVisible();
        const button = this.getButton(command);
        await expect(button).toBeVisible();
        await button.click();
    }

    async assertButtonActive(command: BubbleMenuCommand): Promise<void> {
        await this.assertVisible();
        await expect(this.getButton(command)).toHaveClass(/is-active/);
    }

    async assertButtonInactive(command: BubbleMenuCommand): Promise<void> {
        await this.assertVisible();
        await expect(this.getButton(command)).not.toHaveClass(/is-active/);
    }

    async assertButtonDisabled(command: BubbleMenuCommand): Promise<void> {
        await this.assertVisible();
        await expect(this.getButton(command)).toBeDisabled();
    }

    async assertButtonVisible(command: BubbleMenuCommand): Promise<void> {
        await this.assertVisible();
        await expect(this.getButton(command)).toBeVisible();
    }

    async assertButtonHidden(command: BubbleMenuCommand): Promise<void> {
        await this.assertVisible();
        await expect(this.getButton(command)).toBeHidden();
    }

    getPalette(name: ColorPaletteName): Locator {
        return this.getMenu().getByRole('group', { name, exact: true });
    }

    getSwatch(name: ColorPaletteName, color_name: string): Locator {
        return this.getPalette(name).getByRole('button', { name: color_name, exact: true });
    }

    /** Colored "A" or filled square shown before the option's name. */
    getSwatchSymbol(option: Locator): Locator {
        // eslint-disable-next-line playwright/no-raw-locators -- decorative, hidden from the accessibility tree
        return option.locator('.kb-color-swatch');
    }

    /** Reads "Last used", but once a color has been applied its name includes it ("Last used: Blue"). */
    getLastUsedSwatch(name: ColorPaletteName): Locator {
        return this.getPalette(name).getByRole('button', { name: /^Last used/ });
    }

    getSelectedSwatch(name: ColorPaletteName): Locator {
        return this.getPalette(name).getByRole('button', { pressed: true });
    }

    getCustomColorPicker(name: ColorPaletteName): Locator {
        return this.getPalette(name).getByLabel('Custom color', { exact: true });
    }

    /** Stands in for the user choosing a color in the native picker, which Playwright can't drive. */
    async fillCustomColor(name: ColorPaletteName, hex: string): Promise<void> {
        await this.getCustomColorPicker(name).fill(hex);
    }

    /** Opens both palettes, side by side. */
    async openColorMenu(): Promise<void> {
        await this.clickButton('Color');
        await expect(this.getPalette('Text color')).toBeVisible();
        await expect(this.getPalette('Background color')).toBeVisible();
    }

    async pickColor(name: ColorPaletteName, color_name: string): Promise<void> {
        await this.openColorMenu();
        await this.getSwatch(name, color_name).click();
        await expect(this.getPalette(name)).toBeHidden();
    }

    async pickLastUsedColor(name: ColorPaletteName): Promise<void> {
        await this.openColorMenu();
        await this.getLastUsedSwatch(name).click();
        await expect(this.getPalette(name)).toBeHidden();
    }

    /** Clicks "Color picker": it opens the native picker at once, the menus staying open meanwhile. */
    async openCustomColorPicker(name: ColorPaletteName): Promise<void> {
        await this.page.evaluate(() => {
            const w = window as unknown as { showPickerCalls: number };
            w.showPickerCalls = 0;
            const original = HTMLInputElement.prototype.showPicker;
            HTMLInputElement.prototype.showPicker = function () {
                w.showPickerCalls++;
                original.call(this);
            };
        });
        await this.openColorMenu();
        await this.getSwatch(name, 'Color picker').click();

        expect(await this.page.evaluate(() => (window as unknown as { showPickerCalls: number }).showPickerCalls)).toBe(1);
        await expect(this.getCustomColorPicker(name)).toBeFocused();
        await expect(this.getPalette(name)).toBeVisible();
    }

    async setLink(url: string, open_in_new_tab = false): Promise<void> {
        await this.clickButton('Link');

        const dialog = this.page.getByRole('dialog', { name: 'Insert/Edit link' });
        await expect(dialog).toBeVisible();

        await dialog.getByLabel('URL', { exact: true }).fill(url);
        await dialog.getByLabel('Open in new tab').setChecked(open_in_new_tab);

        await dialog.getByRole('button', { name: 'Save' }).click();
        await expect(dialog).toBeHidden();
    }

    async removeLink(): Promise<void> {
        await this.clickButton('Remove link');
    }
}
