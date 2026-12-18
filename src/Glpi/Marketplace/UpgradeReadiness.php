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

namespace Glpi\Marketplace;

use Config;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Toolbox\VersionParser;
use GLPINetwork;
use Plugin;

use function Safe\preg_match;

/**
 * Checks whether the installed plugins are available for the next major versions of GLPI.
 */
final class UpgradeReadiness
{
    public const STATUS_AVAILABLE     = 'available';
    public const STATUS_PRERELEASE = 'prerelease';
    public const STATUS_NOT_AVAILABLE = 'not_available';
    public const STATUS_UNKNOWN    = 'unknown';

    /**
     * Major versions to check, from the next one up to the latest released one.
     *
     * @param string|null $latest_version Latest released GLPI version, as found by the new version check
     *
     * @return array<int, string> Versions like "11.0.0", the next major version first
     */
    public static function getTargetVersions(string $version = GLPI_VERSION, ?string $latest_version = null): array
    {
        $next_major   = (int) VersionParser::getMajorVersion($version) + 1;
        $latest_major = $latest_version !== null && $latest_version !== ''
            ? (int) VersionParser::getMajorVersion($latest_version)
            : $next_major;

        return array_map(
            static fn(int $major): string => $major . '.0.0',
            range($next_major, max($next_major, $latest_major))
        );
    }

    /**
     * @param string|null $latest_version Latest released GLPI version, as found by the new version check
     */
    public static function isKnownRelease(string $target_version, ?string $latest_version): bool
    {
        return $latest_version !== null
            && $latest_version !== ''
            && (int) VersionParser::getMajorVersion($latest_version) >= (int) VersionParser::getMajorVersion($target_version);
    }

    /**
     * @param array<int, array<string, mixed>> $installed_plugins Plugins rows, each with a 'directory' key
     * @param array<string, array{stable: string, prerelease: string, prerelease_stability: string}> $highest_versions
     *        Highest compatible versions indexed by plugin key, empty strings when none
     *
     * @return array<int, array<string, mixed>> Plugins rows with added 'status' and 'compatible_version' keys
     */
    public static function computeStatuses(array $installed_plugins, array $highest_versions): array
    {
        return array_map(
            static function (array $plugin) use ($highest_versions): array {
                $versions = $highest_versions[(string) $plugin['directory']] ?? null;
                return $plugin + match (true) {
                    $versions === null => ['status' => self::STATUS_UNKNOWN, 'compatible_version' => ''],
                    $versions['stable'] !== '' => ['status' => self::STATUS_AVAILABLE, 'compatible_version' => $versions['stable']],
                    $versions['prerelease'] !== '' => [
                        'status'             => self::STATUS_PRERELEASE,
                        'compatible_version' => sprintf('%s (%s)', $versions['prerelease'], $versions['prerelease_stability']),
                    ],
                    default => ['status' => self::STATUS_NOT_AVAILABLE, 'compatible_version' => ''],
                };
            },
            $installed_plugins
        );
    }

    /**
     * @param array<int, array<string, mixed>> $plugins Plugins rows with 'name', 'state' and one 'status_<major>' key per target version
     * @param array<string, mixed> $filters Datatable filters: text for 'name', list of values for 'state' and 'status_<major>'
     *
     * @return array<int, array<string, mixed>>
     */
    public static function filterAndSort(array $plugins, array $filters, string $sort, string $order): array
    {
        $list_filters = array_filter(
            array_keys($filters),
            static fn($key): bool => $key === 'state' || preg_match('/^status_\d+$/', (string) $key) === 1
        );
        $plugins = array_filter($plugins, static function (array $plugin) use ($filters, $list_filters): bool {
            $needle = is_string($filters['name'] ?? null) ? trim($filters['name']) : '';
            if ($needle !== '' && mb_stripos((string) $plugin['name'], $needle) === false) {
                return false;
            }
            foreach ($list_filters as $key) {
                $values = array_map('strval', (array) $filters[$key]);
                if ($values !== [] && !in_array((string) ($plugin[$key] ?? ''), $values, true)) {
                    return false;
                }
            }
            return true;
        });

        $status_order = array_flip([self::STATUS_AVAILABLE, self::STATUS_PRERELEASE, self::STATUS_NOT_AVAILABLE, self::STATUS_UNKNOWN]);
        $compare = match (true) {
            $sort === 'state' => static fn(array $a, array $b): int => strcasecmp(Plugin::getState((int) $a['state']), Plugin::getState((int) $b['state'])),
            preg_match('/^status_\d+$/', $sort) === 1 => static fn(array $a, array $b): int => ($status_order[$a[$sort] ?? ''] ?? 0) <=> ($status_order[$b[$sort] ?? ''] ?? 0),
            default => static fn(array $a, array $b): int => 0,
        };
        $direction = strtoupper($order) === 'DESC' ? -1 : 1;
        usort(
            $plugins,
            static fn(array $a, array $b): int => ($direction * $compare($a, $b))
                ?: ($direction * strnatcasecmp((string) $a['name'], (string) $b['name']))
        );

        return $plugins;
    }

