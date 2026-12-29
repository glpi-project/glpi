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


use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\Database\QueryException;
use Glpi\Exception\Database\StatementException;
use Glpi\Features\Inventoriable;

/// Class Plug
class Plug extends CommonDBRelation
{
    use Inventoriable;
    public const POWER_SUPPLY_FIELD = 'items_devicepowersupplies_id';

    public static ?string $itemtype_1 = 'itemtype_main';
    public static ?string $items_id_1 = 'items_id_main';
    public static bool $mustBeAttached_1       = true;

    public static ?string $itemtype_2       = 'itemtype_asset';
    public static ?string $items_id_2       = 'items_id_asset';
    public static bool $mustBeAttached_2       = false;

    public bool $no_form_page                = false;

    /** @var array<class-string<CommonDBTM>, array<int, CommonDBTM>>|null */
    private ?array $preloaded_items = null;

    public function getConnexityItem(
        $itemtype,
        $items_id,
        $getFromDB = true,
        $getEmpty = true,
        $getFromDBOrEmpty = false
    ) {
        // List rendering already loaded both ends. Keep the standard relation
        // permission checks without reloading these objects for every plug.
        if ($this->preloaded_items !== null && $getFromDB && !$getFromDBOrEmpty) {
            $type = $this->fields[$itemtype] ?? $itemtype;
            foreach ($this->preloaded_items as $loaded_type => $items) {
                if (strcasecmp($type, $loaded_type) === 0 && isset($items[$this->fields[$items_id] ?? 0])) {
                    return $items[$this->fields[$items_id]];
                }
            }
            return false;
        }
        return parent::getConnexityItem($itemtype, $items_id, $getFromDB, $getEmpty, $getFromDBOrEmpty);
    }

    public static function getTypeName($nb = 0)
    {
        return _n('Plug', 'Plugs', $nb);
    }

    public static function getIcon()
    {
        return "ti ti-plug";
    }

    public static function getPostFormAction(string $form_action, bool $action_success): ?string
    {
        return match ($form_action) {
            'delete', 'restore' => 'form', // redirect to the form page after action (instead of list of plug that no longer exists)
            default => parent::getPostFormAction($form_action, $action_success),
        };
    }

    public static function getSectorizedDetails(): array
    {
        return ['assets'];
    }

    public function useDeletedToLockIfDynamic()
    {
        return false;
    }

    public function defineTabs($options = [])
    {
        $ong = [];
        $this->addDefaultFormTab($ong)
            ->addStandardTab(Lock::class, $ong, $options)
            ->addStandardTab(Log::class, $ong, $options);
        return $ong;
    }

