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

declare(strict_types=1);

namespace Glpi\Tests\Controller;

use Glpi\Controller\AbstractController;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use Plugin;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Test-only endpoints to create and delete not installed plugins in `tests/fixtures/plugins`,
 * so E2E tests can cover the plugin files removal.
 *
 * These routes are only exposed in test environments (see routes/testing.php and routes/e2e_testing.php).
 */
final class PluginFixturesController extends AbstractController
{
    private const PREFIX = 'e2eremove';

    #[Route(
        path: "/test/plugin-fixtures/create",
        name: "test_plugin_fixtures_create",
        methods: ['POST']
    )]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function create(): Response
    {
        $key = self::PREFIX . bin2hex(random_bytes(6));
        $name = 'E2E removable plugin ' . $key;

        $filesystem = new Filesystem();
        $filesystem->dumpFile(
            self::getPluginPath($key) . '/setup.php',
            <<<PHP
<?php
function plugin_version_{$key}() {
   return ['name' => '{$name}', 'version' => '1.0.0'];
}
PHP
        );

        (new Plugin())->checkPluginState($key);

        return new JsonResponse(['key' => $key, 'name' => $name]);
    }

    #[Route(
        path: "/test/plugin-fixtures/delete/{key}",
        name: "test_plugin_fixtures_delete",
        requirements: ['key' => self::PREFIX . '[a-f0-9]{12}'],
        methods: ['POST']
    )]
    #[SecurityStrategy(Firewall::STRATEGY_AUTHENTICATED)]
    public function delete(string $key): Response
    {
        // Idempotent, as the tested removal may already have deleted the plugin.
        $plugin = new Plugin();
        if ($plugin->getFromDBbyDir($key)) {
            $plugin->delete(['id' => $plugin->getID()]);
        }
        (new Filesystem())->remove(self::getPluginPath($key));

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    private static function getPluginPath(string $key): string
    {
        return GLPI_ROOT . '/tests/fixtures/plugins/' . $key;
    }
}
