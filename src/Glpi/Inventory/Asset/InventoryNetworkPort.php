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

namespace Glpi\Inventory\Asset;

use Blacklist;
use CommonDBTM;
use DBmysqlIterator;
use Dropdown;
use FQDNLabel;
use Glpi\DBAL\QueryParam;
use Glpi\Inventory\Conf;
use Glpi\Inventory\MainAsset\MainAsset;
use IPAddress;
use IPNetwork;
use Item_DeviceNetworkCard;
use mysqli_stmt;
use NetworkName;
use NetworkPort;
use NetworkPortAggregate;
use NetworkPortEthernet;
use NetworkPortFiberchannel;
use NetworkPortWifi;
use stdClass;
use Toolbox;
use Unmanaged;
use WifiNetwork;

use function Safe\preg_replace;

trait InventoryNetworkPort
{
    private const PORT_TYPES_WITH_NETWORK_CARD = [NetworkPortEthernet::class, NetworkPortWifi::class, NetworkPortFiberchannel::class];

    /** @var object[]  */
    protected array $ports = [];
    protected mysqli_stmt $ipnetwork_stmt;
    protected mysqli_stmt $idevice_stmt;
    /** @var object[]  */
    protected array $networks = [];
    /** @var ?class-string<CommonDBTM> */
    protected ?string $port_itemtype;
    private ?int $port_items_id;
    /** @var array<string, int>|null */
    protected ?array $previous_networkcards_by_mac = null;
    /** @var array<int, true> */
    private array $previous_ports_linked_to_deleted_cards = [];

    public function handle()
    {
        parent::handle();
        $this->handlePorts();
    }

    /**
     * Get network ports
     *
     * @return object[]
     */
    public function getNetworkPorts(): array
    {
        return $this->ports;
    }

    /**
     * Add network ports
     *
     * @param object[] $ports
     *
     * @return $this
     */
    public function addNetworkPorts($ports): self
    {
        $this->ports += $ports;
        return $this;
    }

    private function isMainPartial(): bool
    {
        if ($this instanceof MainAsset) {
            return $this->isPartial();
        }

        return false;
    }

    /**
     * Manage network ports
     *
     * @param ?class-string<CommonDBTM> $itemtype Item type, will take current item per default
     * @param ?int $items_id Item ID, will take current item per default
     *
     * @return void
     */
    public function handlePorts($itemtype = null, $items_id = null)
    {
        if (!$this->checkPortsConf($this->conf)) {
            $this->previous_networkcards_by_mac = null;
            $this->previous_ports_linked_to_deleted_cards = [];
            return;
        }

        $this->port_itemtype = $itemtype ?? $this->item::class;
        $this->port_items_id = $items_id ?? $this->item->fields['id'];

        if (!$this->isMainPartial()) {
            $this->cleanUnmanageds();
        }

        $this->handleDeletesManagementPorts();
        $this->handleIpNetworks();
        $this->handleUpdates();
        $this->handleCreates();

        if ($this instanceof \Glpi\Inventory\Asset\NetworkPort) {
            $this->handleAggregations();
        }

        $this->port_itemtype = null;
        $this->port_items_id = null;
        $this->previous_networkcards_by_mac = null;
        $this->previous_ports_linked_to_deleted_cards = [];
    }

    /**
     * Set pre-update active card IDs and ports linked to deleted cards.
     *
     * @param array<string, int>  $cards_by_mac
     * @param array<int, true>   $ports_linked_to_deleted_cards
     *
     * @return void
     */
    protected function setPreviousNetworkCardsByMac(array $cards_by_mac, array $ports_linked_to_deleted_cards): void
    {
        $this->previous_networkcards_by_mac = $cards_by_mac;
        $this->previous_ports_linked_to_deleted_cards = $ports_linked_to_deleted_cards;
    }

