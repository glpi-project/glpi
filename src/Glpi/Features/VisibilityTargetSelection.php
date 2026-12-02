<?php

/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @copyright 2003-2014 by the INDEPNET Development Team.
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

namespace Glpi\Features;

use Entity;
use Group;
use Profile;
use User;

final class VisibilityTargetSelection
{
    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null The normalized input, or null for an invalid selection.
     */
    public function prepareInput(array $input): ?array
    {
        $type = $input['_type'] ?? null;
        $entities_id = $input['entities_id'] ?? null;
        $valid = match ($type) {
            User::class => (int) ($input['users_id'] ?? 0) > 0,
            Group::class => (int) ($input['groups_id'] ?? 0) > 0,
            Profile::class => (int) ($input['profiles_id'] ?? 0) > 0,
            Entity::class => is_numeric($entities_id) && (int) $entities_id >= 0,
            default => false,
        };

        if (!$valid) {
            return null;
        }

        if (in_array($type, [Group::class, Profile::class], true) && $entities_id == -1) {
            // "No restriction" value selected
            $input['entities_id'] = 'NULL';
            $input['no_entity_restriction'] = 1;
        }

        return $input;
    }
}
