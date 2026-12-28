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

export class TicketPage extends GlpiPage
{
    public notes_area: Locator;
    public readonly followup_pending_switch: Locator;
    public readonly followup_pending_reasons: Locator;
    public readonly add_button: Locator;
    public readonly rich_text_thumbnails: Locator;
    public readonly image_preview: Locator;

    public constructor(page: Page)
    {
        super(page);

        this.notes_area = this.getRegion('Notes');

        const followup_block = page.getByTestId('new-ITILFollowup-block');
        this.followup_pending_switch = followup_block.getByTestId('pending-checkbox');
        this.followup_pending_reasons = followup_block.getByTestId('pending-reasons');
        this.add_button = page.getByTestId('itil-add-button');
        this.rich_text_thumbnails = page.getByTestId('rich-text-image').getByRole('img');
        // eslint-disable-next-line playwright/no-raw-locators -- PhotoSwipe has no accessible roles
        this.image_preview = page.locator('.pswp__item[aria-hidden="false"] img.pswp__img:not(.pswp__img--placeholder)');
    }

    public async doOpenImagePreview(thumbnail: Locator): Promise<void>
    {
        await thumbnail.click();
    }

    public getNaturalRatio(image: Locator): Promise<number>
    {
        return image.evaluate((img: HTMLImageElement) => img.naturalWidth / img.naturalHeight);
    }

    public getDisplayedRatio(image: Locator): Promise<number>
    {
        return image.evaluate((img: HTMLImageElement) => img.clientWidth / img.clientHeight);
    }

    public async doOpenFollowupForm(): Promise<void>
    {
        await this.getButton('Answer').click();
    }

    public async doClickFollowupPendingSwitch(): Promise<void>
    {
        await this.followup_pending_switch.click();
    }

    public async doDoubleClickFollowupPendingSwitch(): Promise<void>
    {
        await this.followup_pending_switch.dblclick();
    }

    public async gotoCreationPage(): Promise<void>
    {
        await this.page.goto(`/front/ticket.form.php`);
    }

    public async goto(id: number, tab?: string): Promise<void>
    {
        let url = `/front/ticket.form.php?id=${id}`;
        if (!tab) {
            tab = 'Ticket$main';
        }
        url += `&forcetab=${tab}`;
        await this.page.goto(url);
    }

    /**
     * Get the answer of a form question, as displayed in the description of a
     * ticket created from a form.
     */
    public getFormAnswer(answer: string): Locator
    {
        return this.page.getByText(`: ${answer}`).first();
    }

    public async doSetEntityDropdown(value: string): Promise<void>
    {
        const dropdown = this.getDropdownByLabel("Entity");
        await this.doSetDropdownValue(dropdown, value, false);
    }
}
