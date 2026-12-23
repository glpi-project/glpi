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

use Glpi\DBAL\QuerySubQuery;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use Safe\DateTime;

class AccessTokenRepository implements AccessTokenRepositoryInterface
{
    /**
     * @param ClientEntityInterface $clientEntity
     * @param array $scopes
     * @param ?string $userIdentifier
     *
     * @return AccessTokenEntityInterface
     */
    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, $userIdentifier = null): AccessTokenEntityInterface
    {
        $token = new AccessToken();
        $token->setClient($clientEntity);
        if ($userIdentifier !== null) {
            $token->setUserIdentifier($userIdentifier);
        }
        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }
        return $token;
    }

    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        global $DB;

        // clean expired tokens, keeping those still referenced by a refresh token: it is the only link from a refresh token to its client
        $DB->delete('glpi_oauth_access_tokens', [
            'date_expiration' => ['<', date('Y-m-d H:i:s')],
            'NOT' => [
                'identifier' => new QuerySubQuery([
                    'SELECT' => 'access_token',
                    'FROM'   => 'glpi_oauth_refresh_tokens',
                ]),
            ],
        ]);

        $DB->insert('glpi_oauth_access_tokens', [
            'identifier' => $accessTokenEntity->getIdentifier(),
            'client' => $accessTokenEntity->getClient()->getIdentifier(),
            'date_expiration' => $accessTokenEntity->getExpiryDateTime()->format('Y-m-d H:i:s'),
            'user_identifier' => $accessTokenEntity->getUserIdentifier(),
            'scopes' => exportArrayToDB($accessTokenEntity->getScopes()),
        ]);
    }

    /**
     * @param string $tokenId
     *
     * @return void
     */
    public function revokeAccessToken($tokenId): void
    {
        global $DB;

        $DB->delete('glpi_oauth_access_tokens', ['identifier' => $tokenId]);
    }

    /**
     * Revoke all access tokens issued for the given client.
     *
     * @param string $clientIdentifier
     *
     * @return void
     */
    public function revokeByClient(string $clientIdentifier): void
    {
        global $DB;

        $DB->delete('glpi_oauth_access_tokens', ['client' => $clientIdentifier]);
    }

    /**
     * @param string $tokenId
     *
     * @return bool
     */
    public function isAccessTokenRevoked($tokenId): bool
    {
        global $DB;

        // A token of a disabled or deleted client is revoked, whether or not its row was cleaned up yet.
        $iterator = $DB->request([
            'SELECT' => ['glpi_oauth_access_tokens.date_expiration'],
            'FROM' => 'glpi_oauth_access_tokens',
            'INNER JOIN' => [
                'glpi_oauthclients' => [
                    'ON' => [
                        'glpi_oauthclients' => 'identifier',
                        'glpi_oauth_access_tokens' => 'client',
                    ],
                ],
            ],
            'WHERE' => [
                'glpi_oauth_access_tokens.identifier' => $tokenId,
                'glpi_oauthclients.is_active' => 1,
            ],
        ]);
        if (count($iterator) === 0) {
            return true;
        }
        // Check if the token is expired
        $expiration = $iterator->current()['date_expiration'];
        return (new DateTime($expiration)) < new DateTime();
    }
}
