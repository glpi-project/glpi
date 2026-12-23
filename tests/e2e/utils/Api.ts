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

import axios, { AxiosInstance, AxiosRequestConfig } from "axios";
import { openSync, closeSync, unlinkSync, existsSync } from "fs";
import { tmpdir } from "os";
import { join } from "path";
import { Config } from "./Config";
import { Fields, getResource, toProperties } from "./HlapiResources";
import { KnowbaseApi } from "./KnowbaseApi";
import { WorkerSessionCache } from "./WorkerSessionCache";

const ENTITY_LOCK_FILE = join(tmpdir(), 'glpi-e2e-entity-creation.lock');
const ASSET_DEFINITION_LOCK_FILE = join(tmpdir(), 'glpi-e2e-asset-definition-creation.lock');

type Tile = {
    title: string,
    description: string
    illustration: string,
    page: string
};

/**
 * Utility class to interact with GLPI's High-Level API.
 * This help to setup tests by creating the needed items directly using the API
 * instead of the UI, which is much faster.
 */
export class Api
{
    private cache: WorkerSessionCache;

    public knowbase: KnowbaseApi;

    public constructor(cache: WorkerSessionCache)
    {
        this.cache = cache;
        this.knowbase = new KnowbaseApi(this);
    }

    public async getItem(itemtype: string, id: number): Promise<any>
    {
        const response = await this.doApiRequest({
            method: 'GET',
            url: this.getItemPath(itemtype, id),
        });
        return response.data;
    }

    public async getItemsByName(itemtype: string, name: string): Promise<any[]>
    {
        const property = itemtype === 'User' ? 'username' : 'name';
        const response = await this.doApiRequest({
            method: 'GET',
            url: getResource(itemtype).path({}),
            params: { filter: `${property}=="${name}"` },
        });
        return response.data;
    }

    public async getSubItems(itemtype: string, id: number, subitemtype: string): Promise<any[]>
    {
        throw new Error(`No High-Level API route to list the "${subitemtype}" of "${itemtype}" ${id}`);
    }

    public async getTimelineItems(itemtype: 'Ticket'|'Change'|'Problem', id: number, type: string): Promise<any[]>
    {
        const response = await this.doApiRequest({
            method: 'GET',
            url: `Assistance/${itemtype}/${id}/Timeline/${type}`,
        });
        return response.data.map((entry: any) => entry.item);
    }

    public async createItem(itemtype: string, fields: object): Promise<number>
    {
        if (itemtype === 'Entity') {
            // Hack for entities to prevent the issue described here:
            // https://github.com/glpi-project/glpi/issues/22625
            // Can be removed once the issue is resolved.
            return this.createItemWithLock(ENTITY_LOCK_FILE, itemtype, fields);
        }

        if (itemtype === 'Glpi\\Asset\\AssetDefinition') {
            // AssetDefinition creation triggers syncProfilesRights() which
            // calls fillProfileRights(). This method collects right names from
            // ALL profiles and inserts missing rows into glpi_profilerights.
            // When two definitions are created concurrently, both see the same
            // missing rows and try to INSERT them, causing a duplicate-key error.
            return this.createItemWithLock(ASSET_DEFINITION_LOCK_FILE, itemtype, fields);
        }

        return this.doCreateItem(itemtype, fields);
    }

    public async updateItem(
        itemtype: string,
        id: number,
        fields: object
    ): Promise<any> {
        const response = await this.doApiRequest({
            method: 'PATCH',
            url: this.getItemPath(itemtype, id),
            data: toProperties(itemtype, getResource(itemtype), { ...fields }),
        });
        return response.data;
    }

    public async purgeItem(
        itemtype: string,
        id: number,
        force_purge: boolean = false,
    ): Promise<any> {
        // Without `force_purge`, the items that have a trashbin are only
        // moved to it.
        const response = await this.doApiRequest({
            method: 'DELETE',
            url: this.getItemPath(itemtype, id),
            params: force_purge ? { force: 1 } : {},
        });
        return response.data;
    }

