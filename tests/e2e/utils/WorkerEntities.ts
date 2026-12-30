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

import test from "@playwright/test";
import { Constants } from "./Constants";

export function getWorkerEntityId(): number
{
    // First worker index is 0 and the first entity start at 2.
    // We could make an API request to make this more resilent but IDs aren't
    // likely to change very often so this is probably enough (and it saves
    // some performances).
    return test.info().parallelIndex + 2;
}

export function getWorkerEntityName(): string
{
    const worker_index = String(test.info().parallelIndex + 1).padStart(2, '0');
    return `E2E worker entity ${worker_index}`;
}

export function getWorkerUserId(): number
{
    return test.info().parallelIndex + 8;
}

export function getWorkerIndex(): number
{
    return test.info().parallelIndex + 1;
}

export function getWorkerLogin(): string
{
    const worker_index = String(test.info().parallelIndex + 1).padStart(2, '0');
    return `${Constants.E2E_WORKER_PREFIX}${worker_index}`;
}

export function getSecondWorkerLogin(): string
{
    const worker_index = String(test.info().parallelIndex + 1).padStart(2, '0');
    return `${Constants.E2E_SECOND_WORKER_PREFIX}${worker_index}`;
}

export function getWorkerName(): string
{
    const worker_index = String(test.info().parallelIndex + 1).padStart(2, '0');
    return `E2E worker account ${worker_index}`;
}

export function getSecondWorkerName(): string
{
    const worker_index = String(test.info().parallelIndex + 1).padStart(2, '0');
    return `E2E second worker account ${worker_index}`;
}
