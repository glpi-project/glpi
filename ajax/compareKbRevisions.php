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
use Glpi\Exception\Http\NotFoundHttpException;
use Glpi\RichText\RichText;

use function Safe\json_encode;

header("Content-Type: application/json; charset=UTF-8");
Html::header_nocache();

Session::checkCentralAccess();

if (!isset($_POST['kbid']) || !isset($_POST['oldid']) || !isset($_POST['diffid'])) {
    throw new RuntimeException('Required argument missing!');
}

$kb_item_id = (int) $_POST['kbid'];
$old_rev_id = (int) $_POST['oldid'];
$new_rev_id = (int) $_POST['diffid'];

$kb_item      = new KnowbaseItem();
$new_revision = new KnowbaseItem_Revision();
$old_revision = new KnowbaseItem_Revision();

if (
    !$kb_item->getFromDB($kb_item_id)
    || ($new_rev_id !== 0 && !$new_revision->getFromDB($new_rev_id))
    || !$old_revision->getFromDB($old_rev_id)
) {
    throw new NotFoundHttpException();
}

if (!$kb_item->can($kb_item_id, READ)) {
    throw new AccessDeniedHttpException();
}

if (
    ($new_rev_id !== 0 && $new_revision->fields['knowbaseitems_id'] !== $kb_item_id)
    || $old_revision->fields['knowbaseitems_id'] !== $kb_item_id
) {
    throw new BadRequestHttpException();
}

if ($new_rev_id === 0) {
    $new_revision = $kb_item;
}

$old = [
    'name'   => $old_revision->fields['name'],
    'answer' => KnowbaseItem::normalizeKbRevisionDiffHtml(RichText::getSafeHtml($old_revision->fields['answer'])),
];

$diff = [
    'name'   => $new_revision->fields['name'],
    'answer' => KnowbaseItem::normalizeKbRevisionDiffHtml(RichText::getSafeHtml($new_revision->fields['answer'])),
];

echo json_encode([
    'old'  => $old,
    'diff' => $diff,
]);
