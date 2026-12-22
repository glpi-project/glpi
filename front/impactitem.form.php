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

require_once(__DIR__ . '/_check_webserver_config.php');

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\BadRequestHttpException;

if (isset($_POST["update"])) {
    // The settings form of the list view targets the impact context
    $context_id = (int) ($_POST["id"] ?? 0);

    // Can't update, id is missing
    if ($context_id <= 0) {
        throw new BadRequestHttpException("Can't update the target impact context, id is missing");
    }

    // The asset owning this context must be updatable
    $impact_item = new ImpactItem();
    if (
        !$impact_item->getFromDBByCrit(['impactcontexts_id' => $context_id, 'is_slave' => 0])
        || !$impact_item->canUpdateAsset()
    ) {
        throw new AccessDeniedHttpException();
    }

    // Only the max depth can be changed from this form
    (new ImpactContext())->update([
        'id'        => $context_id,
        'max_depth' => $_POST['max_depth'] ?? 0,
    ]);
    Html::redirect(Html::getBackUrl() . "#list");
}