    /**
     * Load active Item_DeviceNetworkCard IDs for an item keyed by lowercased MAC address.
     * Multiple cards sharing the same MAC are marked as -1 (ambiguous).
     *
     * @param ?string $itemtype
     * @param ?int    $items_id
     *
     * @return array<string, int>
     */
    private function getNetworkCardIdsByMac(?string $itemtype, ?int $items_id): array
    {
        global $DB;

        if ($itemtype === null || $itemtype === '' || $items_id === null || $items_id <= 0) {
            return [];
        }

        $cards = [];
        $iterator = $DB->request([
            'SELECT' => ['id', 'mac'],
            'FROM'   => Item_DeviceNetworkCard::getTable(),
            'WHERE'  => [
                'itemtype'   => $itemtype,
                'items_id'   => $items_id,
                'is_deleted' => 0,
            ],
        ]);
        foreach ($iterator as $row) {
            $mac = strtolower((string) ($row['mac'] ?? ''));
            if ($mac === '') {
                continue;
            }
            $cards[$mac] = isset($cards[$mac]) ? -1 : (int) $row['id'];
        }

        return $cards;
    }

    private function getPortNetworkCardId(int $ports_id, string $instantiation_type): int
    {
        if (!in_array($instantiation_type, self::PORT_TYPES_WITH_NETWORK_CARD, true)) {
            return 0;
        }

        /** @var NetworkPortEthernet|NetworkPortFiberchannel|NetworkPortWifi $instance */
        $instance = new $instantiation_type();
        if ($instance->getFromDB($ports_id)) {
            return (int) ($instance->fields['items_devicenetworkcards_id'] ?? 0);
        }

        return 0;
    }

    protected function isAggregatePort(int $logical_number): bool
    {
        return false;
    }

    /**
     * Handle devices that would no longer be unmanaged
     *
     * @return void
     */
    private function cleanUnmanageds()
    {
        global $DB;

        $networkport = new NetworkPort();
        $unmanaged = new Unmanaged();

        $criteria = [
            'FROM'   => NetworkPort::getTable(),
            'WHERE'  => [
                'itemtype'  => new QueryParam(),
                'mac'       => new QueryParam(),
            ],
        ];

        $it = new DBmysqlIterator(null);
        $it->buildQuery($criteria);
        $query = $it->getSql();
        $stmt = $DB->prepare($query);

        foreach ($this->ports as $port) {
            if (!$this->isMainPartial() && property_exists($port, 'mac') && $port->mac != '') {
                $DB->executeStatement($stmt, [Unmanaged::class, $port->mac,]);
                $results = $DB->getStatementResult($stmt);

                if ($results->num_rows > 0) {
                    $row = $results->fetch_object();
                    $unmanageds_id = $row->items_id;
                    $input = [
                        'logical_number'  => $port->logical_number,
                        'itemtype'        => $this->port_itemtype,
                        'items_id'        => $this->port_items_id,
                        'is_dynamic'      => 1,
                        'name'            => $port->name,
                    ];

                    $networkport->update($input);
                    $unmanaged->delete(['id' => $unmanageds_id], true);
                }
            }
        }
    }

    /**
     * Store IP networks and prepare ports to manage later
     *
     * @return void
     */
    private function handleIpNetworks()
    {
        global $DB;

        $ipnetwork = new IPNetwork();
        foreach ($this->ports as $port) {
            if (
                !property_exists($port, 'gateway') || $port->gateway == ''
                || !property_exists($port, 'netmask') || $port->netmask == ''
                || !property_exists($port, 'subnet') ||  $port->subnet  == ''
            ) {
                // Ignore ports with incomplete information
                continue;
            }

            if (!isset($this->ipnetwork_stmt)) {
                $criteria = [
                    'COUNT'  => 'cnt',
                    'FROM'   => IPNetwork::getTable(),
                    'WHERE'  => [
                        'entities_id'  => new QueryParam(),
                        'address'      => new QueryParam(),
                        'netmask'      => new QueryParam(),
                        'gateway'      => new QueryParam(),
                    ],
                ];

                $it = new DBmysqlIterator(null);
                $it->buildQuery($criteria);
                $query = $it->getSql();
                $stmt = $DB->prepare($query);
                $this->ipnetwork_stmt = $stmt;
            }
            $stmt = $this->ipnetwork_stmt;

            $DB->executeStatement(
                $stmt,
                [
                    $this->entities_id,
                    $port->subnet,
                    $port->netmask,
                    $port->gateway,
                ]
            );
            $results = $DB->getStatementResult($stmt);

            $row = $results->fetch_object();
            $count = $row->cnt;

            if ($count == 0) {
                $input = [
                    'name'         => sprintf('%s/%s - %s', $port->subnet, $port->netmask, $port->gateway),
                    'network'      => sprintf('%s/%s', $port->subnet, $port->netmask),
                    'gateway'      => $port->gateway,
                    'entities_id'  => $this->entities_id,
                    '_no_message'  => true, //to prevent 'Network already defined in visible entities' message on add
                ];
                $ipnetwork->add($input);
            }
        }
    }

