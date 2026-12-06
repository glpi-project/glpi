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
 * @copyright 2010-2022 by the FusionInventory Development Team.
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

namespace Glpi\Inventory\MainAsset;

use Agent;
use Auth;
use AutoUpdateSystem;
use Blacklist;
use CommonDBTM;
use DateTime;
use Domain;
use Domain_Item;
use DomainRelation;
use Dropdown;
use Entity;
use Exception;
use Glpi\Inventory\Asset\Controller;
use Glpi\Inventory\Asset\Firmware;
use Glpi\Inventory\Asset\InventoryAsset;
use Glpi\Inventory\Asset\InventoryNetworkPort;
use Glpi\Inventory\Asset\NetworkCard;
use Glpi\Inventory\Conf;
use Glpi\Inventory\Request;
use NetworkEquipment;
use Printer;
use RefusedEquipment;
use RuleImportAsset;
use RuleImportAssetCollection;
use RuleImportEntityCollection;
use RuleLocationCollection;
use RuleMatchedLog;
use stdClass;
use Transfer;

use function Safe\json_encode;
use function Safe\preg_match;
use function Safe\preg_replace;

abstract class MainAsset extends InventoryAsset
{
    use InventoryNetworkPort;

    protected array $extra_data = [
        'hardware'     => null,
        'bios'         => null,
        'users'        => null,
        NetworkCard::class => null,
    ];
    protected mixed $raw_data;
    protected stdClass $hardware;
    protected ?int $states_id_default = null;
    private stdClass $current_data;
    /** @var array<string, InventoryAsset[]> */
    protected array $assets = [];
    protected Conf $conf;
    /** @var RefusedEquipment[] */
    protected array $refused = [];
    /** @var CommonDBTM[] */
    protected array $inventoried = [];
    protected bool $partial = false;
    protected bool $is_discovery = false;
    protected int $current_key;

    /** @var array<string,mixed> */
    protected array $ruleentity_data = [];

    /** @var array<string,mixed> */
    protected array $rulelocation_data = [];

    /** @var array<string,mixed> */
    protected array $rulematchedlog_input = [];

    public function __construct(CommonDBTM $item, $data)
    {
        $this->itemtype = $item::class;
        $this->item = $item;
        //store raw data for reference
        $this->raw_data = $data;
    }

    /**
     * Get model foreign key field name
     *
     * @return string
     */
    abstract protected function getModelsFieldName(): string;

    /**
     * Get model foreign key field name
     *
     * @return string
     */
    abstract protected function getTypesFieldName(): string;

    public function prepare(): array
    {
        $raw_data = $this->raw_data;
        if (!is_array($raw_data)) {
            $raw_data = [$raw_data];
        }

        $this->data = [];
        foreach ($raw_data as $entry) {
            if (property_exists($entry, 'partial') && $entry->partial) {
                $this->setPartial();
            }

            $val = new stdClass();

            //set update system
            $val->autoupdatesystems_id = $entry->content->autoupdatesystems_id ?? AutoUpdateSystem::NATIVE_INVENTORY;
            $val->last_inventory_update = $_SESSION["glpi_currenttime"];
            $val->is_deleted = 0;

            //try to get "last_boot" only available from "operatingsystem->boot_time" node
            if (
                $this->raw_data instanceof stdClass
                && property_exists($this->raw_data, 'content')
                && property_exists($this->raw_data->content, 'operatingsystem')
                && property_exists($this->raw_data->content->operatingsystem, 'boot_time')
            ) {
                $boot_time = $entry->content->operatingsystem->boot_time;
                // Some agents send invalid dates (e.g. "2019-54-17 10:54:37"), that would make the SQL query fail
                $boot_date = DateTime::createFromFormat('Y-m-d H:i:s', (string) $boot_time);
                if ($boot_date !== false && $boot_date->format('Y-m-d H:i:s') === $boot_time) {
                    $val->last_boot = $boot_time;
                }
            }

            if (isset($this->extra_data['hardware'])) {
                $this->prepareForHardware($val);
            }

            $this->prepareForUsers($val);

            if (isset($this->extra_data['bios'])) {
                $this->prepareForBios($val);
            }

            if (method_exists($this, 'postPrepare')) {
                $this->postPrepare($val);
            }

            $this->data[] = $val;
        }

        return $this->data;
    }

