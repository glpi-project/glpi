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

namespace tests\units\Glpi\Api\HL\Controller;

use Glpi\Api\HL\Middleware\InternalAuthMiddleware;
use Glpi\Asset\Asset_PeripheralAsset;
use Glpi\Http\Request;
use Glpi\OAuth\Server;
use Glpi\Tests\HLAPITestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Transfer;

class CoreControllerTest extends HLAPITestCase
{
    public static function routeMatchProvider()
    {
        return [
            [new Request('GET', '/Session'), true],
            [new Request('POST', '/token'), true],
            [new Request('GET', '/doc'), true],
            [new Request('GET', '/Administration/User'), true],
            [new Request('GET', '/A/B/C'), false],
        ];
    }

    #[DataProvider('routeMatchProvider')]
    public function testRouteMatches(Request $request, bool $expected)
    {
        $this->assertEquals($expected, $this->api->hasMatch($request));
    }

    public function testOptionsRoute()
    {
        $this->login();
        $this->api->call(new Request('OPTIONS', '/Session'), function ($call) {
            $call->response
                ->isOK()
                ->headers(function ($headers) {
                    $this->assertEquals('GET', $headers['Allow']);
                })
                ->status(fn($status) => $this->assertEquals(204, $status));
        });

        $this->api->call(new Request('OPTIONS', '/Administration/User'), function ($call) {
            $call->response
                ->isOK()
                ->headers(function ($headers) {
                    $this->assertCount(2, array_intersect($headers['Allow'], ['GET', 'POST']));
                })
                ->status(fn($status) => $this->assertEquals(204, $status));
        });
    }

    public function testHeadMethod()
    {
        $this->login();
        $this->api->call(new Request('HEAD', '/Session'), function ($call) {
            $call->response
                ->isOK()
                ->headers(function ($headers) {
                    $this->assertEquals('application/json', $headers['Content-Type']);
                })
                ->content(fn($content) => $this->assertEmpty($content));
        });
    }

    public static function responseContentSchemaProvider()
    {
        return [
            [new Request('GET', '/Session'), 'Session'],
        ];
    }

    #[DataProvider('responseContentSchemaProvider')]
    public function testResponseContentSchema(Request $request, string $schema_name)
    {
        $this->login();
        $this->api->call($request, function ($call) use ($schema_name) {
            $call->response->matchesSchema($schema_name);
        });
    }

    public function testTransferEntity()
    {
        $this->loginWeb('glpi', 'glpi');
        $root_entity = getItemByTypeName('Entity', '_test_root_entity', true);

        // Create 2 computers (not using API)
        $computer = new \Computer();
        $computers_id_1 = $computer->add([
            'name' => 'Computer 1',
            'entities_id' => $root_entity,
        ]);
        $this->assertGreaterThan(0, $computers_id_1);

        $computers_id_2 = $computer->add([
            'name' => 'Computer 2',
            'entities_id' => $root_entity,
        ]);
        $this->assertGreaterThan(0, $computers_id_2);

        // Create a monitor to test transfer options are passed correctly (keep_dc_monitor)
        $monitor = new \Monitor();
        $monitors_id = $monitor->add([
            'name' => 'Monitor 1',
            'entities_id' => $root_entity,
        ]);
        $this->assertGreaterThan(0, $monitors_id);

        // Connect the monitor to the computer
        $connection_item = new Asset_PeripheralAsset();
        $connection_item_id = $connection_item->add([
            'itemtype_asset' => \Computer::class,
            'items_id_asset' => $computers_id_1,
            'itemtype_peripheral' => \Monitor::class,
            'items_id_peripheral' => $monitors_id,
        ]);
        $this->assertGreaterThan(0, $connection_item_id);

        // Create 2 new entities (not using API)
        $entity = new \Entity();
        $entities_id_1 = $entity->add([
            'name' => 'Entity 1',
            'entities_id' => $root_entity,
        ]);
        $this->assertGreaterThan(0, $entities_id_1);

        $entities_id_2 = $entity->add([
            'name' => 'Entity 2',
            'entities_id' => $root_entity,
        ]);
        $this->assertGreaterThan(0, $entities_id_2);

        $transfer_records = [
            [
                'itemtype' => 'Computer',
                'items_id' => $computers_id_1,
                'entity' => $entities_id_1,
                'options' => [
                    'keep_dc_monitor' => 1,
                ],
            ],
            [
                'itemtype' => 'Computer',
                'items_id' => $computers_id_2,
                'entity' => $entities_id_2,
                'options' => [
                    'keep_dc_monitor' => 0,
                ],
            ],
        ];

        $request = new Request('POST', '/Transfer', [
            'Content-Type' => 'application/json',
            'GLPI-Entity' => $root_entity,
            'GLPI-Entity-Recursive' => 'true',
        ], json_encode($transfer_records));

        $_SESSION['glpiactiveprofile'][Transfer::$rightname] = 0;
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        $this->api->call($request, function ($call) {
            $call->response->isAccessDenied();
        });

        $_SESSION['glpiactiveprofile'][Transfer::$rightname] = READ;

        $request = new Request('POST', '/Transfer', [
            'Content-Type' => 'application/json',
            'GLPI-Entity' => $root_entity,
            'GLPI-Entity-Recursive' => 'true',
        ], json_encode($transfer_records));
        $this->api->call($request, function ($call) {
            $call->response
                ->status(fn($status) => $this->assertEquals(200, $status))
                ->content(fn($content) => $this->assertEmpty($content));
        });

        // Check the computers have been transferred
        $this->assertTrue($computer->getFromDB($computers_id_1));
        $this->assertEquals($entities_id_1, $computer->fields['entities_id']);

        $this->assertTrue($computer->getFromDB($computers_id_2));
        $this->assertEquals($entities_id_2, $computer->fields['entities_id']);

        // Verify computer 1 has a monitor connection, and computer 2 doesn't
        $this->assertTrue($connection_item->getFromDBByCrit([
            'itemtype_asset' => \Computer::class,
            'items_id_asset' => $computers_id_1,
            'itemtype_peripheral' => \Monitor::class,
            'items_id_peripheral' => $monitors_id,
        ]) === true);

        $this->assertFalse($connection_item->getFromDBByCrit([
            'itemtype_asset' => \Computer::class,
            'items_id_asset' => $computers_id_2,
            'itemtype_peripheral' => \Monitor::class,
            'items_id_peripheral' => $monitors_id,
        ]) === true);
    }

