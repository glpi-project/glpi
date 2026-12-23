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

import { randomUUID } from 'crypto';
import { readFileSync } from 'fs';
import path from 'path';
import { Locator } from '@playwright/test';
import { expect, test } from '../../fixtures/glpi_fixture';
import { TicketPage } from '../../pages/TicketPage';
import { pasteImageInRichText } from '../../utils/ImagePasteHelpers';
import { Profiles } from '../../utils/Profiles';

// Stored as 60x120 with an EXIF orientation of 6: browsers display it as 120x60
const ROTATED_IMAGE = path.join(__dirname, '../../../fixtures/uploads/rotated.jpg');
const ROTATED_RATIO = 2;

const getDisplayedRatio = (image: Locator): Promise<number> => image.evaluate(
    (img: HTMLImageElement) => img.clientWidth / img.clientHeight
);

test('Rich text image respects its EXIF orientation', async ({ profile, page }) => {
    await profile.set(Profiles.SuperAdmin);

    const ticket = new TicketPage(page);
    await ticket.gotoCreationPage();
    await ticket.getTextbox('Title').fill(`Rotated image ${randomUUID()}`);
    const description = ticket.getRichTextByLabel('Description');
    await pasteImageInRichText(
        page,
        async () => description,
        '_uploader_filename',
        `data:image/jpeg;base64,${readFileSync(ROTATED_IMAGE, 'base64')}`,
    );
    await expect(description.getByRole('img')).toBeVisible();
    await ticket.add_button.click();
    await page.waitForURL(/ticket\.form\.php\?id=\d+/);

    const thumbnail = ticket.rich_text_thumbnails;
    await expect(thumbnail).toBeVisible();
    await expect.poll(
        () => thumbnail.evaluate((img: HTMLImageElement) => img.naturalWidth / img.naturalHeight)
    ).toBe(ROTATED_RATIO);
    await expect.soft.poll(() => getDisplayedRatio(thumbnail), 'thumbnail').toBeCloseTo(ROTATED_RATIO, 1);

    await thumbnail.click();
    const preview = ticket.image_preview;
    await expect(preview).toBeVisible();
    await expect.soft.poll(() => getDisplayedRatio(preview), 'preview').toBeCloseTo(ROTATED_RATIO, 1);
});
