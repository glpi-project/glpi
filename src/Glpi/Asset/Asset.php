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

namespace Glpi\Asset;

use CommonDBTM;
use Dropdown;
use Entity;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Asset\CustomFieldType\TextType;
use Glpi\CustomObject\AbstractDefinition;
use Glpi\CustomObject\CustomObjectTrait;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryFunction;
use Glpi\Features\AssignableItem;
use Glpi\Features\AssignableItemInterface;
use Glpi\Features\Clonable;
use Glpi\Features\DCBreadcrumb;
use Glpi\Features\Inventoriable;
use Glpi\Features\StateInterface;
use Glpi\Search\SearchOption;
use Group;
use Group_Item;
use InvalidArgumentException;
use Location;
use Log;
use Manufacturer;
use RuntimeException;
use Safe\Exceptions\JsonException;
use Session;
use State;
use User;

use function Safe\json_decode;
use function Safe\json_encode;

abstract class Asset extends CommonDBTM implements AssignableItemInterface, StateInterface
{
    use CustomObjectTrait;

    use AssignableItem {
        getEmpty as getEmptyFromAssignableItem;
        post_getFromDB as post_getFromDBFromAssignableItem;
        post_addItem as post_addItemFromAssignableItem;
        post_updateItem as post_updateItemFromAssignableItem;
        canView as canViewFromAssignableItem;
    }
    /** @use Clonable<static> */
    use Clonable;
    use \Glpi\Features\State;
    use Inventoriable;
    use DCBreadcrumb;

    /**
     * Asset definition system name.
     *
     * Must be defined here to make PHPStan happy (see https://github.com/phpstan/phpstan/issues/8808).
     * Must be defined by child class too to ensure that assigning a value to this property will affect
     * each child classe independently.
     */
    protected static string $definition_system_name;

    final public function __construct()
    {
        foreach (static::getDefinition()->getEnabledCapacities() as $capacity) {
            $capacity->onObjectInstanciation($this, static::getDefinition()->getCapacityConfiguration($capacity::class));
        }
    }

    public static function canView(): bool
    {
        if (!static::canViewFromAssignableItem()) {
            return false;
        }
        return (bool) static::getDefinition()->fields['is_active'];
    }

    /**
     * Get the asset definition related to concrete class.
     *
     * @return AssetDefinition
     */
    public static function getDefinition(): AssetDefinition
    {
        $definition = AssetDefinitionManager::getInstance()->getDefinition(static::$definition_system_name);
        if (!($definition instanceof AssetDefinition)) {
            throw new RuntimeException('Asset definition is expected to be defined in concrete class.');
        }

        return $definition;
    }

    /**
     * @return AssetDefinition
     */
    public static function getDefinitionClassInstance(): AbstractDefinition
    {
        return new AssetDefinition();
    }

    public static function getSectorizedDetails(): array
    {
        return ['assets', static::getDefinition()->getAssetClassName()];
    }

    public function useDeletedToLockIfDynamic()
    {
        return false;
    }