    public function testOAuthPasswordGrant()
    {
        global $DB;

        // Create an OAuth client
        $client = new \OAuthClient();
        $client_id = $client->add([
            'name' => __FUNCTION__,
            'is_active' => 1,
            'is_confidential' => 1,
        ]);
        $this->assertGreaterThan(0, $client_id);

        // get client ID and secret
        $it = $DB->request([
            'SELECT' => ['identifier', 'secret'],
            'FROM' => \OAuthClient::getTable(),
            'WHERE' => ['id' => $client_id],
        ]);
        $this->assertCount(1, $it);
        $client_data = $it->current();
        $auth_data = [
            'grant_type' => 'password',
            'client_id' => $client_data['identifier'],
            'client_secret' => (new \GLPIKey())->decrypt($client_data['secret']),
            'username' => TU_USER,
            'password' => TU_PASS,
            'scope' => '',
        ];

        $request = new Request('POST', '/Token', ['Content-Type' => 'application/json'], json_encode($auth_data));
        $this->api->call($request, function ($call) {
            $call->response
                ->status(fn($status) => $this->assertEquals(400, $status))
                ->jsonContent(function ($content) {
                    $this->assertEquals('unauthorized_client', $content['error']);
                    $this->assertEquals('The authenticated client is not authorized to use this authorization grant type.', $content['error_description']);
                });
        });

        $client->update([
            'id' => $client_id,
            'grants' => ['password'],
        ]);

        $request = new Request('POST', '/Token', ['Content-Type' => 'application/json'], json_encode($auth_data));
        $this->api->call($request, function ($call) {
            $call->response
                ->status(fn($status) => $this->assertEquals(200, $status))
                ->jsonContent(function ($content) {
                    $this->assertEquals('Bearer', $content['token_type']);
                    $this->assertNotEmpty($content['access_token']);
                    $this->assertGreaterThan(0, $content['expires_in']);
                });
        });
    }

