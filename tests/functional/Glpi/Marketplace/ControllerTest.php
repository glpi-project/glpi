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

namespace tests\units\Glpi\Marketplace;

use Glpi\Marketplace\Controller;
use Glpi\Tests\DbTestCase;
use Plugin;
use Symfony\Component\Filesystem\Filesystem;

class ControllerTest extends DbTestCase
{
    private ?string $plugin_key = null;

    public function tearDown(): void
    {
        if ($this->plugin_key !== null) {
            (new Filesystem())->remove(GLPI_MARKETPLACE_DIR . '/' . $this->plugin_key);
            $this->plugin_key = null;
        }

        parent::tearDown();
    }

    private function createMarketplacePlugin(int $state): string
    {
        $key = 'removetest' . bin2hex(random_bytes(6));
        $this->plugin_key = $key;

        (new Filesystem())->dumpFile(
            GLPI_MARKETPLACE_DIR . '/' . $key . '/setup.php',
            <<<PHP
<?php
function plugin_version_{$key}() {
   return ['name' => 'Plugin {$key}', 'version' => '1.0.0'];
}
PHP
        );
        $this->createItem(Plugin::class, [
            'directory' => $key,
            'name'      => 'Plugin ' . $key,
            'version'   => '1.0.0',
            'state'     => $state,
        ]);

        return $key;
    }

    public function testRemovePlugin(): void
    {
        $key = $this->createMarketplacePlugin(Plugin::NOTINSTALLED);

        $this->assertTrue((new Controller($key))->removePlugin());

        $this->assertDirectoryDoesNotExist(GLPI_MARKETPLACE_DIR . '/' . $key);
        $this->assertSame(0, countElementsInTable(Plugin::getTable(), ['directory' => $key]));
    }

    public function testRemovePluginRefusesInstalledPlugin(): void
    {
        $key = $this->createMarketplacePlugin(Plugin::NOTACTIVATED);

        $this->assertFalse((new Controller($key))->removePlugin());
        $this->hasSessionMessages(ERROR, ['The plugin is installed. Uninstall it first.']);

        $this->assertFileExists(GLPI_MARKETPLACE_DIR . '/' . $key . '/setup.php');
        $this->assertSame(1, countElementsInTable(Plugin::getTable(), ['directory' => $key]));
    }

    public function testRemovePluginOnUnknownPlugin(): void
    {
        $this->assertFalse((new Controller('unknownplugin'))->removePlugin());
    }
}
