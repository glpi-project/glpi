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

use Glpi\Marketplace\View;
use Glpi\Tests\DbTestCase;
use Plugin;
use ReflectionMethod;
use ReflectionProperty;

class ViewTest extends DbTestCase
{
    private bool $initial_offline_mode;

    public function setUp(): void
    {
        parent::setUp();

        $prop = new ReflectionProperty(View::class, 'offline_mode');
        $this->initial_offline_mode = $prop->getValue();
        $prop->setValue(null, true);
    }

    public function tearDown(): void
    {
        View::$api = null;

        $prop = new ReflectionProperty(View::class, 'offline_mode');
        $prop->setValue(null, $this->initial_offline_mode);

        parent::tearDown();
    }

    public function testGetPluginCardByKeyForInstalledPlugin(): void
    {
        $plugin = new Plugin();
        $this->assertTrue($plugin->getFromDBbyDir('tester'));

        $this->updateItem(Plugin::class, $plugin->getID(), [
            'version'                   => '1.0.0',
            'highest_available_version' => '2.0.0',
            'state'                     => Plugin::ACTIVATED,
        ]);

        ob_start();
        try {
            $card = View::getPluginCardByKey('tester', 'installed');
        } finally {
            ob_end_clean();
        }
        $this->assertStringContainsString('data-key="tester"', $card);
        $this->assertStringContainsString('data-state="activated"', $card);
        $this->assertStringContainsString('bg-warning-subtle', $card);
        $this->assertStringContainsString('1.0.0', $card);

        $this->updateItem(Plugin::class, $plugin->getID(), [
            'version'                   => '2.0.0',
            'highest_available_version' => '2.0.0',
            'state'                     => Plugin::NOTACTIVATED,
        ]);

        ob_start();
        try {
            $updated_card = View::getPluginCardByKey('tester', 'installed');
        } finally {
            ob_end_clean();
        }
        $this->assertStringContainsString('data-key="tester"', $updated_card);
        $this->assertStringContainsString('data-state="notactived"', $updated_card);
        $this->assertStringContainsString('2.0.0', $updated_card);
        $this->assertStringNotContainsString('bg-warning-subtle', $updated_card);
        $this->assertStringNotContainsString('1.0.0', $updated_card);
    }

    public function testGetPluginCardByKeyReturnsEmptyStringWhenPluginNotFound(): void
    {
        $this->assertSame('', View::getPluginCardByKey('unknownplugin', 'installed'));
        $this->assertSame('', View::getPluginCardByKey('tester', 'discover'));
    }

    public function testGetInstalledPluginDataPreservesDescriptions(): void
    {
        $plugin = new Plugin();
        $this->assertTrue($plugin->getFromDBbyDir('tester'));

        $apidata = [
            'descriptions' => [
                [
                    'lang'              => 'en',
                    'short_description' => 'Localized test description',
                ],
            ],
        ];

        $method = new ReflectionMethod(View::class, 'getInstalledPluginData');
        $data = $method->invoke(null, $plugin->fields, $apidata);

        $this->assertArrayHasKey('descriptions', $data);
        $this->assertSame('Localized test description', View::getLocalizedDescription($data));
    }
}
