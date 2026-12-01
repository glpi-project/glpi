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

namespace Glpi\CalDAV\Backend;

use Glpi\Security\TOTPManager;
use Sabre\DAV\Auth\Backend\AbstractBasic;
use Session;

/**
 * Basic authentication backend for CalDAV server.
 *
 * @since 9.5.0
 */
class Auth extends AbstractBasic
{
    protected $principalPrefix = Principal::PREFIX_USERS . '/';

    protected function validateUserPass($username, $password)
    {
        global $CFG_GLPI;

        // TODO Enforce security by accepting here only CalDAV application dedicated password

        $auth = new \Auth();
        if ($auth->validateLogin($username, $password, true)) {
            $totp_manager = new TOTPManager();
            if (
                $CFG_GLPI['refuse_password_login_for_2fa_users']
                && (
                    $totp_manager->is2FAEnabled($auth->user->getID())
                    || $totp_manager->get2FAEnforcement($auth->user->getID()) === TOTPManager::ENFORCEMENT_MANDATORY
                )
            ) {
                return false;
            }


            Session::init($auth);
            return $auth->auth_succeded;
        }

        return false;
    }
}