    public function rawSearchOptions()
    {
        $search_options = parent::rawSearchOptions();

        $search_options = array_merge($search_options, Location::rawSearchOptionsToAdd());

        $asset_model_class = static::getDefinition()->getAssetModelClassName();
        $asset_type_class = static::getDefinition()->getAssetTypeClassName();

        $search_options[] = [
            'id'            => '2',
            'table'         => $this->getTable(),
            'field'         => 'id',
            'name'          => __('ID'),
            'massiveaction' => false,
            'datatype'      => 'number',
        ];

        $search_options[] = [
            'id'        => '4',
            'table'     => $asset_type_class::getTable(),
            'field'     => 'name',
            'name'      => $asset_type_class::getFieldLabel(),
            'datatype'  => 'dropdown',
            // Search class could not be able to retrieve the concrete type class when using `getItemTypeForTable()`
            // so we have to define an `itemtype` here.
            'itemtype'  => $asset_type_class,
        ];

        $search_options[] = [
            'id'        => '40',
            'table'     => $asset_model_class::getTable(),
            'field'     => 'name',
            'name'      => $asset_model_class::getFieldLabel(),
            'datatype'  => 'dropdown',
            // Search class could not be able to retrieve the concrete model class when using `getItemTypeForTable()`
            // so we have to define an `itemtype` here.
            'itemtype'  => $asset_model_class,
        ];

        $search_options[] = [
            'id'                 => '31',
            'table'              => State::getTable(),
            'field'              => 'completename',
            'name'               => __('Status'),
            'datatype'           => 'dropdown',
            'condition'          => $this->getStateVisibilityCriteria(),
        ];

        $search_options[] = [
            'id'                 => '5',
            'table'              => $this->getTable(),
            'field'              => 'serial',
            'name'               => __('Serial number'),
            'datatype'           => 'string',
        ];

        $search_options[] = [
            'id'                 => '6',
            'table'              => $this->getTable(),
            'field'              => 'otherserial',
            'name'               => __('Inventory number'),
            'datatype'           => 'string',
        ];

        $search_options[] = [
            'id'                 => '16',
            'table'              => $this->getTable(),
            'field'              => 'comment',
            'name'               => _n('Comment', 'Comments', Session::getPluralNumber()),
            'datatype'           => 'text',
        ];

        $search_options[] = [
            'id'                 => '7',
            'table'              => $this->getTable(),
            'field'              => 'contact',
            'name'               => __('Alternate username'),
            'datatype'           => 'string',
        ];

        $search_options[] = [
            'id'                 => '8',
            'table'              => $this->getTable(),
            'field'              => 'contact_num',
            'name'               => __('Alternate username number'),
            'datatype'           => 'string',
        ];

        $search_options[] = [
            'id'                 => '70',
            'table'              => User::getTable(),
            'field'              => 'name',
            'name'               => User::getTypeName(1),
            'datatype'           => 'dropdown',
            'right'              => 'all',
        ];

        $search_options[] = [
            'id'                 => '71',
            'table'              => Group::getTable(),
            'field'              => 'completename',
            'name'               => Group::getTypeName(1),
            'condition'          => ['is_itemgroup' => 1],
            'joinparams'         => [
                'beforejoin'         => [
                    'table'              => 'glpi_groups_items',
                    'joinparams'         => [
                        'jointype'           => 'itemtype_item',
                        'condition'          => ['NEWTABLE.type' => Group_Item::GROUP_TYPE_NORMAL],
                    ],
                ],
            ],
            'forcegroupby'       => true,
            'massiveaction'      => false,
            'datatype'           => 'dropdown',
        ];

        $search_options[] = [
            'id'                 => '19',
            'table'              => $this->getTable(),
            'field'              => 'date_mod',
            'name'               => __('Last update'),
            'datatype'           => 'datetime',
            'massiveaction'      => false,
        ];

        $search_options[] = [
            'id'                 => '121',
            'table'              => $this->getTable(),
            'field'              => 'date_creation',
            'name'               => __('Creation date'),
            'datatype'           => 'datetime',
            'massiveaction'      => false,
        ];


        $search_options[] = [
            'id'                 => '23',
            'table'              => Manufacturer::getTable(),
            'field'              => 'name',
            'name'               => Manufacturer::getTypeName(1),
            'datatype'           => 'dropdown',
        ];

        $search_options[] = [
            'id'                 => '24',
            'table'              => User::getTable(),
            'field'              => 'name',
            'linkfield'          => 'users_id_tech',
            'name'               => __('Technician in charge of the hardware'),
            'datatype'           => 'dropdown',
            'right'              => 'own_ticket',
        ];

        $search_options[] = [
            'id'                 => '49',
            'table'              => Group::getTable(),
            'field'              => 'completename',
            'name'               => __('Group in charge of the hardware'),
            'condition'          => ['is_assign' => 1],
            'joinparams'         => [
                'beforejoin'         => [
                    'table'              => 'glpi_groups_items',
                    'joinparams'         => [
                        'jointype'           => 'itemtype_item',
                        'condition'          => ['NEWTABLE.type' => Group_Item::GROUP_TYPE_TECH],
                    ],
                ],
            ],
            'forcegroupby'       => true,
            'massiveaction'      => false,
            'datatype'           => 'dropdown',
        ];

        $search_options[] = [
            'id'                 => '65',
            'table'              => $this->getTable(),
            'field'              => 'template_name',
            'name'               => __('Template name'),
            'datatype'           => 'text',
            'massiveaction'      => false,
            'nosearch'           => true,
            'nodisplay'          => true,
        ];

        $search_options[] = [
            'id'                 => '80',
            'table'              => Entity::getTable(),
            'field'              => 'completename',
            'name'               => Entity::getTypeName(1),
            'datatype'           => 'dropdown',
        ];

        $search_options[] = [
            'id'                 => '250',
            'table'              => $this->getTable(),
            'field'              => AssetDefinition::getForeignKeyField(),
            'name'               => AssetDefinition::getTypeName(),
            'massiveaction'      => false,
            'nosearch'           => true,
            'nodisplay'          => true,
        ];

        foreach (static::getDefinition()->getEnabledCapacities() as $capacity) {
            array_push($search_options, ...$capacity->getSearchOptions(static::class));
        }

        $search_options = $this->amendSearchOptions($search_options);

        $search_options[] = [
            'id' => 'customfields',
            'name' => _n('Custom field', 'Custom fields', Session::getPluralNumber()),
        ];
        $custom_fields = static::getDefinition()->getCustomFieldDefinitions();
        foreach ($custom_fields as $custom_field) {
            $opt = $custom_field->getFieldType()->getSearchOption();
            if ($opt !== null) {
                $opt['itemtype'] ??= static::class;
                $search_options[] = $opt;
            }
        }

        return $search_options;
    }