    public function testOAuthPasswordGrantFailedWhen2FALoginRefused()
    {
        global $DB, $CFG_GLPI;

        $CFG_GLPI['2fa_enforced'] = 1;
        $CFG_GLPI['refuse_password_login_for_2fa_users'] = 1;

        // Create an OAuth client
        $client = new \OAuthClient();
        $client_id = $client->add([
            'name' => __FUNCTION__,
            'is_active' => 1,
            'is_confidential' => 1,
            'grants' => ['password'],
        ]);
        $this->assertGreaterThan(0, $client_id);

        // get client ID and secret
        $it = $DB->request([
            'SELECT' => ['identifier', 'secret'],
            'FROM' => \OAuthClient::getTable(),
            'WHERE' => ['id' => $client_id],
        ]);
        $this->assertCount(1, $it);
        $client_data = $it->current();
        $auth_data = [
            'grant_type' => 'password',
            'client_id' => $client_data['identifier'],
            'client_secret' => (new \GLPIKey())->decrypt($client_data['secret']),
            'username' => TU_USER,
            'password' => TU_PASS,
            'scope' => '',
        ];

        $request = new Request('POST', '/Token', ['Content-Type' => 'application/json'], json_encode($auth_data));
        $this->api->call($request, function ($call) {
            $call->response
                ->status(fn($status) => $this->assertEquals(400, $status))
                ->jsonContent(function ($content) {
                    $this->assertArrayHasKey('error', $content);
                    $this->assertArrayHasKey('error_description', $content);

                    $this->assertEquals('invalid_grant', $content['error']);
                    $this->assertEquals('The user credentials were incorrect.', $content['error_description']);
                });
        });
    }

    public function testOAuthPasswordGrantSuccessWhen2FALoginNotRefused()
    {
        global $DB, $CFG_GLPI;

        $CFG_GLPI['2fa_enforced'] = 1;
        $CFG_GLPI['refuse_password_login_for_2fa_users'] = 0;

        // Create an OAuth client
        $client = new \OAuthClient();
        $client_id = $client->add([
            'name' => __FUNCTION__,
            'is_active' => 1,
            'is_confidential' => 1,
            'grants' => ['password'],
        ]);
        $this->assertGreaterThan(0, $client_id);

        // get client ID and secret
        $it = $DB->request([
            'SELECT' => ['identifier', 'secret'],
            'FROM' => \OAuthClient::getTable(),
            'WHERE' => ['id' => $client_id],
        ]);
        $this->assertCount(1, $it);
        $client_data = $it->current();
        $auth_data = [
            'grant_type' => 'password',
            'client_id' => $client_data['identifier'],
            'client_secret' => (new \GLPIKey())->decrypt($client_data['secret']),
            'username' => TU_USER,
            'password' => TU_PASS,
            'scope' => '',
        ];

        $request = new Request('POST', '/Token', ['Content-Type' => 'application/json'], json_encode($auth_data));
        $this->api->call($request, function ($call) {
            $call->response
                ->status(fn($status) => $this->assertEquals(200, $status))
                ->jsonContent(function ($content) {
                    $this->assertArrayHasKey('token_type', $content);
                    $this->assertArrayHasKey('access_token', $content);
                    $this->assertArrayHasKey('expires_in', $content);

                    $this->assertEquals('Bearer', $content['token_type']);
                    $this->assertNotEmpty($content['access_token']);
                    $this->assertGreaterThan(0, $content['expires_in']);
                });
        });
    }

    public function testOAuthPasswordGrantHeader()
    {
        global $DB;

        // Create an OAuth client
        $client = new \OAuthClient();
        $client_id = $client->add([
            'name' => __FUNCTION__,
            'is_active' => 1,
            'is_confidential' => 1,
            'grants' => ['password'],
        ]);
        $this->assertGreaterThan(0, $client_id);

        // get client ID and secret
        $it = $DB->request([
            'SELECT' => ['identifier', 'secret'],
            'FROM' => \OAuthClient::getTable(),
            'WHERE' => ['id' => $client_id],
        ]);
        $this->assertCount(1, $it);
        $client_data = $it->current();
        $auth_data = [
            'grant_type' => 'password',
            'username' => TU_USER,
            'password' => TU_PASS,
            'scope' => '',
        ];
        $request = new Request('POST', '/Token', [
            'Content-Type' => 'application/json',
            'Authorization' => 'Basic ' . base64_encode($client_data['identifier'] . ':' . (new \GLPIKey())->decrypt($client_data['secret'])),
        ], json_encode($auth_data));
        $this->api->call($request, function ($call) {
            $call->response
                ->status(fn($status) => $this->assertEquals(200, $status))
                ->jsonContent(function ($content) {
                    $this->assertEquals('Bearer', $content['token_type']);
                    $this->assertNotEmpty($content['access_token']);
                    $this->assertGreaterThan(0, $content['expires_in']);
                });
        });
    }