    /**
     * Prepare input data.
     *
     * @param array<string, mixed> $input
     *
     * @return false|array<string, mixed>
     */
    private function prepareInput($input, bool $on_add = false): array|false
    {
        global $DB;

        if (isset($input['name']) && empty($input['name'])) {
            Session::addMessageAfterRedirect(
                __s('Plug name is required'),
                true,
                ERROR
            );
            return false;
        }

        if (isset($input['itemtype_main']) && !is_a($input['itemtype_main'], CommonDBTM::class, true)) {
            trigger_error(
                sprintf('Invalid itemtype_main value: %s', $input['itemtype_main']),
                E_USER_WARNING
            );
            Session::addMessageAfterRedirect(
                __s('The Support type field cannot be empty.'),
                false,
                ERROR
            );
            return false;
        }

        if (
            isset($input['itemtype_asset'])
            && $input['itemtype_asset'] !== ''
            && !is_a($input['itemtype_asset'], CommonDBTM::class, true)
        ) {
            trigger_error(
                sprintf('Invalid itemtype_asset value: %s', $input['itemtype_asset']),
                E_USER_WARNING
            );
            return false;
        }

        // CommonDBTM clears the previous record only after prepareInputForAdd().
        $previous = $on_add ? [] : $this->fields;
        $asset_in_input = isset($input['itemtype_asset']) || isset($input['items_id_asset']);
        $trashed = (int) ($previous['is_deleted'] ?? 0) !== 0;
        $deleted = (int) ($input['is_deleted'] ?? $previous['is_deleted'] ?? 0) !== 0;
        if (!$on_add && !$asset_in_input && !isset($input[self::POWER_SUPPLY_FIELD])) {
            return $input;
        }

        $asset_changed = (
            isset($input['itemtype_asset'])
            && $input['itemtype_asset'] !== ($previous['itemtype_asset'] ?? '')
        ) || (
            isset($input['items_id_asset'])
            && (int) $input['items_id_asset'] !== (int) ($previous['items_id_asset'] ?? 0)
        );
        if ($asset_changed && !isset($input[self::POWER_SUPPLY_FIELD])) {
            // A component reference cannot be kept if its parent asset changes.
            $input[self::POWER_SUPPLY_FIELD] = 0;
        }

        $itemtype_asset = $input['itemtype_asset'] ?? $previous['itemtype_asset'] ?? '';
        $items_id_asset = (int) ($input['items_id_asset'] ?? $previous['items_id_asset'] ?? 0);
        $power_supply_id = (int) ($input[self::POWER_SUPPLY_FIELD] ?? $previous[self::POWER_SUPPLY_FIELD] ?? 0);

        if (
            $power_supply_id === 0
            && $items_id_asset > 0
            && is_a($itemtype_asset, CommonDBTM::class, true)
            && !($trashed && $deleted && !$asset_changed && isset($input[self::POWER_SUPPLY_FIELD]))
            && $DB->request([
                'SELECT' => ['id'],
                'FROM' => Item_DevicePowerSupply::getTable(),
                'WHERE' => ['itemtype' => $itemtype_asset, 'items_id' => $items_id_asset, 'is_deleted' => 0],
                'LIMIT' => 1,
            ])->valid()
        ) {
            Session::addMessageAfterRedirect(
                __s('A specific power supply must be selected for this asset'),
                true,
                ERROR
            );
            return false;
        }

        return $input;
    }

    public function prepareInputForAdd($input)
    {
        global $DB;
        $result = $DB->request([
            'SELECT' => ['MAX' => 'number AS maxnumber'],
            'FROM'   => Plug::getTable(),
            'WHERE'  => [
                'itemtype_main' => $input['itemtype_main'],
                'items_id_main' => $input['items_id_main'],
            ],
        ])->current();
        $base_number = (int) ($result['maxnumber'] ?? 0);

        // always set number
        $input['number'] = $base_number + 1;
        return $this->prepareInput($input, true);
    }

    public function prepareInputForUpdate($input)
    {
        //never update number, it is set only on add
        unset($input['number']);
        return $this->prepareInput($input);
    }

    public static function getItemField($itemtype): string
    {
        return 'items_id_main';
    }