    /**
     * @return string[]
     */
    public function getUnallowedFieldsForUnicity()
    {
        $not_allowed = parent::getUnallowedFieldsForUnicity();
        $not_allowed[] = AssetDefinition::getForeignKeyField();
        return $not_allowed;
    }

    public function getFormFields(): array
    {
        $all_fields = array_keys(static::getDefinition()->getAllFields());
        $fields_display = static::getDefinition()->getDecodedFieldsField();
        $shown_fields = array_column($fields_display, 'key');
        return array_filter($shown_fields, static fn($f) => in_array($f, $all_fields, true));
    }

    /**
     * Check whether a field is hidden for the active profile.
     *
     * The restriction configured with the "Hidden for these profiles" option must be applied on every path
     * that discloses the field value, not only when the form is rendered.
     *
     * @param string $key Core field key (e.g. `name`) or custom field key prefixed by `custom_` (e.g. `custom_my_field`).
     */
    public static function isFieldHiddenForCurrentProfile(string $key): bool
    {
        return in_array($key, static::getHiddenFieldKeysForCurrentProfile(), true);
    }

    /**
     * Get the keys of the fields that are hidden for the active profile.
     *
     * @return string[] Core field keys and custom field keys (prefixed by `custom_`).
     */
    public static function getHiddenFieldKeysForCurrentProfile(): array
    {
        if (Session::isCron() || !isset($_SESSION['glpiactiveprofile']['id'])) {
            // No active profile, there is nothing to hide
            return [];
        }

        if (static::class === self::class) {
            // The abstract class has no definition
            return [];
        }

        $definition = static::getDefinition();
        $hidden_keys = [];

        $core_fields = $definition->getAllFields();
        foreach ($definition->getDecodedFieldsField() as $field) {
            if (!array_key_exists($field['key'], $core_fields)) {
                // Field is not available anymore (e.g. it depends on a capacity that has been disabled)
                continue;
            }
            $f = new CustomFieldDefinition();
            $f->fields['system_name'] = $field['key'];
            $f->fields['type'] = $core_fields[$field['key']]['type'];
            $f->fields['field_options'] = $field['field_options'] ?? [];
            if ($f->getFieldType()->getOptionValues()['hidden'] ?? false) {
                $hidden_keys[] = $field['key'];
            }
        }

        // Fields linked to an inactive custom asset or dropdown are included, as their values are still stored
        foreach ($definition->getCustomFieldDefinitions(true) as $custom_field) {
            if ($custom_field->getFieldType()->getOptionValues()['hidden'] ?? false) {
                $hidden_keys[] = 'custom_' . $custom_field->fields['system_name'];
            }
        }

        return $hidden_keys;
    }

