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

namespace Glpi\Dashboard;

use Agent;
use CommonDBTM;
use CommonDevice;
use CommonITILObject;
use Computer;
use Document;
use Entity;
use Group;
use InvalidArgumentException;
use ITILCategory;
use KnowbaseItem;
use Location;
use Manufacturer;
use Monitor;
use NetworkEquipment;
use Phone;
use Printer;
use Profile;
use Project;
use Rack;
use Session;
use Software;
use SoftwareLicense;
use Supplier;
use Ticket;
use User;

use function Safe\strtotime;

final class FakeProvider extends Provider
{
    private static function getObscureNumberForString(string $string, int $max = 100): int
    {
        // xxh32 is pretty fast and produces a 8 bytes string that has an hexadecimal integer representation lower than `PHP_INT_MAX`
        return (int) abs((int) hexdec(hash('xxh32', $string)) % $max);
    }

    /**
     * @return string[]
     */
    private static function getFakeNames(): array
    {
        $names = [
            ['Mercedes', 'Faulkner'],
            ['German', 'Bond'],
            ['Heidi', 'Bright'],
            ['Theron', 'Mcmillan'],
            ['Shane', 'May'],
            ['Dolores', 'Greene'],
            ['Marcelino', 'Rice'],
            ['Gracie', 'Boyd'],
            ['Zachariah', 'Ellis'],
            ['Rena', 'Velez'],
        ];
        return array_map(static fn($name) => formatUserName(0, '', $name[1], $name[0]), $names);
    }

    /**
     * @param string|null $itemtype
     * @return int|array<string, int>|null
     * @phpstan-return ($itemtype is null ? array<string, int> : (int|null))
     */
    private static function getItemCount(?string $itemtype = null)
    {
        global $CFG_GLPI;

        $values = [
            Software::class => 114700,
            Computer::class => 5400,
            NetworkEquipment::class => 1200,
            Phone::class => 1500,
            SoftwareLicense::class => 130,
            Monitor::class => 3800,
            Rack::class => 12,
            Printer::class => 1350,
            User::class => 4225,
            Group::class => 129,
            Supplier::class => 56,
            Document::class => 37950,
            Entity::class => 67,
            Profile::class => 15,
            KnowbaseItem::class => 261,
            Project::class => 7,
            Manufacturer::class => 12,
            Location::class => 12,
        ];

        foreach (CommonDevice::getDeviceTypes() as $device_type) {
            $item_device_type = $device_type::getItem_DeviceType();

            // Generate an obscure, but static number for the items and device types.
            $values[$item_device_type] = self::getObscureNumberForString($item_device_type, 7500);
            $values[$device_type] = self::getObscureNumberForString($device_type, 20);
        }
        foreach ($CFG_GLPI['asset_types'] as $type) {
            if (class_exists($type . 'Model')) {
                $values[$type . 'Model'] = self::getObscureNumberForString($type . 'Model', 25);
            }
            if (class_exists($type . 'Type')) {
                $values[$type . 'Type'] = self::getObscureNumberForString($type . 'Type', 10);
            }
        }

        if ($itemtype === null) {
            return $values;
        }
        return $values[$itemtype] ?? null;
    }

    public static function bigNumberItem(?CommonDBTM $item = null, array $params = []): array
    {
        if ($item === null) {
            throw new InvalidArgumentException("Item must be provided");
        }
        return [
            'number' => self::getItemCount($item::class) ?? 1500,
            'url'    => '#',
            'label'  => $item::getTypeName(Session::getPluralNumber()),
            'icon'   => $item::getIcon(),
        ];
    }

    public static function getTicketSummary(array $params = [])
    {
        return [
            'data'  => [
                [
                    'number' => 240,
                    'label'  => __("New"),
                    'url'    => '#',
                    'color'  => '#3bc519',
                ], [
                    'number' => 308,
                    'label'  => __("Assigned"),
                    'url'    => '#',
                    'color'  => '#f1cd29',
                ], [
                    'number' => 67,
                    'label'  => __("Pending"),
                    'url'    => '#',
                    'color'  => '#f1a129',
                ], [
                    'number' => 31,
                    'label'  => __("To approve"),
                    'url'    => '#',
                    'color'  => '#266ae9',
                ], [
                    'number' => 78,
                    'label'  => __("Solved"),
                    'url'    => '#',
                    'color'  => '#edc949',
                ], [
                    'number' => 14550,
                    'label'  => __("Closed"),
                    'url'    => '#',
                    'color'  => '#555555',
                ],
            ],
            'label' => $params['label'] ?? '',
            'icon'  => $params['icon'] ?? '',
        ];
    }

