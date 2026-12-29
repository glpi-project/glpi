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


import { Locator, Page } from "@playwright/test";
import { GlpiPage } from "./GlpiPage";

export class AssetPage extends GlpiPage
{
    public readonly add_button: Locator;

    public constructor(page: Page)
    {
        super(page);
        this.add_button = this.getButton('Add');
    }

    public async gotoCreationForm(class_name: string): Promise<void>
    {
        await this.page.goto(`/front/asset/asset.form.php?class=${class_name}`);
    }

    public getFieldByLabel(label: string): Locator
    {
        return this.page.getByLabel(label);
    }

    public async doSubmitWithoutNativeValidation(): Promise<void>
    {
        // Skip native validation, like ITIL forms do, to rely only on GLPI's own checks
        await this.add_button.evaluate((button: HTMLButtonElement) => button.form!.noValidate = true);
        await this.add_button.click();
    }

    public async getValidationMessage(field: Locator): Promise<string>
    {
        return field.evaluate((element: HTMLSelectElement) => element.validationMessage);
    }
}
