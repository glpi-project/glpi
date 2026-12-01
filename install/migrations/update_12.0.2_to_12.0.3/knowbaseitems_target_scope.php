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

/** @var Migration $migration */

$target_fields = [
    'glpi_groups_knowbaseitems'   => 'groups_id',
    'glpi_knowbaseitems_profiles' => 'profiles_id',
];

foreach ($target_fields as $table => $target_field) {
    $migration->dropKey($table, 'unicity');
    $migration->addKey(
        $table,
        ['knowbaseitems_id', $target_field, 'entities_id', 'no_entity_restriction'],
        'unicity_with_scope',
        'UNIQUE'
    );
}