    /**
     * Prepare hardware information
     *
     * @param stdClass $val
     *
     * @return void
     */
    protected function prepareForHardware($val)
    {
        $hardware = (object) $this->extra_data['hardware'];

        $hw_mapping = [
            'name'           => 'name',
            'winprodid'      => 'licenseid',
            'winprodkey'     => 'license_number',
            'workgroup'      => 'domains_id',
            'lastloggeduser' => 'users_id',
            'description'    => 'comment',
            'wincompany'     => 'company',
            'winowner'       => 'owner',
        ];

        foreach ($hw_mapping as $origin => $dest) {
            if (property_exists($hardware, $origin)) {
                $hardware->$dest = $hardware->$origin;
            }
        }
        $this->hardware = $hardware;

        foreach ($hardware as $key => $property) {
            $val->$key = $property;
        }

        // * Type of the asset
        $types_id = $this->getTypesFieldName();
        if (
            property_exists($hardware, 'vmsystem')
            && $hardware->vmsystem != ''
            && $hardware->vmsystem != 'Physical'
        ) {
            $val->$types_id = $hardware->vmsystem;
            // HACK FOR BSDJail, remove serial and UUID (because it's of host, not container)
            if ($hardware->vmsystem == 'BSDJail') {
                if (property_exists($val, 'serial')) {
                    $val->serial = '';
                }
                $val->uuid .= '-' . $val->name;
            }
        } else {
            if (array_key_exists('bios', $this->extra_data)) {
                $bios = (object) $this->extra_data['bios'];
                if (
                    property_exists($hardware, 'chassis_type')
                    && !empty($hardware->chassis_type)
                ) {
                    $val->$types_id = $hardware->chassis_type;
                } elseif (
                    property_exists($bios, 'type')
                    && !empty($bios->type)
                ) {
                    $val->$types_id = $bios->type;
                } elseif (
                    property_exists($bios, 'mmodel')
                    && !empty($bios->mmodel)
                ) {
                    $val->$types_id = $bios->mmodel;
                }
            }
        }
    }

    /**
     * Prepare users information
     *
     * @param stdClass $val
     *
     * @return void
     */
    protected function prepareForUsers($val)
    {
        global $DB;

        if (property_exists($val, 'users_id')) {
            if ($val->users_id == '') {
                unset($val->users_id);
            } else {
                $val->contact = $val->users_id;
                $split_user = explode("@", $val->users_id);
                $iterator = $DB->request([
                    'SELECT' => 'id',
                    'FROM'   => 'glpi_users',
                    'WHERE'  => [
                        'name'   => $split_user[0],
                    ],
                    'LIMIT'  => 1,
                ]);

                if (count($iterator)) {
                    $result = $iterator->current();
                    $val->users_id = $result['id'];
                } else {
                    $val->users_id = 0;
                }
            }
        }

        // * USERS
        $cnt = 0;
        $_inventory_users = [];
        if (isset($this->extra_data['users'])) {
            if (count($this->extra_data['users']) > 0) {
                $user_temp = '';
                if (property_exists($val, 'contact')) {
                    $user_temp = $val->contact;
                }
                $val->contact = '';
            }
            foreach ($this->extra_data['users'] as $a_users) {
                $user = '';
                if (property_exists($a_users, 'login')) {
                    $user = $a_users->login;
                    if (
                        property_exists($a_users, 'domain')
                        && !empty($a_users->domain)
                    ) {
                        $user .= "@" . $a_users->domain;
                    }
                }
                $_inventory_users[] = $user;

                if ($cnt == 0) {
                    if (property_exists($a_users, 'login')) {
                        // Search on domain
                        $where_add = [];
                        if (
                            property_exists($a_users, 'domain')
                            && !empty($a_users->domain)
                        ) {
                            $ldaps = $DB->request([
                                'FROM' => 'glpi_authldaps',
                                'WHERE'  => ['inventory_domain' => $a_users->domain],
                            ]);
                            $ldaps_ids = [];
                            foreach ($ldaps as $data_LDAP) {
                                $ldaps_ids[] = $data_LDAP['id'];
                            }
                            if (count($ldaps_ids)) {
                                $where_add['authtype'] = Auth::LDAP;
                                $where_add['auths_id'] = $ldaps_ids;
                            }
                        }
                        $iterator = $DB->request([
                            'SELECT' => ['id'],
                            'FROM'   => 'glpi_users',
                            'WHERE'  => [
                                'name'   => $a_users->login,
                            ] + $where_add,
                            'LIMIT'  => 1,
                        ]);
                        if ($row = $iterator->current()) {
                            $val->users_id = $row['id'];
                        }
                    }
                }

                if ($user != '') {
                    if (property_exists($val, 'contact')) {
                        if ($val->contact == '') {
                            $val->contact = $user;
                        } elseif (mb_strlen($val->contact . '/' . $user) <= 255) {
                            $val->contact .= "/" . $user;
                        }
                    } else {
                        $val->contact = $user;
                    }
                }
                $cnt++;
            }
            if (empty($val->contact)) {
                $val->contact = $user_temp ?? '';
            }
        }

        if ($_inventory_users !== []) {
            $val->_inventory_users = $_inventory_users;
        }
    }