    public static function nbTicketsGeneric(string $case = "", array $params = []): array
    {
        if (!in_array($case, ['notold', 'late', 'waiting_validation', 'incoming', 'waiting', 'assigned', 'planned', 'solved', 'closed'], true)) {
            throw new InvalidArgumentException("Invalid case: $case");
        }

        $number = match ($case) {
            'notold' => 646,
            'late' => 2,
            'waiting_validation' => 31,
            'incoming' => 240,
            'waiting' => 67,
            'assigned' => 308,
            'planned' => 4,
            'solved' => 78,
            'closed' => 14550,
        };

        $label = match ($case) {
            'notold' => _x('status', 'Not solved'),
            'late' => __("Late tickets"),
            'waiting_validation' => __("Tickets waiting for approval"),
            'incoming' => __("Incoming tickets"),
            'waiting' => __("Pending tickets"),
            'assigned' => __("Assigned tickets"),
            'planned' => __("Planned tickets"),
            'solved' => __("Solved tickets"),
            'closed' => __("Closed tickets"),
        };

        $icon = match ($case) {
            'notold' => Ticket::getIcon(),
            'late' => 'ti ti-clock',
            'waiting_validation' => 'ti ti-eye',
            'incoming' => Ticket::getIcon(),
            'waiting' => 'ti ti-player-pause-filled',
            'assigned' => 'ti ti-users',
            'planned' => 'ti ti-calendar',
            'solved' => 'ti ti-checkbox',
            'closed' => 'ti ti-archive',
        };

        return [
            'number'     => $number,
            'url'        => '#',
            'label'      => $label,
            'icon'       => $icon,
            's_criteria' => [],
            'itemtype'   => Ticket::class,
        ];
    }

    public static function nbTicketsByAgreementStatusAndTechnician(array $params = []): array
    {
        return [
            'label' => __('Tickets by SLA status and by technician'),
            'data' => [
                'series' => [
                    [
                        'name' => __('Late own and resolve'),
                        'data' => [1, 6, 0, 0, 2, 3, 0, 0, 0, 0],
                    ],
                    [
                        'name' => __('Late resolve'),
                        'data' => [3, 6, 0, 0, 3, 3, 0, 0, 0, 0],
                    ],
                    [
                        'name' => __('Late own'),
                        'data' => [1, 6, 0, 0, 2, 3, 0, 0, 0, 0],
                    ],
                    [
                        'name' => __('On time'), //406 not new, solved or closed
                        'data' => [42, 44, 21, 37, 47, 42, 43, 46, 42, 41],
                    ],
                ],
                'labels' => self::getFakeNames(),
            ],
            'icon' => 'ti ti-stopwatch',
        ];
    }

    public static function nbTicketsByAgreementStatusAndTechnicianGroup(array $params = []): array
    {
        return [
            'label' => __('Tickets by SLA status and by technician group'),
            'data' => [
                'series' => [
                    [
                        'name' => __('Late own and resolve'),
                        'data' => [0, 1, 3, 2, 5],
                    ],
                    [
                        'name' => __('Late resolve'),
                        'data' => [0, 1, 3, 2, 5],
                    ],
                    [
                        'name' => __('Late own'),
                        'data' => [0, 1, 3, 2, 5],
                    ],
                    [
                        'name' => __('On time'),
                        'data' => [12, 22, 34, 65, 102],
                    ],
                ],
                'labels' => [
                    _x('fake_data', 'Security team'),
                    _x('fake_data', 'Network team'),
                    _x('fake_data', 'Software team'),
                    _x('fake_data', 'Hardware team'),
                    _x('fake_data', 'Helpdesk team'),
                ],
            ],
            'icon' => 'ti ti-stopwatch',
        ];
    }

    public static function ticketsBySla(array $params = []): array
    {
        $labels = [
            _x('fake_data', 'Incident priority 1'),
            _x('fake_data', 'Incident priority 2'),
            _x('fake_data', 'Standard request'),
            _x('fake_data', 'VIP support'),
        ];

        $series = [];
        foreach ([__('On time') => 60, __('Late') => 15] as $serie_name => $max) {
            $series[] = [
                'name' => $serie_name,
                'data' => array_map(
                    static fn(string $label): array => ['value' => self::getObscureNumberForString($serie_name . $label, $max), 'url' => ''],
                    $labels
                ),
            ];
        }

        return [
            'data'  => [
                'labels' => $labels,
                'series' => $series,
            ],
            'label' => $params['label'] ?? '',
            'icon'  => 'ti ti-stopwatch',
        ];
    }

