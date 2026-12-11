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

namespace tests\units\Glpi\Marketplace;

use Glpi\Marketplace\UpgradeReadiness;
use Glpi\Tests\GLPITestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class UpgradeReadinessTest extends GLPITestCase
{
    public static function targetVersionsProvider(): iterable
    {
        yield 'no known release' => ['12.0.3', null, ['13.0.0']];
        yield 'intermediate version' => ['12.1.0', null, ['13.0.0']];
        yield 'dev version' => ['13.0.0-dev', null, ['14.0.0']];
        yield 'single digit major' => ['9.5.13', null, ['10.0.0']];
        yield 'empty known release' => ['12.0.3', '', ['13.0.0']];
        yield 'known release is the current major' => ['12.0.3', '12.0.4', ['13.0.0']];
        yield 'known release is the next major' => ['10.0.20', '11.0.1', ['11.0.0']];
        yield 'two majors released since' => ['10.0.20', '12.0.3', ['11.0.0', '12.0.0']];
    }

    #[DataProvider('targetVersionsProvider')]
    public function testGetTargetVersions(string $version, ?string $latest_version, array $expected): void
    {
        $this->assertSame($expected, UpgradeReadiness::getTargetVersions($version, $latest_version));
    }

    public static function knownReleaseProvider(): iterable
    {
        yield 'no known release' => ['13.0.0', null, false];
        yield 'empty known release' => ['13.0.0', '', false];
        yield 'older known release' => ['13.0.0', '12.0.4', false];
        yield 'same major' => ['13.0.0', '13.0.1', true];
        yield 'newer major' => ['12.0.0', '13.0.1', true];
    }

    #[DataProvider('knownReleaseProvider')]
    public function testIsKnownRelease(string $target_version, ?string $latest_version, bool $expected): void
    {
        $this->assertSame($expected, UpgradeReadiness::isKnownRelease($target_version, $latest_version));
    }

    public function testComputeStatuses(): void
    {
        $installed = [
            ['directory' => 'available', 'name' => 'Available', 'version' => '1.0.0'],
            ['directory' => 'beta', 'name' => 'Beta', 'version' => '1.5.0'],
            ['directory' => 'notavailable', 'name' => 'Not available', 'version' => '2.0.0'],
            ['directory' => 'inhouse', 'name' => 'In house', 'version' => '3.0.0'],
        ];
        $highest_versions = [
            'available'    => ['stable' => '1.1.0', 'prerelease' => '1.2.0-beta1', 'prerelease_stability' => 'beta'],
            'beta'      => ['stable' => '', 'prerelease' => '2.0.0-rc1', 'prerelease_stability' => 'rc'],
            'notavailable' => ['stable' => '', 'prerelease' => '', 'prerelease_stability' => ''],
            'other'     => ['stable' => '4.0.0', 'prerelease' => '', 'prerelease_stability' => ''],
        ];

        $this->assertSame(
            [
                ['directory' => 'available', 'name' => 'Available', 'version' => '1.0.0', 'status' => UpgradeReadiness::STATUS_AVAILABLE, 'compatible_version' => '1.1.0'],
                ['directory' => 'beta', 'name' => 'Beta', 'version' => '1.5.0', 'status' => UpgradeReadiness::STATUS_PRERELEASE, 'compatible_version' => '2.0.0-rc1 (rc)'],
                ['directory' => 'notavailable', 'name' => 'Not available', 'version' => '2.0.0', 'status' => UpgradeReadiness::STATUS_NOT_AVAILABLE, 'compatible_version' => ''],
                ['directory' => 'inhouse', 'name' => 'In house', 'version' => '3.0.0', 'status' => UpgradeReadiness::STATUS_UNKNOWN, 'compatible_version' => ''],
            ],
            UpgradeReadiness::computeStatuses($installed, $highest_versions)
        );
    }

    public static function filterAndSortProvider(): iterable
    {
        yield 'default sort by name' => [[], 'name', 'ASC', ['Alpha', 'beta', 'Gamma', 'Zeta']];
        yield 'name descending' => [[], 'name', 'DESC', ['Zeta', 'Gamma', 'beta', 'Alpha']];
        yield 'unknown sort falls back to name' => [[], 'foo', 'ASC', ['Alpha', 'beta', 'Gamma', 'Zeta']];
        yield 'status follows availability order' => [[], 'status_13', 'ASC', ['Gamma', 'Alpha', 'Zeta', 'beta']];
        yield 'name filter is case insensitive' => [['name' => 'ETA'], 'name', 'ASC', ['beta', 'Zeta']];
        yield 'status of another major' => [[], 'status_12', 'ASC', ['Alpha', 'beta', 'Gamma', 'Zeta']];
        yield 'status filter' => [['status_13' => [UpgradeReadiness::STATUS_NOT_AVAILABLE, UpgradeReadiness::STATUS_UNKNOWN]], 'name', 'ASC', ['beta', 'Zeta']];
        yield 'state filter with string values' => [['state' => [(string) \Plugin::NOTACTIVATED]], 'name', 'ASC', ['Gamma']];
        yield 'state sorted by label' => [[], 'state', 'ASC', ['Alpha', 'beta', 'Zeta', 'Gamma']];
        yield 'combined filters' => [['name' => 'ta', 'status_13' => [UpgradeReadiness::STATUS_NOT_AVAILABLE]], 'name', 'ASC', ['Zeta']];
        yield 'non string name filter is ignored' => [['name' => ['ETA']], 'name', 'ASC', ['Alpha', 'beta', 'Gamma', 'Zeta']];
        yield 'empty filters and active flag are ignored' => [['active' => '1', 'name' => '', 'status_13' => [], 'status' => ['available']], 'name', 'ASC', ['Alpha', 'beta', 'Gamma', 'Zeta']];
    }

    #[DataProvider('filterAndSortProvider')]
    public function testFilterAndSort(array $filters, string $sort, string $order, array $expected_names): void
    {
        $plugins = [
            ['name' => 'Zeta', 'state' => \Plugin::ACTIVATED, 'status_12' => UpgradeReadiness::STATUS_AVAILABLE, 'status_13' => UpgradeReadiness::STATUS_NOT_AVAILABLE],
            ['name' => 'Alpha', 'state' => \Plugin::ACTIVATED, 'status_12' => UpgradeReadiness::STATUS_AVAILABLE, 'status_13' => UpgradeReadiness::STATUS_PRERELEASE],
            ['name' => 'Gamma', 'state' => \Plugin::NOTACTIVATED, 'status_12' => UpgradeReadiness::STATUS_AVAILABLE, 'status_13' => UpgradeReadiness::STATUS_AVAILABLE],
            ['name' => 'beta', 'state' => \Plugin::ACTIVATED, 'status_12' => UpgradeReadiness::STATUS_AVAILABLE, 'status_13' => UpgradeReadiness::STATUS_UNKNOWN],
        ];

        $this->assertSame(
            $expected_names,
            array_column(UpgradeReadiness::filterAndSort($plugins, $filters, $sort, $order), 'name')
        );
    }
}
