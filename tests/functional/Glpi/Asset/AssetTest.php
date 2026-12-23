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

namespace tests\units\Glpi\Asset;

use DropdownTranslation;
use Glpi\Asset\Asset;
use Glpi\Asset\AssetDefinition;
use Glpi\Asset\AssetDefinitionManager;
use Glpi\Asset\Capacity;
use Glpi\Asset\Capacity\CapacityInterface;
use Glpi\Asset\Capacity\IsInventoriableCapacity;
use Glpi\Asset\CapacityConfig;
use Glpi\Asset\CustomFieldDefinition;
use Glpi\Asset\CustomFieldType\DropdownType;
use Glpi\Asset\CustomFieldType\StringType;
use Glpi\Inventory\MainAsset\GenericAsset;
use Glpi\Inventory\MainAsset\GenericNetworkAsset;
use Glpi\Inventory\MainAsset\GenericPrinterAsset;
use Glpi\Search\SearchEngine;
use Glpi\Search\SearchOption;
use Glpi\Tests\DbTestCase;
use Item_Ticket;
use PHPUnit\Framework\Attributes\DataProvider;
use Search;
use Ticket;

class AssetTest extends DbTestCase
{
    protected function getByIdProvider(): iterable
    {
        $foo_definition = $this->initAssetDefinition();
        $foo_classname = $foo_definition->getAssetClassName();

        $bar_definition = $this->initAssetDefinition();
        $bar_classname = $bar_definition->getAssetClassName();

        // Loop to ensure that switching between definition does not cause any issue
        for ($i = 0; $i < 2; $i++) {
            $fields = [
                'name' => 'Foo asset ' . $i,
                'entities_id' => $this->getTestRootEntity(true),
            ];
            $asset = $this->createItem($foo_classname, $fields);
            yield [
                'id'              => $asset->getID(),
                'expected_class'  => $foo_classname,
                'expected_fields' => $fields,
            ];

            $fields = [
                'name' => 'Bar asset ' . $i,
                'entities_id' => $this->getTestRootEntity(true),
            ];
            $asset = $this->createItem($bar_classname, $fields);
            yield [
                'id'              => $asset->getID(),
                'expected_class'  => $bar_classname,
                'expected_fields' => $fields,
            ];
        }
    }

    public function testGetById(): void
    {
        foreach ($this->getByIdProvider() as $row) {
            $id = $row['id'];
            $expected_class = $row['expected_class'];
            $expected_fields = $row['expected_fields'];

            $asset = Asset::getById($id);

            $this->assertInstanceOf($expected_class, $asset);

            foreach ($expected_fields as $name => $value) {
                $this->assertArrayHasKey($name, $asset->fields);
                $this->assertEquals($value, $asset->fields[$name]);
            }
        }
    }

    public function testPrepareInputDefinition(): void
    {
        $definition = $this->initAssetDefinition();
        $classname = $definition->getAssetClassName();
        $asset = new $classname();

        foreach (['prepareInputForAdd','prepareInputForUpdate'] as $method) {
            // definition is automatically set if missing
            $this->assertEquals(
                [
                    'assets_assetdefinitions_id' => $definition->getID(),
                    'custom_fields' => '[]',
                ],
                $asset->{$method}([])
            );
            $this->assertEquals(
                [
                    'name' => 'test',
                    'assets_assetdefinitions_id' => $definition->getID(),
                    'custom_fields' => '[]',
                ],
                $asset->{$method}(['name' => 'test'])
            );

            $this->expectExceptionMessage('Definition does not match the current concrete class.');
            $asset->{$method}(['assets_assetdefinitions_id' => $definition->getID() + 1]);
        }
    }