    public static function ticketsBySlaAndCategory(array $params = []): array
    {
        $labels = [
            _x('fake_data', 'Software > Office suite'),
            _x('fake_data', 'Hardware > Printer'),
            _x('fake_data', 'Network > VPN'),
            _x('fake_data', 'Hardware > Laptop'),
        ];

        $series = [];
        foreach ([__('On time') => 60, __('Late') => 15] as $serie_name => $max) {
            $series[] = [
                'name' => $serie_name,
                'data' => array_map(
                    static fn(string $label): array => ['value' => self::getObscureNumberForString($serie_name . $label, $max), 'url' => ''],
                    $labels
                ),
            ];
        }

        return [
            'data'  => [
                'labels' => $labels,
                'series' => $series,
            ],
            'label' => $params['label'] ?? '',
            'icon'  => 'ti ti-stopwatch',
        ];
    }

    public static function ticketsByCategoryTree(array $params = []): array
    {
        $tree = [
            _x('fake_data', 'Hardware') => [
                _x('fake_data', 'Laptop')  => 184,
                _x('fake_data', 'Printer') => 97,
                _x('fake_data', 'Monitor') => 45,
            ],
            _x('fake_data', 'Software') => [
                _x('fake_data', 'Office suite') => 152,
                _x('fake_data', 'ERP')          => 88,
            ],
            _x('fake_data', 'Network') => [
                _x('fake_data', 'Wi-Fi') => 76,
                _x('fake_data', 'VPN')   => 63,
            ],
        ];

        $data = [];
        foreach ($tree as $label => $children) {
            $child_nodes = [];
            foreach ($children as $child_label => $number) {
                $child_nodes[] = [
                    'label'  => $child_label,
                    'number' => $number,
                    'url'    => '',
                ];
            }
            $data[] = [
                'label'    => $label,
                'number'   => array_sum($children),
                'url'      => '',
                'children' => $child_nodes,
            ];
        }
        $data[] = [
            'label'  => __('None'),
            'number' => 34,
            'url'    => '',
        ];

        return [
            'data'  => $data,
            'label' => $params['label'] ?? '',
            'icon'  => ITILCategory::getIcon(),
        ];
    }

    public static function openedTicketsByCategoryAndStatus(array $params = []): array
    {
        $labels = [
            _x('fake_data', 'Hardware'),
            _x('fake_data', 'Software'),
            _x('fake_data', 'Network'),
            _x('fake_data', 'Accounts'),
            __('None'),
        ];

        $series = [];
        foreach (Ticket::getNotSolvedStatusArray() as $status) {
            $series[] = [
                'name' => Ticket::getStatus($status),
                'data' => array_map(
                    static fn(string $label): int => self::getObscureNumberForString($label . $status, 40),
                    $labels
                ),
            ];
        }

        return [
            'data'  => [
                'labels' => $labels,
                'series' => $series,
            ],
            'label' => $params['label'] ?? '',
            'icon'  => Ticket::getIcon(),
        ];
    }

    public static function ticketsByGroupAndStatus(array $params = []): array
    {
        return [
            'data'  => [
                'labels' => [
                    _x('fake_data', 'Support level 1'),
                    _x('fake_data', 'Support level 2'),
                    _x('fake_data', 'Network team'),
                    _x('fake_data', 'Workstations team'),
                ],
                'series' => [
                    [
                        'name' => __('Opened'),
                        'data' => [48, 23, 12, 31],
                    ],
                    [
                        'name' => __('Closed'),
                        'data' => [214, 97, 45, 132],
                    ],
                ],
            ],
            'label' => $params['label'] ?? '',
            'icon'  => Ticket::getIcon(),
        ];
    }

    public static function ticketsByRequesterGroupAndStatus(array $params = []): array
    {
        return [
            'data'  => [
                'labels' => [
                    _x('fake_data', 'Accounting'),
                    _x('fake_data', 'Sales'),
                    _x('fake_data', 'Human resources'),
                    _x('fake_data', 'Marketing'),
                ],
                'series' => [
                    [
                        'name' => __('Opened'),
                        'data' => [34, 52, 18, 27],
                    ],
                    [
                        'name' => __('Closed'),
                        'data' => [121, 168, 64, 89],
                    ],
                ],
            ],
            'label' => $params['label'] ?? '',
            'icon'  => Ticket::getIcon(),
        ];
    }

