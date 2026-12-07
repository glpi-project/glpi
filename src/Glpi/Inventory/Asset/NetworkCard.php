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

use Computer;
use Glpi\Inventory\Conf;
use Item_DeviceNetworkCard;
use Item_Devices;
use PCIVendor;
use stdClass;

use function Safe\preg_match;

class NetworkCard extends Device
{
    use InventoryNetworkPort;

    private Conf $conf;

    protected array $extra_data = ['controllers' => null];
    protected array $ignored = ['controllers' => null, 'controller_instances' => null];
    /** @var string[] */
    private array $cards_macs = [];

    public function prepare(): array
    {
        $mapping = [
            'name'          => 'designation',
            'manufacturer'  => 'manufacturers_id',
            'macaddr'       => 'mac',
        ];
        $mapping_ports = [
            'description' => 'name',
            'macaddr'     => 'mac',
            'type'        => 'instantiation_type',
            'ipaddress'   => 'ip',
            'virtualdev'  => 'virtualdev',
            'ipsubnet'    => 'subnet',
            'ssid'        => 'ssid',
            'ipgateway'   => 'gateway',
            'ipmask'      => 'netmask',
            'ipdhcp'      => 'dhcpserver',
            'wwn'         => 'wwn',
            'speed'       => 'speed',
            'mtu'         => 'ifmtu',
            'ifinbytes'   => 'ifinbytes',
            'ifoutbytes'  => 'ifoutbytes',
            'ifinerrors'  => 'ifinerrors',
            'ifouterrors' => 'ifouterrors',
        ];
        $pcivendor = new PCIVendor();

        foreach ($this->data as $k => &$val) {
            if (
                !property_exists($val, 'description')
                || ($val->virtualdev ?? 0) == 1 && $this->conf->component_networkcardvirtual == 0
            ) {
                unset($this->data[$k]);
                continue;
            }

            $val_port = clone $val;
            foreach ($mapping as $origin => $dest) {
                if (property_exists($val, $origin)) {
                    $val->$dest = $val->$origin;
                }
            }

            if (property_exists($val, 'status')) {
                switch ($val->status) {
                    case 'up':
                        $val_port->ifinternalstatus = '1';
                        break;
                    case 'down':
                        $val_port->ifinternalstatus = '2';
                        break;
                    default:
                        $val_port->ifinternalstatus = null;
                }
            }
            if (property_exists($val, 'speed')) {
                if ((int) $val->speed > 0) {
                    $val_port->ifstatus = '1';  //up
                } else {
                    $val_port->ifstatus = '2';  //down
                }
            }

            $matched_controller_identifier = '';
            if (isset($this->extra_data['controllers'])) {
                $controllers = $this->extra_data['controllers'];
                $controllers = is_array($controllers) ? $controllers : ($controllers instanceof stdClass ? [$controllers] : []);
                $pnp_device_id = self::normalizePnpDeviceId((string) ($val->pnpdeviceid ?? ''));
                $pci_slot = self::normalizePciSlot((string) ($val->pcislot ?? ''));
                $use_pci_matching = str_starts_with($pnp_device_id, 'pci\\')
                    || ($pnp_device_id === '' && $pci_slot !== '');

                $found_controller = $use_pci_matching
                    ? $this->findPciController($val, $controllers, $pnp_device_id, $pci_slot)
                    : $this->findLegacyController($val, $controllers);

                if ($found_controller) {
                    if (property_exists($found_controller, 'pciid')) {
                        $exploded = explode(":", $found_controller->pciids);

                        //manufacturer
                        if ($pci_manufacturer = $pcivendor->getManufacturer($exploded[0])) {
                            $val->manufacturers_id = $pci_manufacturer;
                        }

                        //product name
                        if ($pci_product = $pcivendor->getProductName($exploded[0], $exploded[1])) {
                            $val->designation = $pci_product;
                        }
                    } elseif (property_exists($found_controller, 'vendorid')) {
                        //manufacturer
                        if ($pci_manufacturer = $pcivendor->getManufacturer($found_controller->vendorid)) {
                            $val->manufacturers_id = $pci_manufacturer;
                        }

                        if (property_exists($found_controller, 'productid')) {
                            //product name
                            if ($pci_product = $pcivendor->getProductName($found_controller->vendorid, $found_controller->productid)) {
                                $val->designation = $pci_product;
                            }
                        }
                    }

                    if (property_exists($val, 'mac')) {
                        $val->mac = strtolower($val->mac);
                        $val->mac_default = $val->mac;
                    }

                    if ($use_pci_matching) {
                        $matched_controller_identifier = Controller::getInventoryIdentifier($found_controller);
                    } elseif (property_exists($val, 'name')) {
                        $this->ignored['controllers'][$val->name] = $val->name;
                    }
                } else {
                    unset($this->data[$k]);
                }
            }

            //network ports
            $ports = [];
            foreach ($mapping_ports as $origin => $dest) {
                if (property_exists($val_port, $origin)) {
                    $val_port->$dest = $val_port->$origin;
                }
            }

            if (
                (property_exists($val_port, 'name') && $val_port->name != '')
                || (property_exists($val_port, 'mac') && $val_port->mac != '')
            ) {
                $val_port->logical_number = 1;
                if (property_exists($val_port, 'virtualdev')) {
                    if ($val_port->virtualdev != 1) {
                        $val_port->virtualdev = 0;
                    } else {
                        $val_port->logical_number = 0;
                    }
                }

                if (property_exists($val_port, 'mac')) {
                    $val_port->mac = strtolower($val_port->mac);
                    $portkey = $val_port->name . '-' . $val_port->mac;
                } else {
                    $portkey = $val_port->name;
                }

                if (isset($this->ports[$portkey])) {
                    if (property_exists($val_port, 'ip') && $val_port->ip != '') {
                        if (!in_array($val_port->ip, $this->ports[$portkey]->ipaddress)) {
                            $this->ports[$portkey]->ipaddress[] = $val_port->ip;
                        }
                    }
                    if (property_exists($val_port, 'ipaddress6') && $val_port->ipaddress6 != '') {
                        if (!in_array($val_port->ipaddress6, $this->ports[$portkey]->ipaddress)) {
                            $this->ports[$portkey]->ipaddress[] = $val_port->ipaddress6;
                        }
                    }
                } else {
                    if (property_exists($val_port, 'ip')) {
                        if ($val_port->ip != '') {
                            $val_port->ipaddress = [$val_port->ip];
                        }
                        unset($val_port->ip);
                    } elseif (property_exists($val_port, 'ipaddress6') && $val_port->ipaddress6 != '') {
                        $val_port->ipaddress = [$val_port->ipaddress6];
                    } else {
                        $val_port->ipaddress = [];
                    }

                    if (property_exists($val_port, 'instantiation_type')) {
                        switch ($val_port->instantiation_type) {
                            case 'Ethernet':
                            case 'ethernet':
                                $val_port->instantiation_type = 'NetworkPortEthernet';
                                break;
                            case 'aggregate':
                                $val_port->instantiation_type = 'NetworkPortAggregate';
                                break;
                            case 'alias':
                                $val_port->instantiation_type = 'NetworkPortAlias';
                                break;
                            case 'dialup':
                                $val_port->instantiation_type = 'NetworkPortDialup';
                                break;
                            case 'loopback':
                                $val_port->instantiation_type = 'NetworkPortLocal';
                                break;
                            case 'wifi':
                                $val_port->instantiation_type = 'NetworkPortWifi';
                                break;
                            case 'fibrechannel':
                            case 'fiberchannel':
                                $val_port->instantiation_type = 'NetworkPortFiberchannel';
                                break;
                            default:
                                if (property_exists($val_port, 'wwn') && !empty($val_port->wwn)) {
                                    $val_port->instantiation_type = 'NetworkPortFiberchannel';
                                } elseif (property_exists($val_port, 'mac') && $val_port->mac != '') {
                                    $val_port->instantiation_type = 'NetworkPortEthernet';
                                } else {
                                    $val_port->instantiation_type = 'NetworkPortLocal';
                                }
                                break;
                        }
                    }

                    // Test if the provided network speed is an integer number
                    if (
                        property_exists($val_port, 'speed')
                        && ctype_digit(strval($val_port->speed))
                    ) {
                        // Old agent version have speed in b/s instead Mb/s
                        if ($val_port->speed > 100000) {
                            $val_port->speed /= 1000000;
                        }
                    } else {
                        $val_port->speed = 0;
                    }

                    $uniq = '';
                    if (property_exists($val_port, 'mac') && !empty($val_port->mac)) {
                        $uniq = $val_port->mac;
                    } elseif (property_exists($val_port, 'wwn') && !empty($val_port->wwn)) {
                        $uniq = $val_port->wwn;
                    }
                    $ports[$val_port->name . '-' . $uniq] = $val_port;
                }
                $this->ports += $ports;
            }

            //check for mac unicity among cards
            if (property_exists($val, 'mac')) {
                if (in_array($val->mac, $this->cards_macs)) {
                    unset($this->data[$k]);
                    continue;
                } else {
                    $this->cards_macs[] = $val->mac;
                }
            }

            if ($matched_controller_identifier !== '') {
                $this->ignored['controller_instances'][$matched_controller_identifier] = $matched_controller_identifier;
            }
        }
        return $this->data;
    }

