<?php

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

namespace Glpi\Knowbase\Collaboration;

/**
 * Stable error codes of the collaboration protocol. Clients decide what to do from the code alone.
 *
 * A code is added here by the change that first returns it.
 */
enum ErrorCode: string
{
    case GenerationChanged = 'GENERATION_CHANGED';
    case RoomNotFound = 'ROOM_NOT_FOUND';
    case SeedRequired = 'SEED_REQUIRED';
    case StaleSequence = 'STALE_SEQUENCE';
    case PayloadTooLarge = 'PAYLOAD_TOO_LARGE';
    case RoomSizeLimit = 'ROOM_SIZE_LIMIT';
    case RoomAgeLimit = 'ROOM_AGE_LIMIT';
    case RoomRestarting = 'ROOM_RESTARTING';
}
