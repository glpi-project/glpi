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
use Glpi\Http\Request;
use Glpi\Tests\HLAPITestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Stat;

class ReportControllerTest extends HLAPITestCase
{
    #[TestWith(['/Assistance/Stat', null])]
    #[TestWith(['/Assistance/Stat/Ticket/Global', null])]
    #[TestWith(['/Assistance/Stat/Ticket/Characteristics', 'user'])]
    #[TestWith(['/Assistance/Stat/Ticket/Characteristics/Export', 'user'])]
    #[TestWith(['/Assistance/Stat/Ticket/Asset', null])]
    #[TestWith(['/Assistance/Stat/Ticket/Asset/Export', null])]
    #[TestWith(['/Assistance/Stat/Ticket/AssetCharacteristics', 'ComputerType'])]
    #[TestWith(['/Assistance/Stat/Ticket/AssetCharacteristics/Export', 'ComputerType'])]
    public function testStatRoutesRequireStatisticRight(string $path, ?string $field): void
    {
        // --- arrange ---
        $this->loginWeb();
        $_SESSION['glpiactiveprofile'][Stat::$rightname] = 0;
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        // export routes need an output format; on the other routes it would make the result formatter rewrite the response
        $headers = str_ends_with($path, '/Export') ? ['Accept' => 'text/csv'] : [];
        $request = new Request('GET', $path, $headers);
        if ($field !== null) {
            // "field" is a required parameter: without it the router answers 400 before reaching the right check
            $request->setParameter('field', $field);
        }

        // --- act + assert ---
        $this->api->call($request, function ($call) {
            $call->response->isAccessDenied();
        });
    }

    #[TestWith(['/Assistance/Stat/Ticket/Characteristics', 'OAuthClient'])]
    #[TestWith(['/Assistance/Stat/Ticket/Characteristics', 'KnowbaseItem'])]
    #[TestWith(['/Assistance/Stat/Ticket/Characteristics', 'ComputerType'])]
    #[TestWith(['/Assistance/Stat/Change/Characteristics', 'requesttypes_id'])]
    #[TestWith(['/Assistance/Stat/Ticket/Characteristics/Export', 'OAuthClient'])]
    #[TestWith(['/Assistance/Stat/Ticket/AssetCharacteristics', 'User'])]
    #[TestWith(['/Assistance/Stat/Ticket/AssetCharacteristics', 'user'])]
    #[TestWith(['/Assistance/Stat/Ticket/AssetCharacteristics/Export', 'OAuthClient'])]
    public function testStatRoutesRejectUnknownField(string $path, string $field): void
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        $headers = str_ends_with($path, '/Export') ? ['Accept' => 'text/csv'] : [];
        $request = new Request('GET', $path, $headers);
        $request->setParameter('field', $field);

