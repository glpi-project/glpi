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
import { APIRequestContext, Page } from '@playwright/test';
import { expect, test } from '../../fixtures/glpi_fixture';
import { Profiles } from '../../utils/Profiles';

/**
 * Plugins list filtered on the given plugin key.
 */
function getPluginListUrl(key: string): string
{
    const params = new URLSearchParams({
        'criteria[0][field]': '2',
        'criteria[0][searchtype]': 'contains',
        'criteria[0][value]': key,
    });
    return `/front/plugin.php?${params.toString()}`;
}

/**
 * Creates a not installed plugin in `tests/fixtures/plugins`.
 */
async function createRemovablePlugin(request: APIRequestContext): Promise<{ key: string, name: string }>
{
    const response = await request.post('/test/plugin-fixtures/create');
    expect(response.ok()).toBe(true);
    return await response.json() as { key: string, name: string };
}

function getMarketplaceCard(page: Page, key: string)
{
    // eslint-disable-next-line playwright/no-raw-locators
    return page.locator(`.marketplace.installed li.plugin[data-key="${key}"]`);
}

function getMarketplaceRemoveButton(page: Page, key: string)
{
    return getMarketplaceCard(page, key).getByRole('button', { name: 'Remove' });
}

test.describe('Plugins', () => {
    // A removal in flight makes a concurrent plugins scan log "Unable to load plugin", which fails the CI PHP errors check.
    test.describe.configure({ mode: 'default' });

    test('Remove a not installed plugin', async ({ page, profile, request }) => {
        await profile.set(Profiles.SuperAdmin);

        const { key, name } = await createRemovablePlugin(request);

        try {
            await page.goto(getPluginListUrl(key));
            const row = page.getByRole('row').filter({ hasText: name });
            await expect(row).toBeVisible();

            await row.getByTitle('Remove').click();
            const dialog = page.getByRole('dialog');
            await expect(dialog).toContainText(
                `"${name}" plugin will be permanently deleted from the server and the plugin will no longer be listed.`
            );
            await dialog.getByRole('button', { name: 'Remove' }).click();

            await expect(page.getByText(`Plugin "${key}" has been removed.`)).toBeVisible();
            await expect(page.getByRole('row').filter({ hasText: name })).toHaveCount(0);
        } finally {
            await request.post(`/test/plugin-fixtures/delete/${key}`);
        }
    });

    test('Remove action is not available for an installed plugin', async ({ page, profile }) => {
        await profile.set(Profiles.SuperAdmin);

        await page.goto(getPluginListUrl('tester'));
        const row = page.getByRole('row').filter({ hasText: 'tester' });
        await expect(row).toBeVisible();
        await expect(row.getByTitle('Remove')).toHaveCount(0);
    });

    test('Remove requires re-authentication in the plugins list', async ({ page, profile, request, reauth }) => {
        await profile.set(Profiles.SuperAdmin);
        const { key, name } = await createRemovablePlugin(request);

        try {
            await page.goto(getPluginListUrl(key));
            const row = page.getByRole('row').filter({ hasText: name });
            await row.getByTitle('Remove').click();

            await reauth.revoke();
            await page.getByRole('dialog').getByRole('button', { name: 'Remove' }).click();
            await expect(page).toHaveURL(/\/ReAuth\/Prompt/);

            await reauth.grant();
            await page.goto(getPluginListUrl(key));
            await expect(page.getByRole('row').filter({ hasText: name })).toBeVisible();
        } finally {
            await request.post(`/test/plugin-fixtures/delete/${key}`);
        }
    });

    test('Remove a not installed plugin from the marketplace', async ({ page, profile, request }) => {
        await profile.set(Profiles.SuperAdmin);
        const { key, name } = await createRemovablePlugin(request);

        try {
            await page.goto('/front/marketplace.php');
            const card = getMarketplaceCard(page, key);
            await expect(card).toBeVisible();

            await getMarketplaceRemoveButton(page, key).click();
            const dialog = card.getByRole('dialog');
            await expect(dialog).toContainText(`"${name}" plugin will be permanently deleted from the server`);
            await dialog.getByRole('link', { name: 'Remove' }).click();

            await expect(card).toHaveCount(0);
            await page.reload();
            await expect(getMarketplaceCard(page, key)).toHaveCount(0);
        } finally {
            await request.post(`/test/plugin-fixtures/delete/${key}`);
        }
    });

    test('Remove from the marketplace is denied without re-authentication', async ({ page, profile, request, reauth }) => {
        await profile.set(Profiles.SuperAdmin);
        const { key } = await createRemovablePlugin(request);

        try {
            await page.goto('/front/marketplace.php');
            const card = getMarketplaceCard(page, key);
            await getMarketplaceRemoveButton(page, key).click();

            await reauth.revoke();
            const response_promise = page.waitForResponse(
                (response) => response.url().includes('/ajax/marketplace.php') && response.request().method() === 'POST'
            );
            await card.getByRole('dialog').getByRole('link', { name: 'Remove' }).click();
            expect((await response_promise).status()).toBe(403);

            await reauth.grant();
            await page.reload();
            await expect(getMarketplaceCard(page, key)).toBeVisible();
        } finally {
            await request.post(`/test/plugin-fixtures/delete/${key}`);
        }
    });
});
