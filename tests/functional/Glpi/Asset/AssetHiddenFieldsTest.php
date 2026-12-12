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

use Dropdown;
use Glpi\Api\HL\Controller\CustomAssetController;
use Glpi\Asset\Asset;
use Glpi\Asset\AssetDefinition;
use Glpi\Asset\AssetDefinitionManager;
use Glpi\Asset\Capacity;
use Glpi\Asset\Capacity\HasHistoryCapacity;
use Glpi\Asset\CustomFieldDefinition;
use Glpi\Asset\CustomFieldType\DropdownType;
use Glpi\Asset\CustomFieldType\StringType;
use Glpi\Search\Output\HTMLSearchOutput;
use Glpi\Search\SearchEngine;
use Glpi\Search\SearchOption;
use Glpi\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Session;

use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\ob_get_clean;
use function Safe\ob_start;

/**
 * Fields that are "hidden for these profiles" must not be disclosed by any path, not only by the form.
 */
class AssetHiddenFieldsTest extends DbTestCase
{
    /**
     * Create an asset definition having a custom field `secret` and the core fields `name`, `comment` and `serial`
     * hidden for the given profiles, and an asset using them.
     *
     * @param int[] $hidden_for_profiles
     *
     * @return array{0: AssetDefinition, 1: class-string<Asset>, 2: Asset}
     */
    private function createHiddenFieldsAsset(array $hidden_for_profiles): array
    {
        $definition = $this->initAssetDefinition(capacities: [
            new Capacity(name: HasHistoryCapacity::class),
        ]);
        $this->createItem(CustomFieldDefinition::class, [
            'assets_assetdefinitions_id' => $definition->getID(),
            'system_name' => 'secret',
            'label' => 'Secret',
            'type' => StringType::class,
            'default_value' => '',
            'field_options' => ['hidden' => $hidden_for_profiles],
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
                'fields_display' => ['name', 'comment', 'serial'],
                'field_options' => [
                    'name' => ['hidden' => $hidden_for_profiles],
                    'comment' => ['hidden' => $hidden_for_profiles],
                    'serial' => ['hidden' => $hidden_for_profiles],
                ],
            ],
            ['fields_display', 'field_options']
        );
        $definition->getFromDB($definition->getID());

        // Reload the session to get the rights on the new asset definition
        $this->login();

        $classname = $definition->getAssetClassName();
        $asset = $this->createItem($classname, [
            'name' => 'LEAKNAME-001',
            'comment' => 'LEAKCOMMENT-001',
            'serial' => 'LEAKSERIAL-001',
            'custom_secret' => 'LEAKSECRET-VALUE',
            'custom_visible' => 'public-value',
            'entities_id' => $this->getTestRootEntity(true),
        ], ['custom_secret', 'custom_visible']);

        return [$definition, $classname, $asset];
    }

    /**
     * @param class-string<Asset> $classname
     */
    private function getCustomFieldOptionId(string $classname, string $label): ?int
    {
        foreach (SearchOption::getOptionsForItemtype($classname) as $num => $option) {
            if (is_array($option) && ($option['name'] ?? null) === $label) {
                return (int) $num;
            }
        }
        return null;
    }

    public function testHiddenFieldKeys(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, $classname] = $this->createHiddenFieldsAsset([$profile_id]);
        $this->assertEqualsCanonicalizing(
            ['name', 'comment', 'serial', 'custom_secret'],
            $classname::getHiddenFieldKeysForCurrentProfile()
        );
        $this->assertTrue($classname::isFieldHiddenForCurrentProfile('custom_secret'));
        $this->assertFalse($classname::isFieldHiddenForCurrentProfile('custom_visible'));

        // Fields hidden for another profile are not hidden for the current one
        [, $other_classname] = $this->createHiddenFieldsAsset([$profile_id + 1000]);
        $this->assertSame([], $other_classname::getHiddenFieldKeysForCurrentProfile());

