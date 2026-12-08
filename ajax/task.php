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
 * @since 9.1
 */

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\BadRequestHttpException;

use function Safe\json_encode;

header("Content-Type: application/json; charset=UTF-8");
Html::header_nocache();

if (!CommonITILTask::canCreate() && !CommonITILTask::canUpdate()) {
    throw new AccessDeniedHttpException();
}

// Mandatory parameter: tasktemplates_id
$tasktemplates_id = $_POST['tasktemplates_id'] ?? null;
if ($tasktemplates_id === null) {
    throw new BadRequestHttpException("Missing or invalid parameter: 'tasktemplates_id'");
} elseif ($tasktemplates_id == 0) {
    // Reset form
    echo json_encode([
        'content' => "",
    ]);
    return;
}

// Optional parameter: items_id (0 = massive action context, no parent to load)
$parents_id = (int) ($_POST['items_id'] ?? 0);

// Optional parameter: itemtype
$parents_itemtype = (string) ($_POST['itemtype'] ?? '');

// Load task template
$template = new TaskTemplate();
if (!$template->getFromDB($tasktemplates_id)) {
    throw new BadRequestHttpException("Unable to load template: $tasktemplates_id");
}
if (Session::haveAccessToEntity($template->getEntityID(), $template->isRecursive()) === false) {
    throw new AccessDeniedHttpException();
}

// Load parent item (optional: not available in massive action context)
$parent = null;
if ($parents_itemtype !== '') {
    if (!is_subclass_of($parents_itemtype, CommonITILObject::class)) {
        throw new BadRequestHttpException("Missing or invalid parameter: 'itemtype'");
    }
    $parent = new $parents_itemtype();
    if ($parents_id > 0) {
        if (!$parent->getFromDB($parents_id)) {
            throw new BadRequestHttpException(
                sprintf(
                    'Unable to load parent item: %s %s',
                    $parents_itemtype,
                    $parents_id
                )
            );
        }
        if (!$parent->can($parents_id, READ)) {
            throw new AccessDeniedHttpException();
        }
        $template->fields['content'] = $template->getRenderedContent($parent);
    }
}

//load taskcategorie name (use to create OPTION dom)
//need when template is used and when GLPI preselected type if defined
$template->fields['taskcategories_name'] = "";
if ($template->fields['taskcategories_id']) {
    $entityRestrict = getEntitiesRestrictCriteria(getTableForItemType(TaskCategory::getType()), "", $parent?->fields['entities_id'] ?? null, true);

    $taskcategory = new TaskCategory();
    if (
        $taskcategory->getFromDBByCrit([
            "id" => $template->fields['taskcategories_id'],
        ] + $entityRestrict)
    ) {
        $template->fields['taskcategories_name'] = Dropdown::getDropdownName(
            getTableForItemType(TaskCategory::getType()),
            $template->fields['taskcategories_id'],
            false,
            true,
            false,
            //default value like "(id)" is the default behavior of GLPI when field 'name' is empty
            "(" . $template->fields['taskcategories_id'] . ")"
        );
    }
}

if (($template->fields['pendingreasons_id'] ?? 0) > 0) {
    $entityRestrict = getEntitiesRestrictCriteria(PendingReason::getTable(), '', $parent?->fields['entities_id'] ?? null, true);

    $pendingReason = new PendingReason();
    if ($pendingReason->getFromDBByCrit(['id' => $template->fields['pendingreasons_id']] + $entityRestrict)) {
        $template->fields = array_merge($template->fields, [
            'pendingreasons_name'         => $pendingReason->fields['name'],
            'followup_frequency'          => $pendingReason->fields['followup_frequency'],
            'followups_before_resolution' => $pendingReason->fields['followups_before_resolution'],
        ]);
    }
}

if ($template->fields['groups_id_tech'] == 0) {
    unset($template->fields['groups_id_tech']);
}

if ($template->fields['users_id_tech'] == -1) {
    $template->fields['users_id_tech'] = Session::getLoginUserID();
}

// Send the duration label, the value may be missing from the dropdown
if ($template->fields['actiontime'] > 0) {
    $actiontime = (int) $template->fields['actiontime'];
    $template->fields['actiontime_label'] = Dropdown::getDurationDropdown($actiontime)[$actiontime];
}

// Return json response with the template fields
echo json_encode($template->fields);
