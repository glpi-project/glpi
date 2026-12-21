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

namespace tests\units\Glpi\Console\Plugin;

use Glpi\Console\Exception\EarlyExitException;
use Glpi\Console\Plugin\RemoveCommand;
use Glpi\Tests\DbTestCase;
use Plugin;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

class RemoveCommandTest extends DbTestCase
{
    private ?string $root = null;

    public function tearDown(): void
    {
        if ($this->root !== null) {
            (new Filesystem())->remove($this->root);
            $this->root = null;
        }

        parent::tearDown();
    }

    private function getPluginsDirectory(string $name): string
    {
        if ($this->root === null) {
            $this->root = GLPI_TMP_DIR . '/plugin_remove_command_' . bin2hex(random_bytes(8));
            $this->assertTrue(mkdir($this->root . '/marketplace', 0o700, true));
            $this->assertTrue(mkdir($this->root . '/plugins', 0o700, true));
        }

        return $this->root . '/' . $name;
    }

    private function getRandomPluginKey(): string
    {
        $key = '';
        for ($i = 0; $i < 15; $i++) {
            $key .= chr(random_int(97, 122));
        }
        return $key;
    }

    private function createPluginFiles(string $plugins_directory, string $key): string
    {
        $plugin_path = $this->getPluginsDirectory($plugins_directory) . '/' . $key;
        $this->assertTrue(mkdir($plugin_path, 0o700, true));
        $this->assertNotFalse(file_put_contents(
            $plugin_path . '/setup.php',
            <<<PHP
<?php
function plugin_version_{$key}() {
   return ['name' => 'Plugin {$key}', 'version' => '1.0.0'];
}
PHP
        ));

        return $plugin_path;
    }

    private function createPlugin(string $plugins_directory, string $key, int $state = Plugin::NOTINSTALLED): string
    {
        $plugin_path = $this->createPluginFiles($plugins_directory, $key);
        $this->createItem(Plugin::class, [
            'directory' => $key,
            'name'      => 'Plugin ' . $key,
            'version'   => '1.0.0',
            'state'     => $state,
        ]);

        return $plugin_path;
    }

    private function getCommandTester(): CommandTester
    {
        $plugin = new class extends Plugin {
            /** @var string[] */
            public static array $directories = [];

            protected static function getPluginDirectories(): array
            {
                return static::$directories;
            }

            protected static function getMarketplaceDirectory(): string
            {
                return static::$directories[0];
            }
        };
        $plugin::$directories = [$this->getPluginsDirectory('marketplace'), $this->getPluginsDirectory('plugins')];

        $command = new class ($plugin) extends RemoveCommand {
            public function __construct(private Plugin $plugin)
            {
                parent::__construct();
            }

            protected function getPluginInstance(): Plugin
            {
                return clone $this->plugin;
            }
        };

        $application = new Application();
        $application->addCommand($command);

        return new CommandTester($application->find('plugin:remove'));
    }

    public function testRemoveWithForce(): void
    {
        $key = $this->getRandomPluginKey();
        $plugin_path = $this->createPlugin('marketplace', $key);

        $tester = $this->getCommandTester();
        $exit_code = $tester->execute(['directory' => [$key], '--force' => true]);

        $this->assertSame(0, $exit_code, $tester->getDisplay());
        $this->assertStringContainsString(sprintf('Plugin "%s" has been removed.', $key), $tester->getDisplay());
        $this->assertDirectoryDoesNotExist($plugin_path);
        $this->assertSame(0, countElementsInTable(Plugin::getTable(), ['directory' => $key]));
    }

    public function testRemoveAfterConfirmation(): void
    {
        $key = $this->getRandomPluginKey();
        $plugin_path = $this->createPlugin('marketplace', $key);

        $tester = $this->getCommandTester();
        $tester->setInputs(['yes']);
        $exit_code = $tester->execute(['directory' => [$key]]);

        $this->assertSame(0, $exit_code, $tester->getDisplay());
        $this->assertStringContainsString('This action will permanently delete plugin files.', $tester->getDisplay());
        $this->assertDirectoryDoesNotExist($plugin_path);
    }

