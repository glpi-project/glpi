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

namespace tests\units;

use Glpi\OAuth\AccessTokenRepository;
use Glpi\OAuth\ClientRepository;
use Glpi\OAuth\RefreshTokenRepository;
use Glpi\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class OAuthClientTest extends DbTestCase
{
    public static function validateAllowedIPsProvider()
    {
        return [
            [null, true],
            ['', true],
            ['::1', true],
            ['127.0.0.1,::1', true],
            ['127.0.0.1, ::1', true],
            ['127.0.0.1, 10.10.13.0/24', true],
            ['10.10.13.0/0', false],
            ['10.10.13.0/1', true],
            ['10.10.13.0/128', false],
            ['::1/0', false],
            ['::1/1', true],
            ['::1/129', false],
            ['::1/128', true],
            ['2001:4860:4860::8888/32', true],
            ['10.10.13.0/24/foo', false],
            ['127.0.0.1, 10.10.13.0/24/foo', false],
        ];
    }

    #[DataProvider('validateAllowedIPsProvider')]
    public function testValidateAllowedIPs($allowed_ips, $is_valid)
    {
        $client = new \OAuthClient();
        $add_result = $client->prepareInputForAdd([
            'allowed_ips' => $allowed_ips,
        ]);
        if (!$is_valid) {
            $this->assertFalse($add_result);
            $this->hasSessionMessages(ERROR, ['Invalid IP address or CIDR range']);
        } else {
            $this->assertSame($allowed_ips, $add_result['allowed_ips']);
        }

        $update_result = $client->prepareInputForUpdate([
            'allowed_ips' => $allowed_ips,
        ]);
        if (!$is_valid) {
            $this->assertFalse($update_result);
            $this->hasSessionMessages(ERROR, ['Invalid IP address or CIDR range']);
        } else {
            $this->assertSame($allowed_ips, $update_result['allowed_ips']);
        }
    }

    public function testPurgeDeletesAssociatedTokens(): void
    {
        global $DB;

        $client = $this->createItem(\OAuthClient::class, ['name' => 'Test client']);
        $identifier = $client->fields['identifier'];

        $this->assertTrue($DB->insert('glpi_oauth_access_tokens', [
            'identifier' => 'access_token_purge_test',
            'client' => $identifier,
            'date_expiration' => date('Y-m-d H:i:s', time() + 3600),
        ]));
        $this->assertTrue($DB->insert('glpi_oauth_refresh_tokens', [
            'identifier' => 'refresh_token_purge_test',
            'access_token' => 'access_token_purge_test',
            'date_expiration' => date('Y-m-d H:i:s', time() + 3600),
        ]));
        $this->assertTrue($DB->insert('glpi_oauth_auth_codes', [
            'identifier' => 'auth_code_purge_test',
            'client' => $identifier,
            'date_expiration' => date('Y-m-d H:i:s', time() + 3600),
        ]));
        $this->assertTrue($DB->insert('glpi_oauth_access_tokens', [
            'identifier' => 'access_token_other_client',
            'client' => 'other_client_identifier',
            'date_expiration' => date('Y-m-d H:i:s', time() + 3600),
        ]));

        $client->delete(['id' => $client->getID(), 'purge' => 1]);

        $this->assertCount(0, $DB->request([
            'FROM'  => 'glpi_oauth_access_tokens',
            'WHERE' => ['client' => $identifier],
        ]));
        $this->assertCount(0, $DB->request([
            'FROM'  => 'glpi_oauth_refresh_tokens',
            'WHERE' => ['identifier' => 'refresh_token_purge_test'],
        ]));
        $this->assertCount(0, $DB->request([
            'FROM'  => 'glpi_oauth_auth_codes',
            'WHERE' => ['client' => $identifier],
        ]));
        $this->assertCount(1, $DB->request([
            'FROM'  => 'glpi_oauth_access_tokens',
            'WHERE' => ['identifier' => 'access_token_other_client'],
        ]));
    }

    public function testDisabledClientIsRefused(): void
    {
        global $DB;

        $client = $this->createItem(\OAuthClient::class, [
            'name'   => 'Test client',
            'grants' => ['password'],
        ]);
        $identifier = $client->fields['identifier'];
        $secret = (new \GLPIKey())->decrypt($client->fields['secret']);
        $repository = new ClientRepository();

        $this->assertNotNull($repository->getClientEntity($identifier));
        $this->assertTrue($repository->validateClient($identifier, $secret, 'password'));

        $this->assertTrue($DB->insert('glpi_oauth_access_tokens', [
            'identifier' => 'access_token_disable_test',
            'client' => $identifier,
            'date_expiration' => date('Y-m-d H:i:s', time() + 3600),
        ]));

        $this->updateItem(\OAuthClient::class, $client->getID(), ['is_active' => 0]);

        $this->assertNull($repository->getClientEntity($identifier));
        $this->assertFalse($repository->validateClient($identifier, $secret, 'password'));
        $this->assertCount(0, $DB->request([
            'FROM'  => 'glpi_oauth_access_tokens',
            'WHERE' => ['client' => $identifier],
        ]));
    }

    public function testAccessTokenOfDisabledClientIsRevoked(): void
    {
        global $DB;

        $client = $this->createItem(\OAuthClient::class, ['name' => 'Test client']);
        $repository = new AccessTokenRepository();

        $this->assertTrue($DB->insert('glpi_oauth_access_tokens', [
            'identifier' => 'access_token_bearer_test',
            'client' => $client->fields['identifier'],
            'date_expiration' => date('Y-m-d H:i:s', time() + 3600),
        ]));
        $this->assertFalse($repository->isAccessTokenRevoked('access_token_bearer_test'));

        // Row survives (e.g. persisted after cleanup) but the client is disabled
        $this->assertTrue($DB->update('glpi_oauthclients', ['is_active' => 0], ['id' => $client->getID()]));
        $this->assertTrue($repository->isAccessTokenRevoked('access_token_bearer_test'));

        // Re-enabling revokes what survived instead of making it valid again
        $this->updateItem(\OAuthClient::class, $client->getID(), ['is_active' => 1]);
        $this->assertTrue($repository->isAccessTokenRevoked('access_token_bearer_test'));
    }

    public function testRefreshTokenOfDisabledClientIsRevoked(): void
    {
        global $DB;

        $client = $this->createItem(\OAuthClient::class, ['name' => 'Test client']);
        $repository = new RefreshTokenRepository();

        $this->assertTrue($DB->insert('glpi_oauth_access_tokens', [
            'identifier' => 'access_token_refresh_test',
            'client' => $client->fields['identifier'],
            'date_expiration' => date('Y-m-d H:i:s', time() + 3600),
        ]));
        $this->assertTrue($DB->insert('glpi_oauth_refresh_tokens', [
            'identifier' => 'refresh_token_refresh_test',
            'access_token' => 'access_token_refresh_test',
            'date_expiration' => date('Y-m-d H:i:s', time() + 3600),
        ]));
        $this->assertFalse($repository->isRefreshTokenRevoked('refresh_token_refresh_test'));

        // Row survives (e.g. issued while the disable cleanup ran) but the client is disabled
        $this->assertTrue($DB->update('glpi_oauthclients', ['is_active' => 0], ['id' => $client->getID()]));
        $this->assertTrue($repository->isRefreshTokenRevoked('refresh_token_refresh_test'));

        // Re-enabling revokes what survived instead of making it valid again
        $this->updateItem(\OAuthClient::class, $client->getID(), ['is_active' => 1]);
        $this->assertTrue($repository->isRefreshTokenRevoked('refresh_token_refresh_test'));
        $this->assertCount(0, $DB->request(['FROM' => 'glpi_oauth_refresh_tokens', 'WHERE' => ['identifier' => 'refresh_token_refresh_test']]));
    }

    public function testIdentifierCannotBeChanged(): void
    {
        $client = $this->createItem(\OAuthClient::class, ['name' => 'Test client']);
        $identifier = $client->fields['identifier'];

        $this->assertTrue($client->update(['id' => $client->getID(), 'identifier' => 'changed', 'is_active' => 0]));
        $this->assertTrue($client->getFromDB($client->getID()));
        $this->assertSame($identifier, $client->fields['identifier']);
    }

    public function testExpiredAccessTokenWithRefreshTokenIsKeptForRevocation(): void
    {
        global $DB;

        $client = $this->createItem(\OAuthClient::class, ['name' => 'Test client']);
        $expired = date('Y-m-d H:i:s', time() - 3600);
        $this->assertTrue($DB->insert('glpi_oauth_access_tokens', [
            'identifier' => 'expired_with_refresh',
            'client' => $client->fields['identifier'],
            'date_expiration' => $expired,
        ]));
        $this->assertTrue($DB->insert('glpi_oauth_refresh_tokens', [
            'identifier' => 'refresh_of_expired',
            'access_token' => 'expired_with_refresh',
            'date_expiration' => date('Y-m-d H:i:s', time() + 3600),
        ]));
        $this->assertTrue($DB->insert('glpi_oauth_access_tokens', [
            'identifier' => 'expired_without_refresh',
            'client' => $client->fields['identifier'],
            'date_expiration' => $expired,
        ]));

        // Issuing a token triggers the expired tokens cleanup
        $repository = new AccessTokenRepository();
        $token = $repository->getNewToken((new ClientRepository())->getClientEntity($client->fields['identifier']), []);
        $token->setIdentifier('new_token');
        $token->setExpiryDateTime(new \DateTimeImmutable('+1 hour'));
        $repository->persistNewAccessToken($token);

        $this->assertCount(1, $DB->request(['FROM' => 'glpi_oauth_access_tokens', 'WHERE' => ['identifier' => 'expired_with_refresh']]));
        $this->assertCount(0, $DB->request(['FROM' => 'glpi_oauth_access_tokens', 'WHERE' => ['identifier' => 'expired_without_refresh']]));

        $this->updateItem(\OAuthClient::class, $client->getID(), ['is_active' => 0]);
        $this->assertCount(0, $DB->request(['FROM' => 'glpi_oauth_refresh_tokens', 'WHERE' => ['identifier' => 'refresh_of_expired']]));
    }
}