    /**
     * Add a network port into database
     *
     * @param stdClass $port Port data
     *
     * @return int
     */
    private function addNetworkPort(stdClass $port)
    {
        $networkport = new NetworkPort();

        $input  = (array) $port;
        foreach ($input as $key => $data) {
            if (is_array($data)) {
                unset($input[$key]);
            }
        }
        $input = array_merge(
            $input,
            [
                'entities_id'  => $this->entities_id,
                'items_id'     => $this->port_items_id,
                'itemtype'     => $this->port_itemtype,
                'is_dynamic'   => 1,
            ]
        );

        if (!isset($input['trunk']) || empty($input['trunk'])) {
            $input['trunk'] = 0;
        }

        if (!isset($input['ifspeed']) && isset($input['speed'])) {
            $input['ifspeed'] = $input['speed'] * 1000000;
        }

        $netports_id = $networkport->add($input);
        return $netports_id;
    }

    /**
     * Add a network name into database
     *
     * @param int $items_id Port id
     * @param string  $name     Network name
     *
     * @return int
     */
    protected function addNetworkName($items_id, $name = null)
    {
        $networkname = new NetworkName();
        $input = [
            'entities_id'  => $this->entities_id,
            'is_dynamic'   => 1,
            'items_id'     => $items_id,
            'is_recursive' => 0,
            'itemtype'     => NetworkPort::class,
        ];

        if ($name !== null) {
            $input['name'] = $name;
        }

        $netname_id = $networkname->add($input);
        return $netname_id;
    }

    /**
     * Add several ip addresses into database
     *
     * @param string[] $ips IP adresses to add
     * @param int $items_id NetworkName id
     *
     * @return void
     */
    private function addIPAddresses(array $ips, $items_id)
    {
        $ipaddress = new IPAddress();
        $blacklist = new Blacklist();
        foreach ($ips as $ip) {
            if ('' != $blacklist->process(Blacklist::IP, $ip)) {
                $input = [
                    'items_id'     => $items_id,
                    'itemtype'     => NetworkName::class,
                    'name'         => $ip,
                    'is_dynamic'   => 1,
                ];
                $ipaddress->add($input);
            }
        }
    }

