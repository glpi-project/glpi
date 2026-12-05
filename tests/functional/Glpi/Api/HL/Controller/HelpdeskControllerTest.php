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

namespace tests\units\Glpi\Api\HL\Controller;

use Glpi\Http\Request;
use Glpi\Tests\HLAPITestCase;

class HelpdeskControllerTest extends HLAPITestCase
{
    public function testGetMyServiceCatalogInfo(): void
    {
        $this->login();
        $this->api->call(new Request('GET', '/Helpdesk/TilesInfo/My'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertEquals('How can we help you?', $content['helpdesk_home_title']);
                    $this->assertTrue($content['helpdesk_home_search_enabled']);
                    $this->assertGreaterThanOrEqual(2, count(array_filter($content['tiles'], static fn($t) => $t['_tile_type'] === 'FormTile')));
                    $this->assertGreaterThanOrEqual(4, count(array_filter($content['tiles'], static fn($t) => $t['_tile_type'] === 'GLPIPageTile')));
                });
        });
    }

    public function testGraphQLFormTileLoadsFullForm(): void
    {
        $graphql = <<<GRAPHQL
            query {
                HelpdeskTilesInfo {
                    tiles {
                        ... on FormTile {
                            _tile_type
                            form { id name is_active entity { id } sections { id questions { id } } }
                        }
                    }
                }
            }
GRAPHQL;
        $this->login();
        $this->graphql->call($graphql, function ($call) {
            $call->response
                ->isOK()
                ->data('HelpdeskTilesInfo', function ($tiles_info) {
                    $this->assertArrayHasKey('tiles', $tiles_info);
                    $form_tiles = array_filter($tiles_info['tiles'], static fn($t) => ($t['_tile_type'] ?? null) === 'FormTile');
                    $this->assertNotEmpty($form_tiles);
                    foreach ($form_tiles as $tile) {
                        // Properties beyond id/name must be loaded, not null
                        $this->assertIsInt($tile['form']['id']);
                        $this->assertIsBool($tile['form']['is_active']);
                        $this->assertIsArray($tile['form']['entity']);
                        $this->assertIsArray($tile['form']['sections']);
                    }
                });
        });
    }
}