    /**
     * @param stdClass $val
     *
     * @return void
     */
    protected function prepareForBios($val)
    {
        $bios = (object) $this->extra_data['bios'];

        if (property_exists($bios, 'assettag') && !empty($bios->assettag)) {
            $val->otherserial = $bios->assettag;
        }

        if (property_exists($bios, 'smanufacturer') && !empty($bios->smanufacturer)) {
            $val->manufacturers_id = $bios->smanufacturer;
        } elseif (property_exists($bios, 'mmanufacturer') && !empty($bios->mmanufacturer)) {
            $val->manufacturers_id = $bios->mmanufacturer;
            $val->mmanufacturer = $bios->mmanufacturer;
        } elseif (property_exists($bios, 'bmanufacturer') && !empty($bios->bmanufacturer)) {
            $val->manufacturers_id = $bios->bmanufacturer;
            $val->bmanufacturer = $bios->bmanufacturer;
        }

        $models_id = $this->getModelsFieldName();
        if (property_exists($bios, 'smodel') && $bios->smodel != '') {
            $val->$models_id = $bios->smodel;
        } elseif (property_exists($bios, 'mmodel') && $bios->mmodel != '') {
            $val->$models_id = $bios->mmodel;
            $val->model = $bios->mmodel;
        }

        if (property_exists($bios, 'ssn')) {
            $val->serial = trim($bios->ssn);
            // HP patch for serial begin with 'S'
            if (
                property_exists($val, 'manufacturers_id')
                && strstr($val->manufacturers_id, "ewlett")
                && preg_match("/^[sS]/", $val->serial)
            ) {
                $val->serial = trim(
                    preg_replace(
                        "/^[sS]/",
                        "",
                        $val->serial
                    )
                );
            }
        }

        if (property_exists($bios, 'msn')) {
            $val->mserial = $bios->msn;
        }
    }

    /**
     * Prepare input rules input, for both Entities rules and Import ones
     *
     * @param stdClass $val Current data values
     *
     * @return array<string, mixed>
     */
    public function prepareAllRulesInput(stdClass $val): array
    {
        $input = ['_auto' => 1];

        $data = $this->metadata;
        if ($agent = $this->getAgent()) {
            $data = $agent->fields;
        }
        if (isset($data['tag'])) {
            $input['tag'] = $data['tag'];
        }

        if (isset($data['deviceid'])) {
            $input['deviceid'] = $data['deviceid'];
        }

        $models_id = $this->getModelsFieldName();
        foreach ($val as $prop => $value) { // @phpstan-ignore foreach.nonIterable
            switch ($prop) {
                case $models_id:
                    $prop = 'model';
                    break;
                case 'domains_id':
                    $prop = 'domain';
                    break;
                case 'manufacturers_id':
                    $prop = 'manufacturer';
                    break;
                case 'ips':
                    $prop = 'ip';
                    break;
            }
            if (!empty($value)) {
                $input[$prop] = $value;
            }
        }

        if (!isset($input['name'])) {
            $input['name'] = '';
        }

        if (isset($this->extra_data[NetworkCard::class])) {
            $blacklist = new Blacklist();
            foreach ($this->extra_data[NetworkCard::class] as $networkcard) {
                $netports = $networkcard->getNetworkPorts();
                $this->ports += $netports;
                foreach ($netports as $network) {
                    if (
                        (property_exists($network, 'virtualdev')
                        //if not virtualdev or is it and inventory conf allow networkcardvirtual import
                        && ($network->virtualdev != 1  || $network->virtualdev == 1 && $this->conf->component_networkcardvirtual))
                        || !property_exists($network, 'virtualdev') //if not virtual
                    ) {
                        if (property_exists($network, 'mac') && !empty($network->mac)) {
                            if ('' != $blacklist->process(Blacklist::MAC, $network->mac)) {
                                $input['mac'][] = $network->mac;
                            }
                        }
                        foreach ($network->ipaddress as $ip) {
                            if ('' != $blacklist->process(Blacklist::IP, $ip)) {
                                $input['ip'][] = $ip;
                            }
                        }
                        if (property_exists($network, 'subnet') && !empty($network->subnet)) {
                            $input['subnet'][] = $network->subnet;
                        }
                    }
                }

                // Case of virtualmachines
                if (
                    !isset($input['mac'])
                     && !isset($input['ip'])
                ) {
                    foreach ($netports as $network) {
                        if (property_exists($network, 'mac') && !empty($network->mac)) {
                            $input['mac'][] = $network->mac;
                        }
                        foreach ($network->ipaddress as $ip) {
                            if ($ip != '127.0.0.1' && $ip != '::1') {
                                $input['ip'][] = $ip;
                            }
                        }
                        if (property_exists($network, 'subnet') && !empty($network->subnet)) {
                            $input['subnet'][] = $network->subnet;
                        }
                    }
                }
            }
        }

        if (isset($this->item)) {
            $input['itemtype'] = $this->item::class;
        }

        if (property_exists($val, 'comment')) {
            $input['oscomment'] = $val->comment;
        }

        // retrieve OS name from raw data because operating system are not handled yet
        $input['osname']
            = $this->raw_data->content->operatingsystem->full_name
            ?? $this->raw_data->content->operatingsystem->name
            ?? '';


        // * entity rules
        $input['entities_id'] = $this->entities_id;

        return $input;
    }

