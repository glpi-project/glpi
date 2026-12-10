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


namespace tests\units\Glpi\Marketplace\Api;

use Glpi\Marketplace\Api\Plugins;
use Glpi\Tests\GLPITestCase;

class PluginsTest extends GLPITestCase
{
    public function testExtractHighestVersions(): void
    {
        $plugins = [
            ['key' => 'unordered', 'versions' => [
                ['num' => '1.10.0', 'stability' => 'stable'],
                ['num' => '1.9.0', 'stability' => 'stable'],
                ['num' => '1.2.0'],
            ]],
            ['key' => 'beta_only', 'versions' => [
                ['num' => '2.0.0-beta1', 'stability' => 'beta'],
                ['num' => '2.0.0-rc1', 'stability' => 'rc'],
            ]],
            ['key' => 'beta_newer', 'versions' => [
                ['num' => '3.0.0', 'stability' => 'stable'],
                ['num' => '3.1.0-alpha', 'stability' => 'alpha'],
            ]],
            ['key' => 'no_version', 'versions' => []],
            ['key' => 'no_versions_key'],
        ];

        $this->assertSame(
            [
                'unordered'       => ['stable' => '1.10.0', 'prerelease' => '', 'prerelease_stability' => ''],
                'beta_only'       => ['stable' => '', 'prerelease' => '2.0.0-rc1', 'prerelease_stability' => 'rc'],
                'beta_newer'      => ['stable' => '3.0.0', 'prerelease' => '3.1.0-alpha', 'prerelease_stability' => 'alpha'],
                'no_version'      => ['stable' => '', 'prerelease' => '', 'prerelease_stability' => ''],
                'no_versions_key' => ['stable' => '', 'prerelease' => '', 'prerelease_stability' => ''],
            ],
            Plugins::extractHighestVersions($plugins)
        );
    }
}
