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

require_once(__DIR__ . '/_check_webserver_config.php');

if (!isset($_POST['notifications_id'])) {
    throw new BadRequestHttpException('notifications_id not set');
}

$notification = new Notification();
$notification->check((int) $_POST['notifications_id'], UPDATE);

$input = [
    'itemtype'         => $notification->fields['itemtype'],
    'notifications_id' => $notification->getID(),
];
foreach (['_targets', '_exclusions'] as $field) {
    if (isset($_POST[$field])) {
        $input[$field] = $_POST[$field];
    }
}
NotificationTarget::updateTargets($input);
Html::back();
