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

export class UnreadItemsBellPage extends GlpiPage
{
    /** The header is rendered for mobile and desktop layouts: only one bell is visible */
    public readonly bell: Locator;
    public readonly badge: Locator;

    public constructor(page: Page)
    {
        super(page);

        this.bell = page.getByTestId('unread-bell').filter({ visible: true });
        this.badge = this.bell.getByTestId('unread-bell-count');
    }

    public async goto(): Promise<void>
    {
        await this.page.goto('/front/central.php');
    }

    public async doOpen(): Promise<void>
    {
        await this.bell.getByTitle('Unread items').click();
    }

    public async doMarkAllAsRead(): Promise<void>
    {
        await this.bell.getByTestId('unread-bell-read-all').click();
    }

    public async doToggleRead(ticket_id: number): Promise<void>
    {
        await this.getTicketEntries(ticket_id).getByRole('button').click();
    }

    public getTicketEntries(ticket_id: number): Locator
    {
        return this.bell.getByTestId(`unread-bell-entry-Ticket-${ticket_id}`);
    }
}
