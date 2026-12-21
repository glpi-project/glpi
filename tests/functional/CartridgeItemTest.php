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

namespace tests\units;

use Glpi\Tests\DbTestCase;

class CartridgeItemTest extends DbTestCase
{
    public function testCronCartridgeRepeatsAlertsOfTheSameRunTogether(): void
    {
        global $CFG_GLPI, $DB;

        $CFG_GLPI['use_notifications'] = $CFG_GLPI['notifications_mailing'] = true;

        $this->login();
        $entity_id = $this->getTestRootEntity(true);
        $this->updateItem(\Entity::class, $entity_id, ['cartridges_alert_repeat' => DAY_TIMESTAMP]);

        // Previous daily run alerted later in the same minute than the current run time.
        $previous_alert_date = date('Y-m-d H:i:59', time() - DAY_TIMESTAMP);
        $items_ids = [];
        foreach (['cartridge 1', 'cartridge 2'] as $name) {
            $item = $this->createItem(\CartridgeItem::class, [
                'name'            => $name,
                'entities_id'     => $entity_id,
                'alarm_threshold' => 1,
            ]);
            $items_ids[] = $item->getID();
            $this->createItem(\Alert::class, [
                'itemtype' => \CartridgeItem::class,
                'items_id' => $item->getID(),
                'type'     => \Alert::THRESHOLD,
                'date'     => $previous_alert_date,
            ]);
        }

        \CartridgeItem::cronCartridge();

        $alert_dates = array_column(
            iterator_to_array($DB->request([
                'SELECT' => ['items_id', 'date'],
                'FROM'   => \Alert::getTable(),
                'WHERE'  => [
                    'itemtype' => \CartridgeItem::class,
                    'items_id' => $items_ids,
                ],
            ]), false),
            'date',
            'items_id'
        );
        $this->assertSame(
            array_fill_keys($items_ids, $_SESSION['glpi_currenttime']),
            $alert_dates
        );
    }
}