    /** @param stdClass[] $controllers */
    private function findLegacyController(object $network, array $controllers): ?stdClass
    {
        $description = $network->description ?? null;
        $found_controller = null;
        foreach ($controllers as $controller) {
            if (
                property_exists($controller, 'type')
                && ($description == $controller->type
                    || strtolower($description . ' controller') === strtolower($controller->type))
                && !isset($this->ignored['controllers'][$controller->name ?? ''])
                && !isset($this->ignored['controller_instances'][Controller::getInventoryIdentifier($controller)])
            ) {
                $found_controller = $controller;
                if (property_exists($network, 'macaddr')) {
                    $found_controller->macaddr = $network->macaddr;
                    break;
                }
            }
        }
        return $found_controller;
    }

    /** @param stdClass[] $controllers */
    private function findPciController(object $network, array $controllers, string $pnp_device_id, string $pci_slot): ?stdClass
    {
        [$adapter_vendor, $adapter_product] = array_pad(explode(':', strtolower((string) ($network->pciid ?? '')), 3), 2, '');
        $has_pci = $adapter_vendor !== '' && $adapter_product !== '';
        $description = strtolower($network->description ?? '');
        $model = strtolower((string) ($network->model ?? ''));
        $pnp_matches = [];
        $slot_matches = [];
        $pci_matches = [];
        $type_matches = [];

        foreach ($controllers as $key => $controller) {
            $vendor = strtolower((string) ($controller->vendorid ?? ''));
            $product = strtolower((string) ($controller->productid ?? ''));
            if (
                ($adapter_vendor !== '' && $vendor !== '' && $vendor !== $adapter_vendor)
                || ($adapter_product !== '' && $product !== '' && $product !== $adapter_product)
            ) {
                continue;
            }

            $controller_pnp_id = self::normalizePnpDeviceId((string) ($controller->pnpdeviceid ?? ''));
            if ($pnp_device_id !== '' && $controller_pnp_id !== '') {
                if ($pnp_device_id === $controller_pnp_id) {
                    $pnp_matches[] = $controller;
                }
                continue;
            }

            $controller_slot = self::normalizePciSlot((string) ($controller->pcislot ?? ''));
            if ($pci_slot !== '' && $controller_slot !== '') {
                if ($pci_slot === $controller_slot) {
                    $slot_matches[] = $controller;
                }
                continue;
            }

            if ($has_pci && $vendor !== '' && $product !== '') {
                $pci_matches[$key] = $controller;
            }

            $type = strtolower((string) ($controller->type ?? ''));
            if (
                $type !== ''
                && ($type === $description || $type === $description . ' controller'
                    || ($model !== '' && ($type === $model || $type === $model . ' controller')))
            ) {
                $type_matches[$key] = $controller;
            }
        }

        if ($pnp_matches !== []) {
            return count($pnp_matches) === 1 ? $pnp_matches[0] : null;
        }
        if ($slot_matches !== []) {
            return count($slot_matches) === 1 ? $slot_matches[0] : null;
        }
        if (count($pci_matches) === 1) {
            return reset($pci_matches);
        }
        if (count($pci_matches) > 1) {
            $type_matches = array_intersect_key($type_matches, $pci_matches);
        }
        return count($type_matches) === 1 ? reset($type_matches) : null;
    }

