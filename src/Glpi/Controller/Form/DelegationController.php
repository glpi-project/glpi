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

namespace Glpi\Controller\Form;

use Glpi\Controller\AbstractController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\BadRequestHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use User;

final class DelegationController extends AbstractController
{
    #[Route(
        "/Form/Delegation",
        name: "glpi_form_delegation",
        methods: "GET",
    )]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function __invoke(Request $request): Response
    {
        $selected_user_id = $request->query->getInt('selected_user_id');
        if ($selected_user_id === 0) {
            throw new BadRequestHttpException('Missing selected_user_id parameter');
        }

        if (!array_key_exists($selected_user_id, User::getUsersFromDelegatedGroups())) {
            throw new AccessDeniedHttpException();
        }

        $selected_user = new User();
        if (!$selected_user->getFromDB($selected_user_id)) {
            throw new NotFoundHttpException('Selected user not found');
        }
        return $this->render('components/helpdesk_forms/delegation_alert.html.twig', [
            'selected_user' => $selected_user,
        ]);
    }
}
