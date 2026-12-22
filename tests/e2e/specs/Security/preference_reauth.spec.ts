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
import { ReAuthPromptPage } from '../../pages/ReAuthPromptPage';
import { UserPage } from '../../pages/UserPage';
import { getWorkerLogin, getWorkerUserId } from '../../utils/WorkerEntities';

test.describe('Settings page reauth (sudo mode)', () => {
    test.beforeEach(async ({ reauth }) => {
        await reauth.revoke();
    });

    test('settings page display requires reauthentication', async ({ page }) => {
        const user_page = new UserPage(page);
        await user_page.gotoPreferences();

        const prompt = new ReAuthPromptPage(page);
        await expect(prompt.heading).toBeVisible();
        await prompt.doVerify(getWorkerLogin());

        await expect(page).toHaveURL(/preference\.php/);
        await expect(user_page.api_token_field).toBeAttached();
    });

    test('settings update requires reauthentication', async ({ page, reauth }) => {
        const phone = randomUUID().slice(0, 8);
        const user_page = new UserPage(page);
        await reauth.grant();
        await user_page.gotoPreferences();
        // Reauthentication expires while the form is open
        await reauth.revoke();
        await user_page.phone_field.fill(phone);
        await user_page.save_button.click();

        const prompt = new ReAuthPromptPage(page);
        await expect(prompt.heading).toBeVisible();
        await prompt.doVerify(getWorkerLogin());

        // The POST is replayed once reauthenticated, then redirects back to the settings page
        await expect(page).toHaveURL(/preference\.php/);
        await expect(user_page.phone_field).toHaveValue(phone);
    });

    test('settings update is denied without reauthentication', async ({ request }) => {
        const response = await request.post('/front/preference.php', {
            form: {
                id: getWorkerUserId(),
                phone: 'not-saved',
                update: 1,
            },
            maxRedirects: 0,
        });
        expect(response.status()).toBe(302);
        expect(response.headers()['location']).toContain('/ReAuth/Prompt');
    });

    test('2FA disabling is denied without reauthentication', async ({ request }) => {
        const response = await request.post('/front/preference.php', {
            form: { disable_2fa: 1 },
            maxRedirects: 0,
        });
        expect(response.status()).toBe(302);
        expect(response.headers()['location']).toContain('/ReAuth/Prompt');
    });

    test('settings tab content is denied without reauthentication', async ({ request, reauth }) => {
        const load_tab = () => request.get('/ajax/common.tabs.php', {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            params: { _itemtype: 'Preference', _glpi_tab: 'User$1' },
        });

        expect((await load_tab()).status()).toBe(403);

        await reauth.grant();
        expect((await load_tab()).status()).toBe(200);
    });

    test('settings tab content is not rendered through another itemtype', async ({ request }) => {
        // Central does not require reauthentication
        const response = await request.get('/ajax/common.tabs.php', {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            params: { _itemtype: 'Central', _glpi_tab: 'Preference$0' },
        });
        expect(response.status()).toBe(200);
        expect((await response.text()).trim()).toBe('');
    });

    test('backup codes regeneration is denied without reauthentication', async ({ request, reauth }) => {
        const regenerate = () => request.post('/ajax/2fa.php', {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            form: { regenerate_backup_codes: 1 },
        });

        const denied = await regenerate();
        expect(denied.status()).toBe(403);
        // Lets the settings page tell a missing reauthentication from any other denial
        expect(await denied.json()).toEqual({ reauth_required: true });

        await reauth.grant();
        expect((await regenerate()).status()).toBe(200);
    });
});