    public static function ticketsByRequesterLocation(array $params = []): array
    {
        $data = [];
        foreach (
            [
                _x('fake_data', 'Headquarters') => 412,
                _x('fake_data', 'North agency') => 238,
                _x('fake_data', 'South agency') => 187,
                _x('fake_data', 'Warehouse')    => 64,
                __('None')                      => 21,
            ] as $label => $number
        ) {
            $data[] = [
                'number' => $number,
                'label'  => $label,
                'url'    => '',
            ];
        }

        return [
            'data'  => $data,
            'label' => $params['label'] ?? '',
            'icon'  => Location::getIcon(),
        ];
    }

    public static function ticketsByStatusAndTechnician(array $params = []): array
    {
        $labels = self::getFakeNames();

        $series = [];
        foreach (array_keys(Ticket::getAllStatusArray()) as $status) {
            $series[] = [
                'name' => Ticket::getStatus($status),
                'data' => array_map(
                    static fn(string $label): int => self::getObscureNumberForString($label . $status, 30),
                    $labels
                ),
            ];
        }
        return [
            'data'  => [
                'labels' => $labels,
                'series' => $series,
            ],
            'label' => $params['label'] ?? '',
            'icon'  => User::getIcon(),
        ];
    }

    public static function ticketsByStatus(array $params = []): array
    {
        $data = [];
        foreach (Ticket::getAllStatusArray() as $status => $label) {
            $data[] = [
                'number' => self::getObscureNumberForString('status' . $status, 200),
                'label'  => $label,
                'url'    => '',
            ];
        }

        return [
            'data'  => $data,
            'label' => $params['label'] ?? '',
            'icon'  => Ticket::getIcon(),
        ];
    }

    public static function ticketsOpenedAndClosed(array $params = []): array
    {
        return [
            'data'  => [
                [
                    'number' => 318,
                    'label'  => _x('status', 'Not solved'),
                    'url'    => '',
                ],
                [
                    'number' => 1247,
                    'label'  => _x('status', 'Solved + Closed'),
                    'url'    => '',
                ],
            ],
            'label' => $params['label'] ?? '',
            'icon'  => Ticket::getIcon(),
        ];
    }

    public static function ticketsBacklog(string $period = 'month', array $params = []): array
    {
        $labels = [];
        for ($i = 11; $i >= 0; $i--) {
            $labels[] = match ($period) {
                'day'   => date('Y-m-d', strtotime("-$i days")),
                'week'  => date('o-\WW', strtotime("-$i weeks")),
                'year'  => date('Y', strtotime("-$i years")),
                default => date('Y-m', strtotime("-$i months")),
            };
        }

        $series = [];
        foreach (
            [
                _nx('ticket', 'Opened', 'Opened', Session::getPluralNumber()),
                _nx('ticket', 'Solved', 'Solved', Session::getPluralNumber()),
                __('Closed'),
            ] as $name
        ) {
            $series[] = [
                'name' => $name,
                'data' => array_map(
                    static fn(string $label): array => ['value' => self::getObscureNumberForString($name . $label, 80) + 20, 'url' => ''],
                    $labels
                ),
            ];
        }

        // Backlog follows the difference between opened and solved tickets
        $backlog = 150;
        $backlog_data = [];
        foreach (array_keys($labels) as $index) {
            $backlog += $series[0]['data'][$index]['value'] - $series[1]['data'][$index]['value'];
            $backlog_data[] = ['value' => max(0, $backlog), 'url' => ''];
        }
        $series[] = [
            'name' => __('Backlog'),
            'data' => $backlog_data,
        ];

        return [
            'data'  => [
                'labels' => $labels,
                'series' => $series,
            ],
            'label' => $params['label'] ?? '',
            'icon'  => Ticket::getIcon(),
        ];
    }

    public static function ticketsBySlaEvolution(string $period = 'month', array $params = []): array
    {
        $labels = [];
        for ($i = 11; $i >= 0; $i--) {
            $labels[] = match ($period) {
                'day'   => date('Y-m-d', strtotime("-$i days")),
                'week'  => date('o-\WW', strtotime("-$i weeks")),
                'year'  => date('Y', strtotime("-$i years")),
                default => date('Y-m', strtotime("-$i months")),
            };
        }

        $series = [];
        foreach ([__('On time') => 60, __('Late') => 15] as $serie_name => $max) {
            $series[] = [
                'name' => $serie_name,
                'data' => array_map(
                    static fn(string $label): array => ['value' => self::getObscureNumberForString($serie_name . $label, $max) + 5, 'url' => ''],
                    $labels
                ),
            ];
        }

        return [
            'data'  => [
                'labels' => $labels,
                'series' => $series,
            ],
            'label' => $params['label'] ?? '',
            'icon'  => 'ti ti-stopwatch',
        ];
    }

