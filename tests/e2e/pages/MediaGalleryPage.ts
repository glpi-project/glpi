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

export class MediaGalleryPage extends GlpiPage
{
    public readonly thumbnails: Locator;
    public readonly preview: Locator;

    public constructor(page: Page)
    {
        super(page);

        this.thumbnails = page.getByTestId('gallery-thumbnail');
        // PhotoSwipe has no accessible roles
        // eslint-disable-next-line playwright/no-raw-locators
        this.preview = page.locator('.pswp__item[aria-hidden="false"] img.pswp__img:not(.pswp__img--placeholder)');
    }

    /**
     * Get the width / height ratio of an image, as displayed on screen.
     */
    public async getDisplayedRatio(image: Locator): Promise<number>
    {
        return image.evaluate((img: HTMLImageElement) => img.clientWidth / img.clientHeight);
    }

    /**
     * Get the width / height ratio of an image file, once its EXIF orientation is applied.
     */
    public async getNaturalRatio(image: Locator): Promise<number>
    {
        return image.evaluate((img: HTMLImageElement) => img.naturalWidth / img.naturalHeight);
    }

    public async doClosePreview(): Promise<void>
    {
        await this.page.keyboard.press('Escape');
    }
}
