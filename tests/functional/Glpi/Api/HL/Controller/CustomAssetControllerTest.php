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

use Glpi\Api\HL\Controller\CustomAssetController;
use Glpi\Asset\AssetDefinitionManager;
use Glpi\CustomAsset\Test01Asset;
use Glpi\Http\Request;
use Glpi\Tests\HLAPITestCase;
use Group;
use Group_Item;
use PHPUnit\Framework\Attributes\DataProvider;

class CustomAssetControllerTest extends HLAPITestCase
{
    public function testGetAssetTypes(): void
    {
        $this->assertNotEmpty(CustomAssetController::getCustomAssetTypes());
    }

    public function testIndex(): void
    {
        $definitions = AssetDefinitionManager::getInstance()->getDefinitions();
        $this->assertNotEmpty($definitions);
        $types = array_map(static fn($d) => $d->fields['system_name'], $definitions);

        $this->login();
        $this->api->call(new Request('GET', '/Assets/Custom'), function ($call) use ($types) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($types) {
                    $this->assertGreaterThanOrEqual(count($types), count($content));
                    foreach ($content as $asset) {
                        $this->assertNotEmpty($asset['itemtype']);
                        $this->assertNotEmpty($asset['name']);
                        $this->assertEquals('/Assets/Custom/' . $asset['itemtype'], $asset['href']);
                    }
                });
        });
    }

    public static function searchProvider()
    {
        return [
            ['schema' => 'Test01', 'filters' => [], 'expected' => ['count' => ['>=', 2]]],
            ['schema' => 'Test01', 'filters' => ['name==Test0'], 'expected' => ['count' => ['=', 0]]],
            ['schema' => 'Test01', 'filters' => ['name==TestA'], 'expected' => ['count' => ['=', 1]]],
            ['schema' => 'Test01', 'filters' => ['name=like=Test*'], 'expected' => ['count' => ['>=', 2]]],
            ['schema' => 'Test01', 'filters' => ['custom_fields.teststring=="Test String A"'], 'expected' => ['count' => ['=', 1]]],
        ];
    }

    #[DataProvider('searchProvider')]
    public function testSearch(string $schema, array $filters, array $expected): void
    {
        $this->login();
        $request = new Request('GET', '/Assets/Custom/' . $schema);
        $request->setParameter('filter', $filters);
        $this->api->call($request, function ($call) use ($expected) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($expected) {
                    $this->checkSimpleContentExpect($content, $expected);
                });
        });
    }

    public static function computedFieldFilterProvider(): array
    {
        return [
            // Two computed comparisons joined by OR.
            ['custom_fields.teststring=="Test String A",custom_fields.teststring=="Test String B"', 2],
            // Two computed comparisons joined by AND.
            ['custom_fields.teststring=like=*String*;custom_fields.teststring!="Test String B"', 1],
            // A single computed comparison wrapped in a group.
            ['(custom_fields.teststring=="Test String A")', 1],
            // A regular field OR a computed field (cannot be expressed by splitting WHERE/HAVING).
            ['name=="TestB",custom_fields.teststring=="Test String A"', 2],
            // A regular field AND a computed field.
            ['name=="TestA";custom_fields.teststring=="Test String A"', 1],
        ];
    }

    #[DataProvider('computedFieldFilterProvider')]
    public function testComputedFieldFilters(string $filter, int $expected_count): void
    {
        $this->login();
        $request = new Request('GET', '/Assets/Custom/Test01');
        $request->setParameter('filter', $filter);
        $this->api->call($request, function ($call) use ($expected_count) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($expected_count) {
                    $this->assertCount($expected_count, $content);
                });
        });
    }

    public static function computedAndMultiGroupFilterProvider(): array
    {
        return [
            ['group.name=="_test_group_2";custom_fields.teststring=="Test String A"', 1],
            ['group.name=="_test_group_3";custom_fields.teststring=="Test String A"', 0],
            ['group.name=="_test_group_2",custom_fields.teststring=="Test String B"', 2],
        ];
    }

    #[DataProvider('computedAndMultiGroupFilterProvider')]
    public function testComputedAndMultiGroupFilters(string $filter, int $expected_count): void
    {
        global $DB;

        $asset_id = getItemByTypeName(Test01Asset::class, 'TestA', true);
        $DB->delete(Group_Item::getTable(), [
            'itemtype' => Test01Asset::class,
            'items_id' => $asset_id,
        ]);
        foreach (['_test_group_1', '_test_group_2'] as $group_name) {
            $DB->insert(Group_Item::getTable(), [
                'itemtype' => Test01Asset::class,
                'items_id' => $asset_id,
                'groups_id' => getItemByTypeName(Group::class, $group_name, true),
                'type' => Group_Item::GROUP_TYPE_NORMAL,
            ]);
        }

        $this->login();
        $request = new Request('GET', '/Assets/Custom/Test01');
        $request->setParameter('filter', $filter);
        $this->api->call($request, function ($call) use ($expected_count, $asset_id) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($expected_count, $asset_id) {
                    $this->assertCount($expected_count, $content);
                    if ($expected_count > 0) {
                        $assets = array_column($content, null, 'id');
                        $this->assertArrayHasKey($asset_id, $assets);
                        $this->assertEqualsCanonicalizing(
                            ['_test_group_1', '_test_group_2'],
                            array_column($assets[$asset_id]['group'], 'name')
                        );
                    }
                });
        });
    }

    public function testCRUD(): void
    {
        $this->api->autoTestCRUD('/Assets/Custom/Test01', [
            'custom_fields' => [
                'teststring' => 'Test String A',
                'customtagmulti' => null,
                'customtagsingle' => null,
                'testboolean' => null,
            ],
        ]);
    }

    public function testCRUDNoRights()
    {
        $this->api->autoTestCRUDNoRights(
            endpoint: '/Assets/Custom/Test01',
            itemtype: 'Glpi\\CustomAsset\\Test01Asset',
            items_id: getItemByTypeName('Glpi\\CustomAsset\\Test01Asset', 'TestA', true)
        );
    }

    public function testAssignableRights()
    {
        $this->api->autoTestAssignableItemRights('/Assets/Custom/Test01', 'Glpi\\CustomAsset\\Test01Asset');
    }

    public function testAssetModelAndTypeProperties()
    {
        $this->login();

        $asset_1 = getItemByTypeName('Glpi\\CustomAsset\\Test01Asset', 'TestB', true);
        $model_1 = getItemByTypeName('Glpi\\CustomAsset\\Test01AssetModel', 'Test01Model01', true);
        $type_1 = getItemByTypeName('Glpi\\CustomAsset\\Test01AssetType', 'Test01Type01', true);

        $this->api->call(new Request('GET', '/Assets/Custom/Test01/' . $asset_1), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertNull($content['model']);
                    $this->assertNull($content['type']);
                });
        });

        $request = new Request('PATCH', '/Assets/Custom/Test01/' . $asset_1);
        $request->setParameter('model', $model_1);
        $request->setParameter('type', $type_1);
        $this->api->call($request, function ($call) {
            $call->response->isOK();
        });
        $this->api->call(new Request('GET', '/Assets/Custom/Test01/' . $asset_1), function ($call) use ($model_1, $type_1) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) use ($model_1, $type_1) {
                    $this->assertEquals($model_1, $content['model']['id']);
                    $this->assertEquals($type_1, $content['type']['id']);
                });
        });
    }

    public function testModelsAndTypesDiscriminated()
    {
        $this->login();

        $this->api->call(new Request('GET', '/Assets/Custom/Test01Model'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertCount(1, $content);
                    $this->assertEquals('Test01Model01', $content[0]['name']);
                });
        });
        $this->api->call(new Request('GET', '/Assets/Custom/Test02Model'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertCount(1, $content);
                    $this->assertEquals('Test02Model01', $content[0]['name']);
                });
        });

        $this->api->call(new Request('GET', '/Assets/Custom/Test01Type'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertCount(1, $content);
                    $this->assertEquals('Test01Type01', $content[0]['name']);
                });
        });
        $this->api->call(new Request('GET', '/Assets/Custom/Test02Type'), function ($call) {
            $call->response
                ->isOK()
                ->jsonContent(function ($content) {
                    $this->assertCount(1, $content);
                    $this->assertEquals('Test02Type01', $content[0]['name']);
                });
        });
    }
}
