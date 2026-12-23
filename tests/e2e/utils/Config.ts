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

export class Config
{
    public static getBaseUrl(): string
    {
        if (process.env.E2E_BASE_URL === undefined) {
            throw new Error("Invalid configuration, 'E2E_BASE_URL' is not defined");
        }

        return process.env.E2E_BASE_URL;
    }

    /** Identifier of the OAuth client created by the Playwright install data */
    public static getOAuthClientId(): string
    {
        return 'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789';
    }

    public static getOAuthClientSecret(): string
    {
        return 'fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210';
    }
}