    /**
     * Hanlde network instantiation
     *
     * @return void
     */
    private function handleUpdates()
    {
        global $DB;

        $db_ports = [];
        $networkport = new NetworkPort();

        $np_dyn_props = ['logical_number', 'ifstatus', 'ifinternalstatus', 'ifalias', 'is_dynamic', 'ifmtu', 'ifspeed'];
        $iterator = $DB->request([
            'SELECT' => array_merge(['id', 'name', 'mac', 'instantiation_type'], $np_dyn_props),
            'FROM'   => 'glpi_networkports',
            'WHERE'  => [
                'items_id'     => $this->port_items_id,
                'itemtype'     => $this->port_itemtype,
            ],
        ]);
        foreach ($iterator as $row) {
            $id = $row['id'];
            unset($row['id']);
            if (is_null($row['mac'])) {
                $row['mac'] = '';
            }
            foreach (['name', 'mac'] as $field) {
                if ($row[$field] !== null) {
                    $row[$field] = strtolower($row[$field]);
                }
            }
            $db_ports[$id] = $row;
        }

        $netname_stmt = null;

        $ports = $this->ports;
        if (method_exists($this, 'getManagementPorts')) {
            $ports += $this->getManagementPorts();
        }

        $incoming_mac_counts = [];
        foreach ($ports as $data) {
            $mac = property_exists($data, 'mac') ? strtolower((string) $data->mac) : '';
            if ($mac !== '') {
                $incoming_mac_counts[$mac] = ($incoming_mac_counts[$mac] ?? 0) + 1;
            }
        }

        $db_mac_counts = [];
        foreach ($db_ports as $datadb) {
            $mac = (string) ($datadb['mac'] ?? '');
            if ($mac !== '') {
                $db_mac_counts[$mac] = ($db_mac_counts[$mac] ?? 0) + 1;
            }
        }

        // Pass 1: exact match on lowercased (name, mac)
        foreach ($ports as $key => $data) {
            $comp_data = [];
            foreach (['name', 'mac'] as $field) {
                if (property_exists($data, $field)) {
                    $comp_data[$field] = strtolower((string) $data->$field);
                } else {
                    $comp_data[$field] = "";
                }
            }

            foreach ($db_ports as $keydb => $datadb) {
                $db_comp_data = [
                    'name' => $datadb['name'],
                    'mac'  => $datadb['mac'],
                ];

                //check if port exists in database
                if ($comp_data != $db_comp_data) {
                    continue;
                }

                $this->updateMatchedNetworkPort(
                    $key,
                    $data,
                    (int) $keydb,
                    $datadb,
                    $np_dyn_props,
                    $networkport,
                    $netname_stmt,
                    $db_ports
                );
                unset($ports[$key]);
                break;
            }
        }

        // Pass 2: MAC-only rename fallback for unique physical ports on the same controller
        if (count($ports) > 0 && count($db_ports) > 0) {
            $blacklist = new Blacklist();
            $current_cards_by_mac = $this->getNetworkCardIdsByMac($this->port_itemtype, $this->port_items_id);

            foreach ($ports as $key => $data) {
                if (!property_exists($data, 'name') || (string) $data->name === '' || !property_exists($data, 'mac')) {
                    continue;
                }

                $mac = strtolower((string) $data->mac);
                if (
                    $mac === ''
                    || $mac === 'ff:ff:ff:ff:ff:ff'
                    || ($incoming_mac_counts[$mac] ?? 0) !== 1
                    || ($db_mac_counts[$mac] ?? 0) !== 1
                    || '' === $blacklist->process(Blacklist::MAC, $mac)
                ) {
                    continue;
                }

                $logical_number = property_exists($data, 'logical_number') ? (int) $data->logical_number : 0;
                if ($logical_number <= 0) {
                    continue;
                }

                $incoming_inst_type = (property_exists($data, 'instantiation_type') && !empty($data->instantiation_type))
                    ? (string) $data->instantiation_type
                    : NetworkPortEthernet::class;

                if (
                    !in_array(
                        $incoming_inst_type,
                        self::PORT_TYPES_WITH_NETWORK_CARD,
                        true
                    )
                    || $this->isAggregatePort($logical_number)
                ) {
                    continue;
                }

                $new_card_id = $current_cards_by_mac[$mac] ?? 0;
                if ($new_card_id === -1) {
                    continue;
                }
                if ($this->previous_networkcards_by_mac !== null) {
                    $old_card_id = $this->previous_networkcards_by_mac[$mac] ?? 0;
                    if ($old_card_id === -1 || ($old_card_id > 0 && $new_card_id > 0 && $old_card_id !== $new_card_id)) {
                        continue;
                    }
                }

                $matched_keydb = null;
                foreach ($db_ports as $keydb => $datadb) {
                    if (
                        !(bool) $datadb['is_dynamic']
                        || $datadb['name'] === 'management'
                        || $datadb['mac'] !== $mac
                        || (int) $datadb['logical_number'] !== $logical_number
                        || ($datadb['instantiation_type'] ?? '') !== $incoming_inst_type
                    ) {
                        continue;
                    }

                    if (
                        $this instanceof \Glpi\Inventory\Asset\NetworkPort
                        && (new NetworkPortAggregate())->getFromDB((int) $keydb)
                    ) {
                        continue;
                    }

                    if ($new_card_id > 0) {
                        $port_card_id = $this->getPortNetworkCardId((int) $keydb, $incoming_inst_type);
                        if (
                            ($port_card_id > 0 && $port_card_id !== $new_card_id)
                            || ($port_card_id === 0 && isset($this->previous_ports_linked_to_deleted_cards[$keydb]))
                        ) {
                            continue;
                        }
                    }

                    $matched_keydb = (int) $keydb;
                    break;
                }

                if ($matched_keydb !== null) {
                    $this->updateMatchedNetworkPort(
                        $key,
                        $data,
                        $matched_keydb,
                        $db_ports[$matched_keydb],
                        $np_dyn_props,
                        $networkport,
                        $netname_stmt,
                        $db_ports,
                        true
                    );
                    unset($ports[$key]);
                }
            }
        }

        //delete remaining network ports, if any
        if (count($db_ports)) {
            foreach ($db_ports as $netpid => $netpdata) {
                if ($netpdata['name'] != 'management' && $netpdata['is_dynamic']) { //prevent removing internal management port or non dynamic ports
                    $networkport->delete(['id' => $netpid], true);
                }
            }
        }
    }