    /** @return list<static> */
    public static function getItemsAssociatedTo($itemtype, $items_id)
    {
        // Only the hosted outlets belong to a clone, never its incoming feeds.
        return iterator_to_array(static::getSeveralFromDBByCrit([
            'itemtype_main' => $itemtype,
            'items_id_main' => $items_id,
        ]), false);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function prepareInputForClone($input)
    {
        $input = parent::prepareInputForClone($input);
        // Cloning a plug host must not duplicate its physical power connections.
        $input['itemtype_asset'] = '';
        $input['items_id_asset'] = 0;
        $input[self::POWER_SUPPLY_FIELD] = 0;
        return $input;
    }

    /**
     * Called while the component write still holds its row lock. Keep the asset
     * connection and record the change in the plug host's history.
     * A trashed plug keeps its previous selection for validation on restore.
     */
    public static function disconnectPowerSupply(Item_DevicePowerSupply $power_supply, bool $purged): void
    {
        global $DB;

        $criteria = [self::POWER_SUPPLY_FIELD => $power_supply->getID()];
        if (!$purged) {
            $criteria['is_deleted'] = 0;
        }
        $rows = $DB->request([
            'FROM' => self::getTable(),
            'WHERE' => $criteria,
            'FOR UPDATE' => true,
        ]);
        if ($rows->isFailed()) {
            throw new RuntimeException('Failed to load power supply connections.');
        }
        foreach ($rows as $row) {
            $plug = new self();
            $plug->fields = $row;
            // update() would reload the plug from a potentially older transaction snapshot.
            $plug->oldvalues = [self::POWER_SUPPLY_FIELD => $row[self::POWER_SUPPLY_FIELD]];
            $plug->fields[self::POWER_SUPPLY_FIELD] = 0;
            if (!$plug->updateInDB([self::POWER_SUPPLY_FIELD], $plug->oldvalues)) {
                throw new RuntimeException('Failed to disconnect power supply.');
            }
            $plug->post_updateItem();
        }
    }

    public function addToDB()
    {
        return $this->saveConnection(fn() => parent::addToDB());
    }

    public function updateInDB($updates, $oldvalues = [])
    {
        if (!array_intersect($updates, [self::POWER_SUPPLY_FIELD, 'itemtype_asset', 'items_id_asset', 'is_deleted'])) {
            return parent::updateInDB($updates, $oldvalues);
        }

        return $this->saveConnection(
            fn() => parent::updateInDB($updates, $oldvalues),
            $updates,
            in_array('is_deleted', $updates, true) && !$this->fields['is_deleted']
        );
    }

    public function restoreInDB()
    {
        return $this->saveConnection(fn() => parent::restoreInDB(), ['is_deleted'], true);
    }

    /**
     * Serialize claims at the write boundary, after hooks have finalized the fields.
     *
     * @template T of int|bool
     * @param callable(): T $save
     * @param array<string> $updates Empty on insert.
     * @return T|false
     */
    private function saveConnection(callable $save, array $updates = [], bool $restoring = false): int|bool
    {
        global $DB;

        $psu_id = (int) ($this->fields[self::POWER_SUPPLY_FIELD] ?? 0);
        if ($psu_id === 0 && ($updates === [] || in_array(self::POWER_SUPPLY_FIELD, $updates, true))) {
            return $save();
        }

        $nested = $DB->getConnection()->isTransactionActive();
        $fields = $this->fields;
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $DB->beginTransaction();
            try {
                $result = $this->lockConnection($psu_id, $updates, $restoring, $nested) ? $save() : false;
            } catch (Throwable $e) {
                $DB->rollBack();
                // InnoDB rolls back the entire transaction. Only its owner can retry it.
                if ($nested || !($e instanceof StatementException || $e instanceof QueryException) || $e->getCode() !== 1213) {
                    throw $e;
                }
                $this->fields = $fields;
                continue;
            }
            if ($result === false) {
                $DB->rollBack();
            } else {
                $DB->commit();
            }
            return $result;
        }
        Session::addMessageAfterRedirect(__s('Could not save the power supply connection. Please try again.'), true, ERROR);
        return false;
    }

