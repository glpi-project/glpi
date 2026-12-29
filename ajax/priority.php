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

use Glpi\Exception\Http\BadRequestHttpException;
use Glpi\ImpactLevel;
use Glpi\Urgency;

use function Safe\json_encode;

Html::header_nocache();

if (
    isset($_REQUEST["urgency"])
    && isset($_REQUEST["impact"])
) {
    // Read predefined templates fields
    $predefined_fields = array_key_exists('_predefined_fields', $_REQUEST)
        ? Toolbox::decodeArrayFromInput($_REQUEST["_predefined_fields"])
        : [];

    $urgency = Urgency::tryFrom((int) (
        $_REQUEST["urgency"]
        ?: $predefined_fields['urgency']
        ?? Urgency::MEDIUM->value
    ));
    $impact  = ImpactLevel::tryFrom((int) (
        $_REQUEST["impact"]
        ?: $predefined_fields['impact']
        ?? ImpactLevel::MEDIUM->value
    ));
    if ($urgency === null || $impact === null) {
        throw new BadRequestHttpException();
    }

    // Fallback to Form value -> Template values -> Medium
    $priority = Ticket::computePriority($urgency->value, $impact->value);

    if (isset($_REQUEST['getJson'])) {
        header("Content-Type: application/json; charset=UTF-8");
        echo json_encode(['priority' => $priority]);
    } elseif ($_REQUEST["priority"]) {
        // Send UTF8 Headers
        header("Content-Type: text/html; charset=UTF-8");
        echo Html::scriptBlock(
            sprintf(
                '$("#%s").trigger("setValue", "%s");',
                jsescape($_REQUEST["priority"]),
                jsescape($priority)
            )
        );
    } else {
        echo htmlescape(Ticket::getPriorityName($priority));
    }
}