        $this->api->call($request, function ($call) {
            $call->response
                ->status(fn($status) => $this->assertEquals(400, $status))
                ->jsonContent(function ($content) {
                    $this->assertSame('ERROR_INVALID_PARAMETER', $content['status']);
                    $this->assertSame('Invalid input parameters', $content['title']);
                    $this->assertSame(['field'], array_keys($content['detail']));
                    $this->assertCount(1, $content['detail']['field']);
                    $error = $content['detail']['field'][0];
                    $this->assertSame('enum', $error['error']);
                    $this->assertNotEmpty($error['enum']);
                    $this->assertSame('This field must be one of: ' . implode(', ', $error['enum']), $error['message']);
                });
        });
    }

    #[TestWith(['/Assistance/Stat/Ticket/Characteristics', 'requesttypes_id'])]
    #[TestWith(['/Assistance/Stat/Ticket/Characteristics/Export', 'user'])]
    #[TestWith(['/Assistance/Stat/Ticket/AssetCharacteristics', 'DeviceProcessor'])]
    #[TestWith(['/Assistance/Stat/Ticket/AssetCharacteristics/Export', 'ComputerType'])]
    public function testStatRoutesAcceptListedField(string $path, string $field): void
    {
        $this->loginWeb();
        $this->api->getRouter()->registerAuthMiddleware(new InternalAuthMiddleware());
        $headers = str_ends_with($path, '/Export') ? ['Accept' => 'text/csv'] : [];
        $request = new Request('GET', $path, $headers);
        $request->setParameter('field', $field);

        $this->api->call($request, function ($call) {
            $call->response->isOK();
        });
    }

    public function testListStatisticReports()
    {
        $this->login();

        $this->api->call(new Request('GET', '/Assistance/Stat'), function ($call) {
            $call->response
                ->isOK()
                ->matchesSchema('StatReport[]')
                ->jsonContent(function ($content) {
                    $this->assertGreaterThan(7, count($content));
                    $tested = 0;
                    foreach ($content as $report) {
                        if (in_array($report['report_type'], ['Global', 'Asset'], true) && in_array($report['assistance_type'], ['Ticket', 'Change', 'Problem'], true)) {
                            $this->assertEmpty($report['report_group_fields']);
                            $tested++;
                        } elseif ($report['report_type'] === 'Characteristics' && in_array($report['assistance_type'], ['Ticket', 'Change', 'Problem'], true)) {
                            $this->assertCount(17, array_intersect(array_keys($report['report_group_fields']), [
                                'user', 'users_id_recipient', 'group', 'group_tree', 'usertitles_id',
                                'usercategories_id', 'itilcategories_id', 'itilcategories_tree', 'urgency', 'impact',
                                'priority', 'solutiontypes_id', 'technician', 'technician_followup', 'groups_id_assign',
                                'groups_tree_assign', 'suppliers_id_assign',
                            ]));
                            $ticket_only_fields = ['type', 'requesttypes_id', 'locations_id', 'locations_tree'];
                            $this->assertSame(
                                $report['assistance_type'] === 'Ticket' ? $ticket_only_fields : [],
                                array_values(array_intersect($ticket_only_fields, array_keys($report['report_group_fields'])))
                            );
                            $tested++;
                        } elseif ($report['report_type'] === 'AssetCharacteristics' && in_array($report['assistance_type'], ['Ticket', 'Change', 'Problem'], true)) {
                            $this->assertCount(22, array_intersect(array_keys($report['report_group_fields']), [
                                'ComputerType', 'ComputerModel', 'OperatingSystem', 'Location', 'DeviceBattery',
                                'DeviceCamera', 'DeviceCase', 'DeviceControl', 'DeviceDrive', 'DeviceFirmware',
                                'DeviceGeneric', 'DeviceGraphicCard', 'DeviceHardDrive', 'DeviceMemory', 'DeviceNetworkCard',
                                'DevicePci', 'DevicePowerSupply', 'DeviceProcessor', 'DeviceSensor', 'DeviceSimcard',
                                'DeviceSoundCard', 'DeviceMotherboard',
                            ]));
                            $tested++;
                        }
                    }
                    $this->assertEquals(12, $tested);
                });
        });
    }

    public function testGetITILGlobalStats()
    {
        $this->login();
        $itil_types = ['Ticket', 'Change', 'Problem'];
        foreach ($itil_types as $itil_type) {
            $this->api->call(new Request('GET', "/Assistance/Stat/$itil_type/Global"), function ($call) {
                $call->response
                    ->isOK()
                    ->matchesSchema('GlobalStats');
            });
        }
    }

    public function testGetITILStats()
    {
        $this->login();
        $itil_types = ['Ticket', 'Change', 'Problem'];
        foreach ($itil_types as $itil_type) {
            $this->api->call(new Request('GET', "/Assistance/Stat/$itil_type/Characteristics"), function ($call) {
                $call->response
                    ->status(fn($status) => $status === 400)
                    ->jsonContent(fn($content) => $this->assertEquals([
                        'status' => 'ERROR_INVALID_PARAMETER',
                        'title' => 'One or more parameters are invalid',
                        'detail' => null,
                        'additional_messages' => [
                            [
                                'priority' => 'error',
                                'message' => 'Missing parameter: field',
                            ],
                        ],
                    ], $content));
            });
            $request = new Request('GET', "/Assistance/Stat/$itil_type/Characteristics");
            $request->setParameter('field', 'user');
            $this->api->call($request, function ($call) {
                $call->response
                    ->isOK()
                    ->matchesSchema('ITILStats[]');
            });
        }
    }

    public function testGetAssetStats()
    {
        $this->login();
        $itil_types = ['Ticket', 'Change', 'Problem'];
        foreach ($itil_types as $itil_type) {
            $this->api->call(new Request('GET', "/Assistance/Stat/$itil_type/Asset"), function ($call) {
                $call->response
                    ->isOK()
                    ->matchesSchema('AssetStats[]');
            });
        }
    }

    public function testGetAssetCharacteristicsStats()
    {
        $this->login();
        $itil_types = ['Ticket', 'Change', 'Problem'];
        foreach ($itil_types as $itil_type) {
            $this->api->call(new Request('GET', "/Assistance/Stat/$itil_type/AssetCharacteristics"), function ($call) {
                $call->response
                    ->status(fn($status) => $status === 400)
                    ->jsonContent(fn($content) => $this->assertEquals([
                        'status' => 'ERROR_INVALID_PARAMETER',
                        'title' => 'One or more parameters are invalid',
                        'detail' => null,
                        'additional_messages' => [
                            [
                                'priority' => 'error',
                                'message' => 'Missing parameter: field',
                            ],
                        ],
                    ], $content));
            });
            $request = new Request('GET', "/Assistance/Stat/$itil_type/AssetCharacteristics");
            $request->setParameter('field', 'ComputerType');
            $this->api->call($request, function ($call) {
                $call->response
                    ->isOK()
                    ->matchesSchema('AssetCharacteristicsStats[]');
            });
        }
    }
}
