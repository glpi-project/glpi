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
    public readonly action_plan: Locator;
    public readonly action_plan_tasks: Locator;
    public readonly action_plan_count: Locator;
    public readonly action_plan_remaining: Locator;
    public readonly action_plan_banner: Locator;

    public constructor(page: Page)
    {
        super(page);

        this.notes_area = this.getRegion('Notes');

        const followup_block = page.getByTestId('new-ITILFollowup-block');
        this.followup_pending_switch = followup_block.getByTestId('pending-checkbox');
        this.followup_pending_reasons = followup_block.getByTestId('pending-reasons');
        this.add_button = page.getByTestId('itil-add-button');

        this.action_plan = page.getByTestId('action-plan');
        this.action_plan_tasks = this.action_plan.getByTestId('timeline-TicketTask');
        this.action_plan_count = this.action_plan.getByTestId('action-plan-count');
        this.action_plan_remaining = this.action_plan.getByTestId('action-plan-remaining');
        this.action_plan_banner = page.getByTestId('action-plan-banner');
    }

    /**
     * Get a task of the action plan, from its content.
     */
    public getActionPlanTask(content: string): Locator
    {
        return this.action_plan_tasks.filter({ hasText: content });
    }

    public async doCompleteActionPlanTask(content: string): Promise<void>
    {
        await this.getActionPlanTask(content).getByRole('checkbox', { name: 'To do' }).click();
    }

    public async doExpandActionPlanTask(content: string): Promise<void>
    {
        await this.getActionPlanTask(content).getByRole('button', { name: 'Expand' }).click();
    }

    /**
     * Collapse the whole action plan, and wait for its state to be saved.
     */
    public async doCollapseActionPlan(): Promise<void>
    {
        const layout_saved = this.page.waitForResponse((response) => response.url().includes('/ajax/itillayout.php'));
        await this.action_plan.getByRole('button', { name: 'Collapse' }).first().click();
        await layout_saved;
    }

    public async doExpandActionPlan(): Promise<void>
    {
        await this.action_plan.getByRole('button', { name: 'Expand' }).click();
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

    /**
     * Open the tickets list, filtered on the given title.
     */
    public async gotoList(title: string): Promise<void>
    {
        const params = new URLSearchParams({
            'criteria[0][field]': '1',
            'criteria[0][searchtype]': 'contains',
            'criteria[0][value]': title,
            'reset': 'reset',
        });
        await this.page.goto(`/front/ticket.php?${params.toString()}`);
    }

    /**
     * Red dot shown in the lists next to the title of a ticket having unread items.
     */
    public getUnreadIndicator(id: number): Locator
    {
        return this.page.getByTestId(`unread-indicator-Ticket-${id}`);
    }
}
