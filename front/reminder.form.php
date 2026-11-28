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

use Glpi\Event;

if (!isset($_GET["id"])) {
    $_GET["id"] = "";
}
$remind = new Reminder();

if (isset($_POST["add"])) {
    $remind->check(-1, CREATE, $_POST);

    if ($newID = $remind->add($_POST)) {
        Event::log(
            $newID,
            "reminder",
            4,
            "tools",
            sprintf(__('%1$s adds the item %2$s'), $_SESSION["glpiname"], $_POST["name"])
        );
        if ($_SESSION['glpibackcreated']) {
            Html::redirect($remind->getLinkURL());
        }
    }
    Html::back();
} elseif (isset($_POST["purge"])) {
    $remind->check($_POST["id"], PURGE);
    $remind->delete($_POST, true);
    Event::log(
        $_POST["id"],
        "reminder",
        4,
        "tools",
        //TRANS: %s is the user login
        sprintf(__('%s purges an item'), $_SESSION["glpiname"])
    );
    if (!isset($_POST["from_planning_edit_ajax"])) {
        $remind->redirectToList();
    } else {
        Html::back();
    }
} elseif (isset($_POST["update"])) {
    $remind->check($_POST["id"], UPDATE);   // Right to update the reminder

    $remind->update($_POST);
    Event::log(
        $_POST["id"],
        "reminder",
        4,
        "tools",
        //TRANS: %s is the user login
        sprintf(__('%s updates an item'), $_SESSION["glpiname"])
    );
    Html::back();
} elseif (isset($_POST["addvisibility"])) {
    if (
        isset($_POST["_type"]) && !empty($_POST["_type"])
        && isset($_POST["reminders_id"]) && $_POST["reminders_id"]
    ) {
        if (
            in_array($_POST['_type'], ['Group', 'Profile'], true)
            && array_key_exists('entities_id', $_POST)
            && $_POST['entities_id'] == -1
        ) {
            // "No restriction" value selected
            $_POST['entities_id'] = 'NULL';
            $_POST['no_entity_restriction'] = 1;
        }
        $item = null;
        switch ($_POST["_type"]) {
            case 'User':
                if (isset($_POST['users_id']) && (int) $_POST['users_id'] > 0) {
                    $item = new Reminder_User();
                }
                break;

            case 'Group':
                if (isset($_POST['groups_id']) && (int) $_POST['groups_id'] > 0) {
                    $item = new Group_Reminder();
                }
                break;

            case 'Profile':
                if (isset($_POST['profiles_id']) && (int) $_POST['profiles_id'] > 0) {
                    $item = new Profile_Reminder();
                }
                break;

            case 'Entity':
                if (isset($_POST['entities_id']) && is_numeric($_POST['entities_id']) && (int) $_POST['entities_id'] >= 0) {
                    $item = new Entity_Reminder();
                }
                break;
        }
        if (!is_null($item)) {
            $item->check(-1, CREATE, $_POST);
            if ($item->add($_POST)) {
                Event::log(
                    $_POST["reminders_id"],
                    "reminder",
                    4,
                    "tools",
                    //TRANS: %s is the user login
                    sprintf(__('%s adds a target'), $_SESSION["glpiname"])
                );
            }
        } elseif (in_array($_POST['_type'], ['User', 'Group', 'Profile', 'Entity'], true)) {
            $remind->check($_POST["reminders_id"], UPDATE);
            Session::addMessageAfterRedirect(__s('Please select an item to add'), false, ERROR);
        }
    }
    Html::back();
} else {
    $menus = [
        'central'  => ["tools", "reminder"],
        'helpdesk' => [],
    ];
    Reminder::displayFullPageForItem($_GET["id"], $menus);
}
