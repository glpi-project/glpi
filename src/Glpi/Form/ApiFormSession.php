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

namespace Glpi\Form;

use Auth;
use Glpi\Api\HL\Middleware\IPRestrictionRequestMiddleware;
use Glpi\OAuth\AccessTokenRepository;
use Plugin;
use Session;
use Toolbox;
use User;

use function Safe\preg_match;

/**
 * Web session opened by an API client to display a single form inside a third-party application.
 *
 * The API client gets a single use code, then the page it embeds trades it for a session.
 */
final class ApiFormSession
{
    public const OPENING_PATH = '/Form/ApiSession';

    public const CODE_HEADER = 'GLPI-Form-Code';

    public const CODE_LIFETIME = MINUTE_TIMESTAMP;

    private const SESSION_LIFETIME = HOUR_TIMESTAMP;

    // The session outlives the submission so that a lost response can be sent again.
    private const SUBMITTED_SESSION_LIFETIME = 5 * MINUTE_TIMESTAMP;

    private const SESSION_KEY = 'glpi_api_form';

    /**
     * Core pages a form needs, anything else is refused.
     */
    private const ALLOWED_PATHS = [
        self::OPENING_PATH,
        '/Form/SubmitAnswers',
        '/Form/ValidateAnswers',
        '/Form/Condition/Engine',
        '/Form/Delegation',
        '/Form/Question/ActorsDropdown',
        '/Form/Question/DropdownValues',
        '/ajax/comments.php',
        '/ajax/displayMessageAfterRedirect.php',
        '/ajax/dropdownAllItems.php',
        '/ajax/fileupload.php',
        '/ajax/genericdate.php',
        '/ajax/getDropdownNumber.php',
        '/ajax/getDropdownUsers.php',
        '/ajax/getDropdownValue.php',
        '/ajax/getFileTag.php',
        '/ajax/kblink.php',
        '/front/document.send.php',
    ];

    private const ALLOWED_PATHS_PATTERN = '#^/UI/Illustration/Custom(Illustration|Scene)/[^/]+$#D';

    /** @var array<string, string[]> */
    private static array $plugins_paths = [];

    /**
     * Declare a path that the questions of a plugin need when a form is displayed.
     *
     * The path must check by itself what the user can access.
     *
     * @param string $plugin_key    The plugin key.
     * @param string $pattern       The resource pattern, relative to the plugin root URI (e.g. `#^/MyDropdown$#`).
     */
    public static function registerPluginPath(string $plugin_key, string $pattern): void
    {
        self::$plugins_paths[$plugin_key][] = $pattern;
    }

