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

/**
 * @since 9.5.0
 * @todo This should use standard GLPI right management. Currently blocking API access.
 */
class ImpactContext extends CommonDBTM
{
    /**
     * Get ImpactContext for the given ImpactItem
     *
     * @param ImpactItem $item
     * @return ImpactContext|false
     */
    public static function findForImpactItem(ImpactItem $item)
    {
        $impactContext = new self();
        $exist = $impactContext->getFromDB($item->fields['impactcontexts_id']);

        return $exist ? $impactContext : false;
    }

    public function prepareInputForUpdate($input)
    {
        if (!isset($input['max_depth'])) {
            return $input;
        }

        $max_depth = $input['max_depth'];
        if (intval($max_depth) <= 0) {
            // If value is not valid, reset to default
            $input['max_depth'] = Impact::DEFAULT_DEPTH;
        } elseif ($max_depth >= Impact::MAX_DEPTH && $max_depth != Impact::NO_DEPTH_LIMIT) {
            // Set to no limit if greater than max
            $input['max_depth'] = Impact::NO_DEPTH_LIMIT;
        }

        return $input;
    }
}