    /**
     * @param array<int, array<int, array<string, mixed>>> $existing
     * @return array{int, array<int, array<string, mixed>>}
     */
    protected function getDeviceImportCandidates(array $existing, int $device_id, object $value): array
    {
        $candidates = $existing[$device_id] ?? [];
        $mac = strtolower((string) ($value->mac ?? ''));
        if (!$this->item instanceof Computer || ($value->virtualdev ?? false) || $mac === '') {
            return [$device_id, $candidates];
        }

        $pnp_device_id = self::getPciPnpDeviceId($value->pnpdeviceid ?? null);
        $verified_candidates = [];
        $cards_to_check = $pnp_device_id === null ? [$device_id => $candidates] : $existing;
        foreach ($cards_to_check as $stored_device_id => $rows) {
            foreach ($rows as $key => $row) {
                if (!$row['is_dynamic'] || strtolower((string) $row['mac']) !== $mac) {
                    continue;
                }
                $stored_pnp_device_id = self::getPciPnpDeviceId($row['busID']);
                if ($stored_pnp_device_id === null) {
                    continue;
                }
                if ($pnp_device_id !== null && $pnp_device_id !== $stored_pnp_device_id) {
                    if ($stored_device_id === $device_id) {
                        unset($candidates[$key]);
                    }
                    continue;
                }

                // PnP is checked here. It may be omitted by another inventory source.
                $row['busID'] = null;
                if ($stored_device_id === $device_id) {
                    $candidates[$key] = $row;
                }
                if ($pnp_device_id !== null && !$row['is_deleted']) {
                    $verified_candidates[] = [$stored_device_id, [$key => $row]];
                }
            }
        }

        // A verified PCI instance can retain its row when its catalog device changes.
        return count($verified_candidates) === 1 ? $verified_candidates[0] : [$device_id, $candidates];
    }

