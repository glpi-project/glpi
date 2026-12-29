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

namespace Glpi\Tests\CollabSpike;

use Auth;
use Glpi\Security\SessionTracker;
use KnowbaseItem;
use Session;
use User;

/**
 * P0.4 spike: temporary security context of a stateless collaboration request.
 *
 * It rebuilds, from the database and for this request only, the `$_SESSION` values the GLPI
 * rights rely on. No PHP session is opened: nothing is read from or written to the session
 * storage, so the browser's session is never locked. Same mechanism as the high-level API
 * (`Session::init($auth, true)`).
 */
final class SecurityContext
{
    /**
     * @param array<string, mixed> $claims Claims of a token already validated by {@see Token::validate()}.
     * @return array{ok: true}|array{ok: false, code: string, reason: string}
     */
    public static function enter(array $claims): array
    {
        $deny = static function (string $reason): array {
            $_SESSION = [];
            Session::initVars();
            return ['ok' => false, 'code' => 'FORBIDDEN', 'reason' => $reason];
        };

        // Logout, session revoked by an administrator, password change: the login session is gone.
        if (!is_string($claims['sid'] ?? null) || !SessionTracker::isSessionValid($claims['sid'])) {
            return $deny('login session ended');
        }

        $user = new User();
        if (!$user->getFromDB($claims['uid'])) {
            return $deny('user removed');
        }
        $auth = new Auth();
        $auth->auth_succeded = true;
        $auth->user = $user;
        // Refuses deleted, disabled and out-of-validity-dates users, then loads profiles and entities.
        Session::init($auth, true);
        if (!$auth->auth_succeded || Session::getLoginUserID() !== $claims['uid']) {
            return $deny('user disabled or deleted');
        }
        if (!isset($_SESSION['glpiprofiles'][$claims['pid']])) {
            return $deny('profile no longer assigned');
        }
        // The token carries the profile and entity the user was editing with, not the defaults.
        Session::changeProfile($claims['pid']);
        if (($_SESSION['glpiactiveprofile']['id'] ?? null) !== $claims['pid']) {
            return $deny('profile not usable');
        }
        $entity = $claims['all'] ? 'all' : $claims['eid'];
        if (!Session::changeActiveEntities($entity, (bool) $claims['rec'])) {
            return $deny('entity no longer allowed');
        }
        return ['ok' => true];
    }

    /** Current right to edit the article, checked exactly as the existing controllers do. */
    public static function canEdit(int $article_id): bool
    {
        $article = new KnowbaseItem();
        return $article->can($article_id, UPDATE);
    }

    /**
     * Claims describing the context of the current, normal GLPI session (used at Join).
     *
     * @return array<string, mixed>
     */
    public static function claimsOfCurrentSession(): array
    {
        return [
            'uid' => (int) Session::getLoginUserID(),
            'pid' => (int) $_SESSION['glpiactiveprofile']['id'],
            'eid' => (int) $_SESSION['glpiactive_entity'],
            'rec' => (bool) ($_SESSION['glpiactive_entity_recursive'] ?? false),
            'all' => (bool) ($_SESSION['glpientity_fullstructure'] ?? false),
            'sid' => $_SESSION['login_session_uid'] ?? null,
        ];
    }
}
