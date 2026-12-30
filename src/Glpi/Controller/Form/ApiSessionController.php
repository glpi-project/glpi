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
use Glpi\Form\ApiFormSession;
use Glpi\Http\Firewall;
use Glpi\Http\RedirectResponse;
use Glpi\Security\Attribute\SecurityStrategy;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ApiSessionController extends AbstractController
{
    #[SecurityStrategy(Firewall::STRATEGY_NO_CHECK)] // The single use code is the authentication
    #[Route(
        "/Form/ApiSession",
        name: "glpi_form_api_session",
        methods: "GET",
    )]
    public function __invoke(Request $request): Response
    {
        // Read from a header only: a link cannot set it, and it is not written in the access logs.
        $forms_id = ApiFormSession::open((string) $request->headers->get(ApiFormSession::CODE_HEADER, ''));
        if ($forms_id === null) {
            throw new AccessDeniedHttpException();
        }

        return new RedirectResponse($request->getBasePath() . '/Form/Render/' . $forms_id);
    }
}