    public function testOAuthClientCredentialsGrant(): void
    {
        global $DB;

        // Create an OAuth client
        $client = new \OAuthClient();
        $client_id = $client->add([
            'name' => __FUNCTION__,
            'is_active' => 1,
            'is_confidential' => 1,
        ]);
        $this->assertGreaterThan(0, $client_id);

        // get client ID and secret
        $it = $DB->request([
            'SELECT' => ['identifier', 'secret'],
            'FROM' => \OAuthClient::getTable(),
            'WHERE' => ['id' => $client_id],
        ]);
        $this->assertCount(1, $it);
        $client_data = $it->current();
        $auth_data = [
            'grant_type' => 'client_credentials',
            'client_id' => $client_data['identifier'],
            'client_secret' => (new \GLPIKey())->decrypt($client_data['secret']),
            'scope' => 'inventory',
        ];

        $request = new Request('POST', '/Token', ['Content-Type' => 'application/json'], json_encode($auth_data));
        $this->api->call($request, function ($call) {
            $call->response
                ->status(fn($status) => $this->assertEquals(400, $status))
                ->jsonContent(function ($content) {
                    $this->assertEquals('unauthorized_client', $content['error']);
                    $this->assertEquals('The authenticated client is not authorized to use this authorization grant type.', $content['error_description']);
                });
        });

        $client->update([
            'id' => $client_id,
            'grants' => ['client_credentials'],
            'scopes' => ['inventory'],
        ]);

        $request = new Request('POST', '/Token', ['Content-Type' => 'application/json'], json_encode($auth_data));
        $this->api->call($request, function ($call) {
            $call->response
                ->status(fn($status) => $this->assertEquals(200, $status))
                ->jsonContent(function ($content) {
                    $this->assertEquals('Bearer', $content['token_type']);
                    $this->assertNotEmpty($content['access_token']);
                    $this->assertGreaterThan(0, $content['expires_in']);
                });
        });
    }

    public function testAuthorizePreservesPkceParamsOnLoginRedirect(): void
    {
        // Create an OAuth client using the authorization code grant
        $client = $this->createItem(\OAuthClient::class, [
            'name' => __FUNCTION__,
            'is_active' => 1,
            'is_confidential' => 1,
            'grants' => ['authorization_code'],
        ]);

        // No session is authenticated
        $request = new Request('GET', '/authorize');
        $request = $request->withQueryParams([
            'response_type'         => 'code',
            'client_id'             => $client->fields['identifier'],
            'redirect_uri'          => '/api.php/oauth2/redirection',
            'scope'                 => 'user',
            'state'                 => 'xyzABC123',
            'code_challenge'        => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cU',
            'code_challenge_method' => 'S256',
        ]);

        $this->api->call($request, function ($call) {
            $call->response
                ->status(fn($status) => $this->assertEquals(302, $status))
                ->headers(function ($headers) {
                    $location = $headers['Location'];
                    $this->assertStringContainsString('redirect=', $location);
                    $redirect_target = urldecode(explode('redirect=', $location, 2)[1]);
                    $this->assertStringContainsString('code_challenge=', $redirect_target);
                    $this->assertStringContainsString('code_challenge_method=', $redirect_target);
                    $this->assertStringContainsString('state=', $redirect_target);
                });
        }, false);
    }

    public function testAccessTokenRecordsUserAgent(): void
    {
        global $DB;

        $user_agent = 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0';
        $previous_user_agent = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $_SERVER['HTTP_USER_AGENT'] = $user_agent;
        try {
            $this->login();
        } finally {
            if ($previous_user_agent === null) {
                unset($_SERVER['HTTP_USER_AGENT']);
            } else {
                $_SERVER['HTTP_USER_AGENT'] = $previous_user_agent;
            }
        }

        $token = $DB->request([
            'SELECT' => ['user_agent'],
            'FROM' => 'glpi_oauth_access_tokens',
            'WHERE' => ['client' => TU_OAUTH_CLIENT_ID],
            'ORDER' => ['date_expiration DESC'],
            'LIMIT' => 1,
        ])->current();
        $this->assertEquals($user_agent, $token['user_agent']);
    }