        // "All" profiles
        [, $all_classname] = $this->createHiddenFieldsAsset([-1]);
        $this->assertEqualsCanonicalizing(
            ['name', 'comment', 'serial', 'custom_secret'],
            $all_classname::getHiddenFieldKeysForCurrentProfile()
        );
    }

    public function testNothingIsHiddenWithoutActiveProfile(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();
        [, $classname, $asset] = $this->createHiddenFieldsAsset([$profile_id]);

        $active_profile = $_SESSION['glpiactiveprofile'];
        unset($_SESSION['glpiactiveprofile']['id']);
        try {
            $this->assertSame([], $classname::getHiddenFieldKeysForCurrentProfile());
            $this->assertSame('LEAKNAME-001', $asset->getName());
        } finally {
            $_SESSION['glpiactiveprofile'] = $active_profile;
        }
    }

    public function testSearchOptionsDoNotContainHiddenFields(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, $hidden_classname] = $this->createHiddenFieldsAsset([$profile_id]);
        [, $control_classname] = $this->createHiddenFieldsAsset([$profile_id + 1000]);

        // Hidden for the current profile
        $this->assertNull($this->getCustomFieldOptionId($hidden_classname, 'Secret'));
        $this->assertNotNull($this->getCustomFieldOptionId($hidden_classname, 'Visible'));
        $options = SearchOption::getOptionsForItemtype($hidden_classname);
        $this->assertArrayNotHasKey(16, $options); // comment
        $this->assertArrayNotHasKey(5, $options); // serial
        $this->assertArrayHasKey(1, $options); // name is replaced by the ID
        $this->assertArrayHasKey('computation', $options[1]);

        // Control, not hidden
        $this->assertNotNull($this->getCustomFieldOptionId($control_classname, 'Secret'));
        $control_options = SearchOption::getOptionsForItemtype($control_classname);
        $this->assertArrayHasKey(16, $control_options);
        $this->assertArrayHasKey(5, $control_options);
        $this->assertArrayNotHasKey('computation', $control_options[1]);

        // The restrictions are applied on each call, whatever the profile that populated the cache
        $backup = $_SESSION['glpiactiveprofile'];
        $_SESSION['glpiactiveprofile']['id'] = $profile_id + 1000;
        try {
            $this->assertNotNull($this->getCustomFieldOptionId($hidden_classname, 'Secret'));
        } finally {
            $_SESSION['glpiactiveprofile'] = $backup;
        }
        $this->assertNull($this->getCustomFieldOptionId($hidden_classname, 'Secret'));
    }

    public function testSearchDoesNotDiscloseHiddenFields(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, $hidden_classname] = $this->createHiddenFieldsAsset([$profile_id]);
        [, $control_classname] = $this->createHiddenFieldsAsset([$profile_id + 1000]);

        // Control: the secret can be displayed and searched
        $secret_opt = $this->getCustomFieldOptionId($control_classname, 'Secret');
        $this->assertNotNull($secret_opt);
        $data = SearchEngine::getData($control_classname, [
            'criteria' => [['field' => $secret_opt, 'searchtype' => 'contains', 'value' => 'LEAKSECRET']],
        ], [$secret_opt]);
        $this->assertCount(1, $data['data']['rows']);
        $this->assertSame(
            'LEAKSECRET-VALUE',
            reset($data['data']['rows'])['raw']['ITEM_' . $control_classname . '_' . $secret_opt]
        );

        // Crafted request using the number of the hidden options: nothing must be disclosed
        $hidden_secret_opt = null;
        foreach (SearchOption::getOptionsForItemtype($hidden_classname, true, false) as $num => $option) {
            if (is_array($option) && ($option['name'] ?? null) === 'Secret') {
                $hidden_secret_opt = $num;
            }
        }
        $this->assertNotNull($hidden_secret_opt);
        $data = SearchEngine::getData($hidden_classname, [
            'criteria' => [['field' => $hidden_secret_opt, 'searchtype' => 'contains', 'value' => 'LEAKSECRET']],
        ], [$hidden_secret_opt, 16, 5]);
        // The criterion is ignored (it is invalid) and the hidden values are not displayed
        $this->hasSessionMessages(WARNING, ['Some search criteria were removed because they are invalid']);
        foreach ($data['data']['rows'] ?? [] as $row) {
            $this->assertStringNotContainsString('LEAKSECRET', json_encode($row));
            $this->assertStringNotContainsString('LEAKCOMMENT', json_encode($row));
            $this->assertStringNotContainsString('LEAKSERIAL', json_encode($row));
            $this->assertStringNotContainsString('LEAKNAME', json_encode($row));
        }

        // The name is replaced by the ID, and the real name cannot be searched
        $data = SearchEngine::getData($hidden_classname, [
            'criteria' => [['field' => 1, 'searchtype' => 'contains', 'value' => 'LEAKNAME']],
        ], [1]);
        $this->assertCount(0, $data['data']['rows']);

        $data = SearchEngine::getData($hidden_classname, [
            'criteria' => [['field' => 1, 'searchtype' => 'contains', 'value' => '#']],
        ], [1]);
        $this->assertGreaterThanOrEqual(1, count($data['data']['rows']));
        $this->assertStringNotContainsString('LEAKNAME', json_encode($data['data']['rows']));
    }

    public function testDropdownDoesNotDiscloseHiddenName(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, $hidden_classname, $hidden_asset] = $this->createHiddenFieldsAsset([$profile_id]);
        [, $control_classname] = $this->createHiddenFieldsAsset([$profile_id + 1000]);

        $get_values = function (string $classname, string $search): array {
            $params = [
                'itemtype' => $classname,
                'searchText' => $search,
                'display_emptychoice' => false,
                'page' => 1,
                'page_limit' => 100,
                'entity_restrict' => -1,
            ];
            $params['_idor_token'] = Session::getNewIDORToken($classname, ['entity_restrict' => -1]);
            $values = Dropdown::getDropdownValue($params, false);
            $this->assertIsArray($values);
            $results = $values['results'];

            // Results are grouped by entity
            $flat_results = [];
            foreach ($results as $result) {
                array_push($flat_results, ...($result['children'] ?? [$result]));
            }
            return $flat_results;
        };

        // Control: the name is displayed and searchable
        $results = $get_values($control_classname, 'LEAKNAME');
        $this->assertCount(1, $results);
        $this->assertSame('LEAKNAME-001', $results[0]['text']);

        // The name is not searchable, whatever the search text
        $this->assertSame([], $get_values($hidden_classname, 'LEAKNAME'));
        $this->assertSame([], $get_values($hidden_classname, 'LEAKNAME-001'));
        $this->assertSame([], $get_values($hidden_classname, 'LEAKCOMMENT'));
        $this->assertSame([], $get_values($hidden_classname, 'nomatch'));

        // The ID can be used to find the asset, and it is used as label
        foreach ([(string) $hidden_asset->getID(), '#' . $hidden_asset->getID()] as $search) {
            $results = $get_values($hidden_classname, $search);
            $this->assertCount(1, $results);
            $this->assertSame($hidden_asset->getID(), (int) $results[0]['id']);
            $this->assertSame('#' . $hidden_asset->getID(), $results[0]['text']);
            $this->assertStringNotContainsString('LEAK', json_encode($results));
        }

        // Without search text, the label is the ID too
        $results = $get_values($hidden_classname, '');
        $this->assertNotEmpty($results);
        $this->assertStringNotContainsString('LEAK', json_encode($results));
    }

    public function testDropdownIsNotSortedByHiddenName(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, $classname, $first_asset] = $this->createHiddenFieldsAsset([$profile_id]);
        // The name of the second asset is alphabetically before the name of the first one
        $second_asset = $this->createItem($classname, [
            'name' => 'AAA-SECOND',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        // A crafted order on another hidden field must be ignored too
        $this->updateItem($classname, $second_asset->getID(), ['serial' => 'AAA-SERIAL']);
        foreach (['name', 'NAME', $classname::getTable() . '.name', $classname::getTable() . '.serial', $classname::getTable() . '.custom_fields'] as $order) {
            $params = [
                'itemtype' => $classname,
                'searchText' => '',
                'display_emptychoice' => false,
                'page' => 1,
                'page_limit' => 100,
                'entity_restrict' => -1,
                'order' => $order,
            ];
            $params['_idor_token'] = Session::getNewIDORToken($classname, ['entity_restrict' => -1]);
            $values = Dropdown::getDropdownValue($params, false);
            $this->assertIsArray($values);
            $ids = [];
            foreach ($values['results'] as $result) {
                foreach ($result['children'] ?? [$result] as $child) {
                    $ids[] = (int) $child['id'];
                }
            }
            $this->assertSame([$first_asset->getID(), $second_asset->getID()], $ids, $order);
        }
    }

    public function testNameIsReplacedByIdInTitles(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, , $hidden_asset] = $this->createHiddenFieldsAsset([$profile_id]);
        [, , $control_asset] = $this->createHiddenFieldsAsset([$profile_id + 1000]);

        $this->assertSame('#' . $hidden_asset->getID(), $hidden_asset->getName());
        $this->assertSame('#' . $hidden_asset->getID(), $hidden_asset->getFriendlyName());
        $this->assertStringNotContainsString('LEAKNAME', $hidden_asset->getNameID());
        $this->assertStringNotContainsString('LEAKSERIAL', $hidden_asset->getComments());
        $this->assertStringNotContainsString('LEAKCOMMENT', $hidden_asset->getComments());

        $this->assertSame('LEAKNAME-001', $control_asset->getName());
        $this->assertStringContainsString('LEAKSERIAL', $control_asset->getComments());
        // The values of the item are not modified by the tooltip generation
        $this->assertSame('LEAKSERIAL-001', $hidden_asset->fields['serial']);
    }

    public function testUndisclosedFields(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, $hidden_classname, $hidden_asset] = $this->createHiddenFieldsAsset([$profile_id]);
        [, $control_classname, $control_asset] = $this->createHiddenFieldsAsset([$profile_id + 1000]);

        $fields = $hidden_asset->fields;
        $hidden_classname::unsetUndisclosedFields($fields);
        $this->assertArrayNotHasKey('name', $fields);
        $this->assertArrayNotHasKey('comment', $fields);
        $this->assertArrayNotHasKey('serial', $fields);
        $this->assertStringNotContainsString('LEAKSECRET', json_encode($fields));
        $this->assertStringContainsString('public-value', json_encode($fields));

        $fields = $control_asset->fields;
        $control_classname::unsetUndisclosedFields($fields);
        $this->assertSame('LEAKNAME-001', $fields['name']);
        $this->assertStringContainsString('LEAKSECRET-VALUE', json_encode($fields));

        // Values that cannot be filtered are not disclosed
        $fields = $hidden_asset->fields;
        $fields['custom_fields'] = '{invalid json';
        $hidden_classname::unsetUndisclosedFields($fields);
        $this->assertArrayNotHasKey('custom_fields', $fields);
    }

    public function testUndisclosedFieldsHideFieldLinkedToInactiveDefinition(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        $target_definition = $this->initAssetDefinition();
        $target_classname = $target_definition->getAssetClassName();
        $target = $this->createItem($target_classname, [
            'name' => 'target asset',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $field_ids = [];
        $assets = [];
        foreach (['hidden' => [$profile_id], 'visible' => [$profile_id + 1000]] as $key => $hidden_for_profiles) {
            $definition = $this->initAssetDefinition();
            $field = $this->createItem(CustomFieldDefinition::class, [
                'assets_assetdefinitions_id' => $definition->getID(),
                'system_name' => 'linked',
                'label' => 'Linked',
                'type' => DropdownType::class,
                'itemtype' => $target_classname,
                'field_options' => ['hidden' => $hidden_for_profiles],
            ]);
            $this->login();
            $field_ids[$key] = (string) $field->getID();
            $assets[$key] = $this->createItem($definition->getAssetClassName(), [
                'name' => 'linking asset',
                'custom_linked' => $target->getID(),
                'entities_id' => $this->getTestRootEntity(true),
            ], ['custom_linked']);
        }

        // The target definition is deactivated: the stored value of the field is kept
        $this->updateItem(AssetDefinition::class, $target_definition->getID(), ['is_active' => 0]);
        // Reload the definitions, as done on a new request
        AssetDefinitionManager::unsetInstance();
        AssetDefinitionManager::getInstance()->bootDefinitions();

        foreach ($assets as $key => $asset) {
            $this->assertTrue($asset->getFromDB($asset->getID()));
            $stored_values = json_decode($asset->fields['custom_fields'], true);
            $this->assertArrayHasKey($field_ids[$key], $stored_values);

            $fields = $asset->fields;
            $asset::unsetUndisclosedFields($fields);
            $values = json_decode($fields['custom_fields'], true);
            if ($key === 'hidden') {
                $this->assertArrayNotHasKey($field_ids[$key], $values);
            } else {
                $this->assertSame($stored_values[$field_ids[$key]], $values[$field_ids[$key]]);
            }
        }
    }

    public function testHighLevelApiSchemaDoesNotContainHiddenFields(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [$hidden_definition] = $this->createHiddenFieldsAsset([$profile_id]);
        [$control_definition] = $this->createHiddenFieldsAsset([$profile_id + 1000]);

        $schemas = CustomAssetController::getKnownSchemas('2.2.0');

        $properties = $schemas['CustomAsset_' . $hidden_definition->fields['system_name']]['properties'];
        $this->assertArrayNotHasKey('name', $properties);
        $this->assertArrayNotHasKey('comment', $properties);
        $this->assertArrayNotHasKey('secret', $properties['custom_fields']['properties']);
        $this->assertArrayHasKey('visible', $properties['custom_fields']['properties']);
        $this->assertArrayNotHasKey('serial', $properties);
        $this->assertArrayHasKey('otherserial', $properties);

        $properties = $schemas['CustomAsset_' . $control_definition->fields['system_name']]['properties'];
        $this->assertArrayHasKey('name', $properties);
        $this->assertArrayHasKey('comment', $properties);
        $this->assertArrayHasKey('secret', $properties['custom_fields']['properties']);
    }

    /**
     * @param class-string<Asset> $classname
     */
    private function insertFieldLogs(string $classname, Asset $asset): void
    {
        global $DB;

        $secret_opt = null;
        foreach (SearchOption::getOptionsForItemtype($classname, true, false) as $num => $option) {
            if (is_array($option) && ($option['name'] ?? null) === 'Secret') {
                $secret_opt = $num;
            }
        }
        $this->assertNotNull($secret_opt);
        foreach ([1, 5, 16, $secret_opt] as $option_id) {
            $DB->insert(\Log::getTable(), [
                'itemtype' => $classname,
                'items_id' => $asset->getID(),
                'itemtype_link' => '',
                'linked_action' => 0,
                'user_name' => 'tester',
                'date_mod' => $_SESSION['glpi_currenttime'],
                'id_search_option' => $option_id,
                'old_value' => 'LEAKOLD-' . $option_id,
                'new_value' => 'LEAKNEW-' . $option_id,
            ]);
        }
    }

    public function testHistoryDoesNotDiscloseHiddenFields(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, $hidden_classname, $hidden_asset] = $this->createHiddenFieldsAsset([$profile_id]);
        [, $control_classname, $control_asset] = $this->createHiddenFieldsAsset([$profile_id + 1000]);

        // Changes done by another profile for all the fields (name, serial, comment and custom field)
        $this->insertFieldLogs($hidden_classname, $hidden_asset);
        $this->insertFieldLogs($control_classname, $control_asset);

        $hidden_history = \Log::getHistoryData($hidden_asset, 0, 50);
        $this->assertStringNotContainsString('LEAK', json_encode($hidden_history));
        $this->assertSame([], array_intersect(['Name', 'Serial number', 'Comments', 'Secret'], array_column($hidden_history, 'field')));

        // Control: the changes are displayed when the fields are not hidden
        $control_history = \Log::getHistoryData($control_asset, 0, 50);
        $this->assertEqualsCanonicalizing(
            ['Name', 'Serial number', 'Comments', 'Secret'],
            array_values(array_intersect(['Name', 'Serial number', 'Comments', 'Secret'], array_column($control_history, 'field')))
        );
        $this->assertStringContainsString('LEAKOLD-5', json_encode($control_history));

        // The pagination is not impacted by the hidden changes (they are filtered by the SQL query)
        $page = \Log::getHistoryData($hidden_asset, 0, 1);
        $this->assertCount(1, $page);
        $this->assertStringNotContainsString('LEAK', json_encode($page));

        $this->assertNotEmpty($hidden_classname::getHiddenSearchOptionIdsForCurrentProfile());
        $this->assertSame([], $control_classname::getHiddenSearchOptionIdsForCurrentProfile());
    }

    public function testHistoryDoesNotDiscloseGroupRelationChanges(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        $histories = [];
        foreach (['hidden' => $profile_id, 'control' => $profile_id + 1000] as $case => $hidden_for_profile) {
            $definition = $this->initAssetDefinition(capacities: [new Capacity(name: HasHistoryCapacity::class)]);
            $this->updateItem(
                AssetDefinition::class,
                $definition->getID(),
                [
                    'fields_display' => ['name', 'groups_id', 'groups_id_tech'],
                    'field_options' => ['groups_id' => ['hidden' => [$hidden_for_profile]]],
                ],
                ['fields_display', 'field_options']
            );
            $this->login();

            $group_a = $this->createItem(\Group::class, ['name' => 'LEAKGROUP-A', 'entities_id' => $this->getTestRootEntity(true)]);
            $group_b = $this->createItem(\Group::class, ['name' => 'LEAKGROUP-B', 'entities_id' => $this->getTestRootEntity(true)]);
            $classname = $definition->getAssetClassName();
            $asset = $this->createItem(
                $classname,
                ['name' => 'visible-name', 'groups_id' => [$group_a->getID()], 'entities_id' => $this->getTestRootEntity(true)],
                ['groups_id']
            );
            $this->updateItem($classname, $asset->getID(), ['groups_id' => [$group_b->getID()]], ['groups_id']);

            // The changes of the groups are logged as relations (added and deleted links), whatever the profile
            foreach ([\Log::HISTORY_ADD_RELATION, \Log::HISTORY_DEL_RELATION] as $linked_action) {
                $this->assertGreaterThan(
                    0,
                    countElementsInTable(\Log::getTable(), [
                        'itemtype' => $classname, 'items_id' => $asset->getID(),
                        'itemtype_link' => \Group::class, 'linked_action' => $linked_action,
                    ])
                );
            }

            // A change of the technical group is also hidden when only the group is hidden (the log line does not tell them apart)
            $this->updateItem($classname, $asset->getID(), ['groups_id_tech' => [$group_a->getID()]], ['groups_id_tech']);

            $histories[$case] = [$asset, \Log::getHistoryData($asset, 0, 50)];
        }

        // The group changes are not displayed when the field is hidden for the profile...
        $this->assertStringNotContainsString('LEAKGROUP', json_encode($histories['hidden'][1]));
        $this->assertSame(['Add the item'], array_map('strip_tags', array_column($histories['hidden'][1], 'change')));
        // ... and they are displayed otherwise
        $this->assertStringContainsString('LEAKGROUP-B', json_encode($histories['control'][1]));

        // The filter lists and the counter of the tab apply the same rule
        $actions = static fn(\CommonDBTM $asset): array => \Log::getDistinctLinkedActionValuesInItemLog($asset);
        $this->assertArrayNotHasKey(\Log::HISTORY_ADD_RELATION, $actions($histories['hidden'][0]));
        $this->assertArrayHasKey(\Log::HISTORY_ADD_RELATION, $actions($histories['control'][0]));
        $_SESSION['glpishow_count_on_tabs'] = 1;
        $tab_count = static function (\CommonDBTM $asset): int {
            $tab = (new \Log())->getTabNameForItem($asset);
            return (int) filter_var(strip_tags(is_array($tab) ? implode(' ', $tab) : (string) $tab), FILTER_SANITIZE_NUMBER_INT);
        };
        $this->assertSame(1, $tab_count($histories['hidden'][0]));
        $this->assertGreaterThan(1, $tab_count($histories['control'][0]));
    }

    public function testDropdownMyDevicesHidesRestrictedFields(): void
    {
        global $CFG_GLPI;

        $this->login();

        $user_id = (int) Session::getLoginUserID();
        $active_profile_id = (int) $_SESSION['glpiactiveprofile']['id'];

        [, $classname, $user_asset] = $this->createHiddenFieldsAsset([$active_profile_id]);

        // Assign the first asset to the current user, with a visible otherserial
        $this->updateItem($classname, $user_asset->getID(), [
            'users_id'    => $user_id,
            'otherserial' => 'VISIBLE-OTHER-001',
        ]);

        // A second asset of the user whose hidden name sorts before the first one: the order must not follow the name
        $user_asset_2 = $this->createItem($classname, [
            'name'        => 'AAA-LEAKNAME-002',
            'serial'      => 'LEAKSERIAL-002',
            'otherserial' => 'VISIBLE-OTHER-002',
            'users_id'    => $user_id,
            'entities_id' => $user_asset->fields['entities_id'],
        ]);

        // An asset of a group of the user, to exercise the second path
        $group = $this->createItem(\Group::class, [
            'name'        => 'HiddenFieldsGroup',
            'entities_id' => $user_asset->fields['entities_id'],
        ]);
        $this->createItem(\Group_User::class, [
            'users_id'  => $user_id,
            'groups_id' => $group->getID(),
        ]);
        $group_asset = $this->createItem($classname, [
            'name'        => 'LEAKNAME-GROUP-003',
            'serial'      => 'LEAKSERIAL-GROUP-003',
            'otherserial' => 'VISIBLE-OTHER-003',
            'users_id'    => 0,
            'entities_id' => $user_asset->fields['entities_id'],
        ]);
        $this->createItem(\Group_Item::class, [
            'itemtype'  => $classname,
            'items_id'  => $group_asset->getID(),
            'groups_id' => $group->getID(),
            'type'      => \Group_Item::GROUP_TYPE_NORMAL,
        ]);

        $extract_items = function (mixed $response) use ($classname): array {
            $this->assertIsArray($response);
            $items = [];
            foreach ($response['results'] as $entry) {
                foreach ($entry['children'] ?? [] as $child) {
                    if (($child['itemtype'] ?? null) === $classname) {
                        $items[$child['id']] = $child['text'];
                    }
                }
            }
            return $items;
        };

        // The form always posts the entity and the pagination
        $entity_id = (int) $user_asset->fields['entities_id'];
        $params = static fn(?string $text = null): array => ['userID' => $user_id, 'entity_restrict' => $entity_id, 'page' => 1, 'page_limit' => 100]
            + ($text === null ? [] : ['searchText' => $text]);

        $orig_linkuser_types = $CFG_GLPI['linkuser_types'];
        $orig_linkgroup_types = $CFG_GLPI['linkgroup_types'];
        $orig_helpdesk_hardware = $_SESSION['glpiactiveprofile']['helpdesk_hardware'];
        $orig_helpdesk_item_type = $_SESSION['glpiactiveprofile']['helpdesk_item_type'];
        $orig_show_group_hardware = $_SESSION['glpiactiveprofile']['show_group_hardware'] ?? 0;

        try {
            if (!in_array($classname, $CFG_GLPI['linkuser_types'], true)) {
                $CFG_GLPI['linkuser_types'][] = $classname;
            }
            if (!in_array($classname, $CFG_GLPI['linkgroup_types'], true)) {
                $CFG_GLPI['linkgroup_types'][] = $classname;
            }
            if (!in_array($classname, $_SESSION['glpiactiveprofile']['helpdesk_item_type'], true)) {
                $_SESSION['glpiactiveprofile']['helpdesk_item_type'][] = $classname;
            }
            $_SESSION['glpiactiveprofile']['helpdesk_hardware'] |= 2 ** \Ticket::HELPDESK_MY_HARDWARE;
            $_SESSION['glpiactiveprofile']['show_group_hardware'] = 1;

            // Hidden name: the label is "#<id>", the hidden serial is omitted, the visible otherserial is kept
            $all = Dropdown::getDropdownMyDevices($params(), false);
            $items = $extract_items($all);

            $user_key_1 = $classname . '_' . $user_asset->getID();
            $user_key_2 = $classname . '_' . $user_asset_2->getID();
            $group_key = $classname . '_' . $group_asset->getID();

            $this->assertSame([
                $user_key_1 => '#' . $user_asset->getID() . ' - VISIBLE-OTHER-001',
                $user_key_2 => '#' . $user_asset_2->getID() . ' - VISIBLE-OTHER-002',
                $group_key  => '#' . $group_asset->getID() . ' - VISIBLE-OTHER-003',
            ], $items);
            $this->assertStringNotContainsString('LEAK', json_encode($all));

            // The hidden values cannot be searched, in both paths
            foreach (['LEAKNAME', 'AAA-LEAKNAME', 'LEAKSERIAL'] as $secret) {
                $result = Dropdown::getDropdownMyDevices($params($secret), false);
                $this->assertSame([], $extract_items($result), "Search for the hidden value '$secret' must find nothing");
            }

            // The ID can be searched, with or without the prefix of the label, in both paths
            $search = fn(string $text): array => $extract_items(
                Dropdown::getDropdownMyDevices($params($text), false)
            );
            $this->assertSame(
                [$user_key_1 => '#' . $user_asset->getID() . ' - VISIBLE-OTHER-001'],
                $search('#' . $user_asset->getID())
            );
            $this->assertSame(
                [$group_key => '#' . $group_asset->getID() . ' - VISIBLE-OTHER-003'],
                $search((string) $group_asset->getID())
            );
            $this->assertSame(
                [$group_key => '#' . $group_asset->getID() . ' - VISIBLE-OTHER-003'],
                $search('#' . $group_asset->getID())
            );

            // A visible field can still be searched
            $this->assertSame(
                [$user_key_1 => '#' . $user_asset->getID() . ' - VISIBLE-OTHER-001'],
                $search('VISIBLE-OTHER-001')
            );
            $this->assertSame(
                [$group_key => '#' . $group_asset->getID() . ' - VISIBLE-OTHER-003'],
                $search('VISIBLE-OTHER-003')
            );
        } finally {
            $CFG_GLPI['linkuser_types'] = $orig_linkuser_types;
            $CFG_GLPI['linkgroup_types'] = $orig_linkgroup_types;
            $_SESSION['glpiactiveprofile']['helpdesk_hardware'] = $orig_helpdesk_hardware;
            $_SESSION['glpiactiveprofile']['helpdesk_item_type'] = $orig_helpdesk_item_type;
            $_SESSION['glpiactiveprofile']['show_group_hardware'] = $orig_show_group_hardware;
        }
    }

    public function testDropdownHelpersDoNotDiscloseHiddenFields(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, $hidden_classname, $hidden_asset] = $this->createHiddenFieldsAsset([$profile_id]);
        [, $control_classname, $control_asset] = $this->createHiddenFieldsAsset([$profile_id + 1000]);
        $table = $hidden_classname::getTable();

        // Name of the item
        $this->assertSame('#' . $hidden_asset->getID(), Dropdown::getDropdownName($table, $hidden_asset->getID()));
        $this->assertSame('LEAKNAME-001', Dropdown::getDropdownName($table, $control_asset->getID()));

        // Comments (tooltip)
        $this->assertStringNotContainsString('LEAKCOMMENT', Dropdown::getDropdownComments($table, $hidden_asset->getID()));
        $this->assertStringContainsString('LEAKCOMMENT', Dropdown::getDropdownComments($table, $control_asset->getID()));

        // "Find num" dropdown
        $find_num = function (string $classname, string $search): array {
            $_POST['searchText'] = $search;
            try {
                $post = [
                    'table' => $classname::getTable(),
                    'itemtype' => $classname,
                    'searchText' => $search,
                    'page' => 1,
                    'page_limit' => 100,
                    'entity_restrict' => -1,
                ];
                $post['_idor_token'] = Session::getNewIDORToken($classname, ['entity_restrict' => -1]);
                $values = Dropdown::getDropdownFindNum($post, false);
                $this->assertIsArray($values);
                return $values['results'];
            } finally {
                unset($_POST['searchText']);
            }
        };

        $results = $find_num($control_classname, 'LEAKNAME');
        $this->assertCount(1, $results);
        $this->assertStringContainsString('LEAKNAME-001', $results[0]['text']);
        $this->assertStringContainsString('LEAKSERIAL-001', $results[0]['text']);

        foreach (['LEAKNAME', 'LEAKSERIAL', 'LEAKCOMMENT'] as $search) {
            $this->assertSame([], $find_num($hidden_classname, $search), $search);
        }
        // Without search text, the label is the ID
        $results = $find_num($hidden_classname, '');
        $this->assertContains('#' . $hidden_asset->getID(), array_column($results, 'text'));
        $this->assertStringNotContainsString('LEAK', json_encode($results));
    }

    public function testChangesOfHiddenFieldsAreLogged(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, $classname, $asset] = $this->createHiddenFieldsAsset([$profile_id]);

        // The changes done by a profile that cannot see the field are logged, the search options of the profile are not used for that
        global $DB;
        $get_logs = static fn(): array => iterator_to_array($DB->request([
            'FROM' => \Log::getTable(),
            'WHERE' => ['itemtype' => $classname, 'items_id' => $asset->getID()],
        ]), false);
        $known_ids = array_column($get_logs(), 'id');

        $this->updateItem($classname, $asset->getID(), ['name' => 'LEAKNAME-CHANGED', 'serial' => 'LEAKSERIAL-CHANGED']);

        // Exactly the two changes are logged: the name (search option 1) and the serial (search option 5)
        $new_logs = array_values(array_filter($get_logs(), static fn(array $log): bool => !in_array($log['id'], $known_ids, true)));
        $changes = [];
        foreach ($new_logs as $log) {
            $changes[(int) $log['id_search_option']] = [$log['old_value'], $log['new_value']];
        }
        $this->assertCount(2, $new_logs);
        ksort($changes);
        $this->assertSame(
            [
                1 => ['LEAKNAME-001', 'LEAKNAME-CHANGED'],
                5 => ['LEAKSERIAL-001', 'LEAKSERIAL-CHANGED'],
            ],
            $changes
        );
    }

    public function testDropdownDisplayWithDoesNotDiscloseHiddenFields(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, $hidden_classname, $hidden_asset] = $this->createHiddenFieldsAsset([$profile_id]);
        [, $control_classname, $control_asset] = $this->createHiddenFieldsAsset([$profile_id + 1000]);

        // The inventory number is visible for both: it must be kept for the restricted profile
        $this->updateItem($hidden_classname, $hidden_asset->getID(), ['otherserial' => 'VISIBLEINVENTORY-001']);
        $this->updateItem($control_classname, $control_asset->getID(), ['otherserial' => 'VISIBLEINVENTORY-001']);

        $get_values = function (string $classname) {
            $displaywith = ['serial', 'otherserial'];
            $params = [
                'itemtype' => $classname,
                'searchText' => '',
                'display_emptychoice' => false,
                'page' => 1,
                'page_limit' => 100,
                'entity_restrict' => -1,
                'displaywith' => $displaywith,
            ];
            $params['_idor_token'] = Session::getNewIDORToken($classname, ['entity_restrict' => -1, 'displaywith' => $displaywith]);
            $values = Dropdown::getDropdownValue($params, false);
            $this->assertIsArray($values);
            return json_encode($values['results']);
        };

        $control_values = $get_values($control_classname);
        $this->assertStringContainsString('LEAKSERIAL-001', $control_values);
        $this->assertStringContainsString('VISIBLEINVENTORY-001', $control_values);

        $hidden_values = $get_values($hidden_classname);
        $this->assertStringContainsString('VISIBLEINVENTORY-001', $hidden_values);
        $this->assertStringContainsString('#' . $hidden_asset->getID(), $hidden_values);
        $this->assertStringNotContainsString('LEAKSERIAL', $hidden_values);
    }

    public function testDropdownFindNumIgnoresThePostedTable(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, $hidden_classname] = $this->createHiddenFieldsAsset([$profile_id]);
        $printer = $this->createItem(\Printer::class, [
            'name' => 'VISIBLE-PRINTER-001',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        // The IDOR token binds the itemtype, not the posted table: the rows of the shared table of the custom assets
        // must not be readable through the token of another itemtype (the table is the one of the asked itemtype)
        $get_result = function (string $table): array {
            $post = [
                'table' => $table,
                'itemtype' => \Printer::class,
                'searchText' => '',
                'page' => 1,
                'page_limit' => 100,
                'entity_restrict' => -1,
            ];
            $post['_idor_token'] = Session::getNewIDORToken(\Printer::class, ['entity_restrict' => -1]);
            $result = Dropdown::getDropdownFindNum($post, false);
            $this->assertIsArray($result);
            return $result;
        };

        $normal = $get_result(\Printer::getTable());
        $this->assertContains('VISIBLE-PRINTER-001', array_column($normal['results'], 'text'));
        $this->assertContains($printer->getID(), array_column($normal['results'], 'id'));

        // Only the posted table changes: the result is the same, and the custom assets are not read
        $forged = $get_result($hidden_classname::getTable());
        $this->assertSame($normal, $forged);
        $this->assertStringNotContainsString('LEAK', json_encode($forged));
    }

    public function testDropdownFindNumSearchesTheIdOfAnAssetWithAHiddenName(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        // name and serial are hidden: the label is "#<id>" and the ID is the only thing that can be searched
        [, $classname, $asset] = $this->createHiddenFieldsAsset([$profile_id]);
        $other_asset = $this->createItem($classname, [
            'name' => 'LEAKNAME-002',
            'serial' => 'LEAKSERIAL-002',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $search = function (string $text) use ($classname): array {
            // the posted values are strings, and the search text is read from the request
            $_POST['searchText'] = $text;
            try {
                $post = [
                    'itemtype' => $classname,
                    'searchText' => $text,
                    'page' => 1,
                    'page_limit' => 100,
                    'entity_restrict' => -1,
                ];
                $post['_idor_token'] = Session::getNewIDORToken($classname, ['entity_restrict' => -1]);
                $result = Dropdown::getDropdownFindNum($post, false);
            } finally {
                unset($_POST['searchText']);
            }
            $this->assertIsArray($result);
            $this->assertStringNotContainsString('LEAK', json_encode($result));
            return array_column($result['results'], 'text', 'id');
        };

        // The ID can be searched, with or without the prefix of its label
        foreach ([(string) $asset->getID(), '#' . $asset->getID()] as $text) {
            $found = $search($text);
            $this->assertArrayHasKey($asset->getID(), $found, $text);
            $this->assertArrayNotHasKey($other_asset->getID(), $found, $text);
            $this->assertStringContainsString('#' . $asset->getID(), $found[$asset->getID()]);
        }

        // The hidden values still cannot be searched
        $this->assertSame([], $search('LEAKNAME-001'));
        $this->assertSame([], $search('LEAKSERIAL-001'));

        // When the name is not hidden, the ID is searched as a number only (the "#" is not part of the label)
        [, $control_classname, $control_asset] = $this->createHiddenFieldsAsset([$profile_id + 1000]);
        $control_search = function (string $text) use ($control_classname): array {
            $_POST['searchText'] = $text;
            try {
                $post = [
                    'itemtype' => $control_classname,
                    'searchText' => $text,
                    'page' => 1,
                    'page_limit' => 100,
                    'entity_restrict' => -1,
                ];
                $post['_idor_token'] = Session::getNewIDORToken($control_classname, ['entity_restrict' => -1]);
                $result = Dropdown::getDropdownFindNum($post, false);
            } finally {
                unset($_POST['searchText']);
            }
            $this->assertIsArray($result);
            return array_column($result['results'], 'text', 'id');
        };
        $this->assertArrayHasKey($control_asset->getID(), $control_search((string) $control_asset->getID()));
        $this->assertArrayNotHasKey($control_asset->getID(), $control_search('#' . $control_asset->getID()));
    }

    public function testHistoryFilterListsDoNotDiscloseHiddenFields(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, $hidden_classname, $hidden_asset] = $this->createHiddenFieldsAsset([$profile_id]);
        [, $control_classname, $control_asset] = $this->createHiddenFieldsAsset([$profile_id + 1000]);
        $this->insertFieldLogs($hidden_classname, $hidden_asset);
        $this->insertFieldLogs($control_classname, $control_asset);

        // The user who changed hidden fields and the changed fields are not proposed as history filters
        $this->assertNotContains('tester', \Log::getDistinctUserNamesValuesInItemLog($hidden_asset));
        $this->assertContains('tester', \Log::getDistinctUserNamesValuesInItemLog($control_asset));

        $has_name_filter = static fn(array $values): bool => array_filter(
            array_keys($values),
            static fn($key) => str_contains((string) $key, 'id_search_option::1;')
        ) !== [];
        $this->assertFalse($has_name_filter(\Log::getDistinctAffectedFieldValuesInItemLog($hidden_asset)));
        $this->assertTrue($has_name_filter(\Log::getDistinctAffectedFieldValuesInItemLog($control_asset)));

        // The types of actions and the counter of the tab do not reveal the changes of hidden fields either
        $this->assertArrayNotHasKey(0, \Log::getDistinctLinkedActionValuesInItemLog($hidden_asset));
        $this->assertArrayHasKey(0, \Log::getDistinctLinkedActionValuesInItemLog($control_asset));

        $_SESSION['glpishow_count_on_tabs'] = 1;
        $tab_count = static function (Asset $asset): int {
            $tab = (new \Log())->getTabNameForItem($asset);
            return (int) filter_var(strip_tags(is_array($tab) ? implode(' ', $tab) : (string) $tab), FILTER_SANITIZE_NUMBER_INT);
        };
        $this->assertSame(4, $tab_count($control_asset) - $tab_count($hidden_asset));
    }

    public function testMetaSearchDoesNotDiscloseHiddenName(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, $hidden_classname, $hidden_asset] = $this->createHiddenFieldsAsset([$profile_id]);
        [, $control_classname, $control_asset] = $this->createHiddenFieldsAsset([$profile_id + 1000]);

        foreach ([[$hidden_classname, $hidden_asset], [$control_classname, $control_asset]] as [$classname, $asset]) {
            $ticket = $this->createItem(\Ticket::class, [
                'name' => 'meta search',
                'content' => 'meta search',
                'entities_id' => $this->getTestRootEntity(true),
            ], ['content']);
            $this->createItem(\Item_Ticket::class, [
                'tickets_id' => $ticket->getID(),
                'itemtype' => $classname,
                'items_id' => $asset->getID(),
            ]);
        }

        // The tickets can be searched on the name of their linked asset (join with an aliased table)
        $search = static function (string $classname, string $value): int {
            $data = SearchEngine::getData(\Ticket::class, [
                'criteria' => [['link' => 'AND', 'itemtype' => $classname, 'meta' => true, 'field' => 1, 'searchtype' => 'contains', 'value' => $value]],
                'reset' => 'reset',
            ], [2]);
            return $data['data']['totalcount'] ?? -1;
        };
        $this->assertSame(1, $search($control_classname, 'LEAKNAME'));
        $this->assertSame(0, $search($hidden_classname, 'LEAKNAME'));
    }

    public function testMapSearchWithHiddenLocation(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        $location = $this->createItem(\Location::class, [
            'name' => 'LEAKLOCATION',
            'latitude' => '48.8566',
            'longitude' => '2.3522',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $classnames = [];
        foreach (['hidden' => [$profile_id], 'visible' => [$profile_id + 1000]] as $key => $hidden_for_profiles) {
            $definition = $this->initAssetDefinition();
            $this->updateItem(
                AssetDefinition::class,
                $definition->getID(),
                [
                    'fields_display' => ['name', 'locations_id'],
                    'field_options' => ['locations_id' => ['hidden' => $hidden_for_profiles]],
                ],
                ['fields_display', 'field_options']
            );
            $this->login();
            $classname = $definition->getAssetClassName();
            $this->createItem($classname, [
                'name' => 'map asset',
                'locations_id' => $location->getID(),
                'entities_id' => $this->getTestRootEntity(true),
            ]);
            $classnames[$key] = $classname;
        }

        $has_map_control = static function (string $classname): bool {
            $data = SearchEngine::getData($classname, ['criteria' => [], 'as_map' => 0, 'reset' => 'reset']);
            ob_start();
            (new HTMLSearchOutput())->displayData($data);
            return str_contains(ob_get_clean(), 'id="show_as_map"');
        };

        // Control: the map is available when the location is visible
        $this->assertTrue($has_map_control($classnames['visible']));
        $data = SearchEngine::getData($classnames['visible'], ['criteria' => [], 'as_map' => 1, 'reset' => 'reset']);
        $this->assertSame(1, $data['data']['totalcount']);
        $this->assertSame(1, $data['search']['as_map']);
        $this->assertStringContainsString('LEAKLOCATION', json_encode($data['data']['rows']));

        // The location is hidden: the map is not available, and a crafted map request is handled as a list
        $this->assertFalse($has_map_control($classnames['hidden']));
        $data = SearchEngine::getData($classnames['hidden'], ['criteria' => [], 'as_map' => 1, 'reset' => 'reset']);
        $this->assertSame(1, $data['data']['totalcount']);
        $this->assertSame(0, $data['search']['as_map']);
        $this->assertStringNotContainsString('LEAKLOCATION', json_encode($data['data']['rows']));
    }

    public function testGroupedMetaCriterionOnHiddenFieldIsRemoved(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, $hidden_classname, $hidden_asset] = $this->createHiddenFieldsAsset([$profile_id]);
        $ticket = $this->createItem(\Ticket::class, [
            'name' => 'grouped meta search',
            'content' => 'grouped meta search',
            'entities_id' => $this->getTestRootEntity(true),
        ], ['content']);
        $this->createItem(\Item_Ticket::class, [
            'tickets_id' => $ticket->getID(),
            'itemtype' => $hidden_classname,
            'items_id' => $hidden_asset->getID(),
        ]);

        // Serial number (5) of the linked asset is hidden for the profile, inside a group (e.g. from a saved search)
        $hidden_criterion = ['link' => 'AND', 'itemtype' => $hidden_classname, 'meta' => true, 'field' => 5, 'searchtype' => 'contains', 'value' => 'LEAKSERIAL'];
        $data = SearchEngine::getData(\Ticket::class, [
            'criteria' => [
                [
                    'link' => 'AND',
                    'criteria' => [
                        $hidden_criterion,
                        ['link' => 'AND', 'field' => 1, 'searchtype' => 'contains', 'value' => 'grouped meta search'],
                    ],
                ],
                // Group that only contains the invalid criterion
                ['link' => 'AND', 'criteria' => [$hidden_criterion]],
            ],
            'reset' => 'reset',
        ], [2]);

        // The invalid criterion is removed, as it is at top level, and the valid sibling is kept
        $this->hasSessionMessages(WARNING, ['Some search criteria were removed because they are invalid']);
        $this->assertSame(1, $data['data']['totalcount']);
        $this->assertCount(1, $data['search']['criteria']);
        $this->assertSame(
            [['link' => 'AND', 'field' => 1, 'searchtype' => 'contains', 'value' => 'grouped meta search']],
            array_values($data['search']['criteria'][0]['criteria'])
        );
    }

    public function testLinkedAssetNameIsNotDisclosedByAnotherAssetSearch(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, $hidden_classname, $hidden_asset] = $this->createHiddenFieldsAsset([$profile_id]);
        [, $control_classname, $control_asset] = $this->createHiddenFieldsAsset([$profile_id + 1000]);

        // Assets of another definition that have a dropdown custom field targeting the previous assets
        $linking_assets = [];
        foreach ([[$hidden_classname, $hidden_asset], [$control_classname, $control_asset]] as [$target_classname, $target]) {
            $linking_definition = $this->initAssetDefinition();
            $this->createItem(CustomFieldDefinition::class, [
                'assets_assetdefinitions_id' => $linking_definition->getID(),
                'system_name' => 'linked',
                'label' => 'Linked',
                'type' => DropdownType::class,
                'itemtype' => $target_classname,
            ]);
            $this->updateItem(
                AssetDefinition::class,
                $linking_definition->getID(),
                ['fields_display' => ['name', 'custom_linked']],
                ['fields_display']
            );
            $linking_definition->getFromDB($linking_definition->getID());
            $this->login();

            $linking_classname = $linking_definition->getAssetClassName();
            $this->createItem($linking_classname, [
                'name' => 'linking asset',
                'custom_linked' => $target->getID(),
                'entities_id' => $this->getTestRootEntity(true),
            ], ['custom_linked']);
            $linking_assets[$target_classname] = $linking_classname;
        }

        $get_linked_option_id = function (string $classname): int {
            /** @var class-string<Asset> $classname */
            $option_id = $this->getCustomFieldOptionId($classname, 'Linked');
            $this->assertNotNull($option_id);
            return $option_id;
        };
        $search = static function (string $classname, int $option_id, string $value): array {
            return SearchEngine::getData($classname, [
                'criteria' => [['field' => $option_id, 'searchtype' => 'contains', 'value' => $value]],
            ], [$option_id]);
        };

        // Control: the name of the targeted asset can be displayed and searched when it is not hidden
        $control_linking_classname = $linking_assets[$control_classname];
        $control_option_id = $get_linked_option_id($control_linking_classname);
        $data = $search($control_linking_classname, $control_option_id, 'LEAKNAME');
        $this->assertCount(1, $data['data']['rows']);
        $this->assertStringContainsString('LEAKNAME-001', json_encode($data['data']['rows']));

        // The name of the targeted asset is hidden: it must neither be displayed nor be usable as a search oracle
        $hidden_linking_classname = $linking_assets[$hidden_classname];
        $hidden_option_id = $get_linked_option_id($hidden_linking_classname);
        $data = $search($hidden_linking_classname, $hidden_option_id, 'LEAKNAME');
        $this->assertCount(0, $data['data']['rows']);

        $data = $search($hidden_linking_classname, $hidden_option_id, '#');
        $this->assertCount(1, $data['data']['rows']);
        $this->assertStringNotContainsString('LEAKNAME', json_encode($data['data']['rows']));
    }

    /**
     * Create an asset definition having a dropdown custom field targeting the given asset class, and an asset of this
     * definition linked to the given target asset.
     *
     * @param class-string<Asset> $target_classname
     * @param int|int[] $linked_id
     *
     * @return class-string<Asset>
     */
    private function createLinkingAsset(string $target_classname, int|array $linked_id, bool $multiple = false): string
    {
        $linking_definition = $this->initAssetDefinition();
        $this->createItem(CustomFieldDefinition::class, [
            'assets_assetdefinitions_id' => $linking_definition->getID(),
            'system_name' => 'linked',
            'label' => 'Linked',
            'type' => DropdownType::class,
            'itemtype' => $target_classname,
            'field_options' => ['multiple' => $multiple],
        ], ['field_options']);
        $this->updateItem(
            AssetDefinition::class,
            $linking_definition->getID(),
            ['fields_display' => ['name', 'custom_linked']],
            ['fields_display']
        );
        $linking_definition->getFromDB($linking_definition->getID());
        $this->login();

        $linking_classname = $linking_definition->getAssetClassName();
        $this->createItem($linking_classname, [
            'name' => 'linking asset',
            'custom_linked' => $multiple ? (array) $linked_id : $linked_id,
            'entities_id' => $this->getTestRootEntity(true),
        ], ['custom_linked']);

        return $linking_classname;
    }

    public function testSelfLinkedAssetNameIsNotDisclosedBySearch(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        // Definition whose name is hidden, with a dropdown custom field targeting its own assets
        [$definition, $classname, $asset] = $this->createHiddenFieldsAsset([$profile_id]);
        $this->createItem(CustomFieldDefinition::class, [
            'assets_assetdefinitions_id' => $definition->getID(),
            'system_name' => 'parent',
            'label' => 'Parent',
            'type' => DropdownType::class,
            'itemtype' => $classname,
            'field_options' => ['multiple' => false],
        ], ['field_options']);
        $this->updateItem(
            AssetDefinition::class,
            $definition->getID(),
            [
                'fields_display' => ['name', 'comment', 'serial', 'custom_parent'],
                'field_options' => [
                    'name' => ['hidden' => [$profile_id]],
                    'comment' => ['hidden' => [$profile_id]],
                    'serial' => ['hidden' => [$profile_id]],
                ],
            ],
            ['fields_display', 'field_options']
        );
        $definition->getFromDB($definition->getID());
        // The search options of this class were already built before the field was added
        SearchOption::clearSearchOptionCache($classname);
        $this->login();

        $this->createItem($classname, [
            'name' => 'LEAKNAME-002',
            'custom_parent' => $asset->getID(),
            'entities_id' => $this->getTestRootEntity(true),
        ], ['custom_parent']);

        // The name of the targeted asset (same definition) is hidden: it must neither be usable as a search oracle...
        $option_id = $this->getCustomFieldOptionId($classname, 'Parent');
        $this->assertNotNull($option_id);
        $search = static fn(string $value): array => SearchEngine::getData($classname, [
            'criteria' => [['field' => $option_id, 'searchtype' => 'contains', 'value' => $value]],
        ], [$option_id]);
        $this->assertCount(0, $search('LEAKNAME-001')['data']['rows']);
        // ... nor displayed (its ID is displayed instead)
        $data = $search('#');
        $this->assertCount(1, $data['data']['rows']);
        $this->assertStringNotContainsString('LEAKNAME-001', json_encode($data['data']['rows']));
        // The ID label of the parent is actually displayed, and the own (hidden) name of the row is not
        $this->assertStringContainsString('#' . $asset->getID(), json_encode($data['data']['rows']));
        $this->assertStringNotContainsString('LEAKNAME-002', json_encode($data['data']['rows']));
    }

    public function testHiddenNameOfSearchedAssetDoesNotRemoveDropdownToAssetWithVisibleName(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        // Target definition: everything is visible for the active profile
        [, $target_classname, $target_asset] = $this->createHiddenFieldsAsset([$profile_id + 1000]);

        // Searched definition: its own name is hidden, and it has a dropdown targeting the visible assets above
        [$definition, $classname] = $this->createHiddenFieldsAsset([$profile_id]);
        $this->createItem(CustomFieldDefinition::class, [
            'assets_assetdefinitions_id' => $definition->getID(),
            'system_name' => 'linked',
            'label' => 'Linked',
            'type' => DropdownType::class,
            'itemtype' => $target_classname,
            'field_options' => ['multiple' => false],
        ], ['field_options']);
        $this->updateItem(
            AssetDefinition::class,
            $definition->getID(),
            [
                'fields_display' => ['name', 'comment', 'serial', 'custom_linked'],
                'field_options' => [
                    'name' => ['hidden' => [$profile_id]],
                    'comment' => ['hidden' => [$profile_id]],
                    'serial' => ['hidden' => [$profile_id]],
                ],
            ],
            ['fields_display', 'field_options']
        );
        $definition->getFromDB($definition->getID());
        SearchOption::clearSearchOptionCache($classname);
        $this->login();

        $this->createItem($classname, [
            'name' => 'LEAKNAME-002',
            'custom_linked' => $target_asset->getID(),
            'entities_id' => $this->getTestRootEntity(true),
        ], ['custom_linked']);

        // The name of the searched asset is hidden, but the name of the targeted asset is not: the option stays usable
        $option_id = $this->getCustomFieldOptionId($classname, 'Linked');
        $this->assertNotNull($option_id);
        $data = SearchEngine::getData($classname, [
            'criteria' => [['field' => $option_id, 'searchtype' => 'contains', 'value' => 'LEAKNAME-001']],
        ], [$option_id]);
        $this->assertCount(1, $data['data']['rows']);
        // The hidden name of the searched asset itself is still not disclosed
        $this->assertStringNotContainsString('LEAKNAME-002', json_encode($data['data']['rows']));
    }

    public function testLinkedAssetOfAnotherDefinitionDoesNotDiscloseItsHiddenName(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        // Target with a visible name, and another definition whose name is hidden
        [, $visible_classname] = $this->createHiddenFieldsAsset([$profile_id + 1000]);
        [, , $hidden_asset] = $this->createHiddenFieldsAsset([$profile_id]);

        // The stored value is only cast to an integer: it can be the ID of an asset of another definition
        $linking_classname = $this->createLinkingAsset($visible_classname, $hidden_asset->getID());

        $option_id = $this->getCustomFieldOptionId($linking_classname, 'Linked');
        $this->assertNotNull($option_id);

        $data = SearchEngine::getData($linking_classname, [
            'criteria' => [['field' => $option_id, 'searchtype' => 'contains', 'value' => 'LEAKNAME']],
        ], [$option_id]);
        $this->assertCount(0, $data['data']['rows']);

        $data = SearchEngine::getData($linking_classname, ['criteria' => []], [$option_id]);
        $this->assertCount(1, $data['data']['rows']);
        $this->assertStringNotContainsString('LEAKNAME', json_encode($data['data']['rows']));
    }

    public function testEmptySearchWithHiddenName(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, $hidden_classname, $hidden_asset] = $this->createHiddenFieldsAsset([$profile_id]);
        $linking_classname = $this->createLinkingAsset($hidden_classname, $hidden_asset->getID());

        $linked_option_id = $this->getCustomFieldOptionId($linking_classname, 'Linked');
        $this->assertNotNull($linked_option_id);

        // The "is empty" search (`searchtype` = `empty`) is applied on the computed name: it must not crash,
        // nor disclose the name. It is done on the name of the asset itself and on the name of a linked asset.
        foreach ([[$hidden_classname, 1], [$linking_classname, $linked_option_id]] as [$classname, $option_id]) {
            // The displayed value is the ID, so it is never empty
            $data = SearchEngine::getData($classname, [
                'criteria' => [['field' => $option_id, 'searchtype' => 'empty', 'value' => 'null']],
                'reset' => 'reset',
            ], [$option_id]);
            $this->assertCount(0, $data['data']['rows']);

            // Negated: the asset is found, without disclosing its name
            $data = SearchEngine::getData($classname, [
                'criteria' => [['link' => 'AND NOT', 'field' => $option_id, 'searchtype' => 'empty', 'value' => 'null']],
                'reset' => 'reset',
            ], [$option_id]);
            $this->assertGreaterThanOrEqual(1, count($data['data']['rows']));
            $this->assertStringNotContainsString('LEAKNAME', json_encode($data['data']['rows']));
        }
    }

    public function testEmptySearchOnLinkedAssetWithHiddenNameDistinguishesEmptyDropdown(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, $hidden_classname, $hidden_asset] = $this->createHiddenFieldsAsset([$profile_id]);
        $linking_classname = $this->createLinkingAsset($hidden_classname, $hidden_asset->getID());
        // Second asset of the same definition, without any linked asset
        $empty_asset = $this->createItem($linking_classname, [
            'name' => 'unlinked asset',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $option_id = $this->getCustomFieldOptionId($linking_classname, 'Linked');
        $this->assertNotNull($option_id);

        $found_names = function (string $link) use ($linking_classname, $option_id): array {
            $data = SearchEngine::getData($linking_classname, [
                'criteria' => [['link' => $link, 'field' => $option_id, 'searchtype' => 'empty', 'value' => 'null']],
                'reset' => 'reset',
            ], [$option_id]);
            $json = json_encode($data['data']['rows']);
            $this->assertStringNotContainsString('LEAKNAME', $json);
            return array_map(
                fn($row) => (int) $row['id'],
                $data['data']['rows']
            );
        };

        // Empty dropdown: only the unlinked asset
        $this->assertSame([$empty_asset->getID()], $found_names('AND'));
        // Not empty: only the asset linked to the (hidden) asset
        $not_empty = $found_names('AND NOT');
        $this->assertCount(1, $not_empty);
        $this->assertNotContains($empty_asset->getID(), $not_empty);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function linkedMaskedNameSearchTypesProvider(): iterable
    {
        yield 'single value' => [false];
        yield 'multiple values' => [true];
    }

    #[DataProvider('linkedMaskedNameSearchTypesProvider')]
    public function testMaskedLinkedNameSupportsEverySearchType(bool $multiple): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, $hidden_classname, $hidden_asset] = $this->createHiddenFieldsAsset([$profile_id]);
        $linking_classname = $this->createLinkingAsset($hidden_classname, $hidden_asset->getID(), $multiple);
        $option_id = $this->getCustomFieldOptionId($linking_classname, 'Linked');
        $this->assertNotNull($option_id);

        // Second source asset, linked to another target asset
        $linking_asset_id = getItemByTypeName($linking_classname, 'linking asset', true);
        $other_target = $this->createItem($hidden_classname, [
            'name' => 'LEAKNAME-OTHER',
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $other_linking_asset = $this->createItem($linking_classname, [
            'name' => 'other linking asset',
            'custom_linked' => $multiple ? [$other_target->getID()] : $other_target->getID(),
            'entities_id' => $this->getTestRootEntity(true),
        ], ['custom_linked']);

        $search = static fn(array $criterion, ?array $sort = null): array => SearchEngine::getData($linking_classname, [
            'criteria' => [$criterion],
            'reset' => 'reset',
        ] + ($sort === null ? [] : $sort), [$option_id]);

        // None of them may fail, nor disclose the hidden name
        $cases = [
            'contains the ID label' => [['field' => $option_id, 'searchtype' => 'contains', 'value' => '#'], 2],
            'does not contain the name' => [['link' => 'AND NOT', 'field' => $option_id, 'searchtype' => 'contains', 'value' => 'LEAKNAME'], 2],
            'does not contain the ID label' => [['link' => 'AND NOT', 'field' => $option_id, 'searchtype' => 'contains', 'value' => '#'], null],
            'equals the name' => [['field' => $option_id, 'searchtype' => 'equals', 'value' => 'LEAKNAME-001'], 0],
        ];
        foreach ($cases as $label => [$criterion, $expected_count]) {
            $data = $search($criterion);
            $this->assertStringNotContainsString('LEAKNAME', json_encode($data['data']['rows']), $label);
            if ($expected_count !== null) {
                $this->assertCount($expected_count, $data['data']['rows'], $label);
            }
        }

        // The ID equality is applied on the linked asset: only the matching source asset is found (or excluded)
        $id_cases = [
            'equals the asset' => ['equals', [$linking_asset_id]],
            'not equals the asset' => ['notequals', [$other_linking_asset->getID()]],
        ];
        foreach ($id_cases as $label => [$searchtype, $expected_ids]) {
            $data = $search(['field' => $option_id, 'searchtype' => $searchtype, 'value' => $hidden_asset->getID()]);
            $this->assertStringNotContainsString('LEAKNAME', json_encode($data['data']['rows']), $label);
            $this->assertSame($expected_ids, array_map(static fn($row) => (int) $row['id'], $data['data']['rows']), $label);
        }

        // Sorting on the masked column must not fail either
        $data = SearchEngine::getData($linking_classname, [
            'criteria' => [['field' => 'view', 'searchtype' => 'contains', 'value' => '']],
            'sort' => [$option_id],
            'order' => ['ASC'],
        ], [$option_id]);
        $this->assertStringNotContainsString('LEAKNAME', json_encode($data['data']['rows']));
    }

    public function testLinkedAssetsWithMultipleValuesDoNotDiscloseHiddenName(): void
    {
        $this->login();
        $profile_id = Session::getCurrentProfile()->getID();

        [, $hidden_classname, $hidden_asset] = $this->createHiddenFieldsAsset([$profile_id]);
        [, $visible_classname, $visible_asset] = $this->createHiddenFieldsAsset([$profile_id + 1000]);

        $search = static fn(string $classname, int $option_id, string $value): array => SearchEngine::getData($classname, [
            'criteria' => [['field' => $option_id, 'searchtype' => 'contains', 'value' => $value]],
        ], [$option_id]);

        // Control: the name of a visible target is displayed and searchable
        $control_classname = $this->createLinkingAsset($visible_classname, $visible_asset->getID(), true);
        $control_option_id = $this->getCustomFieldOptionId($control_classname, 'Linked');
        $this->assertNotNull($control_option_id);
        $data = $search($control_classname, $control_option_id, 'LEAKNAME');
        $this->assertCount(1, $data['data']['rows']);
        $this->assertStringContainsString('LEAKNAME-001', json_encode($data['data']['rows']));

        // Hidden name of the target
        $hidden_linking_classname = $this->createLinkingAsset($hidden_classname, $hidden_asset->getID(), true);
        $hidden_option_id = $this->getCustomFieldOptionId($hidden_linking_classname, 'Linked');
        $this->assertNotNull($hidden_option_id);
        $data = $search($hidden_linking_classname, $hidden_option_id, 'LEAKNAME');
        $this->assertCount(0, $data['data']['rows']);
        $data = $search($hidden_linking_classname, $hidden_option_id, '#');
        $this->assertCount(1, $data['data']['rows']);
        $this->assertStringNotContainsString('LEAKNAME', json_encode($data['data']['rows']));

        // Asset of another definition than the one targeted by the field
        $foreign_classname = $this->createLinkingAsset($visible_classname, $hidden_asset->getID(), true);
        $foreign_option_id = $this->getCustomFieldOptionId($foreign_classname, 'Linked');
        $this->assertNotNull($foreign_option_id);
        $data = $search($foreign_classname, $foreign_option_id, 'LEAKNAME');
        $this->assertCount(0, $data['data']['rows']);

        // List containing a valid asset and an asset of another definition: only the valid one is kept
        $this->updateItem($hidden_classname, $hidden_asset->getID(), ['name' => 'FOREIGN-SECRET-NAME']);
        $mixed_classname = $this->createLinkingAsset(
            $visible_classname,
            [$visible_asset->getID(), $hidden_asset->getID()],
            true
        );
        $mixed_option_id = $this->getCustomFieldOptionId($mixed_classname, 'Linked');
        $this->assertNotNull($mixed_option_id);
        $data = $search($mixed_classname, $mixed_option_id, 'LEAKNAME');
        $this->assertCount(1, $data['data']['rows']);
        $this->assertStringContainsString('LEAKNAME-001', json_encode($data['data']['rows']));
        $this->assertStringNotContainsString('FOREIGN-SECRET-NAME', json_encode($data['data']['rows']));
        $data = $search($mixed_classname, $mixed_option_id, 'FOREIGN-SECRET');
        $this->assertCount(0, $data['data']['rows']);
    }

    public function testAbstractAssetClassIsNotRestricted(): void
    {
        $this->login();

        // The abstract class (returned by `getItemTypeForTable("glpi_assets_assets")`) has no definition, so nothing is hidden for it
        $this->assertSame([], Asset::getHiddenFieldKeysForCurrentProfile());
    }
}
