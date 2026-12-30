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

// The timestamp fields of `glpi_items_olas` were declared without the `NULL` attribute.
// With `explicit_defaults_for_timestamp` disabled (default value prior to MariaDB 10.10), they were created as
// `NOT NULL DEFAULT '0000-00-00 00:00:00'` (`due_time` even as `ON UPDATE CURRENT_TIMESTAMP`), so empty dates
// were stored as zero dates.
$timestamp_fields = ['due_time', 'end_time', 'start_time', 'waiting_start'];
foreach ($timestamp_fields as $field) {
    $migration->changeField('glpi_items_olas', $field, $field, 'timestamp');
}
$migration->migrationOneTable('glpi_items_olas');

foreach ($timestamp_fields as $field) {
    $migration->addPostQuery(
        $DB->buildUpdate(
            'glpi_items_olas',
            [$field => null],
            [
                ['NOT' => [$field => null]],
                [$field => ['<', '1970-01-02 00:00:00']],
            ]
        )
    );
}