    private static function getPciPnpDeviceId(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $pnp_device_id = self::normalizePnpDeviceId($value);
        return strlen($pnp_device_id) <= 255
            && preg_match('~\Apci\\\\[a-z0-9_&.-]+\\\\[a-z0-9_&.-]+\z~', $pnp_device_id) === 1
            ? $pnp_device_id
            : null;
    }

    protected function itemdeviceHandled(
        Item_Devices $itemdevice,
        object $val,
        array $device_input,
        bool $supports_firmware
    ): void {
        parent::itemdeviceHandled($itemdevice, $val, $device_input, $supports_firmware);

        if (!$this->item instanceof Computer || ($val->virtualdev ?? false) || $itemdevice->getID() <= 0) {
            return;
        }

        $pnp_device_id = self::getPciPnpDeviceId($val->pnpdeviceid ?? null);
        $bus_id = $itemdevice->fields['busID'] ?? null;
        if ($pnp_device_id !== null && ($bus_id === null || $bus_id === '')) {
            $itemdevice->update([
                'id' => $itemdevice->getID(),
                'busID' => $pnp_device_id,
                'is_dynamic' => 1,
            ], false);
        }
    }

    public function checkConf(Conf $conf): bool
    {
        $this->conf = $conf;
        return $conf->component_networkcard == 1 && parent::checkConf($conf);
    }

    /**
     * @param ?string $itemtype
     * @param ?int $items_id
     *
     * @return void
     */
    public function handlePorts($itemtype = null, $items_id = null)
    {
        //ports are handled from main asset in NetworkCard case
        return;
    }

    public function getItemtype(): string
    {
        return Item_DeviceNetworkCard::class;
    }
}
