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

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\BadRequestHttpException;
use Glpi\Search\SearchEngine;

use function Safe\json_encode;

header("Content-Type: application/json; charset=UTF-8");
Html::header_nocache();

$result = [];
if (
    !isset($_POST['itemtype'], $_POST['params'])
    || !is_string($_POST['itemtype'])
    || !is_array($_POST['params'])
    || !is_a($_POST['itemtype'], CommonGLPI::class, true)
    || (new ReflectionClass($_POST['itemtype']))->isAbstract()
) {
    throw new BadRequestHttpException();
} else {
    /** @var class-string<CommonGLPI> $itemtype */
    $itemtype = $_POST['itemtype'];
    if (!$itemtype::canView()) {
        throw new AccessDeniedHttpException();
    }
    if ($itemtype !== AllAssets::class) {
        $item = getItemForItemtype($itemtype);
        if (!$item instanceof CommonDBTM || !$item->maybeLocated()) {
            throw new BadRequestHttpException();
        }
    }
    $params   = $_POST['params'];

    $data = SearchEngine::prepareDataForSearch($itemtype, $params);
    if ((int) ($params['as_map'] ?? 0) === 1 && (int) ($data['search']['as_map'] ?? 0) !== 1) {
        // The map is not available (e.g. the location is hidden for the active profile)
        echo json_encode(['points' => []]);
        return;
    }
    Search::constructSQL($data);
    Search::constructData($data);

    if ($itemtype == 'Location') {
        $lat_field = $itemtype . '_21';
        $lng_field = $itemtype . '_20';
        $name_field = $itemtype . '_1';
    } elseif ($itemtype == 'Entity') {
        $lat_field = $itemtype . '_67';
        $lng_field = $itemtype . '_68';
        $name_field = $itemtype . '_1';
    } else {
        $lat_field = $itemtype . '_998';
        $lng_field = $itemtype . '_999';
        $name_field = $itemtype . '_3';
    }
    if ($itemtype == 'Ticket') {
        //duplicate search options... again!
        $name_field = $itemtype . '_83';
    }

    $rows = $data['data']['rows'];
    $points = [];
    foreach ($rows as $row) {
        $idx = $row['raw']["ITEM_$lat_field"] . ',' . $row['raw']["ITEM_$lng_field"];
        if (isset($points[$idx])) {
            $points[$idx]['count'] += 1;
        } else {
            if ($itemtype == 'Entity') {
                $points[$idx] = [
                    'lat'    => $row['raw']["ITEM_$lat_field"],
                    'lng'    => $row['raw']["ITEM_$lng_field"],
                    'title'  => $row['raw']["ITEM_$name_field"],
                    // The marker links to the entity itself, so the location id
                    // used to build the target URL is the entity id.
                    'loc_id' => $row['raw']['id'],
                    'count'  => 1,
                ];
            } else {
                $points[$idx] = [
                    'lat'    => $row['raw']["ITEM_$lat_field"],
                    'lng'    => $row['raw']["ITEM_$lng_field"],
                    'title'  => $row['raw']["ITEM_$name_field"],
                    'loc_id' => $row['raw']['loc_id'],
                    'count'  => 1,
                ];
            }
        }

        if ($itemtype == AllAssets::getType()) {
            $curtype = $row['TYPE'];
            if (isset($points[$idx]['types'][$curtype])) {
                $points[$idx]['types'][$curtype]['count']++;
                $points[$idx]['types'][$curtype]['name'] = strtolower($curtype::getTypeName(Session::getPluralNumber()));
            } else {
                $points[$idx]['types'][$curtype] = [
                    'name'   => strtolower($curtype::getTypeName(1)),
                    'count'  => 1,
                ];
            }
        }
    }
    $result['points'] = $points;
}

echo json_encode($result);
