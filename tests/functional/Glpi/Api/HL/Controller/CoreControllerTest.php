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

use CommonITILObject;
use DocumentCategory;
use DocumentType;
use Glpi\Api\HL\Middleware\InternalAuthMiddleware;
use Glpi\Asset\Asset_PeripheralAsset;
use Glpi\Http\Request;
use Glpi\Tests\HLAPITestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Planning;
use RequestType;
use Transfer;
use User;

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
            [new Request('GET', '/Session/Settings'), 'SessionSettings'],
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

    private function getSessionSettings(): array
    {
        $settings = [];
        $this->api->call(new Request('GET', '/Session/Settings'), function ($call) use (&$settings) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use (&$settings) {
                    $settings = $content;
                });
        });
        return $settings;
    }

    public function testSessionSettingsRequiresAuthentication(): void
    {
        $this->api->call(new Request('GET', '/Session/Settings'), function ($call) {
            $call->response->status(fn($status) => $this->assertEquals(401, $status));
        }, false);
    }

    public function testSessionSettingsRequiresApiScope(): void
    {
        $this->login(api_options: ['scope' => 'email user']);
        $this->api->call(new Request('GET', '/Session/Settings'), function ($call) {
            $call->response->status(fn($status) => $this->assertEquals(403, $status));
        });
    }

    public function testSessionSettingsNotAvailableBeforeV24(): void
    {
        $this->login();
        $this->api->withVersion('2.3.0')->call(new Request('GET', '/Session/Settings'), function ($call) {
            $call->response->isNotFoundError();
        });
    }

    public function testSessionSettingsExposesOnlyKnownKeysToSelfService(): void
    {
        $this->login('post-only', 'postonly');
        $this->api->call(new Request('GET', '/Setup/Config'), function ($call) {
            $call->response->isAccessDenied();
        });

        $this->assertEqualsCanonicalizing([
            'glpi_version', 'language', 'timezone', 'date_format', 'number_format', 'decimal_number', 'name_format',
            'timeline_order', 'timeline_date_format',
            'private_followups_by_default', 'private_tasks_by_default',
            'default_task_state', 'default_task_state_planned', 'default_requesttype',
            'set_default_requester', 'set_default_tech',
            'priority_colors', 'duedate',
            'urgency_levels', 'impact_levels', 'priority_matrix',
            'planning_step', 'planning_begin', 'planning_end', 'planning_work_days',
            'document_max_size', 'document_allowed_types', 'documentcategories_id_forticket',
        ], array_keys($this->getSessionSettings()));
    }

    public function testSessionSettingsUsesServerValues(): void
    {
        global $CFG_GLPI;

        $CFG_GLPI['priority_1'] = '#010101';
        $CFG_GLPI['priority_2'] = '';
        $CFG_GLPI['duedatewarning_color'] = '#020202';
        $CFG_GLPI['duedatewarning_less'] = '3';
        $CFG_GLPI['duedatewarning_unit'] = 'hours';
        $CFG_GLPI['timeline_order'] = CommonITILObject::TIMELINE_ORDER_REVERSE;
        $CFG_GLPI['followup_private'] = '1';
        $CFG_GLPI['decimal_number'] = '3';
        $CFG_GLPI['time_step'] = '15';
        $CFG_GLPI['planning_begin'] = '09:00:00';
        $CFG_GLPI['planning_end'] = '18:00:00';
        $CFG_GLPI['planning_work_days'] = ['1', '2'];
        $CFG_GLPI['document_max_size'] = '2.5';
        $request_type = $this->createItem(RequestType::class, ['name' => __FUNCTION__]);
        $CFG_GLPI['default_requesttypes_id'] = $request_type->getID();
        $document_category = $this->createItem(DocumentCategory::class, ['name' => __FUNCTION__]);
        $CFG_GLPI['documentcategories_id_forticket'] = $document_category->getID();

        $this->login('post-only', 'postonly');
        $settings = $this->getSessionSettings();

        $this->assertSame(GLPI_VERSION, $settings['glpi_version']);
        $this->assertSame('#010101', $settings['priority_colors'][1]);
        $this->assertNull($settings['priority_colors'][2]);
        $this->assertSame([1, 2, 3, 4, 5, 6], array_keys($settings['priority_colors']));
        $this->assertSame(['color' => '#020202', 'threshold' => 3, 'unit' => 'hours'], $settings['duedate']['warning']);
        $this->assertSame('reverse', $settings['timeline_order']);
        $this->assertTrue($settings['private_followups_by_default']);
        $this->assertSame(3, $settings['decimal_number']);
        $this->assertSame(15, $settings['planning_step']);
        $this->assertSame('09:00:00', $settings['planning_begin']);
        $this->assertSame('18:00:00', $settings['planning_end']);
        $this->assertSame([1, 2], $settings['planning_work_days']);
        $this->assertSame(2621440, $settings['document_max_size']);
        $this->assertSame(['id' => $request_type->getID(), 'name' => __FUNCTION__], $settings['default_requesttype']);
        $this->assertSame(['id' => $document_category->getID(), 'name' => __FUNCTION__], $settings['documentcategories_id_forticket']);
    }

    public function testSessionSettingsWithoutDefaultTicketDocumentCategory(): void
    {
        global $CFG_GLPI;

        $CFG_GLPI['documentcategories_id_forticket'] = '0';

        $this->login('post-only', 'postonly');
        $this->assertNull($this->getSessionSettings()['documentcategories_id_forticket']);
    }

    public function testSessionSettingsPrefersUserValues(): void
    {
        global $CFG_GLPI;

        $CFG_GLPI['priority_5'] = '#010101';
        $CFG_GLPI['set_default_tech'] = '1';
        $this->updateItem(User::class, getItemByTypeName(User::class, 'post-only', true), [
            'language' => 'fr_FR',
            'names_format' => User::FIRSTNAME_BEFORE,
            'priority_5' => '#030303',
            'timeline_order' => CommonITILObject::TIMELINE_ORDER_REVERSE,
            'task_state' => Planning::DONE,
            'set_default_tech' => '0',
        ]);

        $this->login('post-only', 'postonly');
        $settings = $this->getSessionSettings();
        $this->assertSame('fr_FR', $settings['language']);
        $this->assertSame(User::FIRSTNAME_BEFORE, $settings['name_format']);
        $this->assertSame('#030303', $settings['priority_colors'][5]);
        $this->assertSame('reverse', $settings['timeline_order']);
        $this->assertSame(Planning::DONE, $settings['default_task_state']);
        $this->assertFalse($settings['set_default_tech']);

        $this->login();
        $this->assertSame('#010101', $this->getSessionSettings()['priority_colors'][5]);
    }

    public static function sessionSettingsTimezoneProvider(): iterable
    {
        yield 'unset' => [true, '0', null];
        yield 'null string' => [true, 'null', null];
        yield 'set' => [true, 'Europe/Paris', 'Europe/Paris'];
        yield 'timezones disabled' => [false, 'Europe/Paris', null];
    }

    #[DataProvider('sessionSettingsTimezoneProvider')]
    public function testSessionSettingsTimezone(bool $use_timezones, string $timezone, ?string $expected): void
    {
        global $CFG_GLPI, $DB;

        $this->login();
        $initial_use_timezones = $DB->use_timezones;
        $CFG_GLPI['timezone'] = $timezone;
        $DB->use_timezones = $use_timezones;
        try {
            $settings = $this->getSessionSettings();
        } finally {
            $DB->use_timezones = $initial_use_timezones;
        }
        $this->assertSame($expected, $settings['timezone']);
    }

    public static function sessionSettingsLevelsProvider(): iterable
    {
        yield 'all levels' => [62, [1, 2, 3, 4, 5]];
        yield 'some levels' => [(1 << 1) | (1 << 3) | (1 << 5), [1, 3, 5]];
        yield 'medium level is always available' => [1 << 2, [2, 3]];
    }

    #[DataProvider('sessionSettingsLevelsProvider')]
    public function testSessionSettingsLevels(int $mask, array $expected): void
    {
        global $CFG_GLPI;

        $CFG_GLPI['urgency_mask'] = $mask;
        $CFG_GLPI['impact_mask'] = 62;
        $this->login();
        $settings = $this->getSessionSettings();
        $this->assertSame($expected, $settings['urgency_levels']);
        $this->assertSame([1, 2, 3, 4, 5], $settings['impact_levels']);

        $CFG_GLPI['urgency_mask'] = 62;
        $CFG_GLPI['impact_mask'] = $mask;
        $settings = $this->getSessionSettings();
        $this->assertSame([1, 2, 3, 4, 5], $settings['urgency_levels']);
        $this->assertSame($expected, $settings['impact_levels']);
    }

    public function testSessionSettingsPriorityMatrixIsKeyedByUrgencyThenImpact(): void
    {
        global $CFG_GLPI;

        $CFG_GLPI['priority_matrix'][1][5] = '6';
        $CFG_GLPI['priority_matrix'][5][1] = '1';
        unset($CFG_GLPI['priority_matrix'][5][5]);

        $this->login();
        $matrix = $this->getSessionSettings()['priority_matrix'];
        $this->assertSame(6, $matrix[1][5]);
        $this->assertSame(1, $matrix[5][1]);
        $this->assertSame(5, $matrix[5][5]);
    }

    public function testSessionSettingsDocumentTypes(): void
    {
        $this->createItems(DocumentType::class, [
            ['name' => 'With MIME', 'ext' => 'TESTA', 'mime' => 'application/x-test-a', 'is_uploadable' => 1],
            ['name' => 'Without MIME', 'ext' => 'testb', 'mime' => '', 'is_uploadable' => 1],
            ['name' => 'Not uploadable', 'ext' => 'testc', 'mime' => 'application/x-test-c', 'is_uploadable' => 0],
            ['name' => 'Pattern', 'ext' => '/testd[0-9]+/', 'mime' => 'application/x-test-d', 'is_uploadable' => 1],
            ['name' => 'Pattern without MIME', 'ext' => '/teste[0-9]+/', 'mime' => '', 'is_uploadable' => 1],
        ]);

        $this->login();
        $types = $this->getSessionSettings()['document_allowed_types'];

        $this->assertContains(['extension' => 'testa', 'mime' => 'application/x-test-a'], $types);
        $this->assertContains(['extension' => 'testb', 'mime' => null], $types);
        $this->assertNotContains('testc', array_column($types, 'extension'));
        $this->assertContains(['extension' => null, 'mime' => 'application/x-test-d'], $types);
        $this->assertStringNotContainsString('teste', json_encode($types));
        $this->assertNotContains(['extension' => null, 'mime' => null], $types);
    }
}
