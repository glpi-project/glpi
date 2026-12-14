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
use Glpi\Asset\AssetDefinition;
use Glpi\Asset\AssetDefinitionManager;
use Glpi\Asset\CustomFieldDefinition;
use Glpi\Asset\CustomFieldType\StringType;
use Glpi\Http\Request;
use Glpi\Tests\HLAPITestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Profile;

use function Safe\json_encode;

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

    public function testHiddenFieldsAreNotDisclosed(): void
    {
        $this->login();
        $profile_id = getItemByTypeName(Profile::class, 'Super-Admin', true);

        $definition = $this->initAssetDefinition();
        $this->createItem(CustomFieldDefinition::class, [
            'assets_assetdefinitions_id' => $definition->getID(),
            'system_name' => 'secret',
            'label' => 'Secret',
            'type' => StringType::class,
            'default_value' => '',
            'field_options' => ['hidden' => [$profile_id]],
        ]);
        $this->createItem(CustomFieldDefinition::class, [
            'assets_assetdefinitions_id' => $definition->getID(),
            'system_name' => 'visible',
            'label' => 'Visible',
            'type' => StringType::class,
            'default_value' => '',
        ]);
        $this->updateItem(
            AssetDefinition::class,
            $definition->getID(),
            [
                'fields_display' => ['name', 'comment'],
                'field_options' => [
                    'name' => ['hidden' => [$profile_id]],
                    'comment' => ['hidden' => [$profile_id]],
                ],
            ],
            ['fields_display', 'field_options']
        );
        $definition->getFromDB($definition->getID());
        $asset = $this->createItem($definition->getAssetClassName(), [
            'name' => 'LEAKNAME-001',
            'comment' => 'LEAKCOMMENT-001',
            'serial' => 'public-serial',
            'custom_secret' => 'LEAKSECRET-VALUE',
            'custom_visible' => 'public-value',
            'entities_id' => $this->getTestRootEntity(true),
        ], ['custom_secret', 'custom_visible']);
        $system_name = $definition->fields['system_name'];

        $check_asset = function (array $content) use ($asset): void {
            $this->assertSame($asset->getID(), $content['id']);
            $this->assertSame('public-serial', $content['serial']);
            $this->assertSame('public-value', $content['custom_fields']['visible']);
            $this->assertArrayNotHasKey('name', $content);
            $this->assertArrayNotHasKey('comment', $content);
            $this->assertArrayNotHasKey('secret', $content['custom_fields']);
            $this->assertStringNotContainsString('LEAK', json_encode($content));
        };

        $this->api->call(
            new Request('GET', '/Assets/Custom/' . $system_name . '/' . $asset->getID()),
            function ($call) use ($check_asset) {
                $call->response->isOK()->jsonContent($check_asset);
            }
        );
        $this->api->call(
            new Request('GET', '/Assets/Custom/' . $system_name),
            function ($call) use ($check_asset) {
                $call->response->isOK()->jsonContent(function ($content) use ($check_asset) {
                    $this->assertCount(1, $content);
                    $check_asset($content[0]);
                });
            }
        );

        // GraphQL uses the same schemas
        $this->graphql->call('query { CustomAsset_' . $system_name . ' { id serial } }', function ($call) use ($asset, $system_name) {
            $call->response->isOK()->data('CustomAsset_' . $system_name, function ($data) use ($asset) {
                $this->assertSame($asset->getID(), $data[0]['id']);
            });
        });
        // The hidden properties do not exist in the schema
        foreach (['name', 'comment', 'custom_fields { secret }'] as $hidden_property) {
            $this->graphql->call('query { CustomAsset_' . $system_name . ' { id ' . $hidden_property . ' } }', function ($call) {
                $call->response->isCompletelyError();
            });
        }

        // Hidden properties can not be used to filter the results: the filters are ignored, whatever the value
        $get_ids = function (string $filter) use ($system_name): array {
            $ids = [];
            $request = new Request('GET', '/Assets/Custom/' . $system_name);
            $request->setParameter('filter', [$filter]);
            $this->api->call($request, function ($call) use (&$ids) {
                $call->response->isOK()->jsonContent(function ($content) use (&$ids) {
                    $ids = array_column($content, 'id');
                });
            });
            return $ids;
        };
        $this->assertSame([$asset->getID()], $get_ids('serial==public-serial'));
        $this->assertSame([], $get_ids('serial==not-the-serial'));
        foreach (['name', 'comment', 'custom_fields.secret'] as $property) {
            $this->assertSame([$asset->getID()], $get_ids($property . '==LEAKVALUE'), $property);
            $this->assertSame([$asset->getID()], $get_ids($property . '==NOMATCH'), $property);
        }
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