    public function testUpdateWithWrongDefinition(): void
    {
        $definition_1 = $this->initAssetDefinition();
        $classname_1  = $definition_1->getAssetClassName();
        $definition_2 = $this->initAssetDefinition();
        $classname_2  = $definition_2->getAssetClassName();

        $asset = $this->createItem($classname_1, [
            'name' => 'new asset',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        // The item of another definition cannot be loaded, so it cannot be updated
        $asset_2 = new $classname_2();
        $this->assertFalse($asset_2->update(['id' => $asset->getID(), 'name' => 'updated']));
        $this->assertTrue($asset->getFromDB($asset->getID()));
        $this->assertSame('new asset', $asset->fields['name']);
    }

    public static function inventoryMainAssetProvider(): iterable
    {
        yield [GenericAsset::class];
        yield [GenericNetworkAsset::class];
        yield [GenericPrinterAsset::class];
    }

    #[DataProvider('inventoryMainAssetProvider')]
    public function testSearchOptionsUnicity(string $inventory_mainasset): void
    {
        $capacities = array_map(
            fn(CapacityInterface $capacity) => new Capacity(
                name: $capacity::class,
                config: $capacity instanceof IsInventoriableCapacity
                    ? new CapacityConfig(['inventory_mainasset' => $inventory_mainasset])
                    : new CapacityConfig()
            ),
            AssetDefinitionManager::getInstance()->getAvailableCapacities()
        );
        $definition = $this->initAssetDefinition(
            capacities: $capacities
        );

        $asset = $this->createItem($definition->getAssetClassName(), [
            'name' => 'test asset',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $this->assertIsArray($asset->searchOptions());
        // Also check options added by other itemtypes (e.g. `Infocom`)
        $this->assertIsArray(SearchOption::getOptionsForItemtype($definition->getAssetClassName()));
    }

    public function testPrepareInputForAdd()
    {
        $asset_definition = $this->initAssetDefinition();
        $string_field = $this->createItem(CustomFieldDefinition::class, [
            'assets_assetdefinitions_id' => $asset_definition->getID(),
            'system_name' => 'test_string',
            'label' => 'Test string',
            'type' => StringType::class,
            'default_value' => 'default',
        ]);

        $asset_definition->getFromDB($asset_definition->getID());

        $asset = new ($asset_definition->getAssetClassName());
        $input = $asset->prepareInputForAdd([
            'custom_test_string' => 'test',
        ]);
        $this->assertEquals(
            json_encode([$string_field->getID() => 'test']),
            $input['custom_fields']
        );
    }

    public function testPrepareInputForAddWithReadOnlyField(): void
    {
        $this->login();
        $user_profile = \Session::getCurrentProfile();

        $asset_definition = $this->initAssetDefinition();
        $asset_settings = [
            'assets_assetdefinitions_id' => $asset_definition->getID(),
            'system_name' => 'test_string',
            'label' => 'Test string',
            'type' => StringType::class,
            'default_value' => 'default',
            'field_options' => ['readonly' => [3, 5, 6]],
        ];

        // We test it with the user having the readonly not applied to his profile
        $string_field = $this->createItem(CustomFieldDefinition::class, $asset_settings);

        $asset_definition->getFromDB($asset_definition->getID());

        $asset = new ($asset_definition->getAssetClassName());
        $input = $asset->prepareInputForAdd([
            'name' => 'custom name',
            'custom_test_string' => 'test',
        ]);
        $this->assertEquals('custom name', $input['name']);
        $this->assertEquals('test', $input['custom_test_string']);
        $this->assertEquals(json_encode([$string_field->getID() => 'test']), $input['custom_fields']);


        // We test it with the user having the readonly apply to his profile
        $asset_settings['system_name'] = 'test2_string';
        $asset_settings['field_options']['readonly'][] = $user_profile->getID();
        $this->createItem(CustomFieldDefinition::class, $asset_settings);

        $asset_definition->getFromDB($asset_definition->getID());
        $update = [
            'fields_display' => ['name'],
            'field_options' => [
                'name' => [
                    'full_width' => '0',
                    'required' => '0',
                    '_readonly' => '1',
                    'readonly' => [$user_profile->getID()],
                ],
            ],
        ];
        $this->updateItem(AssetDefinition::class, $asset_definition->getID(), $update, ['fields_display', 'field_options']);

        $asset = new ($asset_definition->getAssetClassName());
        // We trigger the entities add, so default values are applied
        $asset->add(['add' => true, 'entities_id' => 0]);

        $input = $asset->prepareInputForAdd([
            'name' => 'custom name',
            'custom_test2_string' => 'test',
        ]);
        $this->assertNotEquals('custom name', $input['name']);
        $this->assertEquals($asset->fields['name'], $input['name']);
        $this->assertEquals('default', $input['custom_test2_string']);
    }

    public function testPrepareInputForUpdate()
    {
        $asset_definition = $this->initAssetDefinition();
        $string_field = $this->createItem(CustomFieldDefinition::class, [
            'assets_assetdefinitions_id' => $asset_definition->getID(),
            'system_name' => 'test_string',
            'label' => 'Test string',
            'type' => StringType::class,
            'default_value' => 'default',
        ]);

        $asset_definition->getFromDB($asset_definition->getID());

        $asset = new ($asset_definition->getAssetClassName());
        $input = $asset->prepareInputForUpdate([
            'custom_test_string' => 'test',
        ]);
        $this->assertEquals(
            json_encode([$string_field->getID() => 'test']),
            $input['custom_fields']
        );
    }

    public function testPrepareInputForUpdateWithReadOnlyField(): void
    {
        $this->login();
        $user_profile = \Session::getCurrentProfile();

        $asset_definition = $this->initAssetDefinition();
        $asset_settings = [
            'assets_assetdefinitions_id' => $asset_definition->getID(),
            'system_name' => 'test_string',
            'label' => 'Test string',
            'type' => StringType::class,
            'default_value' => 'default',
            'field_options' => ['readonly' => [3, 5, 6]],
        ];

        // We test it with the user having the readonly not applied to his profile
        $string_field = $this->createItem(CustomFieldDefinition::class, $asset_settings);

        $asset_definition->getFromDB($asset_definition->getID());

        $asset = new ($asset_definition->getAssetClassName());
        $input = $asset->prepareInputForUpdate([
            'name' => 'custom name',
            'custom_test_string' => 'test',
        ]);
        $this->assertEquals('custom name', $input['name']);
        $this->assertEquals('test', $input['custom_test_string']);
        $this->assertEquals(json_encode([$string_field->getID() => 'test']), $input['custom_fields']);


        // We test it with the user having the readonly apply to his profile
        $asset_settings['system_name'] = 'test2_string';
        $asset_settings['field_options']['readonly'][] = $user_profile->getID();
        $this->createItem(CustomFieldDefinition::class, $asset_settings);

        $asset_definition->getFromDB($asset_definition->getID());
        $update = [
            'fields_display' => ['name'],
            'field_options' => [
                'name' => [
                    'full_width' => '0',
                    'required' => '0',
                    '_readonly' => '1',
                    'readonly' => [$user_profile->getID()],
                ],
            ],
        ];
        $this->updateItem(AssetDefinition::class, $asset_definition->getID(), $update, ['fields_display', 'field_options']);

        $asset = new ($asset_definition->getAssetClassName());
        $input = $asset->prepareInputForUpdate([
            'name' => 'custom name',
            'custom_test2_string' => 'test',
        ]);
        $this->assertArrayNotHasKey('name', $input);
        $this->assertArrayNotHasKey('custom_test2_string', $input);
        $this->assertEquals('[]', $input['custom_fields']);
    }

    public function testGetEmpty()
    {
        $asset_definition = $this->initAssetDefinition();
        $this->createItem(CustomFieldDefinition::class, [
            'assets_assetdefinitions_id' => $asset_definition->getID(),
            'system_name' => 'test_string',
            'label' => 'Test string',
            'type' => StringType::class,
            'default_value' => 'default',
        ]);
        $asset = new ($asset_definition->getAssetClassName());
        $asset->getEmpty();

        $this->assertEquals('default', $asset->fields['custom_test_string']);
    }

    public function testPostGetFromDB()
    {
        $asset_definition = $this->initAssetDefinition();
        $this->createItem(CustomFieldDefinition::class, [
            'assets_assetdefinitions_id' => $asset_definition->getID(),
            'system_name' => 'test_string',
            'label' => 'Test string',
            'type' => StringType::class,
            'default_value' => 'default',
        ]);
        $this->createItem(CustomFieldDefinition::class, [
            'assets_assetdefinitions_id' => $asset_definition->getID(),
            'system_name' => 'test_string_two',
            'label' => 'Test string 2',
            'type' => StringType::class,
            'default_value' => 'default2',
        ]);
        $this->createItem(CustomFieldDefinition::class, [
            'assets_assetdefinitions_id' => $asset_definition->getID(),
            'system_name' => 'test_dropdown',
            'label' => 'Test dropdown',
            'type' => DropdownType::class,
            'itemtype' => \Computer::class,
            'field_options' => ['multiple' => true],
        ], ['field_options']);

        $asset = $this->createItem($asset_definition->getAssetClassName(), [
            'entities_id' => $this->getTestRootEntity(true),
            'custom_test_string' => 'test',
            'custom_test_dropdown' => ['1', '2'],
        ], ['custom_test_dropdown']);
        $this->assertTrue($asset->getFromDB($asset->getID()));
        $this->assertEquals('test', $asset->fields['custom_test_string']);
        $this->assertEquals('default2', $asset->fields['custom_test_string_two']);
        $this->assertEquals(['1', '2'], $asset->fields['custom_test_dropdown']);
    }

    public function testCanView(): void
    {
        $definition = $this->initAssetDefinition();
        $this->login();
        $this->assertTrue((new ($definition->getAssetClassName()))::canView());
        $definition->update([
            'id' => $definition->getID(),
            'is_active' => 0,
        ]);
        $this->assertFalse((new ($definition->getAssetClassName()))::canView());
    }

    public function testTemplateUrlsAreUrlEncoded(): void
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $definition = $this->initAssetDefinition();
        $this->login();

        $class_name = $definition->getAssetClassName();
        $encoded    = rawurlencode($class_name);

        // A namespaced class name contains backslashes, which are unsafe in a raw query
        // value; they must be percent-encoded in the generated template URLs.
        $menu = $class_name::getMenuContent();
        $this->assertSame(
            '/front/setup.templates.php?itemtype=' . $encoded . '&add=1',
            $menu['links']['add']
        );
        $this->assertSame(
            '/front/setup.templates.php?itemtype=' . $encoded . '&add=0',
            $menu['links']['template']
        );
        $this->assertStringNotContainsString('\\', $menu['links']['add']);
        $this->assertStringNotContainsString('\\', $menu['links']['template']);

        // The redirect back to the templates list after a template action encodes it too.
        $saved_get = $_GET;
        $_GET['withtemplate'] = 1;
        try {
            $redirect = (new $class_name())->getRedirectToListUrl();
        } finally {
            $_GET = $saved_get;
        }
        $this->assertSame(
            $CFG_GLPI['root_doc'] . '/front/setup.templates.php?add=0&itemtype=' . $encoded,
            $redirect
        );
        $this->assertStringNotContainsString('\\', $redirect);
    }

    public function testTemplateUrlLeavesPlainItemtypeUnchanged(): void
    {
        $this->login();

        // A non-namespaced itemtype has nothing to encode and must be untouched.
        $menu = \Computer::getMenuContent();
        $this->assertSame(
            '/front/setup.templates.php?itemtype=Computer&add=1',
            $menu['links']['add']
        );
        $this->assertSame(
            '/front/setup.templates.php?itemtype=Computer&add=0',
            $menu['links']['template']
        );
    }

    public function testCannotLoadItemOfAnotherDefinition(): void
    {
        $foo_classname = $this->initAssetDefinition()->getAssetClassName();
        $bar_classname = $this->initAssetDefinition()->getAssetClassName();

        $bar_asset = $this->createItem($bar_classname, ['name' => 'Bar asset', 'entities_id' => $this->getTestRootEntity(true)]);

        // Definitions share the same table, an item must only be loaded by the class of its definition
        $foo_asset = new $foo_classname();
        $this->assertFalse($foo_asset->getFromDB($bar_asset->getID()));
        $this->assertSame([], $foo_asset->fields);

        $this->assertTrue((new $bar_classname())->getFromDB($bar_asset->getID()));
    }

    public function testShowFormWithUnavailableField(): void
    {
        $definition = $this->initAssetDefinition(
            capacities: [
                new Capacity(
                    name: IsInventoriableCapacity::class,
                    config: new CapacityConfig(['inventory_mainasset' => GenericNetworkAsset::class])
                ),
            ]
        );
        $this->updateItem(
            AssetDefinition::class,
            $definition->getID(),
            ['fields_display' => ['name', 'sysdescr']],
            ['fields_display']
        );

        // Disabling the capacity makes the `sysdescr` field unavailable, but it is still in `fields_display`
        $this->updateItem(AssetDefinition::class, $definition->getID(), ['capacities' => []], ['capacities']);
        $definition->getFromDB($definition->getID());
        $this->assertContains('sysdescr', array_column($definition->getDecodedFieldsField(), 'key'));
        $this->assertArrayNotHasKey('sysdescr', $definition->getAllFields());

        $this->login(); // must be done after the definition creation, to get rights on it

        $asset = $this->createItem($definition->getAssetClassName(), [
            'name'        => 'test asset',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        ob_start();
        $result = $asset->showForm($asset->getID());
        $output = ob_get_clean();

        $this->assertTrue($result);
        $this->assertStringContainsString('name="name"', $output);
        $this->assertStringNotContainsString('name="sysdescr"', $output);
    }

    public function testSearchWithTranslatedTypeAndModel(): void
    {
        $definition  = $this->initAssetDefinition();
        $asset_class = $definition->getAssetClassName();

        // Login after the definition creation to get the corresponding rights in the session
        $this->login();
        $_SESSION['glpilanguage'] = 'fr_FR';

        $type  = $this->createItem($definition->getAssetTypeClassName(), ['name' => 'Sensor']);
        $model = $this->createItem($definition->getAssetModelClassName(), ['name' => 'Small']);
        foreach ([[$type, 'Capteur'], [$model, 'Petit']] as [$dropdown, $translation]) {
            $this->createItem(DropdownTranslation::class, [
                'itemtype' => $dropdown::class,
                'items_id' => $dropdown->getID(),
                'language' => 'fr_FR',
                'field'    => 'name',
                'value'    => $translation,
            ]);
        }

        $this->createItem($asset_class, [
            'name'                  => 'Translated asset',
            'entities_id'           => $this->getTestRootEntity(true),
            'assets_assettypes_id'  => $type->getID(),
            'assets_assetmodels_id' => $model->getID(),
        ]);
        $this->createItem($asset_class, [
            'name'        => 'Other asset',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        // Without criteria
        $data = SearchEngine::getData($asset_class, ['criteria' => []], [4, 40]);
        $this->assertSame(2, $data['data']['totalcount']);

        // Both the translated and the original names must match
        foreach ([[4, 'Capteur'], [4, 'Sensor'], [40, 'Petit'], [40, 'Small']] as [$option, $value]) {
            $data = SearchEngine::getData($asset_class, [
                'criteria' => [
                    ['field' => $option, 'searchtype' => 'contains', 'value' => $value],
                ],
            ], [4, 40]);

            $this->assertSame(1, $data['data']['totalcount'], $value);
            $row = $data['data']['rows'][0];
            $this->assertSame('Capteur', $row[$asset_class . '_4']['displayname']);
            $this->assertSame('Petit', $row[$asset_class . '_40']['displayname']);
        }
    }

    public function testSearchOnTranslatedTypeAndModelLists(): void
    {
        $definition = $this->initAssetDefinition();

        $this->login();
        $_SESSION['glpilanguage'] = 'fr_FR';

        foreach ([$definition->getAssetTypeClassName(), $definition->getAssetModelClassName()] as $dropdown_class) {
            $dropdown = $this->createItem($dropdown_class, ['name' => 'Sensor']);
            $this->createItem($dropdown_class, ['name' => 'Other']);
            $this->createItem(DropdownTranslation::class, [
                'itemtype' => $dropdown_class,
                'items_id' => $dropdown->getID(),
                'language' => 'fr_FR',
                'field'    => 'name',
                'value'    => 'Capteur',
            ]);

            foreach (['Capteur', 'Sensor'] as $value) {
                $data = SearchEngine::getData($dropdown_class, [
                    'criteria' => [
                        ['field' => 1, 'searchtype' => 'contains', 'value' => $value],
                    ],
                ]);
                $this->assertSame(1, $data['data']['totalcount'], $value);
                $this->assertSame($dropdown->getID(), $data['data']['rows'][0]['id']);
            }
        }
    }

    public function testMetaSearchWithTranslatedType(): void
    {
        $definition  = $this->initAssetDefinition();
        $asset_class = $definition->getAssetClassName();

        $this->login();
        $_SESSION['glpilanguage'] = 'fr_FR';

        $type = $this->createItem($definition->getAssetTypeClassName(), ['name' => 'Sensor']);
        $this->createItem(DropdownTranslation::class, [
            'itemtype' => $type::class,
            'items_id' => $type->getID(),
            'language' => 'fr_FR',
            'field'    => 'name',
            'value'    => 'Capteur',
        ]);

        $asset = $this->createItem($asset_class, [
            'name'                 => 'Translated asset',
            'entities_id'          => $this->getTestRootEntity(true),
            'assets_assettypes_id' => $type->getID(),
        ]);
        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket linked to a translated asset',
            'content'     => 'test',
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $this->createItem(Item_Ticket::class, [
            'tickets_id' => $ticket->getID(),
            'itemtype'   => $asset_class,
            'items_id'   => $asset->getID(),
        ]);

        $data = SearchEngine::getData(Ticket::class, [
            'criteria' => [
                [
                    'link'       => 'AND',
                    'itemtype'   => $asset_class,
                    'meta'       => true,
                    'field'      => 4,
                    'searchtype' => 'contains',
                    'value'      => 'Capteur',
                ],
            ],
        ]);

        $this->assertSame(1, $data['data']['totalcount']);
        $row = $data['data']['rows'][0];
        $this->assertSame($ticket->getID(), $row['id']);
        $this->assertSame('Capteur', $row[$asset_class . '_4']['displayname']);
    }

    public function testNegatedMetaSearchWithTranslatedType(): void
    {
        $definition  = $this->initAssetDefinition();
        $asset_class = $definition->getAssetClassName();

        $this->login();
        $_SESSION['glpilanguage'] = 'fr_FR';

        $types = [];
        foreach (['Sensor' => 'Capteur', 'Engine' => 'Moteur', 'Other' => null] as $name => $translation) {
            $types[$name] = $this->createItem($definition->getAssetTypeClassName(), ['name' => $name]);
            if ($translation !== null) {
                $this->createItem(DropdownTranslation::class, [
                    'itemtype' => $types[$name]::class,
                    'items_id' => $types[$name]->getID(),
                    'language' => 'fr_FR',
                    'field'    => 'name',
                    'value'    => $translation,
                ]);
            }
        }

        foreach (['both' => ['Sensor', 'Engine'], 'other' => ['Other'], 'none' => []] as $ticket_name => $type_names) {
            $ticket = $this->createItem(Ticket::class, [
                'name'        => __FUNCTION__ . " $ticket_name",
                'content'     => 'test',
                'entities_id' => $this->getTestRootEntity(true),
            ]);
            foreach ($type_names as $type_name) {
                $asset = $this->createItem($asset_class, [
                    'name'                 => "$ticket_name $type_name",
                    'entities_id'          => $this->getTestRootEntity(true),
                    'assets_assettypes_id' => $types[$type_name]->getID(),
                ]);
                $this->createItem(Item_Ticket::class, [
                    'tickets_id' => $ticket->getID(),
                    'itemtype'   => $asset_class,
                    'items_id'   => $asset->getID(),
                ]);
            }
        }

        $expected_results = [
            'Capteur' => ['none', 'other'],
            'Sensor'  => ['none', 'other'],
            'Other'   => ['both', 'none'],
            'nu'      => ['both', 'none', 'other'], // must not match the internal `__NULL__` placeholder
        ];
        foreach ($expected_results as $value => $expected_names) {
            $data = SearchEngine::getData(Ticket::class, [
                'criteria' => [
                    ['field' => 1, 'searchtype' => 'contains', 'value' => __FUNCTION__],
                    [
                        'link'       => 'AND NOT',
                        'itemtype'   => $asset_class,
                        'meta'       => true,
                        'field'      => 4,
                        'searchtype' => 'contains',
                        'value'      => $value,
                    ],
                ],
            ]);
            $labels = [];
            foreach ($data['data']['rows'] as $row) {
                $name = str_replace(__FUNCTION__ . ' ', '', $row['Ticket_1'][0]['name']);
                $labels[$name] = $row[$asset_class . '_4']['displayname'];
            }
            $this->assertEqualsCanonicalizing($expected_names, array_keys($labels), $value);
            if (isset($labels['both'])) {
                $this->assertSame('Capteur' . Search::LBBR . 'Moteur', $labels['both']);
            }
        }
    }
}