    /** @param array<string> $updates */
    private function lockConnection(int $psu_id, array $updates, bool $restoring, bool $nested): bool
    {
        global $DB;

        // Always lock the PSU before any plug, including on edit and restore.
        if ($psu_id !== 0) {
            $psu = $DB->request([
                'SELECT' => ['itemtype', 'items_id', 'is_deleted'],
                'FROM' => Item_DevicePowerSupply::getTable(),
                'WHERE' => ['id' => $psu_id],
                'FOR UPDATE' => true,
            ])->current();
            if (
                !$psu
                || $psu['is_deleted']
                || empty($this->fields['itemtype_asset'])
                || empty($this->fields['items_id_asset'])
                || $psu['itemtype'] !== $this->fields['itemtype_asset']
                || (int) $psu['items_id'] !== (int) $this->fields['items_id_asset']
            ) {
                Session::addMessageAfterRedirect(
                    $restoring
                        ? __s('The selected power supply is no longer available for this asset. Clear or replace the power supply connection and save the plug before restoring it.')
                        : __s('The selected power supply does not belong to the associated asset'),
                    true,
                    ERROR
                );
                return false;
            }
        }

        $plug_id = $updates === [] ? 0 : (int) $this->getID();
        if ($psu_id !== 0 && ($restoring || empty($this->fields['is_deleted']))) {
            // The PSU row serializes claims. Take the first snapshot only after acquiring
            // it, without gap-locking empty owner ranges for unrelated PSUs. An outer
            // transaction may already have an older snapshot, so it needs a current read.
            $owners = $DB->request([
                'SELECT' => ['id'],
                'FROM' => self::getTable(),
                'WHERE' => [
                    self::POWER_SUPPLY_FIELD => $psu_id,
                    'is_deleted' => 0,
                    'NOT' => ['id' => $plug_id],
                ],
                'LIMIT' => 1,
                'FOR UPDATE' => $nested,
            ]);
            if ($owners->isFailed()) {
                throw new RuntimeException('Failed to check power supply connections.');
            }
            if ($owners->valid()) {
                Session::addMessageAfterRedirect(
                    __s('The selected power supply is already connected to another plug'),
                    true,
                    ERROR
                );
                return false;
            }
        }

        if ($plug_id > 0) {
            // Reject stale edits if another request changed a field this write will retain.
            $fields = [self::POWER_SUPPLY_FIELD, 'itemtype_asset', 'items_id_asset', 'is_deleted'];
            $stored = $DB->request([
                'SELECT' => $fields,
                'FROM' => self::getTable(),
                'WHERE' => ['id' => $plug_id],
                'FOR UPDATE' => true,
            ])->current();
            $retained = array_flip(array_diff($fields, $updates));
            if (!$stored || array_diff_assoc(array_intersect_key($stored, $retained), $this->fields)) {
                Session::addMessageAfterRedirect(
                    __s('The plug connection has changed. Reload the page and try again.'),
                    true,
                    ERROR
                );
                return false;
            }
        }
        return true;
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        global $CFG_GLPI;

        if (!$item instanceof CommonDBTM) {
            return '';
        }

        $is_plug_host = in_array($item::class, $CFG_GLPI['plug_types'], true);
        $has_power_supplies = in_array(Item_DevicePowerSupply::class, Item_Devices::getItemAffinities($item::class), true);
        $tabs = [];
        if ($is_plug_host) {
            $nb = $_SESSION['glpishow_count_on_tabs'] ? countElementsInTable(self::getTable(), [
                'itemtype_main' => $item::class,
                'items_id_main' => $item->getID(),
                'is_deleted' => false,
            ]) : 0;
            $tabs[1] = self::createTabEntry(self::getTypeName(Session::getPluralNumber()), $nb, $item::class);
        }
        if ($has_power_supplies) {
            $nb = $_SESSION['glpishow_count_on_tabs'] ? count(self::getReadablePowerConnections($item)) : 0;
            $tabs[$is_plug_host ? 2 : 1] = self::createTabEntry(__('Power connections'), $nb, $item::class);
        }

        return $is_plug_host && $has_power_supplies ? $tabs : ($tabs[1] ?? '');
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        global $CFG_GLPI;

        if (!$item instanceof CommonDBTM) {
            return false;
        }

        $is_plug_host = in_array($item::class, $CFG_GLPI['plug_types'], true);
        if ($is_plug_host && $tabnum === 1) {
            return self::showItems($item);
        }
        if (
            $tabnum === ($is_plug_host ? 2 : 1)
            && in_array(Item_DevicePowerSupply::class, Item_Devices::getItemAffinities($item::class), true)
        ) {
            return self::showPowerConnections($item);
        }

        return false;
    }

