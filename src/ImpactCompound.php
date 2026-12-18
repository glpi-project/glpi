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
class ImpactCompound extends CommonDBTM
{
    /**
     * Check that the current user can update or delete the given compound:
     * it must exist and the user must be able to update all of its members.
     *
     * @param int $id
     *
     * @return bool
     */
    public static function canEditCompound(int $id): bool
    {
        if (!(new self())->getFromDB($id)) {
            return false;
        }

        $impact_item = new ImpactItem();
        foreach ($impact_item->find(['parent_id' => $id]) as $member) {
            $impact_item->fields = $member;
            if (!$impact_item->canUpdateAsset()) {
                return false;
            }
        }

        return true;
    }

    public function cleanDBonPurge()
    {
        global $DB;

        // Detach members so they do not point to a deleted compound
        $DB->update(
            ImpactItem::getTable(),
            ['parent_id' => 0],
            ['parent_id' => $this->getID()]
        );
    }
}