    /**
     * Get the keys of the fields that are hidden for the active profile, for the asset described by the given row
     * of the assets table (used by the code that only knows the table, like the dropdown helpers).
     *
     * @param array<string, mixed> $row
     *
     * @return string[]
     */
    public static function getHiddenFieldKeysForRow(array $row): array
    {
        $definitions_id = (int) ($row[AssetDefinition::getForeignKeyField()] ?? 0);

        // The definitions are already loaded by the manager, no need for an extra query.
        foreach (AssetDefinitionManager::getInstance()->getDefinitions() as $definition) {
            if ($definition->getID() === $definitions_id) {
                return $definition->getAssetClassName()::getHiddenFieldKeysForCurrentProfile();
            }
        }

        return [];
    }

    /**
     * Get the IDs of the search options that would disclose a field hidden for the active profile.
     *
     * @param array<int|string, mixed>|null $options Search options of the asset class (not restricted for the profile),
     *                                               retrieved when not provided.
     *
     * @return string[]
     */
    public static function getHiddenSearchOptionIdsForCurrentProfile(?array $options = null): array
    {
        $hidden_keys = static::getHiddenFieldKeysForCurrentProfile();
        if ($hidden_keys === []) {
            return [];
        }

        $options ??= SearchOption::getOptionsForItemtype(static::class, true, false);

        $definition = static::getDefinition();
        $core_fields_option_ids = [
            'name'             => [1],
            'serial'           => [5],
            'otherserial'      => [6],
            'contact'          => [7],
            'contact_num'      => [8],
            'comment'          => [16],
            'manufacturers_id' => [23],
            'users_id_tech'    => [24],
            'states_id'        => [31],
            'groups_id_tech'   => [49],
            'users_id'         => [70],
            'groups_id'        => [71],
            $definition->getAssetTypeClassName()::getForeignKeyField()  => [4],
            $definition->getAssetModelClassName()::getForeignKeyField() => [40],
        ];
        $mapped_option_ids = array_merge(...array_values($core_fields_option_ids));

        $option_ids = [];
        foreach ($hidden_keys as $key) {
            if ($key === 'locations_id') {
                foreach (Location::rawSearchOptionsToAdd() as $location_option) {
                    $option_ids[] = (string) $location_option['id'];
                }
            } else {
                foreach ($core_fields_option_ids[$key] ?? [] as $option_id) {
                    $option_ids[] = (string) $option_id;
                }
            }
        }

        foreach ($options as $option_id => $option) {
            if (!is_array($option)) {
                continue;
            }
            $field_definition = $option['field_definition'] ?? null;
            $is_unmapped_core_option = !in_array((int) $option_id, $mapped_option_ids, true)
                && (
                    // Only the fields of the asset itself: an option joined on the same (shared) table displays another asset,
                    // which is handled by SearchOption::restrictOptionsForProfile() depending on this other asset
                    ($option['table'] ?? null) === static::getTable()
                    && empty($option['joinparams'])
                    && in_array($option['field'] ?? null, $hidden_keys, true)
                    || in_array($option['linkfield'] ?? null, $hidden_keys, true)
                );
            $is_hidden_custom_field = $field_definition instanceof CustomFieldDefinition
                && in_array('custom_' . $field_definition->fields['system_name'], $hidden_keys, true);
            if ($is_unmapped_core_option || $is_hidden_custom_field) {
                $option_ids[] = (string) $option_id;
            }
        }

        return array_values(array_unique($option_ids));
    }

