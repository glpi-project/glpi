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

/**
 * @var DBmysql $DB
 * @var Migration $migration
 */
if (!$DB->fieldExists('glpi_entities', 'unread_items_mode')) {
    $migration->addField('glpi_entities', 'unread_items_mode', 'tinyint NOT NULL DEFAULT -2');
    $migration->addField('glpi_entities', 'unread_items_actor_types', 'text');
}

// Disabled on existing databases; the plugin migration command restores the plugin configuration.
// Done outside the field check, so an interrupted update cannot leave the root entity inheriting.
$migration->addPostQuery(
    $DB->buildUpdate(
        'glpi_entities',
        [
            'unread_items_mode'        => 0,
            'unread_items_actor_types' => '[1,2,3]',
        ],
        [
            'id'                => 0,
            'unread_items_mode' => -2,
        ]
    )
);
