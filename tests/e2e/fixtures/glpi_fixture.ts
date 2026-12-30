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

import { test as baseTest, Page, request } from '@playwright/test';
import { existsSync } from 'fs';
import { resolve } from 'path';
import { Config } from '../utils/Config';
import { JSDOM } from 'jsdom';
import { getSecondWorkerLogin, getSecondWorkerName, getWorkerEntityId, getWorkerLogin } from '../utils/WorkerEntities';
import { ProfileSwitcher } from '../utils/ProfileSwitcher';
import { WorkerSessionCache } from '../utils/WorkerSessionCache';
import { Api } from '../utils/Api';
import { EntitySwitcher } from '../utils/EntitySwitcher';
import { FormImporter } from '../utils/FormImporter';
import { DebugModeSwitcher } from '../utils/DebugModeSwitcher';
import { ReAuthenticator } from '../utils/ReAuthenticator';
import { GeneralConfig } from '../utils/GeneralConfig';
import { Profiles } from '../utils/Profiles';

export * from '@playwright/test';

/**
 * Log in as the given account, in a clean environment, and store its session in a file.
 */
async function storeAuthenticatedSession(login: string, file_name: string): Promise<void>
{
    // Important: make sure we authenticate in a clean environment by
    // unsetting storage state.
    const context = await request.newContext({ storageState: undefined });

    // Render the login page in order to find the
    // login and password fields names
    let response = await context.get(Config.getBaseUrl());
    let body = await response.text();

    if (body.includes('MAINTENANCE MODE')) {
        // An isolated test that enables the maintenance mode is supposed to
        // disable it again, even when it fails (see
        // `playwright.isolated.config.ts`). If it did not, no session could
        // be created anymore and the whole suite would fail with a
        // confusing error.
        // GLPI's own backdoor puts a flag in the session that lets this
        // request go through, see `CheckMaintenanceListener`.
        response = await context.get(
            `${Config.getBaseUrl()}/index.php?skipMaintenance=1`
        );
        body = await response.text();
    }

    const document = new JSDOM(body).window.document;

    // Extract login field name
    const login_field = document.getElementById('login_name');
    if (login_field === null) {
        throw new Error("Can't find login field");
    }
    const login_field_name = login_field.getAttribute('name');
    if (login_field_name === null) {
        throw new Error("Can't find login field name");
    }

    // Extract password field name
    const password_field = document.getElementById('login_password');
    if (password_field === null) {
        throw new Error("Can't find password field");
    }
    const password_field_name = password_field.getAttribute('name');
    if (password_field_name === null) {
        throw new Error("Can't find password field name");
    }

    // Send login request
    await context.post(`${Config.getBaseUrl()}/front/login.php`, {
        form: {
            [login_field_name]     : `${login}`,
            [password_field_name]  : `${login}`,
        }
    });

    // Make sure the login succeeded: an anonymous session would otherwise
    // be stored and every test of this worker would fail later with an
    // unrelated HTTP 401.
    // An authenticated session renders the central page, an anonymous one
    // is redirected to the login page.
    response = await context.get(`${Config.getBaseUrl()}/front/central.php`, {
        maxRedirects: 0,
    });
    if (response.status() !== 200) {
        await context.dispose();
        throw new Error(
            `Unable to log in as "${login}" (worker ${test.info().parallelIndex + 1}, `
            + `HTTP ${response.status()} on the central page). `
            + `The e2e database only contains 16 worker `
            + `accounts (see \`PLAYWRIGHT_MAX_WORKERS\` in \`install/empty_data.php\`): `
            + `run the tests with fewer workers, or increase this constant and `
            + `reinstall the e2e database with \`make e2e-db-install\`.`
        );
    }

    // Store session
    await context.storageState({ path: file_name });
    await context.dispose();
}