    /**
     * Remove the search options that would disclose a field hidden for the active profile.
     *
     * @param array<int|string, mixed> $options Search options of the asset class (modified in place)
     */
    public static function removeHiddenFieldsFromSearchOptions(array &$options): void
    {
        global $DB;

        foreach (static::getHiddenSearchOptionIdsForCurrentProfile($options) as $option_id) {
            if ($option_id === '1') {
                // The name option is needed to display the list, but the name must not be disclosed.
                // Use the ID as replacement (it is searchable and sortable).
                $options[1]['computation'] = QueryFunction::concat([
                    new QueryExpression($DB::quoteValue('#')),
                    'TABLE.id',
                ]);
            } else {
                unset($options[$option_id]);
            }
        }
    }

    public static function unsetUndisclosedFields(&$fields)
    {
        parent::unsetUndisclosedFields($fields);

        $hidden_keys = static::getHiddenFieldKeysForCurrentProfile();
        foreach ($hidden_keys as $key) {
            unset($fields[$key]);
        }

        if (array_key_exists('custom_fields', $fields)) {
            $hidden_ids = [];
            foreach (static::getDefinition()->getCustomFieldDefinitions(true) as $custom_field) {
                if (in_array('custom_' . $custom_field->fields['system_name'], $hidden_keys, true)) {
                    $hidden_ids[] = (string) $custom_field->getID();
                }
            }
            if ($hidden_ids !== []) {
                try {
                    $is_json = is_string($fields['custom_fields']);
                    $values = $is_json ? json_decode($fields['custom_fields'], true) : $fields['custom_fields'];
                } catch (JsonException) {
                    $values = null;
                }
                if (is_array($values)) {
                    $values = array_diff_key($values, array_flip($hidden_ids));
                    $fields['custom_fields'] = $is_json ? json_encode($values) : $values;
                } else {
                    // Unable to filter the values, do not disclose them
                    unset($fields['custom_fields']);
                }
            }
        }
    }

    public function getComments()
    {
        $hidden_keys = array_intersect(static::getHiddenFieldKeysForCurrentProfile(), array_keys($this->fields));
        if ($hidden_keys === []) {
            return parent::getComments();
        }

        // The tooltip is built from the fields values, do not use the hidden ones
        $original_fields = $this->fields;
        foreach ($hidden_keys as $key) {
            $this->fields[$key] = is_int($original_fields[$key]) ? 0 : '';
        }
        try {
            return parent::getComments();
        } finally {
            $this->fields = $original_fields;
        }
    }

    protected function computeFriendlyName()
    {
        if (($this->fields['id'] ?? 0) > 0 && static::isFieldHiddenForCurrentProfile('name')) {
            return '#' . $this->fields['id'];
        }

        return parent::computeFriendlyName();
    }

    public function showForm($ID, array $options = [])
    {
        $this->initForm($ID, $options);
        $custom_fields = static::getDefinition()->getCustomFieldDefinitions();
        $custom_fields = array_combine(array_map(static fn($f) => 'custom_' . $f->fields['system_name'], $custom_fields), $custom_fields);
        $fields_display = static::getDefinition()->getDecodedFieldsField();
        $core_field_options = [];

        // Remove fields that are hidden for the current profile
        $hidden_keys = static::getHiddenFieldKeysForCurrentProfile();
        $custom_fields = array_filter($custom_fields, static fn($key) => !in_array($key, $hidden_keys, true), ARRAY_FILTER_USE_KEY);

        $core_fields = static::getDefinition()->getAllFields();
        foreach ($fields_display as $field) {
            if (!array_key_exists($field['key'], $core_fields)) {
                // Field is not available anymore (e.g. it depends on a capacity that has been disabled)
                continue;
            }
            $f = new CustomFieldDefinition();
            $core_field = $core_fields[$field['key']];
            $f->fields['system_name'] = $field['key'];
            $f->fields['type'] = $core_field['type'];
            $f->fields['field_options'] = $field['field_options'] ?? [];
            $core_field_options[$field['key']] = $f->getFieldType()->getOptionValues();
        }

        $field_order = $this->getFormFields();
        $field_order = array_filter($field_order, static fn($f) => !in_array($f, $hidden_keys, true));

        TemplateRenderer::getInstance()->display(
            'pages/assets/asset.html.twig',
            [
                'item'   => $this,
                'params' => $options,
                'custom_fields' => $custom_fields,
                'field_order' => $field_order,
                'additional_field_options' => $core_field_options,
            ]
        );
        return true;
    }

