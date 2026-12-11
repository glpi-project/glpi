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

namespace Glpi\OAuth;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\Traits\ClientTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;

class Client implements ClientEntityInterface
{
    use ClientTrait;
    use EntityTrait;

    /**
     * @var string[] Grant types allowed for this client
     */
    private array $grants = [];

    public function __construct()
    {
        $this->setRedirectUri([]);
        $this->isConfidential = true;
    }

    /**
     * @param string $name
     *
     * @return void
     */
    public function setName(string $name)
    {
        $this->name = $name;
    }

    /**
     * @param array $redirectUri
     */
    public function setRedirectUri(array $redirectUri): void
    {
        $global_allowed_redirect_uri = [
            '/api.php/oauth2/redirection', // No effect. Maybe don't need it.
            '/api.php/swagger-oauth-redirect', // Used for Swagger UI
        ];
        $this->redirectUri = array_merge($global_allowed_redirect_uri, $redirectUri);
    }

    public function setConfidential(bool $is_confidential): void
    {
        $this->isConfidential = $is_confidential;
    }

    /**
     * @param string[] $grants
     */
    public function setGrants(array $grants): void
    {
        $this->grants = $grants;
    }

    public function supportsGrantType(string $grantType): bool
    {
        if (!$this->isConfidential() && !in_array($grantType, ['authorization_code', 'refresh_token'], true)) {
            // Public clients cannot authenticate with a secret, so they may only use PKCE-protected grants.
            return false;
        }
        $global_grants = ['refresh_token'];
        return in_array($grantType, array_merge($this->grants, $global_grants), true);
    }
}