    public function testConfirmationDefaultsToNo(): void
    {
        $key = $this->getRandomPluginKey();
        $plugin_path = $this->createPlugin('marketplace', $key);

        $tester = $this->getCommandTester();
        $tester->setInputs(['']);
        try {
            $tester->execute(['directory' => [$key]]);
            $this->fail('The command must abort.');
        } catch (EarlyExitException) {
            // Expected: the confirmation defaults to No.
        }

        $this->assertFileExists($plugin_path . '/setup.php');
        $this->assertSame(1, countElementsInTable(Plugin::getTable(), ['directory' => $key]));
    }

    public function testNoInteractionWithoutForceAborts(): void
    {
        $key = $this->getRandomPluginKey();
        $plugin_path = $this->createPlugin('marketplace', $key);

        $tester = $this->getCommandTester();
        $exit_code = $tester->execute(['directory' => [$key], '--no-interaction' => true], ['interactive' => false]);

        $this->assertSame(1, $exit_code);
        $this->assertStringContainsString('The --force option is required in non-interactive mode.', $tester->getDisplay());
        $this->assertFileExists($plugin_path . '/setup.php');
        $this->assertSame(1, countElementsInTable(Plugin::getTable(), ['directory' => $key]));
    }

    public function testInstalledPluginIsRefusedEvenWithForce(): void
    {
        $key = $this->getRandomPluginKey();
        $plugin_path = $this->createPlugin('marketplace', $key, Plugin::NOTACTIVATED);

        $tester = $this->getCommandTester();
        $exit_code = $tester->execute(['directory' => [$key], '--force' => true]);

        $this->assertSame(1, $exit_code);
        $this->assertStringContainsString(
            sprintf('Plugin "%s" cannot be removed: The plugin is installed. Uninstall it first.', $key),
            $tester->getDisplay()
        );
        $this->assertFileExists($plugin_path . '/setup.php');
        $this->assertSame(1, countElementsInTable(Plugin::getTable(), ['directory' => $key]));
    }

    public function testExitCodeIsNonZeroWhenOnePluginFails(): void
    {
        $removable_key = $this->getRandomPluginKey();
        $removable_path = $this->createPlugin('marketplace', $removable_key);
        $installed_key = $this->getRandomPluginKey();
        $installed_path = $this->createPlugin('marketplace', $installed_key, Plugin::NOTACTIVATED);

        $tester = $this->getCommandTester();
        $exit_code = $tester->execute(['directory' => [$installed_key, $removable_key], '--force' => true]);

        $this->assertSame(1, $exit_code);
        $this->assertDirectoryDoesNotExist($removable_path);
        $this->assertFileExists($installed_path . '/setup.php');
    }

    public function testWarnsAboutOtherCopy(): void
    {
        $key = $this->getRandomPluginKey();
        $loaded_copy = $this->createPlugin('marketplace', $key);
        $other_copy = $this->createPluginFiles('plugins', $key);

        $tester = $this->getCommandTester();
        $exit_code = $tester->execute(['directory' => [$key], '--force' => true]);

        $this->assertSame(0, $exit_code, $tester->getDisplay());
        $this->assertStringContainsString(
            sprintf('Another copy of this plugin exists in "%s". It will be listed as not installed after this removal.', $other_copy),
            $tester->getDisplay()
        );
        $this->assertDirectoryDoesNotExist($loaded_copy);
        $this->assertFileExists($other_copy . '/setup.php');
    }

    public function testRefusedWhenPluginsExecutionIsSuspended(): void
    {
        $key = $this->getRandomPluginKey();
        $plugin_path = $this->createPlugin('marketplace', $key);
        $plugin = new Plugin();

        $plugin->suspendAllPluginsExecution();
        try {
            $tester = $this->getCommandTester();
            $exit_code = $tester->execute(['directory' => [$key], '--force' => true]);
        } finally {
            $plugin->resumeAllPluginsExecution();
        }

        $this->assertSame(1, $exit_code);
        $this->assertStringContainsString(
            'Plugins execution is suspended. Resume it before removing a plugin.',
            $tester->getDisplay()
        );
        $this->assertFileExists($plugin_path . '/setup.php');
    }
}