    public function prepareInputForAdd($input)
    {
        $input = $this->prepareGroupFields($input);
        $input = $this->handleReadonlyFieldUpdate($input);
        $input = $this->handleCustomFieldsUpdate($input);

        return $this->prepareDefinitionInput($input);
    }

    public function prepareInputForUpdate($input)
    {
        $input = $this->prepareGroupFields($input);
        $input = $this->handleReadonlyFieldUpdate($input);
        $input = $this->handleCustomFieldsUpdate($input);

        return $this->prepareDefinitionInput($input);
    }

    private function handleReadonlyFieldUpdate(array $input): array
    {
        foreach (static::getDefinition()->getDecodedFieldsField() as $field_definition) {
            $field_options = $field_definition['field_options'] ?? null;
            if (!$this->isReadonlyForCurrentProfile($field_options)) {
                continue;
            }

            $field_name = $field_definition['key'];
            $input = $this->applyPersistedReadonlyValue($input, $field_name);
        }

        // Custom fields
        foreach (static::getDefinition()->getCustomFieldDefinitions() as $custom_field) {
            $field_options = $custom_field->fields['field_options'] ?? null;
            if (!$this->isReadonlyForCurrentProfile($field_options)) {
                continue;
            }

            $field_name = 'custom_' . $custom_field->fields['system_name'];
            $input = $this->applyPersistedReadonlyValue($input, $field_name);
        }

        return $input;
    }

    /**
     * Determine if a field is readonly for the current active profile.
     */
    private function isReadonlyForCurrentProfile(mixed $field_options): bool
    {
        $profile_id = $_SESSION['glpiactiveprofile']['id'] ?? null;
        if ($profile_id === null) {
            return false;
        }

        if (!is_array($field_options) || !array_key_exists('readonly', $field_options)) {
            return false;
        }

        $readonly_profile_ids = $field_options['readonly'];
        if (is_array($readonly_profile_ids)) {
            return in_array($profile_id, $readonly_profile_ids, true);
        }

        // The normalization can return an empty string instead of an array when no profiles are set
        return false;
    }

    /**
     * Ensure the input value for a readonly field is the persisted value.
     */
    private function applyPersistedReadonlyValue(array $input, string $field_name): array
    {
        if (array_key_exists($field_name, $this->fields)) {
            $input[$field_name] = $this->fields[$field_name];
        } else {
            unset($input[$field_name]);
        }
        return $input;
    }

    protected function handleCustomFieldsUpdate(array $input): array
    {
        $custom_fields = $this->getDecodedCustomFields();

        foreach (static::getDefinition()->getCustomFieldDefinitions() as $custom_field) {
            $custom_field_name = 'custom_' . $custom_field->fields['system_name'];
            if (!isset($input[$custom_field_name])) {
                continue;
            }
            $value = $input[$custom_field_name];

            try {
                $custom_fields[$custom_field->getID()] = $custom_field->getFieldType()->formatValueForDB($value);
            } catch (InvalidArgumentException) {
                continue;
            }
        }
        $input['custom_fields'] = json_encode($custom_fields);

        return $input;
    }

    private function getDecodedCustomFields(): array
    {
        $return = [];
        try {
            $return = json_decode($this->fields['custom_fields'] ?? '[]', true);
        } catch (JsonException $e) {
            //empty catch
        }
        return $return;
    }

    public function getEmpty()
    {
        if (!$this->getEmptyFromAssignableItem()) {
            return false;
        }

        foreach (static::getDefinition()->getCustomFieldDefinitions() as $custom_field) {
            $f_name = 'custom_' . $custom_field->fields['system_name'];
            $this->fields[$f_name] = $custom_field->fields['default_value'];
        }
        return true;
    }

    public function post_getFromDB()
    {
        parent::post_getFromDB();

        $this->post_getFromDBFromAssignableItem();

        $custom_field_definitions = static::getDefinition()->getCustomFieldDefinitions();
        $custom_field_values = $this->getDecodedCustomFields();

        foreach ($custom_field_definitions as $custom_field) {
            $custom_field_name = 'custom_' . $custom_field->fields['system_name'];
            $value = $custom_field_values[$custom_field->getID()] ?? $custom_field->fields['default_value'];

            $this->fields[$custom_field_name] = $custom_field->getFieldType()->formatValueFromDB($value);
        }
    }