    /**
     * Prepare input for Entities rules
     *
     * @param stdClass $val Current data values
     * @param array<string, mixed> $input Input processed or all rules
     *
     * @return array<string, mixed>
     */
    public function prepareEntitiesRulesInput(stdClass $val, array $input): array
    {
        if (property_exists($val, 'domains_id') && (!empty($val->domains_id))) {
            $input['domain'] = $val->domains_id;
        }

        if (isset($input['serial'])) {
            $input['serialnumber'] = $input['serial'];
        }

        return $input;
    }

    public function handle()
    {
        $blacklist = new Blacklist();

        $ruleEntity = new RuleImportEntityCollection();
        $ruleEntity->getCollectionPart();
        $ruleLocation = new RuleLocationCollection();
        $ruleLocation->getCollectionPart();
        $ruleImportAsset = new RuleImportAssetCollection();
        $ruleImportAsset->getCollectionPart();

        foreach ($this->data as $key => $data) {
            $blacklist->processBlackList($data);

            $this->current_key = $key;
            $input = $this->prepareAllRulesInput($data);

            if (!$this->isAccessPoint($data)) {
                $entity_input = $this->prepareEntitiesRulesInput($data, $input);
                $dataEntity = $ruleEntity->processAllRules($entity_input, []);

                if (isset($dataEntity['_ignore_import'])) {
                    $input['rules_id'] = $dataEntity['_ruleid'];
                    $this->addRefused($input);
                    return;
                }

                if (!isset($dataEntity['entities_id']) || $dataEntity['entities_id'] == -1) {
                    $input['entities_id'] = $this->conf->entities_id_default ?? 0; //use default entity
                } else {
                    $input['entities_id'] = $dataEntity['entities_id'];
                }
                $this->entities_id = $input['entities_id'];
                if (isset($dataEntity['is_recursive'])) {
                    $input['is_recursive'] = $dataEntity['is_recursive'];
                    $this->setEntityRecursive($dataEntity['is_recursive']);
                }

                // get data from rules (like locations_id, states_id, groups_id_tech, etc)
                // we don't want virtual action (prefixed by _)
                $ruleentity_actions = $ruleEntity->getRuleClass()->getAllActions();
                foreach ($ruleentity_actions as $action_key => $action_data) {
                    if (
                        $action_key[0] !== '_'
                        && $action_key !== "entities_id"
                        && isset($dataEntity[$action_key])
                    ) {
                        $this->ruleentity_data[$action_key] = $dataEntity[$action_key];
                    }
                }

                $dataLocation = $ruleLocation->processAllRules($input, []);

                if (isset($dataLocation['locations_id']) && $dataLocation['locations_id'] != -1) {
                    $this->rulelocation_data['locations_id'] = $dataLocation['locations_id'];
                }
            }

            // store rule input
            $this->rulematchedlog_input = $input;

            //call rules on current collected data to find item
            //a callback on rulepassed() will be done if one is found.
            $datarules = $ruleImportAsset->processAllRules($input, [], ['class' => $this]);

            if (isset($datarules['_no_rule_matches']) && $datarules['_no_rule_matches'] == '1') {
                //no rule matched, this is a new one
                $this->rulepassed(0, $this->item::class, null);
            } elseif (!isset($datarules['found_inventories'])) {
                if ($this->isAccessPoint($data)) {
                    //Only main item is stored as refused, not all APs
                    unset($this->data[$key]);
                } else {
                    if ($datarules['action'] != RuleImportAsset::LINK_RESULT_DENIED) {
                        $input['rules_id'] = $datarules['_ruleid'];
                        $this->addRefused($input);
                    }
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return void
     */
    protected function addRefused(array $input)
    {
        $refused_input = [
            'name'         => $input['name'],
            'itemtype'     => $input['itemtype'],
            'serial'       => $input['serial'] ?? '',
            'ip'           => $input['ip'] ?? '',
            'mac'          => $input['mac'] ?? '',
            'uuid'         => $input['uuid'] ?? '',
            'rules_id'     => $input['rules_id'],
            'entities_id'  => $input['entities_id'],
            'autoupdatesystems_id' => $input['autoupdatesystems_id'],
        ];

        foreach (['ip', 'mac'] as $array) {
            if (is_array($refused_input[$array])) {
                $refused_input[$array] = exportArrayToDB($refused_input[$array]);
            }
        }

        if (!is_numeric($input['autoupdatesystems_id'])) {
            $system_name = $input['autoupdatesystems_id'];
            $auto_update_system = new AutoUpdateSystem();
            if ($auto_update_system->getFromDBByCrit(['name' => $system_name])) {
                // Load from DB
                $input['autoupdatesystems_id'] = $auto_update_system->getID();
            } else {
                // Import
                $input['autoupdatesystems_id'] = Dropdown::importExternal(
                    getItemtypeForForeignKeyField('autoupdatesystems_id'),
                    $system_name,
                    $input['entities_id']
                );
            }
        }
        $refused_input['autoupdatesystems_id'] = $input['autoupdatesystems_id'];

        $refused = new RefusedEquipment();
        $refused->add($refused_input);
        $this->refused[] = $refused;
    }

    public function checkConf(Conf $conf): bool
    {
        $this->conf = $conf;
        $this->states_id_default = $conf->states_id_default;
        return true;
    }

    /**
     * After rule engine passed, update task (log) and create item if required
     *
     * @param int       $items_id id of the item (0 if new)
     * @param class-string<CommonDBTM> $itemtype Item type
     * @param int|null      $rules_id Matched rule id, if any (else null)
     * @param int|int[] $ports_id Matched port id, if any
     *
     * @return void
     */
    public function rulepassed($items_id, $itemtype, $rules_id, $ports_id = [])
    {
        global $CFG_GLPI, $DB;

        $key = $this->current_key;
        $val = &$this->data[$key];
        $entities_id = $this->entities_id;
        $val->is_dynamic = 1;
        $val->entities_id = $entities_id;
        $default_states_id = $this->states_id_default ?? 0;
        if ($items_id != 0 && $default_states_id != '-1') {
            $val->states_id = $default_states_id;
        } elseif ($items_id == 0) {
            //if create mode default states_id can't be '-1' put 0 if needed
            $val->states_id = $default_states_id > 0 ? $default_states_id : 0;
        }

        // set states_id in known links if needed
        if (property_exists($val, 'states_id')) {
            $known_key = md5('states_id' . $val->states_id);
            $this->known_links[$known_key] = $val->states_id;
            $this->raw_links[$known_key] = $val->states_id;
        }

        // append data from RuleImportEntity
        foreach ($this->ruleentity_data as $attribute => $value) {
            $known_key = md5($attribute . $value);
            $this->known_links[$known_key] = $value;
            $val->{$attribute} = $value;
        }
        // append data from RuleLocation
        foreach ($this->rulelocation_data as $attribute => $value) {
            $known_key = md5($attribute . $value);
            $this->known_links[$known_key] = $value;
            $val->{$attribute} = $value;
        }

        $orig_glpiactive_entity = $_SESSION['glpiactive_entity'] ?? null;
        $orig_glpiactiveentities = $_SESSION['glpiactiveentities'] ?? null;
        $orig_glpiactiveentities_string = $_SESSION['glpiactiveentities_string'] ?? null;

        //set entity in session
        $_SESSION['glpiactiveentities']        = [$entities_id];
        $_SESSION['glpiactiveentities_string'] = $entities_id;
        $_SESSION['glpiactive_entity']         = $entities_id;

        if ($items_id != 0) {
            $this->item->getFromDB($items_id);
        } else {
            // reset item with default values to be able to use handleLinks
            // without keep previous item values (from stacked switch for example)
            $this->item->reset();
        }

        // set entities_id in known links
        $entities_key = md5('entities_id' . $val->entities_id);
        $this->known_links[$entities_key] = $val->entities_id;

        //handleLinks relies on $this->data; update it before the call
        $this->handleLinks();

        if ($items_id == 0) {
            $input = $this->handleInput($val, $this->item);
            unset($input['ap_port']);
            unset($input['firmware']);
            $items_id = $this->item->add($input);
            if ($items_id === false) {
                throw new Exception('Unable to create item.');
            }
            $this->setNew();

            //update val according to commonDBTM process (rule)
            foreach ($this->item->fields as $onadd_key => $onadd_value) {
                // handle after
                // we need to manage states_id on both cases (add / update)
                // because states_id can be configured globally by inventory configuration
                if ($onadd_key == 'states_id') {
                    continue;
                }

                // set value computed on add by GLPI (and rules) to $val
                // to prevent data loss during updates
                // only for known keys (from $val)
                if (property_exists($val, $onadd_key)) {
                    $val->$onadd_key = $onadd_value;
                    //update known_list
                    $known_key = md5($onadd_key . $val->$onadd_key);
                    $this->known_links[$known_key] = $onadd_value;
                    $this->raw_links[$known_key] = $onadd_value;
                }
            }
        }

        // special case for states_id (no need for entites_id because RuleAsset has no action for entities_id)
        // when default states is set (> 0) from inventory configuration
        // force it to be set on the item
        if ($default_states_id && $default_states_id != '-1') {
            $val->states_id = $default_states_id;
        } else {
            $val->states_id =  $this->item->fields['states_id'];
        }

        $val->id = $this->item->fields['id'];

        if ($entities_id == -1) {
            $entities_id = $this->item->fields['entities_id'];
        }
        $val->entities_id = $entities_id;

        //handle domains
        if (property_exists($val, 'domains_id')) {
            $domain = new Domain();
            $matching_domains = $DB->request([
                'FROM' => $domain->getTable(),
                'WHERE' => [
                    'name' => $val->domains_id,
                    'is_deleted' => 0,
                ] + getEntitiesRestrictCriteria($domain->getTable(), '', $entities_id, true),
                'LIMIT' => 1, // Get the first domain, as we assume that a domain should not be declared multiple times in the same entity scope
            ]);
            if ($matching_domains->count() > 0) {
                $domain->getFromResultSet($matching_domains->current());
            } else {
                $domain->add(
                    [
                        'name' => $val->domains_id,
                        'entities_id' => $entities_id,
                    ],
                    [],
                    false
                );
            }

            $ditem = new Domain_Item();

            $criteria = [
                'domains_id' => $domain->getID(),
                'itemtype' => $itemtype,
                'items_id' => $items_id,
            ];
            if (!$ditem->getFromDBByCrit($criteria)) {
                $ditem->add($criteria + ['domainrelations_id' => DomainRelation::BELONGS, 'is_dynamic' => 1], [], false);
            }

            //cleanup old dynamic relations
            $ditem->deleteByCriteria(
                [
                    'itemtype' => $itemtype,
                    'items_id' => $items_id,
                    'domainrelations_id' => DomainRelation::BELONGS,
                    'is_dynamic' => 1,
                    ['NOT' => ['domains_id' => $domain->getID()]],
                ],
                true,
                false
            );
        }


        if ($entities_id != $this->item->fields['entities_id']) {
            //asset entity has changed in rules; do transfer
            $doTransfer = Entity::getUsedConfig('transfers_strategy', $this->item->fields['entities_id'], 'transfers_id', 0);
            $transfer = new Transfer();
            if ($doTransfer > 0 && $transfer->getFromDB($doTransfer)) {
                /** @var class-string<CommonDBTM> $current_itemtype */
                $current_itemtype = $this->itemtype;
                $item_to_transfer = [$current_itemtype => [$items_id]];
                $transfer->moveItems($item_to_transfer, $entities_id, $transfer->fields);
                //and set new entity in session
                $_SESSION['glpiactiveentities']        = [$entities_id];
                $_SESSION['glpiactiveentities_string'] = $entities_id;
                $_SESSION['glpiactive_entity']         = $entities_id;
            } else {
                //no transfert so revert to old entities_id
                $val->entities_id = $this->item->fields['entities_id']; //for GLPI item
                $this->entities_id = $val->entities_id; //for this class (usefull for handleAsset step)
                $this->agent->fields['entities_id'] = $this->item->fields['entities_id']; //for Agent
            }
        }

        if (in_array($itemtype, $CFG_GLPI['agent_types'])) {
            $this->agent->update(['id' => $this->agent->fields['id'], 'items_id' => $items_id, 'entities_id' => $val->entities_id]);
        } else {
            $this->agent->fields['items_id'] = $items_id;
            $this->agent->fields['entities_id'] = $entities_id;
        }

        //check for any old agent to remove
        $agent = new Agent();
        $agent->deleteByCriteria([
            'itemtype' => $this->item::class,
            'items_id' => $items_id,
            'NOT' => [
                'id' => $this->agent->fields['id'],
            ],
        ]);

        if ($this->is_discovery === true && !$this->isNew()) {
            //if NetworkEquipment
            //Or printer that has not changed its IP
            //do not update to prevents discoveries to remove all ports, IPs and so on found with network inventory
            if (
                (
                    $itemtype == NetworkEquipment::class
                    || $itemtype == Printer::class
                )
                && !(\Glpi\Inventory\MainAsset\NetworkEquipment::needToBeUpdatedFromDiscovery($this->item, $val))
            ) {
                //only update autoupdatesystems_id, last_inventory_update, snmpcredentials_id
                $input = $this->handleInput($val, $this->item);

                $update_data = [
                    'id'                    => $input['id'],
                    'autoupdatesystems_id'  => $input['autoupdatesystems_id'],
                    'last_inventory_update' => $input['last_inventory_update'],
                    'is_dynamic'            => true,
                ];
                if (isset($input['snmpcredentials_id'])) {
                    $update_data['snmpcredentials_id'] = $input['snmpcredentials_id'];
                }
                $this->item->update($update_data);

                //add rule matched log
                $rulesmatched = new RuleMatchedLog();
                $inputrulelog = [
                    'date'      => date('Y-m-d H:i:s'),
                    'rules_id'  => $rules_id,
                    'items_id'  => $items_id,
                    'itemtype'  => $itemtype,
                    'agents_id' => $this->agent->fields['id'],
                    'method'    => Request::NETDISCOVERY_TASK,
                ];
                $rulesmatched->add($inputrulelog, [], false);
                $rulesmatched->cleanOlddata($items_id, $itemtype);
                return;
            }
        }

        //Ports are handled a different way on network equipments and printers
        if (
            !$this instanceof Computer
            && !$this->item instanceof NetworkEquipment
            && !$this->item instanceof Printer
        ) {
            if (!$this->isPartial() || count($this->ports)) {
                $this->handlePorts();
            }
        }

        if (method_exists($this, 'isWirelessController') && $this->isWirelessController()) {
            if (property_exists($val, 'firmware') && $val->firmware instanceof stdClass) {
                $fw = new Firmware($this->item, [$val->firmware]);
                if ($fw->checkConf($this->conf)) {
                    $fw->setAgent($this->getAgent());
                    $fw->prepare();
                    $fw->handleLinks();
                    $this->assets[Firmware::class] = [$fw];
                    unset($val->firmware);
                }
            }

            if (property_exists($val, 'ap_port') && method_exists($this, 'setManagementPorts')) {
                $this->setManagementPorts(['management' => $val->ap_port]);
                unset($val->ap_port);
            }
        }

        $input = $this->handleInput($val, $this->item);

        if ($this->isNew()) {
            // ONADD were already executed, and we want to skip rules that are only ONUPDATE
            $input['_skip_rules'] = true;
        }

        $this->item->update($input);

        if (!($this->item instanceof RefusedEquipment)) {
            $this->handleAssets();

            if ($this instanceof Computer && (!$this->isPartial() || count($this->ports))) {
                if (isset($this->assets[NetworkCard::class])) {
                    $previous_cards = [];
                    $ports_linked_to_deleted_cards = [];
                    foreach ($this->assets[NetworkCard::class] as $networkcard) {
                        if ($networkcard instanceof NetworkCard) {
                            foreach ($networkcard->getExistingCardIdsByMac() as $mac => $card_id) {
                                $previous_cards[$mac] = isset($previous_cards[$mac]) ? -1 : $card_id;
                            }
                            $ports_linked_to_deleted_cards += $networkcard->getPortsLinkedToDeletedCards();
                        }
                    }
                    $this->setPreviousNetworkCardsByMac($previous_cards, $ports_linked_to_deleted_cards);
                }

                // Ethernet ports reference the network card components created above.
                $this->handlePorts();
            }
        }

        $rulesmatched = new RuleMatchedLog();
        $inputrulelog = [
            'date'      => date('Y-m-d H:i:s'),
            'rules_id'  => $rules_id,
            'items_id'  => $items_id,
            'itemtype'  => $itemtype,
            'agents_id' => $this->agent->fields['id'],
            'method'    => $this->request_query ?? Request::INVENT_QUERY,
            'input'     => json_encode($this->rulematchedlog_input),
        ];
        $rulesmatched->add($inputrulelog, [], false);
        $rulesmatched->cleanOlddata($items_id, $itemtype);

        //keep trace of inventoried assets, but not APs.
        if (!$this->isAccessPoint($val)) {
            $this->inventoried[] = clone $this->item;
        }

        //Restore entities in session
        if ($orig_glpiactive_entity !== null) {
            $_SESSION['glpiactive_entity'] = $orig_glpiactive_entity;
        }

        if ($orig_glpiactiveentities !== null) {
            $_SESSION['glpiactiveentities'] = $orig_glpiactiveentities;
        }

        if ($orig_glpiactiveentities_string !== null) {
            $_SESSION['glpiactiveentities_string'] = $orig_glpiactiveentities_string;
        }
    }

    /**
     * Get modified hardware
     *
     * @return stdClass
     */
    public function getHardware()
    {
        return $this->hardware;
    }

    /**
     * Retrieve computer entities id
     *
     * @return int
     */
    public function getEntityID()
    {
        return $this->entities_id;
    }

    /**
     * Retrieve computer entities is_recursive
     *
     * @return int
     */
    public function getEntityRecursive()
    {
        return $this->is_recursive;
    }

    /**
     * @return void
     */
    public function handleAssets()
    {
        $key = $this->current_key;
        $val = $this->data[$key];

        $mainasset = clone $this;
        $mainasset->setData([$key => $val]);

        $assets_list = $this->assets;

        $controllers = [];
        $ignored_controllers = [];

        //ensure controllers are done last, some components will
        //ask to ignore their associated controller
        if (isset($assets_list[Controller::class])) {
            $controllers = $assets_list[Controller::class];
            unset($assets_list[Controller::class]);
        }

        foreach ($assets_list as $assets) {
            foreach ($assets as $asset) {
                $asset->setEntityID($this->getEntityID());
                $asset->setEntityRecursive($this->getEntityRecursive());
                $asset->setExtraData($this->assets);
                foreach ($this->assets as $asset_type => $asset_list) {
                    if ($asset_type !== $asset::class) {
                        $asset->setExtraData([$asset_type => $asset_list]);
                    }
                }
                $asset->setExtraData([static::class => $mainasset]);
                $asset->handleLinks();
                $asset->handle();
                $ignored_controllers = array_merge($ignored_controllers, $asset->getIgnored('controllers'));
            }
        }

        //do controllers
        foreach ($controllers as $asset) {
            $asset->setEntityID($this->getEntityID());
            $asset->setEntityRecursive($this->getEntityRecursive());
            $asset->setExtraData($this->assets);
            $asset->setExtraData([static::class => $mainasset]);
            //do not handle ignored controllers
            $asset->setExtraData(['ignored' => $ignored_controllers]);
            $asset->handleLinks();
            $asset->handle();
        }
    }

    /**
     * Set prepared assets
     *
     * @param array<string, InventoryAsset[]> $assets Prepared assets list
     *
     * @return MainAsset
     */
    public function setAssets(array $assets): MainAsset
    {
        $this->assets = $assets;
        $this->setExtraData($assets);
        return $this;
    }

    /**
     * Get current item
     *
     * @return CommonDBTM
     */
    public function getItem(): CommonDBTM
    {
        return $this->item;
    }

    /**
     * Get inventoried assets
     *
     * @return CommonDBTM[]
     */
    public function getInventoried(): array
    {
        return $this->inventoried;
    }

    /**
     * Get refused entries
     *
     * @return RefusedEquipment[]
     */
    public function getRefused(): array
    {
        return $this->refused;
    }

    /**
     * Set partial inventory
     *
     * @return self
     */
    protected function setPartial(): self
    {
        $this->partial = true;
        return $this;
    }

    /**
     * Is inventory partial
     *
     * @return bool
     */
    public function isPartial(): bool
    {
        return $this->partial;
    }


    /**
     * Is an access point
     *
     * @param stdClass $object
     *
     * @return bool
     */
    protected function isAccessPoint($object): bool
    {
        return property_exists($object, 'is_ap') && $object->is_ap == true;
    }

    /**
     * Mark as discovery
     *
     * @param bool $disco
     *
     * @return $this
     */
    public function setDiscovery(bool $disco): self
    {
        $this->is_discovery = $disco;
        return $this;
    }
}