    public function showForm($ID, array $options = [])
    {
        $this->initForm($ID, $options);
        TemplateRenderer::getInstance()->display('pages/assets/plug.html.twig', [
            'item'              => $this,
            'params'            => $options,
            'entity_restrict'   => $this->isRecursive() ? getSonsOf('glpi_entities', $this->getEntityID()) : $this->getEntityID(),
            'power_supplies'    => self::getPowerSupplyChoices(
                $this->fields['itemtype_asset'] ?? '',
                (int) ($this->fields['items_id_asset'] ?? 0)
            ),
        ]);
        return true;
    }

    /**
     * Print plugs linked to PDU
     *
     * @param CommonDBTM $item
     *
     * @return bool
     */
    public static function showItems(CommonDBTM $item): bool
    {
        global $DB;

        $ID = $item->getID();
        $rand = mt_rand();

        if (
            !$item->getFromDB($ID)
            || !$item->can($ID, READ)
        ) {
            return false;
        }
        $canedit = $item->canEdit($ID);

        $items = iterator_to_array($DB->request([
            'SELECT' => ['*'],
            'FROM'   => self::getTable(),
            'WHERE'  => [
                'itemtype_main' => $item::class,
                'items_id_main' => $ID,
            ],
            'ORDER' => [
                'number',
            ],
        ]), false);
        $power_supplies = self::getPowerSupplyLabelsForPlugs($items);
        $linked_items = self::loadLinkedItemsForPlugs($items, 'asset');
        $asset_links = self::getLinkedItemLinks($linked_items);
        $linked_items[$item::class][$ID] = $item;

        if (Plug::canCreate()) {
            $rand = mt_rand();
            echo "<form id='form_device_add$rand' name='form_device_add$rand'
               action='" . htmlescape(Toolbox::getItemTypeFormURL(self::class)) . "' method='post'>";
            echo "<input type='hidden' name='items_id_main' value='$ID'>";
            echo "<input type='hidden' name='itemtype_main' value='" . htmlescape($item::class) . "'>";
            echo "<table class='tab_cadre_fixe'><tr class='tab_bg_1'><td>";
            echo "<label for='dropdown_plugs_id$rand'>" . __s('Add a new plug') . "</label> <span class='form-help' data-bs-toggle='tooltip' data-bs-placement='top' data-bs-html='true'
                     data-bs-title='" . __s('Name will by suffixed by number') . "'>?</span></td>";
            echo "<td>";
            echo Html::input(
                'name',
                [
                    'type'   => 'text',
                    'required' => true,
                    'placeholder' => __('Plug name'),
                ]
            );
            echo "</td><td>";
            echo Html::input(
                'number',
                [
                    'type'   => 'number',
                    'min'    => 1,
                    'placeholder' => __('Number of plugs to add'),
                    'required' => true,
                ]
            );
            echo "</td><td>";
            echo "<input type='submit' class='btn btn-primary' name='add_several' value='" . _sx('button', 'Add') . "'>";
            echo "</td></tr></table>";
            Html::closeForm();
        }

        $plug_types = [];
        $entries = [];
        foreach ($items as $row) {
            $plug = new Plug();
            $plug->fields = $row;
            $plug->preloaded_items = $linked_items;
            $plug_types[$row['plugtypes_id']] ??= Dropdown::getDropdownName(PlugType::getTable(), $row['plugtypes_id']);

            $entries[] = [
                'name' => $plug->getLink(),
                'number' => $plug->fields['number'],
                'row_class' => $plug->fields['is_deleted'] ? 'table-danger' : '',
                'type' => $plug_types[$row['plugtypes_id']],
                'itemtype' => $plug::class,
                'items_id' => $plug->getID(),
                'custom_name' => $plug->fields['custom_name'],
                'linked_item' => $asset_links[$row['itemtype_asset']][$row['items_id_asset']] ?? '',
                'power_supply' => isset($asset_links[$row['itemtype_asset']][$row['items_id_asset']])
                    ? ($power_supplies[$row['id']] ?? '')
                    : '',
                'id' => $row['id'],
            ];
        }

        TemplateRenderer::getInstance()->display('components/datatable.html.twig', [
            'is_tab' => true,
            'nofilter' => true,
            'columns' => [
                'name' => Plug::getTypeName(0),
                'number' => _x('plug', 'Number'),
                'custom_name' => __('Custom name'),
                'type' => PlugType::getTypeName(0),
                'linked_item' => __s('Associated asset'),
                'power_supply' => DevicePowerSupply::getTypeName(1),
            ],
            'formatters' => [
                'name' => 'raw_html',
                'custom_name' => 'text',
                'linked_item' => 'raw_html',
                'power_supply' => 'text',
            ],
            'entries' => $entries,
            'total_number' => count($entries),
            'showmassiveactions' => $canedit,
            'massiveactionparams' => [
                'num_displayed' => min($_SESSION['glpilist_limit'], count($entries)),
                'container'     => 'mass' . static::class . $rand,
            ],
        ]);

        return true;
    }