    /**
     * @param string $path Normalized path, relative to the GLPI root.
     */
    public static function isPathAllowed(string $path): bool
    {
        if (
            in_array($path, self::ALLOWED_PATHS, true)
            || $path === '/Form/Render/' . $_SESSION[self::SESSION_KEY]['forms_id']
            || preg_match(self::ALLOWED_PATHS_PATTERN, $path) === 1
        ) {
            return true;
        }

        $matches = [];
        if (preg_match(Plugin::PLUGIN_RESOURCE_PATTERN, $path, $matches) === 1) {
            $plugin_key      = $matches['plugin_key'] ?? '';
            $plugin_resource = ($matches['plugin_resource'] ?? '') ?: '/';

            foreach (self::$plugins_paths[$plugin_key] ?? [] as $pattern) {
                if (preg_match($pattern, $plugin_resource) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Create a code bound to the given form and OAuth token, and to the current user, profile and entity.
     */
    public static function createCode(Form $form, string $oauth_client_id, string $oauth_token_id): string
    {
        global $GLPI_CACHE;

        $code = Toolbox::getRandomString(64);
        $GLPI_CACHE->set(self::getCacheKey($code), [
            'users_id'     => (int) Session::getLoginUserID(),
            'profiles_id'  => (int) $_SESSION['glpiactiveprofile']['id'],
            'entities_id'  => Session::getActiveEntity(),
            'is_recursive' => Session::getIsActiveEntityRecursive(),
            'forms_id'     => $form->getID(),
            'client_id'    => $oauth_client_id,
            'token_id'     => $oauth_token_id,
            'expires_at'   => time() + self::CODE_LIFETIME,
        ], self::CODE_LIFETIME);

        return $code;
    }

    /**
     * Trade a code for a session.
     *
     * @return int|null Id of the form to display, null if the code is refused.
     */
    public static function open(string $code): ?int
    {
        $context = self::consumeCode($code);
        if (
            $context === null
            || $context['expires_at'] < time()
            || (new AccessTokenRepository())->isAccessTokenRevoked($context['token_id'])
            || !self::isOAuthClientAllowed($context['client_id'])
        ) {
            return null;
        }

        $auth = new Auth();
        $auth->user = new User();
        $auth->auth_succeded = $auth->user->getFromDB($context['users_id']);
        Session::init($auth);

        // `Session::init()` resets this flag when the account is not allowed to log in.
        if (!$auth->auth_succeded) {
            Session::destroy();
            return null;
        }

        Session::changeProfile($context['profiles_id']);
        if (
            (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0) !== $context['profiles_id']
            || !Session::changeActiveEntities($context['entities_id'], $context['is_recursive'])
        ) {
            Session::destroy();
            return null;
        }

        // The API client got access to this profile only, the others must not be reachable.
        $_SESSION['glpiprofiles'] = array_intersect_key($_SESSION['glpiprofiles'], [$context['profiles_id'] => true]);
        // The client closes the page by itself, it must not be redirected to the created item.
        $_SESSION['glpibackcreated'] = 0;
        $_SESSION[self::SESSION_KEY] = [
            'forms_id'    => $context['forms_id'],
            'profiles_id' => $context['profiles_id'],
            'entities_id' => $context['entities_id'],
            'client_id'   => $context['client_id'],
            'expires_at'  => time() + self::SESSION_LIFETIME,
            'result'      => null,
        ];

        return $context['forms_id'];
    }

    public static function isActive(): bool
    {
        return isset($_SESSION[self::SESSION_KEY]);
    }

    public static function isExpired(): bool
    {
        return self::isActive() && $_SESSION[self::SESSION_KEY]['expires_at'] < time();
    }

    /**
     * Whether the OAuth client that opened this session can still be used from the current IP address.
     */
    public static function isClientAllowed(): bool
    {
        return self::isOAuthClientAllowed($_SESSION[self::SESSION_KEY]['client_id']);
    }

    /**
     * Whether the given form is the one this session was opened for, in the same profile and entity.
     */
    public static function isBoundTo(Form $form): bool
    {
        $context = $_SESSION[self::SESSION_KEY];

        return $context['forms_id'] === $form->getID()
            && $context['profiles_id'] === (int) $_SESSION['glpiactiveprofile']['id']
            && $context['entities_id'] === Session::getActiveEntity();
    }

    /** @return array<string, mixed>|null */
    public static function getResult(): ?array
    {
        return $_SESSION[self::SESSION_KEY]['result'];
    }

    /** @param array<string, mixed> $result */
    public static function saveResult(array $result): void
    {
        $_SESSION[self::SESSION_KEY]['result'] = $result;
        $_SESSION[self::SESSION_KEY]['expires_at'] = time() + self::SUBMITTED_SESSION_LIFETIME;
    }

    private static function isOAuthClientAllowed(string $client_id): bool
    {
        global $DB;

        $client = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_oauthclients',
            'WHERE'  => ['identifier' => $client_id, 'is_active' => 1],
        ])->current();

        return $client !== null
            && (new IPRestrictionRequestMiddleware())->isClientIPAllowed($client_id, $_SERVER['REMOTE_ADDR'] ?? '');
    }

    /** @return array<string, mixed>|null */
    private static function consumeCode(string $code): ?array
    {
        global $DB, $GLPI_CACHE;

        // Reading then deleting is not atomic, the lock prevents simultaneous requests from using the same code.
        // The hash is truncated because the name of a lock is limited to 64 characters.
        $lock = 'api_form_' . substr(hash('sha256', $code), 0, 16);
        if (!$DB->getLock($lock)) {
            return null;
        }

        try {
            $cache_key = self::getCacheKey($code);
            $context = $GLPI_CACHE->get($cache_key);

            return is_array($context) && $GLPI_CACHE->delete($cache_key) ? $context : null;
        } finally {
            $DB->releaseLock($lock);
        }
    }

    private static function getCacheKey(string $code): string
    {
        return 'api_form_code_' . hash('sha256', $code);
    }
}