    /**
     * Update an existing database NetworkPort record from an incoming inventory port.
     *
     * @param int|string $key
     * @param object $data
     * @param int $keydb
     * @param array<string, mixed> $datadb
     * @param string[] $np_dyn_props
     * @param NetworkPort $networkport
     * @param ?mysqli_stmt $netname_stmt
     * @param array<int, array<string, mixed>> $db_ports
     * @param bool $update_name
     *
     * @return void
     */
    private function updateMatchedNetworkPort(
        int|string $key,
        object $data,
        int $keydb,
        array $datadb,
        array $np_dyn_props,
        NetworkPort $networkport,
        ?mysqli_stmt &$netname_stmt,
        array &$db_ports,
        bool $update_name = false
    ): void {
        global $DB;

        $dbdata_copy = [];
        foreach (array_merge(['instantiation_type'], $np_dyn_props) as $k) {
            $dbdata_copy[$k] = $datadb[$k];
        }

        $criteria = [];
        if ($update_name && property_exists($data, 'name')) {
            $criteria['name'] = $data->name;
        }
        foreach ($np_dyn_props as $k) {
            if (property_exists($data, $k) && $data->$k != $dbdata_copy[$k]) {
                $criteria[$k] = $data->$k;
            }
        }

        if (!isset($criteria['ifspeed']) && !property_exists($data, 'ifspeed') && property_exists($data, 'speed')) {
            $computed_ifspeed = (int) round($data->speed * 1000000);
            if ($computed_ifspeed != $dbdata_copy['ifspeed']) {
                $criteria['ifspeed'] = $computed_ifspeed;
            }
        }

        // force dynamic for manually added NetworkPort
        if (count($criteria) || !$dbdata_copy['is_dynamic']) {
            $criteria['id'] = $keydb;
            $criteria['is_dynamic'] = 1;
            $networkport->update($criteria);
        }

        // force NetworkPortEthernet type if no instantiation_type and mac is set
        if (!property_exists($data, 'instantiation_type') && property_exists($data, 'mac') && !empty($data->mac)) {
            $data->instantiation_type = NetworkPortEthernet::class;
        }

        //check for instantiation_type switch for NetworkPort
        if (
            property_exists($data, 'instantiation_type')
            && $data->instantiation_type != $dbdata_copy['instantiation_type']
        ) {
            $networkport->getFromDB($keydb);
            $networkport->switchInstantiationType($data->instantiation_type);
        }

        //handle instantiation type
        if ($data instanceof stdClass && property_exists($data, 'instantiation_type')) {
            $type = $data->instantiation_type;
            //handle only ethernet, fiberchannel and wifi
            $this->handleInstantiation($type, $data, $keydb, true);
        }

        if (property_exists($data, 'ipaddress')) {
            $ips = $data->ipaddress ?? [];

            //handle network name
            if ($netname_stmt == null) {
                $criteria = [
                    'SELECT' => 'id',
                    'FROM'   => NetworkName::getTable(),
                    'WHERE'  => [
                        'itemtype'  => NetworkPort::class,
                        'items_id'  => new QueryParam(),
                    ],
                ];

                $it = new DBmysqlIterator(null);
                $it->buildQuery($criteria);
                $query = $it->getSql();
                $netname_stmt = $DB->prepare($query);
            }

            $DB->executeStatement($netname_stmt, [NetworkPort::class, $keydb]);
            $results = $DB->getStatementResult($netname_stmt);

            $netname_id = null;
            if ($results->num_rows) {
                $row = $results->fetch_object();
                $netname_id = $row->id;
            } elseif (count($ips)) {
                $port_name = $update_name
                    ? (string) ($networkport->fields['name'] ?? $datadb['name'] ?? '')
                    : (string) ($datadb['name'] ?? '');
                if (!empty($port_name)) {
                    $netname = Toolbox::slugify($port_name);
                    if (!FQDNLabel::checkFQDNLabel($netname)) {
                        $netname = null;
                    }
                } else {
                    $netname = null;
                }
                $netname_id = $this->addNetworkName($keydb, $netname);
            }

            if ($netname_id !== null) {
                //Handle ipaddresses
                $db_addresses = [];
                $iterator = $DB->request([
                    'SELECT' => ['id', 'name'],
                    'FROM'   => IPAddress::getTable(),
                    'WHERE'  => [
                        'items_id'  => $netname_id,
                        'itemtype'  => NetworkName::class,
                    ],
                ]);

                foreach ($iterator as $db_data) {
                    $db_addresses[$db_data['id']] = $db_data['name'];
                }

                foreach ($ips as $ip_key => $ip_data) {
                    foreach ($db_addresses as $db_ip_key => $db_ip_data) {
                        if ($ip_data == $db_ip_data) {
                            unset($ips[$ip_key]);
                            unset($db_addresses[$db_ip_key]);
                            //result found in db, useless to continue
                            break 1;
                        }
                    }
                }

                if (count($db_addresses)) {
                    $ipaddress = new IPAddress();
                    //deleted IP addresses
                    foreach (array_keys($db_addresses) as $id_ipa) {
                        $ipaddress->delete(['id' => $id_ipa], true);
                    }
                }

                if (count($ips)) {
                    $this->addIPAddresses($ips, $netname_id);
                }
            }
        }

        unset($db_ports[$keydb]);
        unset($this->networks[$key]);
        unset($this->ports[$key]);
        if (method_exists($this, 'getManagementPorts') && method_exists($this, 'setManagementPorts')) {
            $managements = $this->getManagementPorts();
            unset($managements[$key]);
            $this->setManagementPorts($managements);
        }

        if ($data instanceof stdClass) {
            $this->portUpdated($data, $keydb);
        }
    }