    public async asyncCreateTilesForItem(
        itemtype: string,
        id: number,
        tiles: Tile[]
    ): Promise<void> {
        for (const tile of tiles) {
            await this.createItem('Glpi\\Helpdesk\\Tile\\GlpiPageTile', {
                ...tile,
                '_itemtype_item': itemtype,
                '_items_id_item': id,
            });
        }
    }

    private getItemPath(itemtype: string, id: number): string
    {
        return `${getResource(itemtype).path({})}/${id}`;
    }

    private async doCreateItem(itemtype: string, fields: object): Promise<number>
    {
        const resource = getResource(itemtype);
        const remaining: Fields = { ...fields };

        // Actors are added through the team members of the ITIL object.
        const actors: [string, unknown][] = [];
        if (['Ticket', 'Change', 'Problem'].includes(itemtype)) {
            for (const [field, role] of [['_users_id_requester', 'requester'], ['_users_id_assign', 'assigned']]) {
                if (remaining[field] !== undefined) {
                    actors.push([role, remaining[field]]);
                    delete remaining[field];
                }
            }
        }

        // `path()` removes the fields that are part of the URL.
        const url = resource.path(remaining);
        const response = await this.doApiRequest({
            method: 'POST',
            url: url,
            data: toProperties(itemtype, resource, remaining),
        });
        if (response.status !== 201) {
            throw new Error('Failed to create item');
        }
        const id = Number(response.data.id);

        for (const [role, users] of actors) {
            for (const user_id of [users].flat()) {
                await this.doApiRequest({
                    method: 'POST',
                    url: `${url}/${id}/TeamMember`,
                    data: { type: 'User', id: user_id, role: role },
                });
            }
        }
        // Adding an assignee changes the status, restore the requested one.
        if (actors.length > 0 && remaining.status !== undefined) {
            await this.updateItem(itemtype, id, { status: remaining.status });
        }

        return id;
    }

    private async createItemWithLock(lockFile: string, itemtype: string, fields: object): Promise<number>
    {
        const lock = await this.acquireLock(lockFile);
        try {
            return await this.doCreateItem(itemtype, fields);
        } finally {
            this.releaseLock(lockFile, lock);
        }
    }

    private async acquireLock(lockFile: string): Promise<number>
    {
        const maxAttempts = 100;
        const retryDelay = 50;

        for (let attempt = 0; attempt < maxAttempts; attempt++) {
            try {
                const fd = openSync(lockFile, 'wx');
                return fd;
            } catch {
                await new Promise(resolve => setTimeout(resolve, retryDelay));
            }
        }

        throw new Error(`Failed to acquire lock for ${lockFile}`);
    }

    private releaseLock(lockFile: string, fd: number): void
    {
        try {
            closeSync(fd);
        } finally {
            if (existsSync(lockFile)) {
                unlinkSync(lockFile);
            }
        }
    }

    private async initApiClient(): Promise<AxiosInstance>
    {
        const base_url = Config.getBaseUrl();
        const token_response = await axios.post(`${base_url}/api.php/token`, {
            grant_type: 'password',
            client_id: Config.getOAuthClientId(),
            client_secret: Config.getOAuthClientSecret(),
            username: 'e2e_api_account',
            password: 'e2e_api_account',
            scope: 'api user',
        });

        return axios.create({
            baseURL: `${base_url}/api.php/v3`,
            headers: {
                'Authorization': `Bearer ${token_response.data.access_token}`,
            },
        });
    }

    private async getApiClient(): Promise<AxiosInstance>
    {
        let client = this.cache.getApiClient();
        if (client === null) {
            client = await this.initApiClient();
            this.cache.setApiClient(client);
        }
        return client;
    }

    private async doApiRequest(params: AxiosRequestConfig): Promise<any> {
        try {
            const client = await this.getApiClient();
            return await client.request(params).catch(async (error) => {
                if (error.response?.status !== 401) {
                    throw error;
                }
                // The access token expired, get a new one.
                this.cache.removeApiClient();
                return (await this.getApiClient()).request(params);
            });
        } catch (error) {
            console.error(params);
            throw error;
        }
    }
}
