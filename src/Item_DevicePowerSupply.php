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
 * Relation between item and devices
 **/
class Item_DevicePowerSupply extends Item_Devices
{
    public static ?string $itemtype_2 = DevicePowerSupply::class;
    public static ?string $items_id_2 = 'devicepowersupplies_id';

    protected static bool $notable = false;

    public function updateInDB($updates, $oldvalues = [])
    {
        global $DB;

        if (!array_intersect(['itemtype', 'items_id'], $updates)) {
            return parent::updateInDB($updates, $oldvalues);
        }

        return $DB->getConnection()->transactional(function () use ($updates, $oldvalues) {
            if (!parent::updateInDB($updates, $oldvalues)) {
                return false;
            }
            Plug::disconnectPowerSupply($this, false);
            return true;
        });
    }

    public function deleteFromDB($force = false)
    {
        global $DB;

        return $DB->getConnection()->transactional(function () use ($DB, $force) {
            // Wait for pending claims before purge hooks establish a read snapshot.
            if (!$DB->request([
                'SELECT' => ['id'],
                'FROM' => self::getTable(),
                'WHERE' => ['id' => $this->getID()],
                'FOR UPDATE' => true,
            ])->valid()) {
                return false;
            }
            return parent::deleteFromDB($force);
        });
    }

    public function post_deleteFromDB()
    {
        Plug::disconnectPowerSupply($this, true);
        parent::post_deleteFromDB();
    }

    public static function getSpecificities($specif = '')
    {

        return ['serial' => parent::getSpecificities('serial'),
            'otherserial' => parent::getSpecificities('otherserial'),
            'locations_id' => parent::getSpecificities('locations_id'),
            'states_id' => parent::getSpecificities('states_id'),
        ];
    }

    public function getImportCriteria(): array
    {
        return [
            'serial' => 'equal',
        ];
    }
}
