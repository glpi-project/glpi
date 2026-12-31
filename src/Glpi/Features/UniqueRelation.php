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

namespace Glpi\Features;

use CommonDBRelation;
use Session;

/**
 * Prevents adding duplicate relation rows matching a list of fields.
 *
 * @phpstan-require-extends CommonDBRelation
 */
trait UniqueRelation
{
    /**
     * Return the list of fields that uniquely identify a relation row.
     *
     * @return list<string>
     */
    abstract protected static function getUniqueRelationFields(): array;

    public function prepareInputForAdd($input)
    {
        $input = parent::prepareInputForAdd($input);
        if (!is_array($input)) {
            return false;
        }

        $unique_fields = static::getUniqueRelationFields();
        if (in_array('entities_id', $unique_fields, true) && !array_key_exists('entities_id', $input)) {
            $input['entities_id'] = ($this->isField('no_entity_restriction') && !empty($input['no_entity_restriction']))
                ? null
                : Session::getActiveEntity();
        }

        $where = [];
        foreach ($unique_fields as $field) {
            $value = array_key_exists($field, $input) ? $input[$field] : 0;
            $where[$field] = $value === 'NULL' ? null : $value;
        }

        // Application-level check provides a user-facing error instead of a DB duplicate-key
        // exception, and is also required when nullable scope columns (entities_id = NULL)
        // are used because MySQL/MariaDB UNIQUE indexes treat NULL != NULL.
        if (
            countElementsInTable(
                static::getTable(),
                [
                    'WHERE' => $where,
                    'LIMIT' => 1,
                ]
            ) > 0
        ) {
            Session::addMessageAfterRedirect(
                __s('Relation already exists.'),
                false,
                ERROR
            );
            return false;
        }

        return $input;
    }
}