    /** @return list<array{self, CommonDBTM}> */
    private static function getReadablePowerConnections(CommonDBTM $item): array
    {
        global $DB;

        $ID = $item->getID();
        $items = iterator_to_array($DB->request([
            'SELECT' => ['*'],
            'FROM'   => self::getTable(),
            'WHERE'  => [
                'itemtype_asset' => $item::class,
                'items_id_asset' => $ID,
                'is_deleted' => false,
                self::POWER_SUPPLY_FIELD => ['>', 0],
            ],
            'ORDER' => ['id'],
        ]), false);
        $linked_items = self::loadLinkedItemsForPlugs($items, 'main');
        $linked_items[$item::class][$ID] = $item;

        $plugs = [];
        foreach ($items as $row) {
            $plug = new Plug();
            $plug->fields = $row;
            $plug->preloaded_items = $linked_items;
            $host = $linked_items[$row['itemtype_main']][$row['items_id_main']] ?? null;
            if ($host !== null && $host->can($host->getID(), READ) && $plug->can($plug->getID(), READ)) {
                $plugs[] = [$plug, $host];
            }
        }
        return $plugs;
    }

    /**
     * Print the PDU plugs connected to an asset.
     */
    public static function showPowerConnections(CommonDBTM $item): bool
    {
        $ID = $item->getID();
        if (
            !$item->getFromDB($ID)
            || !$item->can($ID, READ)
        ) {
            return false;
        }

        $plugs = self::getReadablePowerConnections($item);
        $power_supplies = self::getPowerSupplyLabelsForPlugs(array_map(static fn(array $pair) => $pair[0]->fields, $plugs));
        $entries = [];
        foreach ($plugs as [$plug, $host]) {
            $row = $plug->fields;
            $entries[] = [
                'itemtype'    => $plug::class,
                'id'          => $plug->getID(),
                'plug_host'   => $host->getLink(),
                'plug'        => $plug->getLink(),
                'custom_name' => $row['custom_name'],
                'connected_to' => $power_supplies[$row['id']] ?? '',
            ];
        }

        TemplateRenderer::getInstance()->display('components/datatable.html.twig', [
            'is_tab' => true,
            'nofilter' => true,
            'columns' => [
                'plug_host' => __('Power distribution unit'),
                'plug' => self::getTypeName(1),
                'custom_name' => __('Custom name'),
                'connected_to' => __('Connected to'),
            ],
            'formatters' => [
                'plug_host' => 'raw_html',
                'plug' => 'raw_html',
                'custom_name' => 'text',
                'connected_to' => 'text',
            ],
            'entries' => $entries,
            'total_number' => count($entries),
        ]);

        return true;
    }