    public function pre_updateInDB()
    {
        parent::pre_updateInDB();
        // Fill old values for custom fields
        $custom_field_definitions = static::getDefinition()->getCustomFieldDefinitions();
        foreach ($custom_field_definitions as $custom_field) {
            $custom_field_name = 'custom_' . $custom_field->fields['system_name'];
            $this->oldvalues[$custom_field_name] = $this->fields[$custom_field_name];
        }
    }

    public function post_addItem()
    {
        $this->post_addItemFromAssignableItem();

        $this->addFilesFromRichTextCustomFields();
    }

    public function post_updateItem($history = true)
    {
        $this->post_updateItemFromAssignableItem($history);
        if ($this->dohistory && $history && in_array('custom_fields', $this->updates, true)) {
            foreach (static::getDefinition()->getCustomFieldDefinitions() as $custom_field) {
                $custom_field_name = 'custom_' . $custom_field->fields['system_name'];
                $field_type = $custom_field->getFieldType();
                $old_value = $field_type->formatValueFromDB($this->oldvalues[$custom_field_name] ?? $field_type->getDefaultValue());
                $current_value = $field_type->formatValueFromDB($this->fields[$custom_field_name] ?? null);
                $opt = $custom_field->getFieldType()->getSearchOption();

                if ($old_value !== $current_value) {
                    $dropdown = $opt['table'] !== static::getTable();
                    if ($dropdown) {
                        $old_value = $old_value !== null ? Dropdown::getDropdownName($opt['table'], $old_value) : $old_value;
                        $current_value = $current_value !== null ? Dropdown::getDropdownName($opt['table'], $current_value) : $current_value;
                    }
                    Log::history($this->getID(), static::class, [
                        $custom_field->getSearchOptionID(),
                        $old_value,
                        $current_value,
                    ]);
                }
            }
        }
        $this->addFilesFromRichTextCustomFields();
    }

    /**
     * Add files from rich text custom fields.
     */
    private function addFilesFromRichTextCustomFields(): void
    {
        $update_input = [];
        foreach (static::getDefinition()->getCustomFieldDefinitions() as $custom_field) {
            if (
                $custom_field->fields['type'] !== TextType::class
                || ($custom_field->fields['field_options']['enable_richtext'] ?? false) === false
                || ($custom_field->fields['field_options']['enable_images'] ?? false) === false
            ) {
                continue;
            }

            $custom_field_name = sprintf('custom_%s', $custom_field->fields['system_name']);
            $current_value     = $this->input[$custom_field_name];

            $result_input = $this->addFiles(
                $this->input,
                [
                    'force_update'  => false,
                    'name'          => $custom_field_name,
                    'content_field' => $custom_field_name,
                ]
            );

            if ($result_input[$custom_field_name] !== $current_value) {
                $update_input[$custom_field_name] = $result_input[$custom_field_name];
            }
        }

        if (count($update_input) > 0) {
            (new static())->update(['id' => $this->fields['id']] + $update_input, history: false);
        }
    }

    public function getNonLoggedFields(): array
    {
        $ignored_fields = array_map(
            static fn(CustomFieldDefinition $field) => 'custom_' . $field->fields['system_name'],
            static::getDefinition()->getCustomFieldDefinitions()
        );
        $ignored_fields[] = 'custom_fields';
        return $ignored_fields;
    }

    public function getCloneRelations(): array
    {
        $relations = [];
        $capacities = static::getDefinition()->getEnabledCapacities();
        foreach ($capacities as $capacity) {
            $relations = [...$relations, ...$capacity->getCloneRelations()];
        }
        return array_unique($relations);
    }

    public static function getSystemSQLCriteria(?string $tablename = null): array
    {
        return static::getDefinition()->getSystemSQLCriteriaForConcreteClass($tablename);
    }
}
