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

use Glpi\Inventory\Conf;
use Item_DeviceNetworkCard;
use stdClass;

class NetworkCard extends Device
{
    use InventoryNetworkPort;

    private Conf $conf;

    protected array $extra_data = ['controllers' => null, 'usbdevices' => null];
    protected array $ignored = ['controllers' => null, 'usbdevices' => null];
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

        /** @var stdClass $val */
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

            // MAC addresses are stored lowercase; compare existing items on the same basis
            if (property_exists($val, 'mac')) {
                $val->mac = strtolower($val->mac);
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

            $matched_usb_name = null;
            if (isset($this->extra_data['controllers'])) {
                $found_controller = false;
                $controllers = $this->extra_data['controllers'];
                [$adapter_vendor] = self::getPciIds($val);
                // Search in controller if find NAME = CONTROLLER TYPE
                foreach (is_array($controllers) ? $controllers : [$controllers] as $controller) {
                    if (
                        $controller instanceof stdClass
                        && property_exists($controller, 'type')
                        && ($val->description == $controller->type
                        || strtolower($val->description . " controller")
                              == strtolower($controller->type))
                        && !isset($this->ignored['controllers'][$controller->name ?? ''])
                    ) {
                        [$controller_vendor] = self::getPciIds($controller);
                        if ($adapter_vendor !== '' && $controller_vendor !== '' && $adapter_vendor !== $controller_vendor) {
                            continue;
                        }
                        $found_controller = $controller;
                        if (property_exists($val, 'macaddr')) {
                            $found_controller->macaddr = $val->macaddr;
                            break; //found, stop the loop
                        }
                    }
                }

                if ($found_controller) {
                    if ($this->applyPciInfoFromController($val, $found_controller)) {
                        if (empty($val->designation)) {
                            $val->designation = ($found_controller->name ?? '') ?: $val->description;
                        }
                        $val->devicenetworkcardmodels_id = $val->designation;
                    }

                    if (property_exists($val, 'mac')) {
                        $val->mac_default = $val->mac;
                    }

                    if (property_exists($val, 'name')) {
                        $this->ignored['controllers'][$val->name] = $val->name;
                    }
                } else {
                    $matched_usb_name = $this->applyUsbNetworkCard($val);
                    if ($matched_usb_name === null) {
                        unset($this->data[$k]);
                    }
                }
            } else {
                $matched_usb_name = $this->applyUsbNetworkCard($val);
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

            if (!isset($this->data[$k])) {
                continue;
            }

            // Check MAC uniqueness among imported network cards.
            if (property_exists($val, 'mac')) {
                if (in_array($val->mac, $this->cards_macs)) {
                    unset($this->data[$k]);
                    continue;
                }
                $this->cards_macs[] = $val->mac;
            }

            if ($matched_usb_name !== null) {
                $this->ignored['usbdevices'][$matched_usb_name] = $matched_usb_name;
            }
        }
        return $this->data;
    }

    public function checkConf(Conf $conf): bool
    {
        $this->conf = $conf;
        return $conf->component_networkcard == 1 && parent::checkConf($conf);
    }

    private function applyUsbNetworkCard(stdClass $val): ?string
    {
        if (!isset($this->extra_data['usbdevices'])) {
            return null;
        }

        $usbdevices = is_array($this->extra_data['usbdevices'])
            ? $this->extra_data['usbdevices']
            : [$this->extra_data['usbdevices']];
        foreach ($usbdevices as $usbdevice) {
            /** @var stdClass $usbdevice */
            if (
                property_exists($usbdevice, 'name') && property_exists($val, 'model') && $val->model === $usbdevice->name
                && property_exists($usbdevice, 'manufacturer') && property_exists($val, 'manufacturer') && $val->manufacturer === $usbdevice->manufacturer
            ) {
                $this->applyUsbInfoFromDevice($val, $usbdevice);
                if (empty($val->designation)) {
                    $val->designation = $usbdevice->name ?: $val->description;
                }
                $val->devicenetworkcardmodels_id = $val->designation;

                if (property_exists($val, 'mac')) {
                    $val->mac = strtolower($val->mac);
                    $val->mac_default = $val->mac;
                }

                return (string) $usbdevice->name;
            }
        }

        return null;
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