    /**
     * @param stdClass $port
     * @param int $netports_id
     *
     * @return void
     */
    protected function portUpdated(stdClass $port, int $netports_id)
    {
        //does nothing
    }

    /**
     * Handle network port instantiation
     *
     * @param string    $type     Instantiation class name
     * @param stdClass $data Data
     * @param int   $ports_id NetworkPort id
     * @param bool   $load     Whether to load db results
     *
     * @return void
     */
    private function handleInstantiation($type, $data, $ports_id, $load)
    {
        global $DB;

        if (!in_array($type, [NetworkPortEthernet::class, NetworkPortFiberchannel::class, NetworkPortWifi::class])) {
            return;
        }

        $instance = new $type();
        $input = [];

        if ($instance->getFromDB($ports_id)) {
            $input = $instance->fields;
        }
        $input['networkports_id'] = $ports_id;

        if ($type === NetworkPortWifi::class) {
            if (property_exists($data, 'wifi_ssid') && (!empty($data->wifi_ssid) || (string) $data->wifi_ssid === '0')) {
                $wifinetworks_id = Dropdown::importExternal(
                    WifiNetwork::class,
                    $data->wifi_ssid,
                    $this->entities_id
                );
                if ($wifinetworks_id > 0) { //importExternal can return -1
                    $input['wifinetworks_id'] = $wifinetworks_id;
                }
            }

            //`mode` only accepts a limited set of values
            if (property_exists($data, 'wifi_mode')) {
                $modes = WifiNetwork::getWifiCardModes();
                $mode = strtolower(trim((string) $data->wifi_mode));
                if ($mode !== '' && array_key_exists($mode, $modes)) {
                    $input['mode'] = $mode;
                }
            }

            if (property_exists($data, 'wifi_version')) {
                $version = $this->getWifiVersion((string) $data->wifi_version);
                if ($version !== null) {
                    $input['version'] = $version;
                }
            }
        } else {
            if (property_exists($data, 'speed')) {
                $input['speed'] = $data->speed;
                $input['speed_other_value'] = $data->speed;
            } elseif (property_exists($data, 'ifspeed') && $data->ifspeed > 0) {
                // network equipment (SNMP) inventory only provides `ifspeed` (in bits/s),
                // while the instantiation `speed` is expected in Mbit/s.
                $speed = (int) ($data->ifspeed / 1000000);
                // ignore out of range values (the `speed` column is a signed int):
                // some interfaces report a saturated/garbage ifspeed (e.g. 4294967295000000).
                if ($speed > 0 && $speed <= 2147483647) {
                    $input['speed'] = $speed;
                    $input['speed_other_value'] = $speed;
                }
            }

            if (property_exists($data, 'wwn')) {
                $input['wwn'] = $data->wwn;
            }
        }

        if (property_exists($data, 'mac')) {
            if (!isset($this->idevice_stmt)) {
                $criteria = [
                    'SELECT' => 'id',
                    'FROM'   => Item_DeviceNetworkCard::getTable(),
                    'WHERE'  => [
                        'itemtype'   => new QueryParam(),
                        'items_id'   => new QueryParam(),
                        'mac'        => new QueryParam(),
                        'is_deleted' => new QueryParam(),
                    ],
                ];

                $it = new DBmysqlIterator(null);
                $it->buildQuery($criteria);
                $query = $it->getSql();
                $this->idevice_stmt = $DB->prepare($query);
            }

            $stmt = $this->idevice_stmt;
            $DB->executeStatement(
                $stmt,
                [
                    $this->port_itemtype,
                    $this->port_items_id,
                    $data->mac,
                    0,
                ]
            );
            $results = $DB->getStatementResult($stmt);

            if ($results->num_rows > 0) {
                $row = $results->fetch_object();
                $input['items_devicenetworkcards_id'] = $row->id;
            }
        }

        //store instance
        if ($instance->isNewItem()) {
            $instance->add($input);
        } else {
            $instance->update($input);
        }
    }