export const test = baseTest.extend<{
    // Test scoped fixtures, these object will be created for each tests.
    anonymousPage: Page,
    secondUserPage: Page,
    profile: ProfileSwitcher,
    entity: EntitySwitcher,
    formImporter: FormImporter,
    api: Api,
    debug: DebugModeSwitcher,
    reauth: ReAuthenticator,
    ensureReauthenticated: void,
    general_config: GeneralConfig,
    retryTimeout: void,
}, {
    // Worker scoped fixtures, these objects will be created once per thread.
    workerSessionCache: WorkerSessionCache,
    workerStorageState: string,
    secondUserStorageState: string,
}>({
    // Use the same storage state for all tests in this worker.
    storageState: ({ workerStorageState }, use) => use(workerStorageState),

    // Authenticate once per worker with a worker-scoped fixture.
    // See: https://playwright.dev/docs/auth#moderate-one-account-per-parallel-worker
    workerStorageState: [async ({}, use) => {
        // Use parallelIndex as a unique identifier for each worker.
        const id = test.info().parallelIndex;
        const file_name = resolve(
            test.info().project.outputDir,
            `.auth/${id}.json`
        );

        if (existsSync(file_name)) {
            // Reuse existing authentication state if any.
            await use(file_name);
            return;
        }

        await storeAuthenticatedSession(getWorkerLogin(), file_name);
        await use(file_name);
    }, { scope: 'worker' }],

    // A second account for this worker, in the same entity as the first one,
    // for tests that need two distinct users at the same time. It is created
    // on first use and authenticated once per worker.
    secondUserStorageState: [async ({ workerSessionCache }, use) => {
        const login = getSecondWorkerLogin();
        const file_name = resolve(
            test.info().project.outputDir,
            `.auth/${test.info().parallelIndex}-second.json`
        );

        if (!existsSync(file_name)) {
            const api = new Api(workerSessionCache);
            if ((await api.getItemsByName('User', login)).length === 0) {
                await api.createItem('User', {
                    name         : login,
                    password     : login,
                    password2    : login,
                    realname     : getSecondWorkerName(),
                    _profiles_id : Profiles.SuperAdmin,
                    _entities_id : getWorkerEntityId(),
                    _is_recursive: 1,
                });
            }
            await storeAuthenticatedSession(login, file_name);
        }

        await use(file_name);
    }, { scope: 'worker' }],

    // A page of the second account of this worker, in its own browser context:
    // nothing is shared with the default page, which belongs to the first one.
    secondUserPage: async ({ browser, secondUserStorageState }, use) => {
        const context = await browser.newContext({
            storageState: secondUserStorageState,
            baseURL: Config.getBaseUrl(),
        });
        await use(await context.newPage());
        await context.close();
    },

    // Service used to switch profiles as needed.
    profile: [async ({ request, workerSessionCache }, use) => {
        await use(new ProfileSwitcher(request, workerSessionCache));
    }, { scope: 'test' }],

    // Service used to switch entites.
    // Unlike the profile service, this shouldn't be needed on most tests, it is
    // only required when testing very specific entity related actions
    entity:  [async ({ request }, use) => {
        await use(new EntitySwitcher(request));
    }, { scope: 'test' }],

    // Service used to send API request to GLPI.
    api: [async ({ workerSessionCache }, use) => {
        await use(new Api(workerSessionCache));
    }, { scope: 'test' }],

    formImporter: [async ({ request }, use) => {
        await use(new FormImporter(request));
    }, { scope: 'test' }],

    // Service used to switch debug mode on/off.
    debug: [async ({ request }, use) => {
        await use(new DebugModeSwitcher(request));
    }, { scope: 'test' }],

    // Service used to grant/revoke reauth (sudo mode) on the current session.
    reauth: [async ({ request }, use) => {
        await use(new ReAuthenticator(request));
    }, { scope: 'test' }],

    // Service used to update GLPI's general configuration.
    // This configuration is global to the whole application, thus only the
    // isolated tests (`*.spec.isolated.ts`) may use it.
    general_config: [async ({ request }, use) => {
        await use(new GeneralConfig(request));
    }, { scope: 'test' }],

    // Store the state of the current session.
    // This avoid trying to set a profile that is already the one being used.
    // Worker scoped so we will get one object per thread (= per session since
    // each of our thread has a unique account).
    workerSessionCache: [async ({}, use) => {
        await use(new WorkerSessionCache());
    }, { scope: 'worker' }],

    // Since the default page will be authenticated, expose another fixture that
    // return a page without an active GLPI session.
    anonymousPage: async ({ browser }, use) => {
        const context = await browser.newContext({
            storageState: {
                cookies: [],
                origins: []
            }
        });
        await use(await context.newPage());
        await context.close();
    },

    // Grant reauth (sudo mode) before each test so pages requiring reauth do
    // not redirect to the prompt. The worker only logs in once, and reauth
    // expires after ReAuthManager::REAUTH_DELAY_SECONDS, so it is re-granted
    // per test rather than once per worker. Tests covering the reauth flow can
    // opt out by calling `await reauth.revoke()` at the start of the test.
    ensureReauthenticated: [async ({ reauth }, use) => {
        await reauth.grant();
        await use();
    }, { auto: true, scope: 'test' }],

    // Increase the timeout when retrying a test.
    // This is needed because the first retry on the CI enable trace mode to
    // debug the error, which slow the test down.
    // This can cause the test to go over the 30 seconds timeout so this fixture
    // add a bit a leeway to avoid this unfortunate side effect.
    retryTimeout: [async ({}, use, testInfo) => {
        if (testInfo.retry > 0) {
            testInfo.setTimeout(testInfo.timeout * 2);
        }
        await use();
    }, { auto: true, scope: 'test' }],
});