    public static function showForm(): void
    {
        /** @var array<string, mixed> $CFG_GLPI */
        global $CFG_GLPI;

        if (!Config::canUpdate()) {
            return;
        }

        $latest_version  = $CFG_GLPI['found_new_version'] ?? null;
        $target_versions = self::getTargetVersions(GLPI_VERSION, $latest_version);
        $target_majors   = array_map(static fn(string $version): string => VersionParser::getMajorVersion($version), $target_versions);
        $is_registered   = GLPINetwork::isRegistered();

        $highest_versions = [];
        if ($is_registered) {
            $api = Controller::getAPI();
            foreach ($target_versions as $i => $target_version) {
                $highest_versions[$target_majors[$i]] = $api->getHighestVersionsForGlpiVersion($target_version);
            }
        }
        $is_available = $is_registered && !in_array(null, $highest_versions, true);

        $installed_plugins = array_values(array_filter(
            (new Plugin())->getList(['directory', 'name', 'state'], ['name']),
            static fn(array $plugin): bool => !in_array(
                (int) $plugin['state'],
                [Plugin::TOBECLEANED, Plugin::REPLACED],
                true
            )
        ));

        // One 'status_<major>' and 'compatible_version_<major>' pair per target version
        $plugins = $is_available ? $installed_plugins : [];
        foreach ($is_available ? $highest_versions : [] as $major => $versions) {
            foreach (self::computeStatuses($installed_plugins, $versions) as $i => $result) {
                $plugins[$i]['status_' . $major]             = $result['status'];
                $plugins[$i]['compatible_version_' . $major] = $result['compatible_version'];
            }
        }

        $status_keys = array_map(static fn(string $major): string => 'status_' . $major, $target_majors);
        $sort        = in_array($_GET['sort'] ?? '', ['name', 'state', ...$status_keys], true) ? $_GET['sort'] : 'name';
        $order       = ($_GET['order'] ?? '') === 'DESC' ? 'DESC' : 'ASC';
        $filters     = is_array($_GET['filters'] ?? null) ? $_GET['filters'] : [];

        $badges = [
            self::STATUS_AVAILABLE     => ['label' => __('Available'), 'class' => 'bg-green-lt'],
            self::STATUS_PRERELEASE => ['label' => __('Pre-release available'), 'class' => 'bg-orange-lt'],
            self::STATUS_NOT_AVAILABLE => ['label' => __('Not available yet'), 'class' => 'bg-red-lt'],
            self::STATUS_UNKNOWN    => ['label' => __('Not in the marketplace'), 'class' => 'bg-secondary-lt'],
        ];
        $entries = array_map(
            static function (array $plugin) use ($badges, $target_majors): array {
                $entry = [
                    'name'  => $plugin['name'],
                    'state' => Plugin::getState((int) $plugin['state']),
                ];
                foreach ($target_majors as $major) {
                    $badge   = $badges[$plugin['status_' . $major]];
                    $version = $plugin['compatible_version_' . $major];
                    $entry['status_' . $major] = sprintf(
                        '<span class="badge %s">%s</span>',
                        $badge['class'],
                        htmlescape($version !== '' ? sprintf(__('%1$s: %2$s'), $badge['label'], $version) : $badge['label'])
                    );
                }
                return $entry;
            },
            self::filterAndSort($plugins, $filters, $sort, $order)
        );

        $states = array_unique(array_map(static fn(array $plugin): int => (int) $plugin['state'], $plugins));
        sort($states);
        $columns_values = [
            'state' => array_combine($states, array_map(static fn(int $state): string => Plugin::getState($state), $states)),
        ];
        foreach ($status_keys as $status_key) {
            $columns_values[$status_key] = array_map(static fn(array $badge): string => $badge['label'], $badges);
        }

        TemplateRenderer::getInstance()->display('pages/setup/general/glpi_updates.html.twig', [
            'target_majors'  => $target_majors,
            'unknown_majors' => array_values(array_map(
                static fn(string $version): string => VersionParser::getMajorVersion($version),
                array_filter($target_versions, static fn(string $version): bool => !self::isKnownRelease($version, $latest_version))
            )),
            'is_registered'  => $is_registered,
            'is_available'   => $is_available,
            'entries'        => $entries,
            'total_number'   => count($plugins),
            'sort'           => $sort,
            'order'          => $order,
            'filters'        => $filters,
            'filters_query'  => $filters !== [] ? http_build_query(['filters' => $filters]) : '',
            'columns_values' => $columns_values,
        ]);
    }
}