    public static function nbItemByFk(?CommonDBTM $item = null, ?CommonDBTM $fk_item = null, array $params = []): array
    {
        if ($item === null) {
            throw new InvalidArgumentException("Item must be provided");
        }
        if ($fk_item === null) {
            throw new InvalidArgumentException("FK Item must be provided");
        }

        $item_counts = self::getItemCount();
        $number_fk = $item_counts[$fk_item::class] ?? 20;
        $number = $item_counts[$item::class] ?? 1500;

        $fk_item_index = array_keys($item_counts, $fk_item::class)[0] ?? 1;

        $data = [];
        for ($i = 0; $i < $number_fk; $i++) {
            $nb = self::getObscureNumberForString($number . $fk_item_index . $i, $number);
            // Reduce number of items so the total won't exceed the total number of items
            $number -= $nb;

            $data[] = [
                'number' => $nb,
                'label'  => '',
                'url'    => '#',
            ];
        }

        return [
            'data'  => $data,
            'label' => $params['label'] ?? '',
            'icon'  => $fk_item::getIcon(),
        ];
    }

    public static function computersByOperatingSystem(array $params = []): array
    {
        $data = [];
        foreach (['Microsoft Windows 11' => 2600, 'Microsoft Windows 10' => 1500, 'Ubuntu' => 600, 'macOS' => 400] as $os => $number) {
            $data[] = [
                'number' => $number,
                'label'  => $os,
                'url'    => '',
            ];
        }

        return [
            'data'  => $data,
            'label' => $params['label'] ?? '',
            'icon'  => Computer::getIcon(),
        ];
    }

    public static function computersByAge(array $params = []): array
    {
        $data = [];
        foreach (
            [
                __('< 1 year')  => 1100,
                __('1-3 years') => 2100,
                __('3-5 years') => 1400,
                __('> 5 years') => 600,
                __('Undefined') => 200,
            ] as $label => $number
        ) {
            $data[] = [
                'number' => $number,
                'label'  => $label,
                'url'    => '',
            ];
        }

        return [
            'data'  => $data,
            'label' => $params['label'] ?? '',
            'icon'  => Computer::getIcon(),
        ];
    }

    public static function computersByAgentVersion(array $params = []): array
    {
        $data = [];
        foreach (['1.11' => 800, '1.10' => 300, '1.9' => 120, '1.7.3' => 40] as $version => $max) {
            $data[] = [
                'number' => self::getObscureNumberForString('agent' . $version, $max),
                'label'  => (string) $version,
                'url'    => '#',
            ];
        }

        return [
            'data'  => $data,
            'label' => $params['label'] ?? '',
            'icon'  => Agent::getIcon(),
        ];
    }

    public static function articleListItem(?CommonDBTM $item = null, array $params = []): array
    {
        $data = [];
        if ($item === null) {
            throw new InvalidArgumentException("Item must be provided");
        }
        for ($i = 0; $i < 5; $i++) {
            $days_ago = self::getObscureNumberForString($i . $item::class, 30);
            $date = date("Y-m-d", strtotime("-$days_ago days"));
            $data[] = [
                'date' => $date,
                'label' => 'Lorem ipsum',
                'content' => 'Lorem ipsum dolor sit amet, consectetur adipiscing elit. Sed non risus. Suspendisse lectus tortor, dignissim sit amet, adipiscing nec, ultricies sed, dolor.',
                'author' => self::getFakeNames()[$i],
                'url' => '#',
            ];
        }
        // sort by date so newest is first
        usort($data, static fn($a, $b): int => $b['date'] <=> $a['date']);
        return [
            'data'   => $data,
            'number' => 5,
            'url'    => $item::getSearchURL(),
            'label'  => sprintf(__('List of %s'), $item::getTypeName(Session::getPluralNumber())),
            'icon'   => $item::getIcon(),
        ];
    }

