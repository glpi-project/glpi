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

namespace Glpi\Controller\Knowbase;

use Entity;
use Entity_KnowbaseItem;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Controller\AbstractController;
use Glpi\Event;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\BadRequestHttpException;
use Glpi\Knowbase\SidePanel\PermissionsRenderer;
use Group;
use Group_KnowbaseItem;
use KnowbaseItem;
use KnowbaseItem_Profile;
use KnowbaseItem_User;
use Profile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use User;

final class AddPermissionController extends AbstractController
{
    #[Route('/Knowbase/AddPermission', name: 'glpi_knowbaseitem_add_permission', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        $id = $request->request->getInt('knowbaseitems_id');
        $kb = new KnowbaseItem();
        if (!$kb->can($id, UPDATE)) {
            throw new AccessDeniedHttpException();
        }

        $input = ['knowbaseitems_id' => $id];
        $type = $request->request->getString('_type');
        if (empty($type)) {
            throw new BadRequestHttpException();
        }

        if ($type === User::class) {
            $users_id = $request->request->getInt('users_id');
            if ($users_id <= 0) {
                return new JsonResponse(
                    ['message' => __s('Please select an item to add')],
                    Response::HTTP_UNPROCESSABLE_ENTITY
                );
            }
            $input['users_id'] = $users_id;
            $class             = KnowbaseItem_User::class;
        } elseif ($type === Group::class) {
            $groups_id = $request->request->getInt('groups_id');
            if ($groups_id <= 0) {
                return new JsonResponse(
                    ['message' => __s('Please select an item to add')],
                    Response::HTTP_UNPROCESSABLE_ENTITY
                );
            }
            $input['groups_id']    = $groups_id;
            $input['entities_id']  = $request->request->getInt('entities_id');
            $input['is_recursive'] = $request->request->getBoolean('is_recursive');
            $class                 = Group_KnowbaseItem::class;
        } elseif ($type === Profile::class) {
            $profiles_id = $request->request->getInt('profiles_id');
            if ($profiles_id <= 0) {
                return new JsonResponse(
                    ['message' => __s('Please select an item to add')],
                    Response::HTTP_UNPROCESSABLE_ENTITY
                );
            }
            $input['profiles_id']  = $profiles_id;
            $input['entities_id']  = $request->request->getInt('entities_id');
            $input['is_recursive'] = $request->request->getBoolean('is_recursive');
            $class                 = KnowbaseItem_Profile::class;
        } elseif ($type === Entity::class) {
            $entities_id = $request->request->getInt('entities_id', -1);
            if ($entities_id < 0) {
                return new JsonResponse(
                    ['message' => __s('Please select an item to add')],
                    Response::HTTP_UNPROCESSABLE_ENTITY
                );
            }
            $input['entities_id']  = $entities_id;
            $input['is_recursive'] = $request->request->getBoolean('is_recursive');
            $class                 = Entity_KnowbaseItem::class;
        } else {
            throw new BadRequestHttpException();
        }

        if (
            in_array($type, [Group::class, Profile::class], true)
            && isset($input['entities_id'])
            && $input['entities_id'] == -1
        ) {
            $input['entities_id'] = 'NULL';
            $input['no_entity_restriction'] = 1;
        }

        $relation = getItemForItemtype($class);
        if (!$relation) {
            throw new BadRequestHttpException();
        }
        if (!$relation->can(-1, CREATE, $input)) {
            throw new AccessDeniedHttpException();
        }

        $errors_before = $_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] ?? [];
        if (!$relation->add($input)) {
            $current_errors = $_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] ?? [];
            $new_errors = array_slice($current_errors, count($errors_before));
            if ($errors_before === []) {
                unset($_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR]);
            } else {
                $_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] = $errors_before;
            }

            $message = $new_errors !== []
                ? implode('<br>', $new_errors)
                : __s('An unexpected error occurred.');

            return new JsonResponse(
                ['message' => $message],
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }
        Event::log(
            $id,
            "knowbaseitem",
            4,
            "tools",
            sprintf(__('%s adds a target'), $_SESSION["glpiname"])
        );

        $renderer = new PermissionsRenderer();
        $entry = $renderer->buildEntry($class, $relation->getID());
        if ($entry === null) {
            throw new BadRequestHttpException();
        }

        $html = TemplateRenderer::getInstance()->render(
            'pages/tools/kb/permission_entry.html.twig',
            [
                'entry'    => $entry,
                'can_edit' => true,
            ]
        );

        return new JsonResponse([
            'html' => $html,
            'name' => $entry['name'],
        ]);
    }
}
