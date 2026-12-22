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

use Glpi\Marketplace\View;
use Glpi\Tests\DbTestCase;
use Plugin;
use ReflectionProperty;
use Symfony\Component\Filesystem\Filesystem;

class ViewTest extends DbTestCase
{
    private ?string $plugin_key = null;

    public function setUp(): void
    {
        parent::setUp();

        // Prevent calls to the marketplace API.
        (new ReflectionProperty(View::class, 'offline_mode'))->setValue(null, true);
    }

    public function tearDown(): void
    {
        (new ReflectionProperty(View::class, 'offline_mode'))->setValue(null, false);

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
        Plugin::load($key, true);

        return $key;
    }

    /**
     * `View::getButtons()` directly outputs the tooltips scripts, discard them.
     */
    private function getButtons(string $key): string
    {
        ob_start();
        $buttons = View::getButtons($key);
        ob_end_clean();

        return $buttons;
    }

    public function testGetButtonsDisplaysRemoveButtonForRemovablePlugin(): void
    {
        $key = $this->createMarketplacePlugin(Plugin::NOTINSTALLED);

        $buttons = $this->getButtons($key);

        $this->assertStringContainsString('data-bs-target="#removeModal' . $key . '"', $buttons);
        $this->assertStringContainsString('data-action="remove_plugin"', $buttons);
        $this->assertStringContainsString(
            htmlescape(sprintf('"Plugin %s" plugin will be permanently deleted from the server', $key)),
            $buttons
        );
    }

    public function testGetButtonsDoesNotDisplayRemoveButtonForInstalledPlugin(): void
    {
        $key = $this->createMarketplacePlugin(Plugin::NOTACTIVATED);

        $this->assertStringNotContainsString('remove_plugin', $this->getButtons($key));
    }

    public function testGetButtonsDisplaysRemoveButtonForIncompatiblePlugin(): void
    {
        $key = 'removetest' . bin2hex(random_bytes(6));
        $this->plugin_key = $key;
        (new Filesystem())->dumpFile(
            GLPI_MARKETPLACE_DIR . '/' . $key . '/setup.php',
            <<<PHP
<?php
function plugin_version_{$key}() {
   return [
      'name'         => 'Plugin {$key}',
      'version'      => '1.0.0',
      'requirements' => ['glpi' => ['min' => '99.0.0']],
   ];
}
PHP
        );
        $this->createItem(Plugin::class, [
            'directory' => $key,
            'name'      => 'Plugin ' . $key,
            'version'   => '1.0.0',
            'state'     => Plugin::NOTINSTALLED,
        ]);
        Plugin::load($key, true);

        $buttons = $this->getButtons($key);

        $this->assertStringContainsString('plugin-error', $buttons);
        $this->assertStringContainsString('data-action="remove_plugin"', $buttons);
    }
}