    public static function computersByOperatingSystemVersion(string $family = 'windows', string $group_by = 'version', array $params = []): array
    {
        $labels = match ($family . '-' . $group_by) {
            'linux-name'    => ['Ubuntu', 'Debian GNU/Linux', 'Red Hat Enterprise Linux', 'Rocky Linux'],
            'linux-version' => ['Ubuntu 24.04', 'Ubuntu 22.04', 'Debian GNU/Linux 12', 'Red Hat Enterprise Linux 9.4'],
            'macos-major'   => ['macOS 15', 'macOS 14', 'macOS 13', 'Mac OS X 10.15'],
            'macos-version' => ['macOS 15.1', 'macOS 14.7', 'macOS 13.6', 'Mac OS X 10.15.7'],
            default         => ['Microsoft Windows 11 Professionnel 23H2', 'Microsoft Windows 11 Professionnel 24H2', 'Microsoft Windows 10 Professionnel 22H2', 'Microsoft Windows Server 2022 Standard'],
        };

        $data = [];
        foreach ($labels as $label) {
            $data[] = [
                'number' => self::getObscureNumberForString($label, 300),
                'label'  => $label,
                'url'    => '#',
            ];
        }
        usort($data, static fn(array $a, array $b): int => $b['number'] <=> $a['number']);

        return [
            'data'  => $data,
            'label' => $params['label'] ?? '',
            'icon'  => Computer::getIcon(),
        ];
    }

    public static function computersByMonitorsNumber(array $params = []): array
    {
        $data = [];
        foreach ([0 => 120, 1 => 600, 2 => 300, 3 => 40] as $nb_monitors => $max) {
            $data[] = [
                'number' => self::getObscureNumberForString('monitors' . $nb_monitors, $max),
                'label'  => sprintf(_n('%d monitor', '%d monitors', $nb_monitors), $nb_monitors),
                'url'    => '',
            ];
        }

        return [
            'data'  => $data,
            'label' => $params['label'] ?? '',
            'icon'  => Monitor::getIcon(),
        ];
    }

    public static function ticketsByCategoryAndEntity(array $params = []): array
    {
        $labels = [];
        for ($i = 1; $i <= 4; $i++) {
            $labels[] = sprintf(__('%1$s %2$s'), Entity::getTypeName(1), $i);
        }

        $series = [];
        for ($i = 1; $i <= 4; $i++) {
            $name     = sprintf(__('%1$s %2$s'), ITILCategory::getTypeName(1), $i);
            $series[] = [
                'name' => $name,
                'data' => array_map(
                    static fn(string $label): int => self::getObscureNumberForString($name . $label, 40),
                    $labels
                ),
            ];
        }

        return [
            'data'  => [
                'labels' => $labels,
                'series' => $series,
            ],
            'label' => $params['label'] ?? '',
            'icon'  => Ticket::getIcon(),
        ];
    }

    public static function ticketsByCategoryAndType(string $case = 'open', array $params = []): array
    {
        $labels = [];
        for ($i = 1; $i <= 5; $i++) {
            $labels[] = sprintf(__('%1$s %2$s'), ITILCategory::getTypeName(1), $i);
        }

        $series = [];
        foreach ([Ticket::INCIDENT_TYPE, Ticket::DEMAND_TYPE] as $type) {
            $name     = Ticket::getTicketTypeName($type);
            $series[] = [
                'name' => $name,
                'data' => array_map(
                    static fn(string $label): int => self::getObscureNumberForString($case . $name . $label, 40),
                    $labels
                ),
            ];
        }

        return [
            'data'  => [
                'labels' => $labels,
                'series' => $series,
            ],
            'label' => $params['label'] ?? '',
            'icon'  => Ticket::getIcon(),
        ];
    }

    public static function ticketsByAssignedGroupAndStatuses(array $params = []): array
    {
        $labels = [];
        for ($i = 1; $i <= 5; $i++) {
            $labels[] = sprintf(__('%1$s %2$s'), Group::getTypeName(1), $i);
        }
        $labels[] = __('None');

        $series = [];
        foreach (Ticket::getAllStatusArray() as $status_name) {
            $series[] = [
                'name' => $status_name,
                'data' => array_map(
                    static fn(string $label): array => ['value' => self::getObscureNumberForString($status_name . $label, 30), 'url' => ''],
                    $labels
                ),
            ];
        }

        return [
            'data'  => [
                'labels' => $labels,
                'series' => $series,
            ],
            'label' => $params['label'] ?? '',
            'icon'  => Ticket::getIcon(),
        ];
    }