    public function rawSearchOptions()
    {
        $tab[] = [
            'id'                 => 'common',
            'name'               => __('Characteristics'),
        ];

        $tab[] = [
            'id'                 => 1,
            'table'              => static::getTable(),
            'field'              => 'name',
            'name'               => __('Name'),
            'datatype'           => 'itemlink',
            'massiveaction'      => false,
        ];

        $tab[] = [
            'id'                 => 86,
            'table'              => static::getTable(),
            'field'              => 'is_recursive',
            'name'               => __('Child entities'),
            'datatype'           => 'bool',
            'searchtype'         => 'equals',
        ];

        $tab[] = [
            'id'                 => 2,
            'table'              => $this->getTable(),
            'field'              => 'id',
            'name'               => __('ID'),
            'massiveaction'      => false,
            'datatype'           => 'number',
        ];

        $tab[] = [
            'id'                 => 3,
            'table'              => 'glpi_plugtypes',
            'field'              => 'name',
            'name'               => _n('Type', 'Types', 1),
            'datatype'           => 'dropdown',
        ];

        $tab[] = [
            'id'                 => 4,
            'table'              => $this->getTable(),
            'field'              => 'number',
            'name'               => _x('plug', 'Number'),
            'massiveaction'      => false,
            'datatype'           => 'number',
        ];

        $tab[] = [
            'id'                 => 5,
            'table'              => $this->getTable(),
            'field'              => 'itemtype_main',
            'name'               => sprintf(__('%s (%s)'), _n('Associated item type', 'Associated item types', 1), __('Support type')),
            'datatype'           => 'itemtypename',
            'itemtype_list'      => 'plug_types',
            'forcegroupby'       => true,
            'massiveaction'      => false,
        ];

        $tab[] = [
            'id'                 => 6,
            'table'              => $this->getTable(),
            'field'              => 'items_id_main',
            'name'               => sprintf(__('%s (%s)'), _n('Associated item', 'Associated items', 1), __('Support type')),
            'massiveaction'      => false,
            'datatype'           => 'specific',
            'searchtype'         => 'equals',
            'additionalfields'   => ['itemtype_main'],
        ];


        $tab[] = [
            'id'                 => 7,
            'table'              => $this->getTable(),
            'field'              => 'itemtype_asset',
            'name'               => sprintf(__('%s (%s)'), _n('Associated item type', 'Associated item types', 1), __('Associated asset')),
            'datatype'           => 'itemtypename',
            'itemtype_list'      => 'inventory_types',
            'forcegroupby'       => true,
            'massiveaction'      => false,
        ];


        $tab[] = [
            'id'                 => 8,
            'table'              => $this->getTable(),
            'field'              => 'items_id_asset',
            'name'               => sprintf(__('%s (%s)'), _n('Associated item', 'Associated items', 1), __('Associated asset')),
            'massiveaction'      => false,
            'datatype'           => 'specific',
            'searchtype'         => 'equals',
            'additionalfields'   => ['itemtype_asset'],
        ];

        return $tab;
    }

    /**
     * Return the installed power supplies belonging to an asset.
     *
     * @return array<int, string>
     */
    public static function getPowerSupplyChoices(string $itemtype, int $items_id): array
    {
        if ($items_id <= 0 || !is_a($itemtype, CommonDBTM::class, true)) {
            return [];
        }

        return array_map(static fn(array $details): string => $details['label'], self::getPowerSupplyDetails([
            'itemtype' => $itemtype,
            'items_id' => $items_id,
            'is_deleted' => 0,
        ]));
    }

