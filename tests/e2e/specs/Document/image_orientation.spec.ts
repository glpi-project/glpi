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
import { expect, test } from '../../fixtures/glpi_fixture';
import { MediaGalleryPage } from '../../pages/MediaGalleryPage';
import { NetworkEquipmentModelPage } from '../../pages/NetworkEquipmentModelPage';
import { TicketPage } from '../../pages/TicketPage';
import { Profiles } from '../../utils/Profiles';
import { getWorkerEntityId } from '../../utils/WorkerEntities';

// Stored as 60x120 with an EXIF orientation of 6: browsers display it as 120x60
const ROTATED_IMAGE = 'uploads/rotated.jpg';
const ROTATED_RATIO = 2;

// 120x12, without EXIF data
const PLAIN_IMAGE = 'uploads/wide.png';
const PLAIN_RATIO = 10;

test('Previews of ticket images respect their EXIF orientation', async ({ profile, page }) => {
    await profile.set(Profiles.SuperAdmin);

    const ticket = new TicketPage(page);
    await ticket.gotoCreationPage();
    await ticket.getTextbox('Title').fill(`Rotated image ${randomUUID()}`);
    await ticket.getRichTextByLabel('Description').fill('See attached images');
    await ticket.doAddFileToUploadArea(ROTATED_IMAGE, page.getByRole('main'));
    await ticket.doAddFileToUploadArea(PLAIN_IMAGE, page.getByRole('main'));
    await ticket.add_button.click();
    await page.waitForURL(/ticket\.form\.php\?id=\d+/);

    const gallery = new MediaGalleryPage(page);
    await expect(gallery.thumbnails).toHaveCount(2);

    const ratios: number[] = [];
    for (const thumbnail of await gallery.thumbnails.all()) {
        const ratio = await thumbnail.evaluate((img: HTMLImageElement) => img.naturalWidth / img.naturalHeight);
        ratios.push(ratio);

        await thumbnail.click();
        await expect(gallery.preview).toBeVisible();
        await expect.poll(() => gallery.getDisplayedRatio(gallery.preview)).toBeCloseTo(ratio, 0);
        await gallery.doClosePreview();
        await expect(gallery.preview).not.toBeAttached();
    }
    expect(ratios.sort((a, b) => a - b)).toEqual([ROTATED_RATIO, PLAIN_RATIO]);
});

test('Preview of an asset picture respects its EXIF orientation', async ({ profile, page, api }) => {
    await profile.set(Profiles.SuperAdmin);

    const model_id = await api.createItem('NetworkEquipmentModel', {
        name: `Rotated picture ${randomUUID()}`,
    });
    const model_page = new NetworkEquipmentModelPage(page);
    await model_page.goto(model_id);
    await model_page.doUploadFrontImage(ROTATED_IMAGE);
    await model_page.doSaveForm();
    await expect(page.getByRole('alert')).toBeVisible();

    const equipment_id = await api.createItem('NetworkEquipment', {
        name: `Rotated picture ${randomUUID()}`,
        networkequipmentmodels_id: model_id,
        entities_id: getWorkerEntityId(),
    });
    await page.goto(`/front/networkequipment.form.php?id=${equipment_id}&forcetab=NetworkEquipment$main`);

    const gallery = new MediaGalleryPage(page);
    await gallery.thumbnails.click();
    await expect(gallery.preview).toBeVisible();
    await expect.poll(() => gallery.getDisplayedRatio(gallery.preview)).toBeCloseTo(ROTATED_RATIO, 1);
});