    /**
     * Get the Wi-Fi protocol version to store from the inventoried one
     *
     * Inventory reports the version the way the operating system does, prefixed with the
     * standard name (`802.11`, `802.11ac`, `802.11abgn`, ...).
     *
     * @param string $value Inventoried version
     *
     * @return ?string Version to store, or null if it is not a known one
     */
    private function getWifiVersion(string $value): ?string
    {
        $versions = WifiNetwork::getWifiCardVersion();

        //drop the standard name; `802.11` alone does not tell anything on the protocol
        //also drop potential `ieee` prefix, and normalize to lowercase
        $version = (string) preg_replace(
            '/^(ieee[\s_-]*)?802\.11[\s_-]*/',
            '',
            strtolower(trim($value))
        );

        if ($version === '') {
            return null;
        }

        if (array_key_exists($version, $versions)) {
            return $version;
        }

        //protocols may be reported as a plain letters list (`abgn`)
        $listed = implode('/', str_split($version));
        if (array_key_exists($listed, $versions)) {
            return $listed;
        }

        return null;
    }

    /**
     * Handle network ports, name and instantiation creation
     *
     * @return void
     */
    private function handleCreates()
    {
        $ports = $this->ports;
        if (method_exists($this, 'getManagementPorts')) {
            $ports += $this->getManagementPorts();
        }
        foreach ($ports as $port) {
            // force NetworkPortEthernet type if no instantiation_type and mac is set
            if (!property_exists($port, 'instantiation_type') && property_exists($port, 'mac') && !empty($port->mac)) {
                $port->instantiation_type = 'NetworkPortEthernet';
            }

            $netports_id = $this->addNetworkPort($port);
            if (count(($port->ipaddress ?? []))) {
                if (property_exists($port, 'name')) {
                    $netname = Toolbox::slugify($port->name);
                    if (!FQDNLabel::checkFQDNLabel($netname)) {
                        $netname = null;
                    }
                } else {
                    $netname = null;
                }
                $netnames_id = $this->addNetworkName($netports_id, $netname);
                $this->addIPAddresses($port->ipaddress, $netnames_id);
            }

            if (property_exists($port, 'instantiation_type')) {
                $type = $port->instantiation_type;
                $this->handleInstantiation($type, $port, $netports_id, false);
            }
            $this->portCreated($port, $netports_id);
        }
    }

    /**
     * Delete Management Ports if needed
     *
     * @return void
     */
    private function handleDeletesManagementPorts()
    {
        if (method_exists($this, 'getManagementPorts')) {
            if (empty($this->getManagementPorts())) {
                //remove all port management ports
                $networkport = new NetworkPort();
                $networkport->deleteByCriteria([
                    "itemtype"           => $this->port_itemtype,
                    "items_id"           => $this->port_items_id,
                    "instantiation_type" => NetworkPortAggregate::class,
                    "name"               => "Management",
                ], true);
            }
        }
    }

    /**
     * @param stdClass $port
     * @param int $netports_id
     *
     * @return void
     */
    protected function portCreated(stdClass $port, int $netports_id)
    {
        //does nothing
    }

    public function checkPortsConf(Conf $conf): bool
    {
        global $CFG_GLPI;
        return $conf->component_networkcard == 1 && in_array($this->item::class, $CFG_GLPI['networkport_types']);
    }
}