    /**
     * Load component labels with their model designation in a single query.
     *
     * @param array<string, int|list<int>|string> $criteria
     * @return array<int, array{label: string, itemtype: string, items_id: int}>
     */
    private static function getPowerSupplyDetails(array $criteria): array
    {
        global $DB;

        $table = Item_DevicePowerSupply::getTable();
        $device_table = DevicePowerSupply::getTable();
        $where = [];
        foreach ($criteria as $field => $value) {
            $where["$table.$field"] = $value;
        }
        $labels = [];
        $iterator = $DB->request([
            'SELECT' => [
                "$table.id", "$table.serial", "$table.otherserial", "$table.itemtype", "$table.items_id",
                "$device_table.id AS model_id", "$device_table.designation",
            ],
            'FROM' => $table,
            'LEFT JOIN' => [
                $device_table => ['ON' => [$table => 'devicepowersupplies_id', $device_table => 'id']],
            ],
            'WHERE' => $where,
            'ORDER' => ["$table.id"],
        ]);
        foreach ($iterator as $row) {
            $designation = $row['model_id'] === null
                ? DevicePowerSupply::getTypeName(1)
                : (($row['designation'] ?? '') !== '' ? $row['designation'] : NOT_AVAILABLE);
            $details = [];
            if (!empty($row['serial'])) {
                $details[] = sprintf(__('Serial number: %s'), $row['serial']);
            }
            if (!empty($row['otherserial'])) {
                $details[] = sprintf(__('Inventory number: %s'), $row['otherserial']);
            }
            $label = sprintf('%s (#%d)', $designation, $row['id']);
            $labels[(int) $row['id']] = [
                'label' => $details === [] ? $label : sprintf('%s — %s', $label, implode(', ', $details)),
                'itemtype' => $row['itemtype'],
                'items_id' => (int) $row['items_id'],
            ];
        }
        return $labels;
    }

    /**
     * @param list<array<string, mixed>> $plugs
     * @return array<int, string>
     */
    private static function getPowerSupplyLabelsForPlugs(array $plugs): array
    {
        $ids = array_values(array_unique(array_filter(array_column($plugs, self::POWER_SUPPLY_FIELD))));
        $details = $ids === [] ? [] : self::getPowerSupplyDetails(['id' => $ids, 'is_deleted' => 0]);
        $labels = [];
        foreach ($plugs as $plug) {
            $power_supply = $details[$plug[self::POWER_SUPPLY_FIELD]] ?? null;
            if (
                $power_supply !== null
                && strcasecmp($power_supply['itemtype'], $plug['itemtype_asset']) === 0
                && $power_supply['items_id'] === (int) $plug['items_id_asset']
            ) {
                $labels[$plug['id']] = $power_supply['label'];
            }
        }
        return $labels;
    }

    /**
     * Load related assets once per item type.
     *
     * @param list<array<string, mixed>> $plugs
     * @return array<class-string<CommonDBTM>, array<int, CommonDBTM>>
     */
    private static function loadLinkedItemsForPlugs(array $plugs, string $side): array
    {
        $ids_by_type = [];
        foreach ($plugs as $plug) {
            if ($plug["itemtype_$side"] !== '' && $plug["items_id_$side"] > 0) {
                $ids_by_type[$plug["itemtype_$side"]][] = (int) $plug["items_id_$side"];
            }
        }
        $items = [];
        foreach ($ids_by_type as $itemtype => $ids) {
            $item = getItemForItemtype($itemtype);
            if (!$item instanceof CommonDBTM) {
                continue;
            }
            foreach ($item::getSeveralFromDBByCrit(['id' => array_values(array_unique($ids))]) as $linked_item) {
                $items[$itemtype][$linked_item->getID()] = $linked_item;
            }
        }
        return $items;
    }

    /**
     * @param array<class-string<CommonDBTM>, array<int, CommonDBTM>> $items
     * @return array<class-string<CommonDBTM>, array<int, string>>
     */
    private static function getLinkedItemLinks(array $items): array
    {
        $links = [];
        foreach ($items as $itemtype => $linked_items) {
            foreach ($linked_items as $id => $linked_item) {
                if ($linked_item->can($id, READ)) {
                    $links[$itemtype][$id] = $linked_item->getLink();
                }
            }
        }
        return $links;
    }

}
