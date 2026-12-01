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
use Glpi\Features\VisibilityTargetSelection;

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
    $target_class = match ($_POST['_type'] ?? null) {
        User::class => Reminder_User::class,
        Group::class => Group_Reminder::class,
        Profile::class => Profile_Reminder::class,
        Entity::class => Entity_Reminder::class,
        default => null,
    };
    if (empty($_POST["reminders_id"]) || $target_class === null) {
        Html::back();
    }

    $input = (new VisibilityTargetSelection())->prepareInput($_POST);
    if ($input === null) {
        $remind->check($_POST["reminders_id"], UPDATE);
        Session::addMessageAfterRedirect(__s('Please select an item to add'), false, ERROR);
        Html::back();
    }

    $item = new $target_class();
    $item->check(-1, CREATE, $input);
    if ($input !== null && $item->add($input)) {
        Event::log(
            $input["reminders_id"],
            "reminder",
            4,
            "tools",
            //TRANS: %s is the user login
            sprintf(__('%s adds a target'), $_SESSION["glpiname"])
        );
    }
    Html::back();
} else {
    $menus = [
        'central'  => ["tools", "reminder"],
        'helpdesk' => [],
    ];
    Reminder::displayFullPageForItem($_GET["id"], $menus);
}