    public static function ticketsByAssignedGroupChanges(array $params = []): array
    {
        $data = [];
        // Fewer tickets as the number of changes grows
        foreach ([60, 25, 10, 4, 1] as $nb_changes => $max) {
            $data[] = [
                'number' => self::getObscureNumberForString('group changes ' . $nb_changes, $max) + $max,
                'label'  => sprintf(_n('%d change', '%d changes', $nb_changes), $nb_changes),
                'url'    => '',
            ];
        }

        return [
            'data'  => $data,
            'label' => $params['label'] ?? '',
            'icon'  => Group::getIcon(),
        ];
    }

    public static function ticketsOpened(array $params = []): array
    {
        $data = [];
        // generate data for the last 12 months
        for ($i = 0; $i < 12; $i++) {
            $date = date("Y-m", strtotime("-$i months"));
            $data[] = [
                'number' => self::getObscureNumberForString($date . 'ticketsOpened', 2500),
                'label' => $date,
                'url' => '#',
            ];
        }

        return [
            'data'        => array_reverse($data),
            'distributed' => false,
            'label'       => $params['label'] ?? '',
            'icon'        => Ticket::getIcon(),
        ];
    }

    public static function getTicketsEvolution(array $params = []): array
    {
        $series = [
            'inter_total' => [
                'name'   => _nx('ticket', 'Opened', 'Opened', Session::getPluralNumber()),
                'search' => [],
            ],
            'inter_solved' => [
                'name'   => _nx('ticket', 'Solved', 'Solved', Session::getPluralNumber()),
                'search' => [],
            ],
            'inter_solved_late' => [
                'name'   => __('Late'),
                'search' => [],
            ],
            'inter_closed' => [
                'name'   => __('Closed'),
                'search' => [],
            ],
        ];

        $date_labels = [];
        // generate data for the last 12 months
        for ($i = 0; $i < 12; $i++) {
            $date = date("Y-m", strtotime("-$i months"));
            $date_labels[] = $date;
            $opened = self::getObscureNumberForString($date . 'inter_total', 1500);
            $solved = $opened - self::getObscureNumberForString($date . 'inter_solved', min(500, $opened));
            $solved_late = $solved - self::getObscureNumberForString($date . 'inter_solved_late', min(20, $solved));
            $closed = $solved - self::getObscureNumberForString($date . 'inter_closed', min(5, $solved));

            $series['inter_total']['data'][] = [
                'value' => $opened,
                'url'   => '#',
            ];
            $series['inter_solved']['data'][] = [
                'value' => $solved,
                'url'   => '#',
            ];
            $series['inter_solved_late']['data'][] = [
                'value' => $solved_late,
                'url'   => '#',
            ];
            $series['inter_closed']['data'][] = [
                'value' => $closed,
                'url'   => '#',
            ];
        }
        $date_labels = array_reverse($date_labels);
        foreach ($series as $serie) {
            $serie['data'] = array_reverse($serie['data']);
        }

        return [
            'data'  => [
                'labels' => $date_labels,
                'series' => array_values($series),
            ],
            'label' => $params['label'] ?? '',
            'icon'  => Ticket::getIcon(),
        ];
    }

    public static function getTicketsStatus(array $params = []): array
    {
        $statuses = Ticket::getAllStatusArray();
        $date_labels = [];
        $series = [];

        foreach ($statuses as $status_i => $status) {
            $series[$status] = [
                'name'   => $status,
                'search' => [],
            ];
            for ($i = 0; $i < 12; $i++) {
                $date = date("Y-m", strtotime("-$i months"));
                $date_labels[] = $date;

                if ($i >= 4 && $status_i === CommonITILObject::CLOSED) {
                    $num = self::getObscureNumberForString($date . $status, 500) + 1500;
                } elseif ($i >= 8 && $status_i === CommonITILObject::CLOSED) {
                    $num = self::getObscureNumberForString($date . $status, 2500);
                } elseif ($i >= 8) {
                    $num = 0;
                } elseif ($i >= 4) {
                    $num = self::getObscureNumberForString($date . $status, 20);
                } elseif (($i === 3 || $i === 2) && $status_i === CommonITILObject::CLOSED) {
                    $num = self::getObscureNumberForString($date . $status, 500) + 1000;
                } elseif ($i === 0) {
                    // base the max number on how far into the current month we are
                    $num = self::getObscureNumberForString($date . $status, (int) date("d") * 16);
                } else {
                    $num = self::getObscureNumberForString($date . $status, 500);
                }

                $series[$status]['data'][] = [
                    'value' => $num,
                    'url'   => '#',
                ];
            }
        }

        $date_labels = array_reverse($date_labels);
        foreach ($series as $status => $serie) {
            $series[$status]['data'] = array_reverse($serie['data']);
        }

        $data = [
            'labels' => $date_labels,
            'series' => $series,
        ];

        return [
            'data'  => $data,
            'label' => $params['label'] ?? '',
            'icon'  => Ticket::getIcon(),
        ];
    }

