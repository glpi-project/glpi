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

import { Locator, Page, Response } from "@playwright/test";
import { GlpiPage } from "./GlpiPage";

export class ImpactPage extends GlpiPage
{
    public readonly graph_view: Locator;
    public readonly list_view: Locator;
    public readonly canvas_elements: Locator;
    public readonly view_as_list_button: Locator;
    public readonly view_as_graph_button: Locator;
    public readonly save_button: Locator;

    public constructor(page: Page)
    {
        super(page);

        this.graph_view = page.getByTestId('impact-graph-view');
        this.list_view = page.getByTestId('impact-list-view');
        // eslint-disable-next-line playwright/no-raw-locators
        this.canvas_elements = page.locator('.__________cytoscape_container > canvas');
        this.view_as_list_button = page.getByTitle('View as list');
        this.view_as_graph_button = page.getByTitle('View graphical representation');
        // eslint-disable-next-line playwright/no-raw-locators
        this.save_button = page.locator('#save_impact');
    }

    public async gotoComputerImpact(computer_id: number): Promise<void>
    {
        await this.page.goto(`/front/computer.form.php?id=${computer_id}&forcetab=Impact$1`);
    }

    // Canvas has no DOM handles, so the graph is read through GLPIImpact.
    public async getComputerGroup(computer_id: number): Promise<string | null>
    {
        return this.page.evaluate((id) => {
            // @ts-expect-error GLPIImpact is a legacy global set by js/impact.js
            const node = window.GLPIImpact?.cy?.getElementById(`Computer::${id}`);
            return node?.data('parent') ?? null;
        }, computer_id);
    }

    public async doSaveGraph(): Promise<Response>
    {
        const response_promise = this.page.waitForResponse(
            (resp) => resp.url().includes('ajax/impact.php') && resp.request().method() === 'POST'
        );
        await this.save_button.click();
        return response_promise;
    }

    public async doAddImpactedComputers(source_id: number, computers_ids: number[]): Promise<void>
    {
        await this.page.waitForFunction(
            // @ts-expect-error GLPIImpact is a legacy global set by js/impact.js
            (id) => window.GLPIImpact?.cy?.getElementById(`Computer::${id}`).length === 1,
            source_id
        );
        await this.page.evaluate((ids) => {
            ids.forEach((id, index) => {
                // @ts-expect-error GLPIImpact is a legacy global set by js/impact.js
                window.GLPIImpact.addNode(id, 'Computer', { x: 200, y: 150 * index });
            });
        }, computers_ids);
        await this.page.waitForFunction(
            // @ts-expect-error GLPIImpact is a legacy global set by js/impact.js
            (ids) => ids.every((id) => window.GLPIImpact.cy.getElementById(`Computer::${id}`).length === 1),
            computers_ids
        );
        await this.page.evaluate(([source, ids]) => {
            // @ts-expect-error GLPIImpact is a legacy global set by js/impact.js
            const GLPIImpact = window.GLPIImpact;
            ids.forEach((id) => {
                const source_node = `Computer::${source}`;
                const target_node = `Computer::${id}`;
                GLPIImpact.cy.add({
                    group: 'edges',
                    data: {
                        id: GLPIImpact.makeID(GLPIImpact.EDGE, source_node, target_node),
                        source: source_node,
                        target: target_node,
                    },
                });
            });
        }, [source_id, computers_ids] as const);
    }

    public async doGroupComputers(computers_ids: number[]): Promise<void>
    {
        await this.page.evaluate((ids) => {
            // @ts-expect-error GLPIImpact is a legacy global set by js/impact.js
            const GLPIImpact = window.GLPIImpact;
            const compound = GLPIImpact.cy.add({ group: 'nodes', data: { color: '#dadada', label: 'E2E group' } });
            ids.forEach((id) => GLPIImpact.cy.getElementById(`Computer::${id}`).move({ parent: compound.id() }));
            GLPIImpact.updateFlags();
        }, computers_ids);
    }

    public async doRemoveComputerFromGroup(computer_id: number): Promise<void>
    {
        await this.page.evaluate((id) => {
            // @ts-expect-error GLPIImpact is a legacy global set by js/impact.js
            const GLPIImpact = window.GLPIImpact;
            GLPIImpact.menuOnRemoveFromCompound({ target: GLPIImpact.cy.getElementById(`Computer::${id}`) });
        }, computer_id);
    }
}
