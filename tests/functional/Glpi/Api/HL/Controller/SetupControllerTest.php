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

use AuthLDAP;
use AuthLdapReplicate;
use AuthMail;
use Computer;
use Config;
use Glpi\Api\HL\Controller\SetupController;
use Glpi\Api\HL\Middleware\InternalAuthMiddleware;
use Glpi\Http\Request;
use Glpi\Tests\HLAPITestCase;
use GLPIKey;
use Link;
use MailCollector;
use NotImportedEmail;
use PHPUnit\Framework\Attributes\TestWith;
use QueuedWebhook;
use SLM;

class SetupControllerTest extends HLAPITestCase
{
    public function testIndex()
    {
        $this->login();
        $this->api->call(new Request('GET', '/Setup'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertGreaterThanOrEqual(1, count($content));
                    foreach ($content as $asset) {
                        $this->assertNotEmpty($asset['itemtype']);
                        $this->assertNotEmpty($asset['name']);
                        $this->assertStringStartsWith('/Setup/', $asset['href']);
                    }
                });
        });
    }

    public function testAutoSearch()
    {
        $this->login();
        $entity = $this->getTestRootEntity(true);
        $slm = $this->createItem(SLM::class, ['name' => 'Test SLM for AutoSearch', 'entities_id' => $entity]);

        $dataset = [
            [
                'name' => 'testAutoSearch_1',
                'entity' => $entity,
                'slm' => $slm->getID(),
                'time' => 30,
                'time_unit' => 'hour',
                'execution_time' => 45,
                'url' => 'https://example.com',
                'link' => 'https://example.com',
            ],
            [
                'name' => 'testAutoSearch_2',
                'entity' => $entity,
                'slm' => $slm->getID(),
                'time' => 30,
                'time_unit' => 'hour',
                'execution_time' => 45,
                'url' => 'https://example.com',
                'link' => 'https://example.com',
            ],
            [
                'name' => 'testAutoSearch_3',
                'entity' => $entity,
                'slm' => $slm->getID(),
                'time' => 30,
                'time_unit' => 'hour',
                'execution_time' => 45,
                'url' => 'https://example.com',
                'link' => 'https://example.com',
            ],
        ];
        $this->api->call(new Request('GET', '/Setup'), function ($call) use ($dataset) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($dataset) {
                    $this->assertGreaterThanOrEqual(1, count($content));
                    foreach ($content as $type) {
                        if ($type['itemtype'] === 'ManualLink') {
                            $dataset[0]['itemtype'] = Computer::class;
                            $dataset[0]['items_id'] = getItemByTypeName(Computer::class, '_test_pc01', true);
                            $dataset[1]['itemtype'] = Computer::class;
                            $dataset[1]['items_id'] = getItemByTypeName(Computer::class, '_test_pc01', true);
                            $dataset[2]['itemtype'] = Computer::class;
                            $dataset[2]['items_id'] = getItemByTypeName(Computer::class, '_test_pc01', true);
                        } elseif ($type['itemtype'] === 'FieldUnicity') {
                            $dataset[0]['itemtype'] = Computer::class;
                            $dataset[0]['fields'] = 'serial';
                            $dataset[1]['itemtype'] = Computer::class;
                            $dataset[1]['fields'] = 'serial';
                            $dataset[2]['itemtype'] = Computer::class;
                            $dataset[2]['fields'] = 'serial';
                        } else {
                            continue;
                        }
                        $this->api->autoTestSearch($type['href'], $dataset);
                    }
                });
        });
    }

    public function testAutoCRUD()
    {
        $this->login();


        $this->api->call(new Request('GET', '/Setup'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertGreaterThanOrEqual(1, count($content));
                    $entity = $this->getTestRootEntity(true);
                    $slm = $this->createItem(SLM::class, ['name' => 'Test SLM for AutoSearch', 'entities_id' => $entity]);
                    $sla = $this->createItem('SLA', [
                        'name' => 'Test SLA for AutoCRUD',
                        'entities_id' => $entity,
                        'slms_id' => $slm->getID(),
                        'number_time' => 30,
                        'definition_time' => 'hour',
                    ]);
                    $ola = $this->createItem('OLA', [
                        'name' => 'Test OLA for AutoCRUD',
                        'entities_id' => $entity,
                        'slms_id' => $slm->getID(),
                        'number_time' => 30,
                        'definition_time' => 'hour',
                    ]);
                    foreach ($content as $type) {
                        if ($type['itemtype'] === 'CronTask' || $type['itemtype'] === 'QueuedWebhook') {
                            continue;
                        }
                        $create_params = [];
                        if ($type['itemtype'] === 'SLA' || $type['itemtype'] === 'OLA') {
                            $create_params['slm'] = $slm->getID();
                            $create_params['entity'] = $entity;
                            $create_params['time'] = 30;
                            $create_params['time_unit'] = 'hour';
                        } elseif ($type['itemtype'] === 'ManualLink') {
                            $create_params['itemtype'] = Computer::class;
                            $create_params['url'] = 'https://example.com';
                            $create_params['items_id'] = getItemByTypeName(Computer::class, '_test_pc01', true);
                        } elseif ($type['itemtype'] === 'SlaLevel') {
                            $create_params['execution_time'] = 45;
                            $create_params['sla'] = $sla->getID();
                            $create_params['entity'] = $entity;
                        } elseif ($type['itemtype'] === 'OlaLevel') {
                            $create_params['execution_time'] = 45;
                            $create_params['ola'] = $ola->getID();
                            $create_params['entity'] = $entity;
                        } elseif ($type['itemtype'] === 'FieldUnicity') {
                            $create_params['itemtype'] = Computer::class;
                            $create_params['fields'] = 'serial';
                        } elseif ($type['itemtype'] === 'MailCollector') {
                            $create_params['host'] = '{imap.example.com:993/imap/ssl/novalidate-cert}';
                        } elseif ($type['itemtype'] === 'AuthLdapReplicate') {
                            $create_params['host'] = 'ldap.example.com';
                        }
                        $this->api->autoTestCRUD($type['href'], $create_params);
                    }
                });
        });
    }

    public function testCRUDNoRights()
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $types_20 = SetupController::getSetupEndpointTypes20();
        $types_23 = SetupController::getSetupEndpointTypes23();

        $entity = $this->getTestRootEntity(true);
        $slm = $this->createItem(SLM::class, ['name' => 'Test SLM for AutoSearch', 'entities_id' => $entity]);
        $sla = $this->createItem('SLA', [
            'name' => 'Test SLA for AutoCRUD',
            'entities_id' => $entity,
            'slms_id' => $slm->getID(),
            'number_time' => 30,
            'definition_time' => 'hour',
        ]);
        $ola = $this->createItem('OLA', [
            'name' => 'Test OLA for AutoCRUD',
            'entities_id' => $entity,
            'slms_id' => $slm->getID(),
            'number_time' => 30,
            'definition_time' => 'hour',
        ]);

        foreach ([...$types_20, ...$types_23] as $type) {
            if ($type === 'QueuedWebhook') {
                continue;
            }
            $itemtype = $type;
            $create_request = new Request('POST', '/Setup/' . $type);
            $create_request->setParameter('name', 'testCRUDNoRights' . random_int(0, 10000));
            $create_request->setParameter('entity', getItemByTypeName('Entity', '_test_root_entity', true));
            if ($type === 'SLA' || $type === 'OLA') {
                $create_request->setParameter('slm', $slm->getID());
                $create_request->setParameter('time', 2);
                $create_request->setParameter('time_unit', 'hour');
            } elseif ($type === 'FieldUnicity') {
                $create_request->setParameter('itemtype', 'Computer');
                $create_request->setParameter('fields', 'serial');
            } elseif ($type === 'EmailCollector') {
                $itemtype = MailCollector::class;
                $create_request->setParameter('host', '{imap.example.com:993/imap/ssl/novalidate-cert}');
            } elseif ($type === 'EmailAuthServer') {
                $itemtype = AuthMail::class;
            } elseif ($type === 'LDAPDirectory') {
                $itemtype = AuthLDAP::class;
            } elseif ($type === 'LDAPDirectoryReplicate') {
                $itemtype = AuthLdapReplicate::class;
                $create_request->setParameter('ldap_directory', getItemByTypeName('AuthLDAP', '_local_ldap', true));
                $create_request->setParameter('host', 'ldap.example.com');
            } elseif ($type === 'ManualLink') {
                $create_request->setParameter('itemtype', Computer::class);
                $create_request->setParameter('url', 'https://example.com');
                $create_request->setParameter('items_id', getItemByTypeName(Computer::class, '_test_pc01', true));
            } elseif ($type === 'ExternalLink') {
                $itemtype = Link::class;
            } elseif ($type === 'SLALevel') {
                $create_request->setParameter('execution_time', 45);
                $create_request->setParameter('sla', $sla->getID());
                $create_request->setParameter('entity', $entity);
            } elseif ($type === 'OLALevel') {
                $create_request->setParameter('execution_time', 45);
                $create_request->setParameter('ola', $ola->getID());
                $create_request->setParameter('entity', $entity);
            }
            $new_location = null;
            $new_items_id = null;
            $this->login();
            $this->api->call($create_request, function ($call) use (&$new_location, &$new_items_id) {
                $call->response
                    ->isOK()
                    ->headers(function ($headers) use (&$new_location) {
                        $new_location = $headers['Location'];
                    })
                    ->jsonContent(function ($content) use (&$new_items_id) {
                        $new_items_id = $content['id'];
                    });
            });
            if (
                $type === 'LDAPDirectory'
                || $type === 'LDAPDirectoryReplicate'
                || $type === 'EmailAuthServer'
                || $type === 'FieldUnicity'
                || $type === 'EmailCollector'
                || $type === 'Webhook'
            ) {
                $this->api->autoTestCRUDNoRights(
                    endpoint: '/Setup/' . $type,
                    itemtype: $itemtype,
                    items_id: (int) $new_items_id,
                    deny_create: static function () use ($itemtype) {
                        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = ALLSTANDARDRIGHT & ~UPDATE;
                    },
                    deny_purge: static function () use ($itemtype) {
                        $_SESSION['glpiactiveprofile'][$itemtype::$rightname] = ALLSTANDARDRIGHT & ~UPDATE;
                    },
                );
            } elseif ($type === 'SLALevel' || $type === 'OLALevel') {
                $this->api->autoTestCRUDNoRights(
                    endpoint: '/Setup/' . $type,
                    itemtype: $itemtype,
                    items_id: (int) $new_items_id,
                    deny_create: static function () {
                        $_SESSION['glpiactiveprofile']['slm'] = ALLSTANDARDRIGHT & ~UPDATE;
                    },
                    deny_purge: static function () {
                        $_SESSION['glpiactiveprofile']['slm'] = ALLSTANDARDRIGHT & ~UPDATE;
                    },
                );
            } elseif ($type === 'ManualLink') {
                continue;
            } else {
                $this->api->autoTestCRUDNoRights(
                    endpoint: '/Setup/' . $type,
                    itemtype: $itemtype,
                    items_id: (int) $new_items_id,
                );
            }
        }
    }

    #[TestWith(['core', 'url_base', 'gopher://127.0.0.1:6379/_poc'])]
    #[TestWith(['CORE', 'url_base', 'gopher://127.0.0.1:6379/_poc'])] // matches the `core` rows in DB
    #[TestWith(['core', 'URL_BASE', 'gopher://127.0.0.1:6379/_poc'])] // matches the `url_base` row in DB
    #[TestWith(['core', 'pdffont', 'notafont'])]
    #[TestWith(['core', 'lock_lockprofile_id', '999999'])]
    #[TestWith(['core', 'lock_lockprofile_id', 'abc'])]
    #[TestWith(['core', 'lock_lockprofile_id', ''])]
    #[TestWith(['core', 'lock_lockprofile_id', '8abc'])]
    #[TestWith(['core', 'id', '1'])]
    #[TestWith(['core', 'context', 'core'])]
    #[TestWith(['core', 'config_context', 'plugin:tester'])]
    #[TestWith(['core', '_dbslave_status', '1'])]
    #[TestWith(['core', 'update', '1'])]
    #[TestWith(['core', 'planning_work_days', '5'])]
    #[TestWith(['core', 'planning_work_days', 5])]
    #[TestWith(['core', 'planning_work_days', null])]
    #[TestWith(['core', 'devices_in_menu', '"foo"'])]
    #[TestWith(['core', 'proxy_exclusions', 'foo'])]
    #[TestWith(['core', 'impact_enabled_itemtypes', 'null'])]
    #[TestWith(['core', 'url_base', ['foo']])]
    #[TestWith(['core', 'smtp_passwd', ['foo']])]
    #[TestWith(['core', 'proxy_passwd', ['foo']])]
    public function testUpdateCoreConfigRejectsInvalidValue(string $context, string $name, mixed $value): void
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $before = getAllDataFromTable(Config::getTable());

        $request = new Request('PATCH', "/Setup/Config/$context/$name");
        $request->setParameter('value', $value);
        $this->api->call($request, function ($call) {
            $call->response->status(fn($status) => $this->assertSame(400, $status));
        });

        $this->assertSame($before, getAllDataFromTable(Config::getTable()));
    }

    public function testUpdateCoreConfigErrorReasonIsNotHtmlEscaped(): void
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $request = new Request('PATCH', '/Setup/Config/core/pdffont');
        $request->setParameter('value', 'notafont');
        $this->api->call($request, function ($call) {
            $call->response
                ->status(fn($status) => $this->assertSame(400, $status))
                ->jsonContent(function ($content) {
                    $this->assertSame(
                        'Invalid parameter: pdffont. The following field has an incorrect value: "PDF export font".',
                        $content['additional_messages'][0]['message']
                    );
                });
        });
    }

    #[TestWith(['url_base', 'https://glpi.example.org/', 'https://glpi.example.org'])]
    #[TestWith(['devices_in_menu', '["Item_DeviceSimcard","Item_DeviceBattery"]', '["Item_DeviceSimcard","Item_DeviceBattery"]'])]
    #[TestWith(['planning_work_days', '[1,2,3]', '[1,2,3]'])]
    #[TestWith(['a_new_config', 'value', 'value'])]
    public function testUpdateCoreConfigStoresValidValue(string $name, string $value, string $expected): void
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $request = new Request('PATCH', "/Setup/Config/core/$name");
        $request->setParameter('value', $value);
        $this->api->call($request, function ($call) use ($expected) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($expected) {
                    $this->assertSame($expected, $content['value']);
                });
        });
        $this->assertSame($expected, Config::getConfigurationValue('core', $name));
    }

    #[TestWith(['smtp_passwd', ''])]
    #[TestWith(['smtp_passwd', '0'])]
    #[TestWith(['smtp_passwd', 'new secret'])]
    #[TestWith(['proxy_passwd', ''])]
    #[TestWith(['proxy_passwd', '0'])]
    #[TestWith(['proxy_passwd', 'new secret'])]
    public function testUpdateCoreConfigPassword(string $name, string $value): void
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        Config::setConfigurationValues('core', [$name => 'secret']);

        $request = new Request('PATCH', "/Setup/Config/core/$name");
        $request->setParameter('value', $value);
        $this->api->call($request, function ($call) {
            $call->response->status(fn($status) => $this->assertSame(204, $status));
        });
        $this->assertSame($value, (new GLPIKey())->decrypt(Config::getConfigurationValue('core', $name)));
    }

    #[TestWith(['text/csv'])]
    #[TestWith(['application/xml'])]
    public function testUpdateCoreConfigErrorStatusIsKeptWhenFormatted(string $accept): void
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());

        $request = new Request('PATCH', '/Setup/Config/core/url_base', ['Accept' => $accept]);
        $request->setParameter('value', 'gopher://127.0.0.1:6379/_poc');
        $this->api->call($request, function ($call) use ($accept) {
            $call->response
                ->status(fn($status) => $this->assertSame(400, $status))
                ->headers(fn($headers) => $this->assertSame($accept, $headers['Content-Type']));
        });
    }

    #[TestWith(['2fa_enforced', 1])]
    #[TestWith(['2fa_grace_days', 5])]
    public function testUpdateCoreConfigWithSame2FAValueKeepsGraceStartDate(string $name, int $value): void
    {
        global $CFG_GLPI;

        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        $values = [
            '2fa_enforced'         => '1',
            '2fa_grace_days'       => '5',
            '2fa_grace_date_start' => '2020-01-01 00:00:00',
        ];
        Config::setConfigurationValues('core', $values);
        $CFG_GLPI = array_merge($CFG_GLPI, $values);

        $request = new Request('PATCH', "/Setup/Config/core/$name");
        $request->setParameter('value', $value);
        $this->api->call($request, fn($call) => $call->response->isOK());

        $this->assertSame('2020-01-01 00:00:00', Config::getConfigurationValue('core', '2fa_grace_date_start'));
    }

    #[TestWith([MAIL_SMTPOAUTH, '1'])]
    #[TestWith([MAIL_SMTP, '0'])]
    public function testDisableSmtpCertificateCheck(int $smtp_mode, string $expected): void
    {
        global $CFG_GLPI;

        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        $values = [
            'smtp_mode'              => (string) $smtp_mode,
            'smtp_check_certificate' => '1',
        ];
        Config::setConfigurationValues('core', $values);
        $CFG_GLPI = array_merge($CFG_GLPI, $values);

        $request = new Request('PATCH', '/Setup/Config/core/smtp_check_certificate');
        $request->setParameter('value', '0');
        $this->api->call($request, fn($call) => $call->response->isOK());

        $this->assertSame($expected, (string) Config::getConfigurationValue('core', 'smtp_check_certificate'));
    }

    public function testCRUDConfigValues()
    {
        $this->loginWeb();

        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        // Can get a config value
        $this->api->call(new Request('GET', '/Setup/Config/core/priority_1'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertEquals('priority_1', $content['name']);
                    $this->assertEquals('core', $content['context']);
                    $this->assertEquals('#fff2f2', $content['value']);
                });
        });

        // Get an undisclosable config value
        Config::setConfigurationValues('core', ['smtp_passwd' => 'test']);
        $this->api->call(new Request('GET', '/Setup/Config/core/smtp_passwd'), function ($call) {
            $call->response->isAccessDenied();
        });

        // Not existing config value
        $this->api->call(new Request('GET', '/Setup/Config/core/notrealconfig'), function ($call) {
            $call->response->isNotFoundError();
        });

        // Can update a config value
        $request = new Request('PATCH', '/Setup/Config/core/priority_1');
        $request->setParameter('value', '#ffffff');
        $this->api->call($request, function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertEquals('priority_1', $content['name']);
                    $this->assertEquals('core', $content['context']);
                    $this->assertEquals('#ffffff', $content['value']);
                });
        });
        $this->api->call(new Request('GET', '/Setup/Config/core/priority_1'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertEquals('priority_1', $content['name']);
                    $this->assertEquals('core', $content['context']);
                    $this->assertEquals('#ffffff', $content['value']);
                });
        });

        // Can update an undisclosable config value
        $request = new Request('PATCH', '/Setup/Config/core/smtp_passwd');
        $request->setParameter('value', 'newtest');
        $this->api->call($request, function ($call) {
            $call->response->status(static fn($status) => $status === 204);
        });

        // Can delete a config value
        $this->api->call(new Request('DELETE', '/Setup/Config/core/priority_1'), function ($call) {
            $call->response->status(static fn($status) => $status === 204);
        });
        $this->api->call(new Request('GET', '/Setup/Config/core/priority_1'), function ($call) {
            $call->response->isNotFoundError();
        });

        // Can delete an undisclosable config value
        $this->api->call(new Request('DELETE', '/Setup/Config/core/smtp_passwd'), function ($call) {
            $call->response->status(static fn($status) => $status === 204);
        });

        // Can get a config value using GraphQL
        $this->graphql->call('query { Config(filter: "context==core;name==priority_2") { context, name, value } }', function ($call) {
            $call->response
                ->isOK()
                ->data('Config', function ($config) {
                    $this->assertCount(1, $config);
                    $this->assertEquals('core', $config[0]['context']);
                    $this->assertEquals('priority_2', $config[0]['name']);
                    $this->assertEquals('#ffe0e0', $config[0]['value']);
                });
        });

        // Cannot get an undisclosable config value using GraphQL
        $this->graphql->call('query { Config(filter: "context==core;name==smtp_passwd") { context, name, value } }', function ($call) {
            $call->response
                ->isOK()
                ->data('Config', function ($config) {
                    $this->assertEmpty($config);
                });
        });

        // Can search config values
        $request = new Request('GET', '/Setup/Config');
        $request->setParameter('filter', 'name==priority_2');
        $this->api->call($request, function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertCount(1, $content);
                    $config = $content[0];
                    $this->assertEquals('core', $config['context']);
                    $this->assertEquals('priority_2', $config['name']);
                    $this->assertEquals('#ffe0e0', $config['value']);
                });
        });

        // Cannot search undisclosable config values
        $request = new Request('GET', '/Setup/Config');
        $request->setParameter('filter', 'name==smtp_passwd');
        $this->api->call($request, function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertEmpty($content);
                });
        });
    }

    public function testConfigNotIn2_0()
    {
        $this->login();

        $v2_api = $this->api->withVersion('2.0.0');
        $v2_api->call(new Request('GET', '/Setup/Config/core/test'), function ($call) {
            $call->response->isNotFoundError();
        });
        $v2_api->call(new Request('PATCH', '/Setup/Config/core/test'), function ($call) {
            $call->response->isNotFoundError();
        });
        $v2_api->call(new Request('DELETE', '/Setup/Config/core/test'), function ($call) {
            $call->response->isNotFoundError();
        });

        $this->graphql->withVersion('2.0.0')->call('query { Config(filter: "context==core;name==test") { context, name, value } }', function ($call) {
            $call->response
                ->isCompletelyError()
                ->hasErrorWithMessage('Cannot query field "Config" on type "Query".');
        });
    }

    private function createQueuedWebhook()
    {
        $webhook = $this->createItem('Webhook', [
            'name' => 'Test Queued Webhook',
            'url' => 'https://example.com',
            'http_method' => 'POST',
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $queued_webhook = $this->createItem('QueuedWebhook', [
            'webhooks_id' => $webhook->getID(),
            'url' => 'https://example.com',
            'http_method' => 'POST',
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->assertEquals($webhook->getID(), $queued_webhook->fields['webhooks_id']);
        $this->assertEquals('https://example.com', $queued_webhook->fields['url']);
        return $queued_webhook;
    }

    public function testCRUDQueuedWebhook()
    {
        $this->login();
        $queued_webhook = $this->createQueuedWebhook();

        $this->api->call(new Request('GET', '/Setup/QueuedWebhook/' . $queued_webhook->getID()), function ($call) use ($queued_webhook) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($queued_webhook) {
                    $this->assertEquals($queued_webhook->getID(), $content['id']);
                    $this->assertEquals('https://example.com', $content['url']);
                    $this->assertEquals('POST', $content['http_method']);
                });
        });

        $this->api->call(new Request('DELETE', '/Setup/QueuedWebhook/' . $queued_webhook->getID()), function ($call) {
            $call->response->isOK();
        });

        $this->api->call(new Request('GET', '/Setup/QueuedWebhook/' . $queued_webhook->getID()), function ($call) use ($queued_webhook) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($queued_webhook) {
                    $this->assertTrue($content['is_deleted']);
                });
        });

        $force_delete_request = new Request('DELETE', '/Setup/QueuedWebhook/' . $queued_webhook->getID());
        $force_delete_request->setParameter('force', true);
        $this->api->call($force_delete_request, function ($call) {
            $call->response->isOK();
        });

        $this->api->call(new Request('GET', '/Setup/QueuedWebhook/' . $queued_webhook->getID()), function ($call) {
            $call->response->isNotFoundError();
        });
    }

    public function testCRUDNotImportedEmails()
    {
        $not_imported_id = $this->createItem(NotImportedEmail::class, [
            'from' => 'sender@example.com',
            'to' => 'helpdesk@example.com',
            'subject' => 'Test email',
            'messageid' => '8f9510c1-0f31-450d-8082-71f22e2ac58f@exmaple.com',
            'reason' => NotImportedEmail::USER_UNKNOWN,
        ])->getID();

        // search, get, delete only

        $this->login();
        $this->api->call(new Request('GET', '/Setup/NotImportedEmail'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $found = false;
                    foreach ($content as $email) {
                        if ($email['messageid'] === '8f9510c1-0f31-450d-8082-71f22e2ac58f@exmaple.com') {
                            $found = true;
                            $this->assertEquals('sender@example.com', $email['from']);
                            $this->assertEquals('helpdesk@example.com', $email['to']);
                            $this->assertEquals('Test email', $email['subject']);
                            $this->assertEquals(NotImportedEmail::USER_UNKNOWN, $email['reason']);
                            break;
                        }
                    }
                    $this->assertTrue($found);
                });
        });

        $this->api->call(new Request('GET', "/Setup/NotImportedEmail/{$not_imported_id}"), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($email) {
                    $this->assertEquals('8f9510c1-0f31-450d-8082-71f22e2ac58f@exmaple.com', $email['messageid']);
                    $this->assertEquals('helpdesk@example.com', $email['to']);
                    $this->assertEquals('Test email', $email['subject']);
                    $this->assertEquals(NotImportedEmail::USER_UNKNOWN, $email['reason']);
                });
        });

        $this->api->call(new Request('DELETE', "/Setup/NotImportedEmail/{$not_imported_id}"), function ($call) {
            $call->response->isOK();
        });
        $this->api->call(new Request('GET', "/Setup/NotImportedEmail/{$not_imported_id}"), function ($call) {
            $call->response->isNotFoundError();
        });
    }

    public function testCRUDNoRightsQueuedWebhook()
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        $queued_webhook = $this->createQueuedWebhook();

        $_SESSION['glpiactiveprofile'][QueuedWebhook::$rightname] = ALLSTANDARDRIGHT & ~READ;

        $this->api->call(new Request('GET', '/Setup/QueuedWebhook/' . $queued_webhook->getID()), function ($call) {
            $call->response->isAccessDenied();
        });

        $_SESSION['glpiactiveprofile'][QueuedWebhook::$rightname] = ALLSTANDARDRIGHT & ~UPDATE;

        $this->api->call(new Request('DELETE', '/Setup/QueuedWebhook/' . $queued_webhook->getID()), function ($call) {
            $call->response->isAccessDenied();
        });
    }

    public function testCRUDNotImportedEmailsNoRights()
    {
        $not_imported_id = $this->createItem(NotImportedEmail::class, [
            'from' => 'sender@example.com',
            'to' => 'helpdesk@example.com',
            'subject' => 'Test email',
            'messageid' => '8f9510c1-0f31-450d-8082-71f22e2ac58f@exmaple.com',
            'reason' => NotImportedEmail::USER_UNKNOWN,
        ])->getID();

        $this->api->autoTestCRUDNoRights(
            endpoint: '/Setup/NotImportedEmail',
            itemtype: NotImportedEmail::class,
            items_id: $not_imported_id,
            deny_purge: static function () {
                $_SESSION['glpiactiveprofile'][NotImportedEmail::$rightname] = ALLSTANDARDRIGHT & ~UPDATE;
            },
            create_params: [
                'from' => 'sender2@example.com',
                'to' => 'helpdesk@example.com',
                'subject' => 'Test email',
                'messageid' => 'c9b53a8a-a460-4b4a-98ad-02fd548e3c25@exmaple.com',
                'reason' => NotImportedEmail::USER_UNKNOWN,
            ],
            extra_options: ['skip_create_test' => true, 'skip_update_test' => true],
        );
    }
}