    public static function ticketsLifetime(string $period = 'month', array $params = []): array
    {
        $labels = [];
        for ($i = 11; $i >= 0; $i--) {
            $labels[] = match ($period) {
                'day'   => date('Y-m-d', strtotime("-$i days")),
                'week'  => date('o-\WW', strtotime("-$i weeks")),
                'year'  => date('Y', strtotime("-$i years")),
                default => date('Y-m', strtotime("-$i months")),
            };
        }

        $series = [];
        foreach (Ticket::getAllStatusArray() as $status_name) {
            $series[] = [
                'name' => $status_name,
                'data' => array_map(
                    static fn(string $label): array => ['value' => self::getObscureNumberForString($status_name . $label, 50), 'url' => ''],
                    $labels
                ),
            ];
        }

        return [
            'data'  => [
                'labels' => $labels,
                'series' => $series,
            ],
            'label' => $params['label'] ?? '',
            'icon'  => Ticket::getIcon(),
        ];
    }

    public static function ticketsActionTimeVsSolveDelay(string $period = 'month', array $params = []): array
    {
        $labels = [];
        for ($i = 11; $i >= 0; $i--) {
            $labels[] = match ($period) {
                'day'   => date('Y-m-d', strtotime("-$i days")),
                'week'  => date('o-\WW', strtotime("-$i weeks")),
                'year'  => date('Y', strtotime("-$i years")),
                default => date('Y-m', strtotime("-$i months")),
            };
        }

        return [
            'data'  => [
                'labels' => $labels,
                'series' => [
                    [
                        'name' => __("Tasks duration / solve delay (%)"),
                        'data' => array_map(
                            static fn(string $label) => self::getObscureNumberForString('actiontime' . $label, 40) + 10,
                            $labels
                        ),
                    ],
                ],
            ],
            'label' => $params['label'] ?? '',
            'icon'  => "ti ti-stopwatch",
        ];
    }

    public static function nbTicketsActor(string $case = "", array $params = []): array
    {
        $default_params = [
            'label'         => "",
            'icon'          => null,
            'apply_filters' => [],
        ];
        $params = array_merge($default_params, $params);

        $fake_names = self::getFakeNames();
        $data = [];
        foreach ($fake_names as $fake_name) {
            $data[] = [
                'number' => self::getObscureNumberForString($fake_name . $case, 500),
                'label'  => $fake_name,
                'url'    => '#',
            ];
        }

        $case_array = explode('_', $case);
        $icon = match ($case_array[0]) {
            'group' => Group::getIcon(),
            default => User::getIcon(),
        };

        return [
            'data'  => $data,
            'label' => $params['label'],
            'icon'  => $icon,
        ];
    }

    public static function averageTicketTimes(array $params = [])
    {
        $data = [
            'labels' => [],
            'series' => [
                [
                    'name' => __("Time to own"),
                    'data' => [],
                ], [
                    'name' => __("Waiting time"),
                    'data' => [],
                ], [
                    'name' => __("Time to resolve"),
                    'data' => [],
                ], [
                    'name' => __("Time to close"),
                    'data' => [],
                ],
            ],
        ];
        for ($i = 0; $i < 12; $i++) {
            $date = date("Y-m", strtotime("-$i months"));
            $data['labels'][] = $date;

            $ttr = round(self::getObscureNumberForString($date . 'time_to_resolve', 5 * DAY_TIMESTAMP) / HOUR_TIMESTAMP, 1);
            $ttc = $ttr + round(self::getObscureNumberForString($date . '}', DAY_TIMESTAMP) / HOUR_TIMESTAMP, 1);
            $data['series'][0]['data'][] = round(self::getObscureNumberForString($date . 'time_to_own', DAY_TIMESTAMP) / HOUR_TIMESTAMP, 1);
            $data['series'][1]['data'][] = round(self::getObscureNumberForString($date . 'waiting_time', DAY_TIMESTAMP) / HOUR_TIMESTAMP, 1);
            $data['series'][2]['data'][] = $ttr;
            $data['series'][3]['data'][] = $ttc;
        }

        return [
            'data'  => $data,
            'label' => $params['label'] ?? '',
            'icon'  => Ticket::getIcon(),
        ];
    }
}
