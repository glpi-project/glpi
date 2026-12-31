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

$migration->displayMessage(__('Add unicity keys on reminder and RSS feed targets'));

$targets = [
    'glpi_entities_reminders' => ['reminders_id', 'entities_id'],
    'glpi_groups_reminders'   => ['reminders_id', 'groups_id', 'entities_id'],
    'glpi_profiles_reminders' => ['reminders_id', 'profiles_id', 'entities_id'],
    'glpi_reminders_users'    => ['reminders_id', 'users_id'],
    'glpi_entities_rssfeeds'  => ['rssfeeds_id', 'entities_id'],
    'glpi_groups_rssfeeds'    => ['rssfeeds_id', 'groups_id', 'entities_id'],
    'glpi_profiles_rssfeeds'  => ['rssfeeds_id', 'profiles_id', 'entities_id'],
    'glpi_rssfeeds_users'     => ['rssfeeds_id', 'users_id'],
];

foreach ($targets as $table => $fields) {
    $has_no_entity_restriction = $DB->fieldExists($table, 'no_entity_restriction');
    $has_recursivity           = $DB->fieldExists($table, 'is_recursive');

    // Clean up duplicate entries that may exist prior to the unicity constraint.
    // Prefer keeping rows with no_entity_restriction = 1 and is_recursive = 1.
    $duplicates_iterator = $DB->request([
        'SELECT'  => array_merge($fields, ['COUNT' => '* AS count']),
        'FROM'    => $table,
        'GROUPBY' => $fields,
        'HAVING'  => ['count' => ['>', 1]],
    ]);

    $order = [];
    if ($has_no_entity_restriction) {
        $order[] = 'no_entity_restriction DESC';
    }
    if ($has_recursivity) {
        $order[] = 'is_recursive DESC';
    }
    $order[] = 'id ASC';

    foreach ($duplicates_iterator as $duplicate_group) {
        $conditions = [];
        foreach ($fields as $field) {
            $conditions[$field] = $duplicate_group[$field];
        }

        $rows_iterator = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => $table,
            'WHERE'  => $conditions,
            'ORDER'  => $order,
        ]);

        $ids_to_delete = [];
        foreach ($rows_iterator as $row) {
            $ids_to_delete[] = $row['id'];
        }
        array_shift($ids_to_delete); // Keep the first (best) entry

        if ($ids_to_delete !== []) {
            $DB->delete($table, ['id' => $ids_to_delete]);
        }
    }

    $migration->dropKey($table, $fields[0]);
    $migration->addKey($table, $fields, 'unicity', 'UNIQUE');
}
