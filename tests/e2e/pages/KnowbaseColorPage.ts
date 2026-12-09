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

import { expect, Locator, Page } from "@playwright/test";
import { GlpiPage } from "./GlpiPage";

export type ColorPaletteName = 'Text color' | 'Background color';

/** Text and background color controls of the KB editor's bubble menu, and their "Custom color" dialog. */
export class KnowbaseColorPage extends GlpiPage
{
    public readonly bubble_menu: Locator;
    /** Main part of the split button: its name includes the color it applies ("Text color Red"). */
    public readonly text_color_button: Locator;
    public readonly background_color_button: Locator;
    public readonly custom_color_dialog: Locator;
    public readonly custom_color_picker: Locator;
    public readonly custom_color_hex: Locator;
    public readonly custom_color_error: Locator;
    public readonly custom_color_save_button: Locator;
    public readonly custom_color_cancel_button: Locator;

    public constructor(page: Page)
    {
        super(page);

        this.bubble_menu = page.getByRole('toolbar', { name: 'Text formatting' });
        this.text_color_button = this.bubble_menu.getByRole('button', { name: /^Text color (?!menu$)/ });
        this.background_color_button = this.bubble_menu.getByRole('button', { name: /^Background color (?!menu$)/ });

        this.custom_color_dialog = page.getByRole('dialog', { name: 'Custom color' });
        this.custom_color_picker = this.custom_color_dialog.getByLabel('Color', { exact: true });
        this.custom_color_hex = this.custom_color_dialog.getByLabel('Hex color code');
        this.custom_color_error = this.custom_color_dialog.getByRole('alert');
        this.custom_color_save_button = this.custom_color_dialog.getByRole('button', { name: 'Save' });
        this.custom_color_cancel_button = this.custom_color_dialog.getByRole('button', { name: 'Cancel' });
    }

    public getPaletteMenuButton(name: ColorPaletteName): Locator
    {
        return this.bubble_menu.getByRole('button', { name: `${name} menu`, exact: true });
    }

    public getPalette(name: ColorPaletteName): Locator
    {
        return this.bubble_menu.getByRole('group', { name, exact: true });
    }

    public getSwatch(name: ColorPaletteName, color_name: string): Locator
    {
        return this.getPalette(name).getByRole('button', { name: color_name, exact: true });
    }

    public getSelectedSwatch(name: ColorPaletteName): Locator
    {
        return this.getPalette(name).getByRole('button', { pressed: true });
    }

    public async doOpenPalette(name: ColorPaletteName): Promise<void>
    {
        await this.getPaletteMenuButton(name).click();
        await expect(this.getPalette(name)).toBeVisible();
    }

    public async doPickColor(name: ColorPaletteName, color_name: string): Promise<void>
    {
        await this.doOpenPalette(name);
        await this.getSwatch(name, color_name).click();
        await expect(this.getPalette(name)).toBeHidden();
    }

    public async doOpenCustomColorDialog(name: ColorPaletteName): Promise<void>
    {
        await this.doPickColor(name, 'Custom color');
        await expect(this.custom_color_dialog).toBeVisible();
    }

    public async doSaveCustomColor(hex: string): Promise<void>
    {
        await this.custom_color_hex.fill(hex);
        await this.custom_color_save_button.click();
        await expect(this.custom_color_dialog).toBeHidden();
    }

    public async doCancelCustomColor(): Promise<void>
    {
        await this.custom_color_cancel_button.click();
        await expect(this.custom_color_dialog).toBeHidden();
    }
}
