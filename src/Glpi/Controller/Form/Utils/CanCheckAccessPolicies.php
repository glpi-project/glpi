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

namespace Glpi\Controller\Form\Utils;

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\SessionExpiredException;
use Glpi\Form\AccessControl\FormAccessControlManager;
use Glpi\Form\AccessControl\FormAccessParameters;
use Glpi\Form\Form;
use Session;
use Symfony\Component\HttpFoundation\Request;

trait CanCheckAccessPolicies
{
    protected function checkFormAccessPolicies(Form $form, Request $request): void
    {
        $form_access_manager = FormAccessControlManager::getInstance();

        // Load current user session info and URL parameters.
        $parameters = new FormAccessParameters(
            session_info: Session::getCurrentSessionInfo(),
            url_parameters: $request->query->all(),
        );

        // If the user is not logged in and the form require a valid session,
        // redirect him to the login page instead.
        // Note that the session validity will still be checked by the `canAnswerForm`
        if (
            !Session::isAuthenticated()
            && !$form_access_manager->allowUnauthenticatedAccess($form)
        ) {
            // Will trigger a redirection to the loggin page
            throw new SessionExpiredException();
        }
        // Must be authenticated here
        // Policies are always evaluated, as `DirectAccess` stores the link token needed by later AJAX requests.
        $can_answer = $form_access_manager->canAnswerForm($form, $parameters);

        // Form administrators can bypass restrictions while previewing forms.
        if (!$can_answer && !$form->can($form->getID(), READ)) {

            throw new AccessDeniedHttpException();
        }
    }
}
