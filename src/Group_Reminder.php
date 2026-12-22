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

use Glpi\Features\UniqueRelation;

/// Class Group_Reminder
/// @since 0.83
class Group_Reminder extends CommonDBRelation
{
    use UniqueRelation;

    // From CommonDBRelation
    public static $itemtype_1 = Reminder::class;
    public static $items_id_1          = 'reminders_id';
    public static $itemtype_2 = Group::class;
    public static $items_id_2          = 'groups_id';

    public static $checkItem_2_Rights  = self::DONT_CHECK_ITEM_RIGHTS;
    public static $logs_for_item_2     = false;

    public static $checkAlwaysBothItems   = true;
    public static $disableAutoEntityForwarding = true;

    protected static function getUniqueRelationFields(): array
    {
        return ['reminders_id', 'groups_id', 'entities_id'];
    }


    /**
     * Get groups for a reminder
     *
     * @param int $reminders_id ID of the reminder
     *
     * @return array of groups linked to a reminder
     **/
    public static function getGroups($reminders_id)
    {
        global $DB;

        $groups = [];
        $iterator = $DB->request([
            'FROM'   => self::getTable(),
            'WHERE'  => [
                'reminders_id' => $reminders_id,
            ],
        ]);

        foreach ($iterator as $data) {
            $groups[$data['groups_id']][] = $data;
        }
        return $groups;
    }
}