    public function testAuthorizeConsentRequiresSameOriginPost(): void
    {
        $client = $this->createItem(\OAuthClient::class, [
            'name' => __FUNCTION__,
            'is_active' => 1,
            'is_confidential' => 1,
            'grants' => ['authorization_code'],
        ]);
        $this->loginWeb();

        $build_request = function (string $method, array $parameters, array $query = [], array $headers = []) use ($client): Request {
            $request = (new Request($method, '/authorize', $headers))->withQueryParams([
                'response_type' => 'code',
                'client_id'     => $client->fields['identifier'],
                'redirect_uri'  => '/api.php/oauth2/redirection',
                'scope'         => 'user',
            ] + $query);
            // The router seeds the parameters from $_REQUEST, query string included
            foreach ($query as $name => $value) {
                $request->setParameter($name, $value);
            }
            foreach ($parameters as $name => $value) {
                $request->setParameter($name, $value);
            }
            return $request;
        };

        // A GET carrying the decision only displays the consent form
        $this->api->call($build_request('GET', ['accept' => '1'], [], ['Sec-Fetch-Site' => 'cross-site']), function ($call) {
            $call->response
                ->status(fn($status) => $this->assertEquals(200, $status))
                ->headers(fn($headers) => $this->assertArrayNotHasKey('Location', $headers));
        }, false);

        // A POST coming from another site is refused
        $this->api->call($build_request('POST', ['accept' => ''], [], ['Sec-Fetch-Site' => 'cross-site']), function ($call) {
            $call->response->isAccessDenied();
        }, false);
        $this->api->call($build_request('POST', ['accept' => ''], [], ['Origin' => 'https://attacker.example', 'Host' => 'glpi.example']), function ($call) {
            $call->response->isAccessDenied();
        }, false);

        // A decision passed in the query string is ignored: clicking "Deny" on a crafted URL does not approve
        $this->api->call($build_request('POST', ['deny' => ''], ['accept' => '1'], ['Sec-Fetch-Site' => 'same-origin']), function ($call) {
            $call->response
                ->status(fn($status) => $this->assertEquals(302, $status))
                ->headers(function ($headers) {
                    $this->assertStringContainsString('error=access_denied', $headers['Location']);
                    $this->assertStringNotContainsString('code=', $headers['Location']);
                });
        }, false);

        // A same-origin POST issues the code
        $this->api->call($build_request('POST', ['accept' => ''], [], ['Sec-Fetch-Site' => 'same-origin']), function ($call) {
            $call->response
                ->status(fn($status) => $this->assertEquals(302, $status))
                ->headers(fn($headers) => $this->assertStringContainsString('code=', $headers['Location']));
        }, false);
    }

    public function testStatusScope()
    {
        $this->login(api_options: ['scope' => 'api']);
        $this->api->call(new Request('GET', '/Status'), function ($call) {
            $call->response
                ->isAccessDenied()
                ->jsonContent(function ($content) {
                    $this->assertEquals('You do not have the required scope(s) to access this endpoint.', $content['detail']);
                });
        });
        $this->login(api_options: ['scope' => 'status']);
        $this->api->call(new Request('GET', '/Status'), function ($call) {
            $call->response
                ->isOK();
        });
    }

    public function testMcpScopeIsRefusedByApi()
    {
        global $DB;

        $this->assertArrayHasKey('mcp', Server::getAllowedScopes());
        $this->assertArrayHasKey('mcp', Server::getScopeDescriptions());

        // HL API routes require the `api` scope, a token with only `mcp` must be refused
        $DB->update('glpi_oauthclients', ['scopes' => json_encode(['api', 'mcp'])], ['identifier' => TU_OAUTH_CLIENT_ID]);

        $this->login(api_options: ['scope' => 'mcp']);
        $this->api->call(new Request('GET', '/Session'), function ($call) {
            $call->response
                ->isAccessDenied()
                ->jsonContent(function ($content) {
                    $this->assertEquals('You do not have the required scope(s) to access this endpoint.', $content['detail']);
                });
        });
    }

    public function testSessionEntityTree()
    {
        $this->login();
        $this->api->call(new Request('GET', '/Session/EntityTree'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertIsArray($content);
                    $this->assertNotEmpty($content);
                    $fn_check_node = function ($node) use (&$fn_check_node) {
                        $this->assertArrayHasKey('key', $node);
                        $this->assertArrayHasKey('label', $node);
                        $this->assertArrayHasKey('children', $node);
                        $this->assertIsArray($node['children']);
                        foreach ($node['children'] as $child) {
                            $fn_check_node($child);
                        }
                    };
                    foreach ($content as $root_node) {
                        $fn_check_node($root_node);
                    }
                });
        });
    }
}
