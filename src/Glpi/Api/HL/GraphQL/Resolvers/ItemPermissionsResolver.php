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

namespace Glpi\Api\HL\GraphQL\Resolvers;

use CommonDBTM;
use GraphQL\Deferred;

final class ItemPermissionsResolver
{
    /** @var array<class-string<CommonDBTM>, array<int, bool>> */
    private array $permission_queue = [];

    /** @var array<class-string<CommonDBTM>, array<int, CommonDBTM>> */
    private array $permission_items = [];

    /**
     * @param class-string<CommonDBTM> $itemtype
     * @param int $id
     * @return Deferred
     */
    public function resolve(string $itemtype, int $id): Deferred
    {
        // IDs are in keys instead of values to avoid having to call array_unique(). This should be faster and scale better.
        if (!isset($this->permission_queue[$itemtype][$id])) {
            $this->permission_queue[$itemtype][$id] = true;
        }

        return new Deferred(function () use ($itemtype, $id) {
            global $DB;

            if (!empty($this->permission_queue[$itemtype])) {
                $ids = array_keys($this->permission_queue[$itemtype] ?? []);
                $it = $DB->request(['FROM' => $itemtype::getTable(), 'WHERE' => ['id' => $ids]]);
                foreach ($it as $row) {
                    $item = getItemForItemtype($itemtype);
                    $item->getFromResultSet($row);
                    $item->post_getFromDB();
                    $this->permission_items[$itemtype][(int) $row['id']] = $item;
                }
                unset($this->permission_queue[$itemtype]);
            }
            /** @var CommonDBTM|null $item */
            $item = $this->permission_items[$itemtype][$id] ?? null;
            if ($item === null) {
                return null;
            }
            return [
                'view'    => $item->can($item->getID(), READ),
                'update'  => $item->can($item->getID(), UPDATE),
                'delete'  => $item->can($item->getID(), DELETE),
                'purge'   => $item->can($item->getID(), PURGE),
                'restore' => $item->can($item->getID(), DELETE),
            ];
        });
    }
}
