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

namespace tests\units\Glpi\Inventory;

use Config;
use Glpi\Inventory\Conf;
use GLPIKey;
use GuzzleHttp;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class RequestTest extends TestCase
{
    private $http_client;
    private $base_uri;

    public function setUp(): void
    {
        $this->http_client = new GuzzleHttp\Client();
        $this->base_uri    = trim(GLPI_URI, '/') . '/';

        // Enable inventory
        Config::setConfigurationValues('inventory', [
            'enabled_inventory' => '1',
        ]);

        parent::setUp();
    }

    public static function tearDownAfterClass(): void
    {
        // Re-enable HLAPI as it is disabled in some tests
        Config::setConfigurationValues('core', [
            'enable_hlapi' => true,
        ]);

        parent::tearDownAfterClass();
    }

    /**
     * Check a XML response
     *
     * @param Response $res   Request response
     * @param string   $reply Reply tag contents
     * @param int  $reply Reply HTTP code
     *
     * @return void
     */
    private function checkXmlResponse(Response $res, $reply, $code)
    {
        $this->assertSame($code, $res->getStatusCode());
        $this->assertSame(
            'application/xml',
            $res->getHeader('content-type')[0]
        );
        $this->assertSame(
            "<?xml version=\"1.0\"?>\n<REPLY>$reply</REPLY>",
            (string) $res->getBody()
        );
    }

    /**
     * Check a JSON response
     *
     * @param Response $res   Request response
     * @param string   $reply Reply tag contents
     * @param int  $reply Reply HTTP code
     *
     * @return void
     */
    private function checkJsonResponse(Response $res, $reply, $code)
    {
        $this->assertSame($code, $res->getStatusCode());
        $this->assertSame('application/json', $res->getHeader('content-type')[0]);
        $this->assertSame($reply, (string) $res->getBody());
    }

    public function testUnsupportedHttpMethod()
    {
        try {
            $this->http_client->request(
                'GET',
                $this->base_uri . 'front/inventory.php'
            );
        } catch (RequestException $e) {
            $response = $e->getResponse();
            $this->assertInstanceOf(Response::class, $response);
            $this->assertSame(405, $response->getStatusCode());
            $this->assertSame('', (string) $response->getBody());
        }
    }

    public function testUnsupportedLegacyRequest()
    {
        try {
            $this->http_client->request(
                'GET',
                $this->base_uri . 'front/inventory.php?action=getConfig'
            );
        } catch (RequestException $e) {
            $response = $e->getResponse();
            $this->assertInstanceOf(Response::class, $response);
            $this->assertSame(400, $response->getStatusCode());
            $this->assertSame(
                '{"status":"error","message":"Protocol not supported","expiration":24}',
                (string) $response->getBody()
            );
        }
    }

    public function testRequestInvalidContent()
    {
        try {
            $this->http_client->request(
                'POST',
                $this->base_uri . 'front/inventory.php',
                [
                    'headers' => [
                        'Content-Type' => 'application/xml',
                    ],
                ]
            );
        } catch (RequestException $e) {
            $response = $e->getResponse();
            $this->assertInstanceOf(Response::class, $response);
            $this->assertSame(400, $response->getStatusCode());
            $this->assertSame(
                "<?xml version=\"1.0\"?>\n<REPLY><ERROR><![CDATA[XML not well formed!]]></ERROR></REPLY>",
                (string) $response->getBody()
            );
        }
    }

    public function testRequestInvalidJSONContent()
    {
        try {
            $this->http_client->request(
                'POST',
                $this->base_uri . 'front/inventory.php',
                [
                    'headers' => [
                        'Content-Type' => 'application/json',
                    ],
                ]
            );
        } catch (RequestException $e) {
            $response = $e->getResponse();
            $this->assertInstanceOf(Response::class, $response);
            $this->assertSame(400, $response->getStatusCode());
            $this->assertSame(
                '{"status":"error","message":"JSON not well formed!","expiration":24}',
                (string) $response->getBody()
            );
        }

        try {
            $this->http_client->request(
                'POST',
                $this->base_uri . 'front/inventory.php',
                [
                    'headers' => [
                        'GLPI-Agent-ID' => 'a31ff7b5-4d8d-4e39-891e-0cca91d9df13',
                    ],
                    'body'   => '{ bad content',
                ]
            );
        } catch (RequestException $e) {
            $response = $e->getResponse();
            $this->assertInstanceOf(Response::class, $response);
            $this->assertSame(400, $response->getStatusCode());
            $this->assertSame(
                '{"status":"error","message":"JSON not well formed!","expiration":24}',
                (string) $response->getBody()
            );
        }

        try {
            $this->http_client->request(
                'POST',
                $this->base_uri . 'front/inventory.php',
                [
                    'headers' => [
                        'Content-Type' => 'application/x-compress-zlib',
                        'GLPI-Agent-ID' => 'a31ff7b5-4d8d-4e39-891e-0cca91d9df13',
                    ],
                    'body'   => gzcompress('{ bad content'),
                ]
            );
        } catch (RequestException $e) {
            $response = $e->getResponse();
            $this->assertInstanceOf(Response::class, $response);
            $this->assertSame(400, $response->getStatusCode());
            $this->assertSame(
                gzcompress('{"status":"error","message":"JSON not well formed!","expiration":24}'),
                (string) $response->getBody()
            );
        }
    }

    public function testPrologRequest()
    {
        $res = $this->http_client->request(
            'POST',
            $this->base_uri . 'Inventory',
            [
                'headers' => [
                    'Content-Type' => 'application/xml',
                ],
                'body'   => '<?xml version="1.0" encoding="UTF-8" ?>'
                . '<REQUEST>'
                  . '<DEVICEID>mydeviceuniqueid</DEVICEID>'
                  . '<QUERY>PROLOG</QUERY>'
                . '</REQUEST>',
            ]
        );
        $this->checkXmlResponse($res, '<PROLOG_FREQ>24</PROLOG_FREQ><RESPONSE>SEND</RESPONSE>', 200);
    }

    public function testPrologRequestLegacyURI()
    {
        $res = $this->http_client->request(
            'POST',
            $this->base_uri . 'front/inventory.php',
            [
                'headers' => [
                    'Content-Type' => 'application/xml',
                ],
                'body'   => '<?xml version="1.0" encoding="UTF-8" ?>'
                . '<REQUEST>'
                  . '<DEVICEID>mydeviceuniqueid</DEVICEID>'
                  . '<QUERY>PROLOG</QUERY>'
                . '</REQUEST>',
            ]
        );
        $this->checkXmlResponse($res, '<PROLOG_FREQ>24</PROLOG_FREQ><RESPONSE>SEND</RESPONSE>', 200);
    }

    public function testPrologRequestRootURI()
    {
        $res = $this->http_client->request(
            'POST',
            $this->base_uri,
            [
                'headers' => [
                    'Content-Type' => 'application/xml',
                ],
                'body'   => '<?xml version="1.0" encoding="UTF-8" ?>'
                . '<REQUEST>'
                  . '<DEVICEID>mydeviceuniqueid</DEVICEID>'
                  . '<QUERY>PROLOG</QUERY>'
                . '</REQUEST>',
            ]
        );
        $this->checkXmlResponse($res, '<PROLOG_FREQ>24</PROLOG_FREQ><RESPONSE>SEND</RESPONSE>', 200);
    }

    public function testAuthBasic()
    {
        $basic_auth_password = "a_password";
        $basic_auth_login = "a_login";

        // enable inventory with basic auth
        Config::setConfigurationValues('inventory', [
            'enabled_inventory'   => true,
            'auth_required'       => Conf::BASIC_AUTH,
            'basic_auth_login'    => $basic_auth_login,
            'basic_auth_password' => (new GLPIKey())->encrypt($basic_auth_password),
        ]);

        //first call should be unauthorized and return 401
        try {
            $this->http_client->request(
                'POST',
                $this->base_uri . 'Inventory',
                [
                    'headers' => [
                        'Content-Type' => 'application/xml',
                    ],
                    'body'   => '<?xml version="1.0" encoding="UTF-8" ?>'
                        . '<REQUEST>'
                        . '<DEVICEID>mydeviceuniqueid</DEVICEID>'
                        . '<QUERY>PROLOG</QUERY>'
                        . '</REQUEST>',
                ]
            );
        } catch (RequestException $e) {
            $response = $e->getResponse();
            $this->assertInstanceOf(Response::class, $response);
            $this->checkJsonResponse($response, '{"status":"error","message":"Authorization header required to send an inventory","expiration":24}', 401);
        }

        //second attempt should be authorized
        $res = $this->http_client->request(
            'POST',
            $this->base_uri . 'Inventory',
            [
                'headers' => [
                    'Content-Type' => 'application/xml',
                    'Authorization' => 'Basic ' . base64_encode($basic_auth_login . ":" . $basic_auth_password),
                ],
                'body'   => '<?xml version="1.0" encoding="UTF-8" ?>'
                . '<REQUEST>'
                  . '<DEVICEID>mydeviceuniqueid</DEVICEID>'
                  . '<QUERY>PROLOG</QUERY>'
                . '</REQUEST>',
            ]
        );
        $this->checkXmlResponse($res, '<PROLOG_FREQ>24</PROLOG_FREQ><RESPONSE>SEND</RESPONSE>', 200);

        // disable basic auth
        Config::setConfigurationValues('inventory', [
            'enabled_inventory'   => true,
            'auth_required'       => 'none',
            'basic_auth_login'    => '',
            'basic_auth_password' => '',
        ]);
    }

    public function testAuthBasicMalformed()
    {
        $basic_auth_password = "a_password";
        $basic_auth_login = "a_login";

        // enable inventory with basic auth
        Config::setConfigurationValues('inventory', [
            'enabled_inventory'   => true,
            'auth_required'       => Conf::BASIC_AUTH,
            'basic_auth_login'    => $basic_auth_login,
            'basic_auth_password' => (new GLPIKey())->encrypt($basic_auth_password),
        ]);

        //first call should be unauthorized and return 401
        try {
            $this->http_client->request(
                'POST',
                $this->base_uri . 'Inventory',
                [
                    'headers' => [
                        'Content-Type' => 'application/xml',
                    ],
                    'body'   => '<?xml version="1.0" encoding="UTF-8" ?>'
                        . '<REQUEST>'
                        . '<DEVICEID>mydeviceuniqueid</DEVICEID>'
                        . '<QUERY>PROLOG</QUERY>'
                        . '</REQUEST>',
                ]
            );
        } catch (RequestException $e) {
            $response = $e->getResponse();
            $this->assertInstanceOf(Response::class, $response);
            $this->checkJsonResponse($response, '{"status":"error","message":"Authorization header required to send an inventory","expiration":24}', 401);
        }

        //second attempt should be unauthorized and return 401
        try {
            $this->http_client->request(
                'POST',
                $this->base_uri . 'Inventory',
                [
                    'headers' => [
                        'Content-Type' => 'application/xml',
                        //deliberate omission of "Basic "
                        'Authorization' => base64_encode($basic_auth_login . ":" . $basic_auth_password),
                    ],
                    'body'   => '<?xml version="1.0" encoding="UTF-8" ?>'
                        . '<REQUEST>'
                        . '<DEVICEID>mydeviceuniqueid</DEVICEID>'
                        . '<QUERY>PROLOG</QUERY>'
                        . '</REQUEST>',
                ]
            );
        } catch (RequestException $e) {
            $response = $e->getResponse();
            $this->assertInstanceOf(Response::class, $response);
            $this->assertEquals('Basic realm="basic"', $response->getHeaderLine('www-authenticate'));
            $this->checkJsonResponse($response, '{"status":"error","message":"Access denied. Wrong login or password for basic authentication.","expiration":24}', 401);
        }

        // disable basic auth
        Config::setConfigurationValues('inventory', [
            'enabled_inventory'   => true,
            'auth_required'       => 'none',
            'basic_auth_login'    => '',
            'basic_auth_password' => '',
        ]);
    }

    public function testAuthBasicWithFakeCredential()
    {
        /** @var mixed $DB */
        global $DB;

        $basic_auth_password = "a_password";
        $basic_auth_login = "a_login";

        // enable inventory with basic auth
        Config::setConfigurationValues('inventory', [
            'enabled_inventory'   => true,
            'auth_required'       => Conf::BASIC_AUTH,
            'basic_auth_login'    => $basic_auth_login,
            'basic_auth_password' => (new GLPIKey())->encrypt($basic_auth_password),
        ]);

        //first call should be unauthorized and return 401
        try {
            $this->http_client->request(
                'POST',
                $this->base_uri . 'Inventory',
                [
                    'headers' => [
                        'Content-Type' => 'application/xml',
                    ],
                    'body'   => '<?xml version="1.0" encoding="UTF-8" ?>'
                        . '<REQUEST>'
                        . '<DEVICEID>mydeviceuniqueid</DEVICEID>'
                        . '<QUERY>PROLOG</QUERY>'
                        . '</REQUEST>',
                ]
            );
        } catch (RequestException $e) {
            $response = $e->getResponse();
            $this->assertInstanceOf(Response::class, $response);
            $this->assertEquals('Basic realm="basic"', $response->getHeaderLine('www-authenticate'));
            $this->checkJsonResponse($response, '{"status":"error","message":"Authorization header required to send an inventory","expiration":24}', 401);
        }

        //second attempt should be unauthorized and return 401
        try {
            $this->http_client->request(
                'POST',
                $this->base_uri . 'Inventory',
                [
                    'headers' => [
                        'Content-Type' => 'application/xml',
                        'Authorization' => base64_encode("Basic wrong_login:wrong_password"),
                    ],
                    'body'   => '<?xml version="1.0" encoding="UTF-8" ?>'
                        . '<REQUEST>'
                        . '<DEVICEID>mydeviceuniqueid</DEVICEID>'
                        . '<QUERY>PROLOG</QUERY>'
                        . '</REQUEST>',
                ]
            );
        } catch (RequestException $e) {
            $response = $e->getResponse();
            $this->assertInstanceOf(Response::class, $response);
            $this->assertEquals('Basic realm="basic"', $response->getHeaderLine('www-authenticate'));
            $this->checkJsonResponse($response, '{"status":"error","message":"Access denied. Wrong login or password for basic authentication.","expiration":24}', 401);
        }

        // disable basic auth
        Config::setConfigurationValues('inventory', [
            'enabled_inventory'   => true,
            'auth_required'       => 'none',
            'basic_auth_login'    => '',
            'basic_auth_password' => '',
        ]);
    }

    public function testAuthOAuthClientCredentials()
    {
        // enable inventory with OAuth client credentials
        Config::setConfigurationValues('inventory', [
            'enabled_inventory' => true,
            'auth_required' => Conf::CLIENT_CREDENTIALS,
        ]);
        // Disable HLAPI as the inventory process should not be impacted by the API status
        Config::setConfigurationValues('core', [
            'enable_hlapi' => false,
        ]);

        // create an OAuth client
        $client = new \OAuthClient();
        $client_id = $client->add([
            'name'            => __FUNCTION__,
            'is_active'       => 1,
            'is_confidential' => 1,
            'grants'          => ['client_credentials'],
            'scopes'          => ['inventory'],
        ]);
        $this->assertGreaterThan(0, $client_id);

        // get client ID and secret
        global $DB;
        $it = $DB->request([
            'SELECT' => ['identifier', 'secret'],
            'FROM'   => \OAuthClient::getTable(),
            'WHERE'  => ['id' => $client_id],
        ]);
        $this->assertCount(1, $it);
        $client_data = $it->current();
        $auth_data = [
            'grant_type'    => 'client_credentials',
            'client_id'     => $client_data['identifier'],
            'client_secret' => (new GLPIKey())->decrypt($client_data['secret']),
            'scope'         => 'inventory',
        ];

        // call api.php/token to get an access token
        $response = $this->http_client->request(
            'POST',
            $this->base_uri . 'api.php/token',
            [
                'headers' => [
                    'Content-Type' => 'application/json',
                ],
                'body' => json_encode($auth_data),
            ]
        );

        // check the response contains a valid access token
        $this->assertEquals(200, $response->getStatusCode());
        $responseContent = json_decode((string) $response->getBody(), true);

        $this->assertArrayHasKey('token_type', $responseContent);
        $this->assertArrayHasKey('access_token', $responseContent);
        $this->assertArrayHasKey('expires_in', $responseContent);

        $this->assertEquals('Bearer', $responseContent['token_type']);
        $this->assertNotEmpty($responseContent['access_token']);
        $this->assertIsNumeric($responseContent['expires_in']);
        $this->assertGreaterThan(0, $responseContent['expires_in']);

        //first call to inventory should be unauthorized and return 401
        try {
            $this->http_client->request(
                'POST',
                $this->base_uri . 'Inventory',
                [
                    'headers' => [
                        'Content-Type' => 'application/xml',
                    ],
                    'body'   => '<?xml version="1.0" encoding="UTF-8" ?>'
                        . '<REQUEST>'
                        . '<DEVICEID>mydeviceuniqueid</DEVICEID>'
                        . '<QUERY>PROLOG</QUERY>'
                        . '</REQUEST>',
                ]
            );
        } catch (RequestException $e) {
            $response = $e->getResponse();
            $this->assertInstanceOf(Response::class, $response);
            $this->checkJsonResponse($response, '{"status":"error","message":"Authorization header required to send an inventory","expiration":24}', 401);
        }

        // second attempt with Bearer token, should be authorized
        $response =  $this->http_client->request(
            'POST',
            $this->base_uri . 'Inventory',
            [
                'headers' => [
                    'Content-Type' => 'application/xml',
                    'Authorization' => 'Bearer ' . $responseContent['access_token'],
                ],
                'body'   => '<?xml version="1.0" encoding="UTF-8" ?>'
                    . '<REQUEST>'
                    . '<DEVICEID>mydeviceuniqueid</DEVICEID>'
                    . '<QUERY>PROLOG</QUERY>'
                    . '</REQUEST>',
            ]
        );

        $this->checkXmlResponse($response, '<PROLOG_FREQ>24</PROLOG_FREQ><RESPONSE>SEND</RESPONSE>', 200);

        // disable oauth client credentials
        Config::setConfigurationValues('inventory', [
            'enabled_inventory' => true,
            'auth_required'     => 'none',
        ]);
    }

    public function testAuthOAuthClientCredentialsIpRestriction()
    {
        // Enable inventory with OAuth client credentials
        Config::setConfigurationValues('inventory', [
            'enabled_inventory' => true,
            'auth_required'     => Conf::CLIENT_CREDENTIALS,
        ]);

        global $DB;

        // Create an OAuth client with 192.168.99.99 in allowed_ips
        $blocked_client = new \OAuthClient();
        $blocked_client_id = $blocked_client->add([
            'name'            => __FUNCTION__,
            'is_active'       => 1,
            'is_confidential' => 1,
            'grants'          => ['client_credentials'],
            'scopes'          => ['inventory'],
            'allowed_ips'     => '192.168.99.99',
        ]);
        $this->assertGreaterThan(0, $blocked_client_id);

        $it = $DB->request([
            'SELECT' => ['identifier', 'secret'],
            'FROM'   => \OAuthClient::getTable(),
            'WHERE'  => ['id' => $blocked_client_id],
        ]);
        $this->assertCount(1, $it);
        $blocked_data = $it->current();

        // Obtaining a token must be denied because the IP is not allowed
        try {
            $this->http_client->request(
                'POST',
                $this->base_uri . 'api.php/token',
                [
                    'headers' => ['Content-Type' => 'application/json'],
                    'body'    => json_encode([
                        'grant_type'    => 'client_credentials',
                        'client_id'     => $blocked_data['identifier'],
                        'client_secret' => (new GLPIKey())->decrypt($blocked_data['secret']),
                        'scope'         => 'inventory',
                    ]),
                ]
            );
            $this->fail('Expected a 401 response due to IP restriction on token endpoint');
        } catch (RequestException $e) {
            $response = $e->getResponse();
            $this->assertInstanceOf(Response::class, $response);
            $this->assertSame(401, $response->getStatusCode());
            $body = json_decode((string) $response->getBody(), true);
            $this->assertSame('access_denied', $body['error']);
        }

        // Create an OAuth client with the local IP allowed (127.0.0.1)
        $allowed_client = new \OAuthClient();
        $allowed_client_id = $allowed_client->add([
            'name'            => __FUNCTION__ . '_allowed',
            'is_active'       => 1,
            'is_confidential' => 1,
            'grants'          => ['client_credentials'],
            'scopes'          => ['inventory'],
            'allowed_ips'     => '127.0.0.1',
        ]);
        $this->assertGreaterThan(0, $allowed_client_id);

        $it = $DB->request([
            'SELECT' => ['identifier', 'secret'],
            'FROM'   => \OAuthClient::getTable(),
            'WHERE'  => ['id' => $allowed_client_id],
        ]);
        $this->assertCount(1, $it);
        $allowed_data = $it->current();

        // Obtaining a token must succeed because the IP is allowed
        $token_response = $this->http_client->request(
            'POST',
            $this->base_uri . 'api.php/token',
            [
                'headers' => ['Content-Type' => 'application/json'],
                'body'    => json_encode([
                    'grant_type'    => 'client_credentials',
                    'client_id'     => $allowed_data['identifier'],
                    'client_secret' => (new GLPIKey())->decrypt($allowed_data['secret']),
                    'scope'         => 'inventory',
                ]),
            ]
        );
        $this->assertEquals(200, $token_response->getStatusCode());
        $token_content = json_decode((string) $token_response->getBody(), true);
        $this->assertNotEmpty($token_content['access_token']);

        // Inventory request must succeed
        $inventory_response = $this->http_client->request(
            'POST',
            $this->base_uri . 'Inventory',
            [
                'headers' => [
                    'Content-Type'  => 'application/xml',
                    'Authorization' => 'Bearer ' . $token_content['access_token'],
                ],
                'body' => '<?xml version="1.0" encoding="UTF-8" ?>'
                    . '<REQUEST>'
                    . '<DEVICEID>mydeviceuniqueid</DEVICEID>'
                    . '<QUERY>PROLOG</QUERY>'
                    . '</REQUEST>',
            ]
        );
        $this->checkXmlResponse($inventory_response, '<PROLOG_FREQ>24</PROLOG_FREQ><RESPONSE>SEND</RESPONSE>', 200);

        // disable oauth client credentials
        Config::setConfigurationValues('inventory', [
            'enabled_inventory' => true,
            'auth_required'     => 'none',
        ]);
    }

    /**
     * Create an active OAuth client with the "inventory" scope and return its identifier and secret.
     */
    private function createInventoryOAuthClient(array $grants, ?string $allowed_ips = null): array
    {
        global $DB;

        $client = new \OAuthClient();
        $client_id = $client->add([
            'name'            => $this->name(),
            'is_active'       => 1,
            'is_confidential' => 1,
            'grants'          => $grants,
            'scopes'          => ['inventory'],
            'allowed_ips'     => $allowed_ips,
        ]);
        $this->assertGreaterThan(0, $client_id);

        $client_data = $DB->request([
            'SELECT' => ['identifier', 'secret'],
            'FROM'   => \OAuthClient::getTable(),
            'WHERE'  => ['id' => $client_id],
        ])->current();

        return [
            'id'            => $client_id,
            'client_id'     => $client_data['identifier'],
            'client_secret' => (new GLPIKey())->decrypt($client_data['secret']),
        ];
    }

    private function getOAuthAccessToken(array $auth_data): string
    {
        $response = $this->http_client->request(
            'POST',
            $this->base_uri . 'api.php/token',
            [
                'headers' => ['Content-Type' => 'application/json'],
                'body'    => json_encode($auth_data + ['scope' => 'inventory']),
            ]
        );
        $this->assertEquals(200, $response->getStatusCode());
        $content = json_decode((string) $response->getBody(), true);
        $this->assertNotEmpty($content['access_token']);

        return $content['access_token'];
    }

    private function sendPrologWithToken(string $token): Response
    {
        return $this->http_client->request(
            'POST',
            $this->base_uri . 'Inventory',
            [
                'headers' => [
                    'Content-Type'  => 'application/xml',
                    'Authorization' => 'Bearer ' . $token,
                ],
                'body' => '<?xml version="1.0" encoding="UTF-8" ?>'
                    . '<REQUEST>'
                    . '<DEVICEID>mydeviceuniqueid</DEVICEID>'
                    . '<QUERY>PROLOG</QUERY>'
                    . '</REQUEST>',
                'http_errors' => false,
            ]
        );
    }

    private function checkOAuthAccessDenied(Response $response): void
    {
        $this->checkJsonResponse(
            $response,
            '{"status":"error","message":"Access denied. Agent must authenticate using client credentials and have the \"inventory\" OAuth scope","expiration":24}',
            401
        );
    }

    public function testAuthOAuthClientCredentialsRejectsUserToken()
    {
        Config::setConfigurationValues('inventory', [
            'enabled_inventory' => true,
            'auth_required'     => Conf::CLIENT_CREDENTIALS,
        ]);

        $client = $this->createInventoryOAuthClient(['password']);
        $token = $this->getOAuthAccessToken([
            'grant_type'    => 'password',
            'client_id'     => $client['client_id'],
            'client_secret' => $client['client_secret'],
            'username'      => TU_USER,
            'password'      => TU_PASS,
        ]);

        $this->checkOAuthAccessDenied($this->sendPrologWithToken($token));

        Config::setConfigurationValues('inventory', [
            'enabled_inventory' => true,
            'auth_required'     => 'none',
        ]);
    }

    public function testAuthOAuthClientCredentialsRejectsInactiveClient()
    {
        Config::setConfigurationValues('inventory', [
            'enabled_inventory' => true,
            'auth_required'     => Conf::CLIENT_CREDENTIALS,
        ]);

        $client = $this->createInventoryOAuthClient(['client_credentials']);
        $token = $this->getOAuthAccessToken([
            'grant_type'    => 'client_credentials',
            'client_id'     => $client['client_id'],
            'client_secret' => $client['client_secret'],
        ]);
        $this->checkXmlResponse($this->sendPrologWithToken($token), '<PROLOG_FREQ>24</PROLOG_FREQ><RESPONSE>SEND</RESPONSE>', 200);

        // Disabling the client revokes its tokens: the bearer is refused as invalid
        $this->assertTrue((new \OAuthClient())->update(['id' => $client['id'], 'is_active' => 0]));
        $this->checkJsonResponse(
            $this->sendPrologWithToken($token),
            '{"status":"error","message":"Access denied. Invalid, expired or revoked access token","expiration":24}',
            401
        );

        Config::setConfigurationValues('inventory', [
            'enabled_inventory' => true,
            'auth_required'     => 'none',
        ]);
    }

    public function testAuthOAuthClientCredentialsRejectsNotAllowedIp()
    {
        Config::setConfigurationValues('inventory', [
            'enabled_inventory' => true,
            'auth_required'     => Conf::CLIENT_CREDENTIALS,
        ]);

        $client = $this->createInventoryOAuthClient(['client_credentials'], '127.0.0.1');
        $token = $this->getOAuthAccessToken([
            'grant_type'    => 'client_credentials',
            'client_id'     => $client['client_id'],
            'client_secret' => $client['client_secret'],
        ]);
        $this->checkXmlResponse($this->sendPrologWithToken($token), '<PROLOG_FREQ>24</PROLOG_FREQ><RESPONSE>SEND</RESPONSE>', 200);

        // token was issued from an allowed IP, but the request IP is no longer allowed
        $this->assertTrue((new \OAuthClient())->update(['id' => $client['id'], 'allowed_ips' => '192.168.99.99']));
        $this->checkOAuthAccessDenied($this->sendPrologWithToken($token));

        Config::setConfigurationValues('inventory', [
            'enabled_inventory' => true,
            'auth_required'     => 'none',
        ]);
    }

    public function testAuthOAuthClientCredentialsInvalidToken()
    {
        $invalid_bearer_token = 'invalid_token';

        // Enable inventory with OAuth client credentials
        Config::setConfigurationValues('inventory', [
            'enabled_inventory' => true,
            'auth_required' => Conf::CLIENT_CREDENTIALS,
        ]);
        // Disable HLAPI as the inventory process should not be impacted by the API status
        Config::setConfigurationValues('core', [
            'enable_hlapi' => false,
        ]);

        // first call to inventory should be unauthorized and return 401
        try {
            $this->http_client->request(
                'POST',
                $this->base_uri . 'Inventory',
                [
                    'headers' => [
                        'Content-Type' => 'application/xml',
                    ],
                    'body'   => '<?xml version="1.0" encoding="UTF-8" ?>'
                        . '<REQUEST>'
                        . '<DEVICEID>mydeviceuniqueid</DEVICEID>'
                        . '<QUERY>PROLOG</QUERY>'
                        . '</REQUEST>',
                ]
            );
        } catch (RequestException $e) {
            $response = $e->getResponse();
            $this->assertInstanceOf(Response::class, $response);
            $this->checkJsonResponse($response, '{"status":"error","message":"Authorization header required to send an inventory","expiration":24}', 401);
        }

        // second call to inventory with an invalid Bearer token should return 401
        try {
            $this->http_client->request(
                'POST',
                $this->base_uri . 'Inventory',
                [
                    'headers' => [
                        'Content-Type' => 'application/xml',
                        'Authorization' => 'Bearer ' . $invalid_bearer_token,
                    ],
                    'body'   => '<?xml version="1.0" encoding="UTF-8" ?>'
                        . '<REQUEST>'
                        . '<DEVICEID>mydeviceuniqueid</DEVICEID>'
                        . '<QUERY>PROLOG</QUERY>'
                        . '</REQUEST>',
                ]
            );
        } catch (RequestException $e) {
            $response = $e->getResponse();
            $this->assertInstanceOf(Response::class, $response);
            $this->checkJsonResponse($response, '{"status":"error","message":"Access denied. Invalid, expired or revoked access token","expiration":24}', 401);
        }

        // disable oauth client credentials
        Config::setConfigurationValues('inventory', [
            'enabled_inventory' => true,
            'auth_required'     => 'none',
        ]);
    }
}
