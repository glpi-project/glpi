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

use function Safe\json_decode;
use function Safe\json_encode;

/**
 * @var DBmysql $DB
 * @var Migration $migration
 */

// Since 11.0.1, a question or a comment used in a section's visibility
// conditions could be deleted from the editor, leaving the section with
// conditions that reference a missing item (and hiding it).
// Remove these orphan conditions.
$sections = $DB->request([
    'SELECT' => ['id', 'visibility_strategy', 'conditions'],
    'FROM'   => 'glpi_forms_sections',
    'WHERE'  => ['NOT' => ['conditions' => '[]']],
]);

$existing_uuids = null;
foreach ($sections as $section) {
    try {
        $conditions = json_decode($section['conditions'], true);
    } catch (Throwable $e) {
        continue;
    }
    if (!is_array($conditions) || $conditions === []) {
        continue;
    }

    // Lazy load the UUIDs of all existing form items
    if ($existing_uuids === null) {
        $existing_uuids = [];
        foreach (['glpi_forms_questions', 'glpi_forms_comments', 'glpi_forms_sections'] as $table) {
            foreach ($DB->request(['SELECT' => 'uuid', 'FROM' => $table]) as $row) {
                $existing_uuids[$row['uuid']] = true;
            }
        }
    }

    $valid_conditions = array_values(array_filter(
        $conditions,
        static function ($condition) use ($existing_uuids): bool {
            // Item key format is "<type>-<uuid>"
            $item = $condition['item'] ?? '';
            if (!is_string($item) || !str_contains($item, '-')) {
                return true; // Not an item reference, leave it as is
            }
            return isset($existing_uuids[explode('-', $item, 2)[1]]);
        }
    ));
    if (count($valid_conditions) === count($conditions)) {
        continue;
    }

    $migration->addPostQuery(
        $DB->buildUpdate(
            'glpi_forms_sections',
            [
                'visibility_strategy' => $valid_conditions === [] ? 'always_visible' : $section['visibility_strategy'],
                'conditions'          => json_encode($valid_conditions),
            ],
            ['id' => $section['id']]
        )
    );
}
