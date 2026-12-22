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

namespace tests\units {

    use AppendIterator;
    use Closure;
    use DirectoryIterator;
    use Error;
    use Glpi\Plugin\Hooks;
    use Glpi\Tests\DbTestCase;
    use Glpi\Toolbox\VersionParser;
    use org\bovigo\vfs\vfsStream;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\RunInSeparateProcess;
    use Plugin;
    use Psr\Log\LogLevel;
    use Random\RandomException;
    use RecursiveDirectoryIterator;
    use RecursiveIteratorIterator;
    use Symfony\Component\Filesystem\Exception\IOException;
    use Symfony\Component\Filesystem\Filesystem;

    class PluginTest extends DbTestCase
    {
        private $test_plugin_directory = 'test';
        public static bool $plugin_test_check_config = true;
        public static bool $plugin_test_check_prerequisites = true;

        /**
         * Real temporary directory used by removal tests, as vfsStream does not support `realpath()` nor symlinks.
         */
        private ?string $removal_root = null;

        public function setUp(): void
        {
            parent::setUp();
            self::$plugin_test_check_config = true;
            self::$plugin_test_check_prerequisites = true;

            vfsStream::setup('glpi', null, [
                'plugins' => [],
            ]);
        }

        public function tearDown(): void
        {
            if ($this->removal_root !== null && is_dir($this->removal_root)) {
                // Restore write permissions changed by tests, otherwise the cleanup fails.
                $filesystem = new Filesystem();
                $filesystem->chmod($this->removal_root, 0o700);
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($this->removal_root, RecursiveDirectoryIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::SELF_FIRST
                );
                foreach ($iterator as $file) {
                    if ($file->isDir() && !$file->isLink()) {
                        $filesystem->chmod($file->getPathname(), 0o700);
                    }
                }
                $filesystem->remove($this->removal_root);
            }
            $this->removal_root = null;

            parent::tearDown();
        }

        /**
         * @return string a randomized plugin directory name composed only of lowercase letters
         * @throws RandomException
         */
        private function getRandomPluginName()
        {
            $name = '';
            for ($i = 0; $i < 15; $i++) {
                $name .= chr(random_int(97, 122));
            }
            return $name;
        }

        /**
         * Returns test plugin files path.
         *
         * @param string $directory
         *
         * @return string
         */
        private function getTestPluginPath($directory)
        {
            return vfsStream::url('glpi/plugins/' . $directory);
        }

        public function testGetGlpiVersion()
        {
            $plugin = new Plugin();
            $this->assertEquals(VersionParser::getNormalizedVersion(GLPI_VERSION, false), $plugin->getGlpiVersion());
        }

        public function testCheckGlpiVersion()
        {
            // Test min compatibility
            $infos = ['min' => '0.90'];
            $this->assertTrue($this->getPluginMock(['_mock_getGlpiVersion' => '9.2.0'])->checkGlpiVersion($infos));
            ob_start();
            $this->assertFalse($this->getPluginMock(['_mock_getGlpiVersion' => '0.89.0'])->checkGlpiVersion($infos));
            $this->assertEquals('This plugin requires GLPI >= 0.90.', trim(ob_get_clean()));

            // Test max compatibility
            $infos = ['max' => '9.3'];
            $this->assertTrue($this->getPluginMock(['_mock_getGlpiVersion' => '9.2.0'])->checkGlpiVersion($infos));
            ob_start();
            $this->assertFalse($this->getPluginMock(['_mock_getGlpiVersion' => '9.3.0'])->checkGlpiVersion($infos));
            $this->assertEquals('This plugin requires GLPI < 9.3.', trim(ob_get_clean()));

            // Test min and max compatibility
            $infos = ['min' => '0.90', 'max' => '9.3'];
            $this->assertTrue($this->getPluginMock(['_mock_getGlpiVersion' => '9.2.0'])->checkGlpiVersion($infos));
            ob_start();
            $this->assertFalse($this->getPluginMock(['_mock_getGlpiVersion' => '0.89.0'])->checkGlpiVersion($infos));
            $this->assertEquals('This plugin requires GLPI >= 0.90 and < 9.3.', trim(ob_get_clean()));
            ob_start();
            $this->assertFalse($this->getPluginMock(['_mock_getGlpiVersion' => '9.3.0'])->checkGlpiVersion($infos));
            $this->assertEquals('This plugin requires GLPI >= 0.90 and < 9.3.', trim(ob_get_clean()));
        }

        public function testcheckPhpVersion()
        {
            $infos = ['min' => '5.6'];
            $this->assertTrue($this->getPluginMock()->checkPhpVersion($infos));
            ob_start();
            $this->assertFalse($this->getPluginMock(['_mock_getPhpVersion' => '5.4'])->checkPhpVersion($infos));
            $this->assertEquals('This plugin requires PHP >= 5.6.', trim(ob_get_clean()));

            $this->assertTrue($this->getPluginMock(['_mock_getPhpVersion' => '7.1'])->checkPhpVersion($infos));

            $infos = ['min' => '5.6', 'max' => '7.0'];
            ob_start();
            $this->assertFalse($this->getPluginMock(['_mock_getPhpVersion' => '7.1'])->checkPhpVersion($infos));
            $this->assertEquals('This plugin requires PHP >= 5.6 and < 7.0.', trim(ob_get_clean()));

            $infos = ['min' => '5.6', 'max' => '7.2'];
            $this->assertTrue($this->getPluginMock(['_mock_getPhpVersion' => '7.1'])->checkPhpVersion($infos));
        }

        public function testCheckPhpExtensions()
        {
            $plugin = new Plugin();

            ob_start();
            $this->assertTrue($plugin->checkPhpExtensions(['gd' => ['required' => true]]));
            $this->assertEmpty(ob_get_clean());

            ob_start();
            $this->assertFalse($plugin->checkPhpExtensions(['myext' => ['required' => true]]));
            $this->assertEquals('This plugin requires PHP extension myext', trim(ob_get_clean()));
        }

        public function testCheckGlpiParameters()
        {
            global $CFG_GLPI;

            $params = ['my_param'];

            $plugin = new Plugin();

            ob_start();
            $this->assertFalse($plugin->checkGlpiParameters($params));
            $this->assertEquals('This plugin requires GLPI parameter my_param', trim(ob_get_clean()));

            $CFG_GLPI['my_param'] = '';
            ob_start();
            $this->assertFalse($plugin->checkGlpiParameters($params));
            $this->assertEquals('This plugin requires GLPI parameter my_param', trim(ob_get_clean()));

            $CFG_GLPI['my_param'] = '0';
            ob_start();
            $this->assertFalse($plugin->checkGlpiParameters($params));
            $this->assertEquals('This plugin requires GLPI parameter my_param', trim(ob_get_clean()));

            $CFG_GLPI['my_param'] = 'abc';
            ob_start();
            $this->assertTrue($plugin->checkGlpiParameters($params));
            $this->assertEmpty(ob_get_clean());
        }

        public function testCheckGlpiPlugins()
        {
            $plugin = $this->getPluginMock([
                '_mock_isInstalled' => false,
                '_mock_isActivated' => false,
            ]);
            ob_start();
            $this->assertFalse($plugin->checkGlpiPlugins(['myplugin']));
            $this->assertEquals('This plugin requires myplugin plugin', trim(ob_get_clean()));

            $plugin = $this->getPluginMock([
                '_mock_isInstalled' => true,
                '_mock_isActivated' => false,
            ]);
            ob_start();
            $this->assertFalse($plugin->checkGlpiPlugins(['myplugin']));
            $this->assertEquals('This plugin requires myplugin plugin', trim(ob_get_clean()));

            $plugin = $this->getPluginMock([
                '_mock_isInstalled' => true,
                '_mock_isActivated' => true,
            ]);
            ob_start();
            $this->assertTrue($plugin->checkGlpiPlugins(['myplugin']));
            $this->assertEmpty(ob_get_clean());
        }

        /**
         * Test state checking on an invalid directory corresponding to an unknown plugin.
         * Should have no effect.
         */
        public function testCheckPluginStateForInvalidUnknownPlugin()
        {
            $this->doTestCheckPluginState(null, null, null);
        }

        /**
         * Test state checking on an invalid directory corresponding to a known plugin.
         * Should results in no change in plugin state, as "TOBECLEANED" state is realtime computed.
         */
        public function testCheckPluginStateForInvalidKnownPlugin()
        {
            $directory = $this->getRandomPluginName();
            $initial_data = [
                'directory' => $directory,
                'name' => 'Test plugin',
                'version' => '1.0',
                'state' => Plugin::ACTIVATED,
            ];
            $expected_data = $initial_data;

            $this->doTestCheckPluginState(
                $initial_data,
                null,
                $expected_data,
                'Unable to load plugin "' . $directory . '" information.',
                $directory
            );

            // check also Plugin::isActivated method
            $plugin_inst = new Plugin();
            $this->assertFalse($plugin_inst->isActivated($directory));
        }

        /**
         * Test state checking on a valid directory corresponding to an unknown plugin.
         * Should results in creating plugin with "NOTINSTALLED" state.
         */
        public function testCheckPluginStateForNewPlugin()
        {
            $directory = $this->getRandomPluginName();
            $setup_informations = [
                'name' => 'Test plugin',
                'version' => '1.0',
            ];
            $expected_data = array_merge(
                $setup_informations,
                [
                    'directory' => $directory,
                    'state' => Plugin::NOTINSTALLED,
                ]
            );

            $this->doTestCheckPluginState(
                initial_data: null,
                setup_informations: $setup_informations,
                expected_data: $expected_data,
                plugin_directory: $directory
            );
        }

        /**
         * Test state checking on a valid directory corresponding to an unknown plugin that has a replacement plugin.
         * Should results in creating plugin with "REPLACED" state.
         */
        public function testCheckPluginStateForNewPluginThatHasBeenReplaced()
        {
            $old_directory = $this->getRandomPluginName();
            $new_directory = $this->getRandomPluginName();
            // Create files for replacement plugin
            $new_informations = [
                'name' => 'Test plugin revamped',
                'oldname' => $old_directory,
                'version' => '2.0',
            ];
            $this->createTestPluginFiles(
                true,
                $new_informations,
                $new_directory
            );

            // Check plugin state
            $setup_informations = [
                'name' => 'Old plugin',
                'version' => '1.0',
            ];
            $expected_data = array_merge(
                $setup_informations,
                [
                    'directory' => $old_directory,
                    'state' => Plugin::REPLACED,
                ]
            );

            $this->doTestCheckPluginState(
                initial_data: null,
                setup_informations: $setup_informations,
                expected_data: $expected_data,
                plugin_directory: $old_directory
            );
        }

        /**
         * Test state checking on a valid directory corresponding to a known and installed plugin
         * with a different version.
         * Should results in changing plugin state to "NOTUPDATED".
         */
        public function testCheckPluginStateForInstalledAndUpdatablePlugin()
        {
            $directory = $this->getRandomPluginName();
            $initial_data = [
                'directory' => $directory,
                'name' => 'Test plugin',
                'version' => '1.0',
                'state' => Plugin::ACTIVATED,
            ];
            $setup_informations = [
                'name' => 'Test plugin NG',
                'version' => '2.0',
            ];
            $expected_data = array_merge(
                $initial_data,
                $setup_informations,
                [
                    'state' => Plugin::NOTUPDATED,
                ]
            );

            $this->doTestCheckPluginState(
                $initial_data,
                $setup_informations,
                $expected_data,
                'Plugin "' . $directory . '" version changed. It has been deactivated as its update process has to be launched.',
                $directory
            );

            // check also Plugin::isUpdatable method
            $plugin_inst = $this->getPluginMock();
            $this->assertTrue($plugin_inst->isUpdatable($directory));
        }

        /**
         * The check of the active plugins done on each request detects a new version on disk.
         */
        public function testCheckStatesDetectsVersionChangeOfActivePlugin(): void
        {
            $directory = $this->getRandomPluginName();
            $plugin = new class extends Plugin {
                protected static function getPluginDirectories(): array
                {
                    // The test plugin, plus the real directories of the other active plugins.
                    return [vfsStream::url('glpi/plugins'), ...parent::getPluginDirectories()];
                }
            };

            $this->assertGreaterThan(0, (int) $plugin->add([
                'directory' => $directory,
                'name'      => 'Test plugin',
                'version'   => '1.0',
                'state'     => Plugin::ACTIVATED,
            ]));
            $this->createTestPluginFiles(
                informations: ['name' => 'Test plugin', 'version' => '2.0'],
                directory: $directory
            );

            $errors = [];
            // PHPUnit won't let us expect errors so we need our own handler
            set_error_handler(static function (int $errno, string $errstr) use (&$errors): bool {
                $errors[] = $errstr;
                return true;
            }, E_USER_WARNING);
            $plugin->checkStates();
            restore_error_handler();

            $this->assertContains(
                'Plugin "' . $directory . '" version changed. It has been deactivated as its update process has to be launched.',
                $errors
            );
            $this->assertTrue($plugin->getFromDBByCrit(['directory' => $directory]));
            $this->assertSame(Plugin::NOTUPDATED, (int) $plugin->fields['state']);
            $this->assertSame('2.0', $plugin->fields['version']);
        }

        /**
         * Test state checking on a valid directory corresponding to a known and NOT installed plugin
         * with a different version.
         * Should results in keeping plugin state to "NOTINSTALLED".
         */
        public function testCheckPluginStateForNotInstalledAndUpdatablePlugin()
        {
            $directory = $this->getRandomPluginName();
            $initial_data = [
                'directory' => $directory,
                'name' => 'Test plugin',
                'version' => '1.0',
                'state' => Plugin::NOTINSTALLED,
            ];
            $setup_informations = [
                'name' => 'Test plugin NG',
                'version' => '2.0',
            ];
            $expected_data = array_merge(
                $initial_data,
                $setup_informations,
                [
                    'state' => Plugin::NOTINSTALLED,
                ]
            );

            $this->doTestCheckPluginState(
                initial_data: $initial_data,
                setup_informations: $setup_informations,
                expected_data: $expected_data,
                plugin_directory: $directory
            );
        }

        /**
         * Test state checking on a valid directory corresponding to a known and NOT UPDATED plugin
         * with a different version.
         * Should results in keeping plugin state to "NOTUPDATED".
         */
        public function testCheckPluginStateForNotUpdatededAndUpdatablePlugin()
        {
            $directory = $this->getRandomPluginName();
            $initial_data = [
                'directory' => $directory,
                'name' => 'Test plugin',
                'version' => '1.0',
                'state' => Plugin::NOTUPDATED,
            ];
            $setup_informations = [
                'name' => 'Test plugin NG',
                'version' => '2.0',
            ];
            $expected_data = array_merge(
                $initial_data,
                $setup_informations,
                [
                    'state' => Plugin::NOTUPDATED,
                ]
            );

            $this->doTestCheckPluginState(
                initial_data: $initial_data,
                setup_informations: $setup_informations,
                expected_data: $expected_data,
                plugin_directory: $directory
            );
        }

        /**
         * Test state checking on a valid directory corresponding to a known plugin that has a replacement plugin.
         * Should results changing state to "REPLACED".
         */
        public function testCheckPluginStateForKnownPluginThatHasBeenReplaced()
        {
            $plugin = $this->getPluginMock();
            $old_directory = $this->getRandomPluginName();
            $new_directory = $this->getRandomPluginName();

            // Create files for replacement plugin
            $new_informations = [
                'name' => 'Test plugin revamped',
                'oldname' => $old_directory,
                'version' => '2.0',
            ];
            $this->createTestPluginFiles(
                true,
                $new_informations,
                $new_directory
            );

            // Create initial data in DB
            $initial_data = [
                'directory' => $old_directory,
                'name' => 'Old plugin',
                'version' => '1.0',
                'state' => Plugin::ACTIVATED,
            ];
            $plugin_id = $plugin->add($initial_data);
            $this->assertGreaterThan(0, (int) $plugin_id);

            // Create files for original plugin
            $old_information = [
                'name' => 'Old plugin',
                'version' => '1.0',
            ];
            $this->createTestPluginFiles(
                true,
                $old_information,
                $old_directory
            );

            $errors = [];
            // PHPUnit won't let us expect errors so we need our own handler
            set_error_handler(static function ($code, $message) use (&$errors) {
                $errors[] = new Error($message, $code);
            }, E_USER_WARNING);

            // Check state without checking if there is a replacement plugin
            $plugin->checkPluginState($old_directory);
            $this->assertEmpty($errors);

            // Assert old plugin entry has not been updated
            $this->assertTrue($plugin->getFromDBByCrit(['directory' => $old_directory]));
            $this->assertEquals($old_directory, $plugin->fields['directory']);
            $this->assertEquals($old_information['name'], $plugin->fields['name']);
            $this->assertEquals($old_information['version'], $plugin->fields['version']);
            $this->assertEquals(Plugin::ACTIVATED, (int) $plugin->fields['state']);

            // Check state and check if there is a replacement plugin
            $plugin->checkPluginState($old_directory, true);
            $this->assertCount(1, $errors);
            $this->assertEquals(E_USER_WARNING, $errors[0]->getCode());
            $this->assertEquals(
                'Plugin "' . $old_directory . '" has been replaced by "' . $new_directory . '" and therefore has been deactivated.',
                $errors[0]->getMessage()
            );
            restore_error_handler();

            // Assert old plugin entry has been updated and status set to REPLACED
            $this->assertTrue($plugin->getFromDBByCrit(['directory' => $old_directory]));
            $this->assertEquals($old_directory, $plugin->fields['directory']);
            $this->assertEquals($old_information['name'], $plugin->fields['name']);
            $this->assertEquals($old_information['version'], $plugin->fields['version']);
            $this->assertEquals(Plugin::REPLACED, (int) $plugin->fields['state']);
        }

        /**
         * Test state checking on a valid directory corresponding to a known inactive plugin with no modifications.
         * Should results in no changes.
         */
        public function testCheckPluginStateForInactiveAndNotUpdatedPlugin()
        {
            $directory = $this->getRandomPluginName();
            $initial_data = [
                'directory' => $directory,
                'name' => 'Test plugin',
                'version' => '1.0',
                'state' => Plugin::NOTACTIVATED,
            ];
            $setup_informations = [
                'name' => 'Test plugin',
                'version' => '1.0',
            ];
            $expected_data = $initial_data;

            $this->doTestCheckPluginState(
                initial_data: $initial_data,
                setup_informations: $setup_informations,
                expected_data: $expected_data,
                plugin_directory: $directory
            );
        }

        public function testGetAvailablePluginsLanguages(): void
        {
            $plugin = 'tester';
            $availableLanguages = Plugin::getAvailableLanguages($plugin);
            $this->assertArraysEqualRecursive(['en_GB', 'fr_FR'], $availableLanguages);
        }

        public function testLoadPluginLocales(): void
        {
            global $TRANSLATE;

            $plugin = 'tester';
            $string = 'my plugin translation';

            $translation = $TRANSLATE->translate($string, $plugin, 'fr_FR');
            $this->assertEquals($string, $translation); // Translation not here

            Plugin::loadAllLang($plugin);
            $translation = $TRANSLATE->translate($string, $plugin, 'fr_FR');
            $this->assertEquals('ma traduction de plugin', $translation);
        }

        /**
         * Test state checking on a valid directory corresponding to a known inactive plugin with no modifications
         * but not validating config.
         * Should results in changing plugin state to "TOBECONFIGURED".
         */
        #[RunInSeparateProcess]
        public function testCheckPluginStateForInactiveAndNotUpdatedPluginNotValidatingConfig()
        {
            $initial_data = [
                'directory' => $this->test_plugin_directory,
                'name' => 'Test plugin',
                'version' => '1.0',
                'state' => Plugin::NOTACTIVATED,
            ];
            $setup_informations = [
                'name' => 'Test plugin',
                'version' => '1.0',
            ];
            $expected_data = array_merge(
                $initial_data,
                [
                    'state' => Plugin::TOBECONFIGURED,
                ]
            );

            self::$plugin_test_check_config = false;

            $this->doTestCheckPluginState(
                $initial_data,
                $setup_informations,
                $expected_data,
                'Plugin "' . $this->test_plugin_directory . '" must be configured.'
            );
        }

        /**
         * Test state checking on a valid directory corresponding to a known active plugin with no modifications
         * but not matching versions.
         * Should results in changing plugin state to "NOTACTIVATED".
         */
        public function testCheckPluginStateForActiveAndNotUpdatedPluginNotMatchingVersions()
        {
            $directory = $this->getRandomPluginName();
            $initial_data = [
                'directory' => $directory,
                'name' => 'Test plugin',
                'version' => '1.0',
                'state' => Plugin::ACTIVATED,
            ];
            $setup_informations = [
                'name' => 'Test plugin',
                'version' => '1.0',
                'requirements' => [
                    'glpi' => [
                        'min' => '15.0',
                    ],
                ],
            ];
            $expected_data = array_merge(
                $initial_data,
                [
                    'state' => Plugin::NOTACTIVATED,
                ]
            );

            $this->doTestCheckPluginState(
                initial_data: $initial_data,
                setup_informations: $setup_informations,
                expected_data: $expected_data,
                expected_warning: 'Plugin "' . $directory . '" prerequisites are not matched. It has been deactivated.',
                plugin_directory: $directory
            );

            // check also Plugin::isUpdatable method
            $plugin_inst = $this->getPluginMock();
            $this->assertFalse($plugin_inst->isUpdatable($directory));
        }

        /**
         * Test state checking on a valid directory corresponding to a known active plugin with no modifications
         * but not matching prerequisites.
         * Should results in changing plugin state to "NOTACTIVATED".
         */
        #[RunInSeparateProcess]
        public function testCheckPluginStateForActiveAndNotUpdatedPluginNotMatchingPrerequisites()
        {
            $initial_data = [
                'directory' => $this->test_plugin_directory,
                'name' => 'Test plugin',
                'version' => '1.0',
                'state' => Plugin::ACTIVATED,
            ];
            $setup_informations = [
                'name' => 'Test plugin',
                'version' => '1.0',
            ];
            $expected_data = array_merge(
                $initial_data,
                [
                    'state' => Plugin::NOTACTIVATED,
                ]
            );

            self::$plugin_test_check_prerequisites = false;

            $this->doTestCheckPluginState(
                $initial_data,
                $setup_informations,
                $expected_data,
                'Plugin "' . $this->test_plugin_directory . '" prerequisites are not matched. It has been deactivated.'
            );
        }

        /**
         * Test state checking on a valid directory corresponding to a known active plugin with no modifications
         * but not validating config.
         * Should results in changing plugin state to "TOBECONFIGURED".
         */
        #[RunInSeparateProcess]
        public function testCheckPluginStateForActiveAndNotUpdatedPluginNotValidatingConfig()
        {
            $initial_data = [
                'directory' => $this->test_plugin_directory,
                'name' => 'Test plugin',
                'version' => '1.0',
                'state' => Plugin::ACTIVATED,
            ];
            $setup_informations = [
                'name' => 'Test plugin',
                'version' => '1.0',
            ];
            $expected_data = array_merge(
                $initial_data,
                [
                    'state' => Plugin::TOBECONFIGURED,
                ]
            );

            self::$plugin_test_check_config = false;

            $this->doTestCheckPluginState(
                $initial_data,
                $setup_informations,
                $expected_data,
                'Plugin "' . $this->test_plugin_directory . '" must be configured.'
            );
        }

        /**
         * Test state checking on a valid directory corresponding to a known active plugin with no modifications,
         * matching prerequisites and validating config.
         * Should results in no changes.
         */
        #[RunInSeparateProcess]
        public function testCheckPluginStateForActiveAndNotUpdatedPluginMatchingPrerequisitesAndConfig()
        {
            $initial_data = [
                'directory' => $this->test_plugin_directory,
                'name' => 'Test plugin',
                'version' => '1.0',
                'state' => Plugin::ACTIVATED,
            ];
            $setup_informations = [
                'name' => 'Test plugin',
                'version' => '1.0',
            ];
            $expected_data = $initial_data;

            self::$plugin_test_check_prerequisites = true;
            self::$plugin_test_check_config = true;

            $this->doTestCheckPluginState(
                $initial_data,
                $setup_informations,
                $expected_data
            );
        }

        /**
         * Test state checking on a valid directory corresponding to a known active plugin with no modifications
         * having nor check_prerequisites nor check_config function.
         * Should results in no changes.
         */
        public function testCheckPluginStateForActiveAndNotUpdatedPluginHavingNoCheckFunctions()
        {
            $directory = $this->getRandomPluginName();
            $initial_data = [
                'directory' => $directory,
                'name' => 'Test plugin',
                'version' => '1.0',
                'state' => Plugin::ACTIVATED,
            ];
            $setup_informations = [
                'name' => 'Test plugin',
                'version' => '1.0',
            ];
            $expected_data = $initial_data;

            $this->doTestCheckPluginState(
                initial_data: $initial_data,
                setup_informations: $setup_informations,
                expected_data: $expected_data,
                plugin_directory: $directory
            );

            // check also Plugin::isActivated method
            // Plugins are not initialized, so the setup file is tried to be loaded which doesn't exist. Therefore, the plugin is not considered as activated.
            $plugin_inst = $this->getPluginMock();
            $this->assertFalse($plugin_inst->isActivated($directory));
        }

        public function testGetPluginOptionsWithExpectedResult()
        {
            $key = $this->test_plugin_directory;
            $plugin_path = $this->getTestPluginPath($key);

            $this->assertTrue(mkdir($plugin_path, 0o700, true));
            $this->assertNotFalse(
                file_put_contents(
                    implode(DIRECTORY_SEPARATOR, [$plugin_path, 'setup.php']),
                    <<<PHP
<?php
function plugin_version_{$key}() {
    return [
        'name'    => 'Test plugin',
        'version' => '1.0',
    ];
}
function plugin_{$key}_options() {
    return [
        'autoinstall_disabled' => true,
        'another_option'       => 'abc',
    ];
}
PHP
                )
            );

            $plugin = $this->getPluginMock();
            $plugin_id = $plugin->add(
                [
                    'directory' => $key,
                    'name' => 'Test plugin',
                    'version' => '1.0',
                    'state' => Plugin::ACTIVATED,
                ]
            );
            $this->assertGreaterThan(0, (int) $plugin_id);

            $this->assertEquals(
                [
                    'autoinstall_disabled' => true,
                    'another_option' => 'abc',
                ],
                $plugin->getPluginOptions($key)
            );
        }

        public function testGetPluginOptionsWithoutDeclaredFunction()
        {
            $key = $this->test_plugin_directory;
            $plugin_path = $this->getTestPluginPath($key);

            $this->assertTrue(mkdir($plugin_path, 0o700, true));
            $this->assertNotFalse(
                file_put_contents(
                    implode(DIRECTORY_SEPARATOR, [$plugin_path, 'setup.php']),
                    <<<PHP
<?php
function plugin_version_{$key}() {
    return [
        'name'    => 'Test plugin',
        'version' => '1.0',
    ];
}
PHP
                )
            );

            $plugin = new Plugin();
            $plugin_id = $plugin->add(
                [
                    'directory' => $key,
                    'name' => 'Test plugin',
                    'version' => '1.0',
                    'state' => Plugin::ACTIVATED,
                ]
            );
            $this->assertGreaterThan(0, (int) $plugin_id);
            $this->assertEmpty($plugin->getPluginOptions($key));
        }

        public function testGetPluginOptionsWithUnexpectedResult()
        {
            $directory = $this->getRandomPluginName();
            $plugin_path = $this->getTestPluginPath($directory);

            $this->assertTrue(mkdir($plugin_path, 0o700, true));
            $this->assertNotFalse(
                file_put_contents(
                    implode(DIRECTORY_SEPARATOR, [$plugin_path, 'setup.php']),
                    <<<PHP
<?php
function plugin_version_{$directory}() {
    return [
        'name'    => 'Test plugin',
        'version' => '1.0',
    ];
}
function plugin_{$directory}_options() {
    return 'malformed result';
}
PHP
                )
            );

            $plugin = $this->getPluginMock();
            $plugin_id = $plugin->add(
                [
                    'directory' => $directory,
                    'name' => 'Test plugin',
                    'version' => '1.0',
                    'state' => Plugin::ACTIVATED,
                ]
            );
            $this->assertGreaterThan(0, (int) $plugin_id);

            $result = null;
            $errors = [];

            set_error_handler(static function ($code, $message) use (&$errors) {
                $errors[] = new Error($message, $code);
            }, E_USER_WARNING);
            $result = $plugin->getPluginOptions($directory);
            restore_error_handler();
            $this->assertCount(1, $errors);
            $this->assertEquals(E_USER_WARNING, $errors[0]->getCode());
            $this->assertEquals(
                sprintf('Invalid "options" key provided by plugin `plugin_%s_options()` method.', $directory),
                $errors[0]->getMessage()
            );

            $this->assertEmpty($result);
        }

        public function testGetPluginOptionsOnUnexistingPlugin()
        {
            $plugin = new Plugin();
            $this->assertEmpty($plugin->getPluginOptions('thisplugindoesnotexists'));
        }

        protected static function pluginDirectoryProvider(): iterable
        {
            yield [
                'directory' => 'MyAwesomePlugin',
                'is_valid' => true,
            ];

            yield [
                'directory' => 'My4wes0mePlugin',
                'is_valid' => true,
            ];

            yield [
                'directory' => '',
                'is_valid' => false,
            ];

            yield [
                'directory' => 'My-Plugin', // - is not valid
                'is_valid' => false,
            ];

            yield [
                'directory' => 'мійплагін', // only latin chars are accepted
                'is_valid' => false,
            ];

            yield [
                'directory' => '../../anotherapp',
                'is_valid' => false,
            ];
        }

        public static function inputProvider(): iterable
        {
            foreach (self::pluginDirectoryProvider() as $specs) {
                $case = [
                    'input' => [
                        'directory' => $specs['directory'],
                    ],
                ];
                if ($specs['is_valid']) {
                    $case['result'] = $case['input'];
                } else {
                    $case['result'] = false;
                    $case['messages'] = ['Invalid plugin directory'];
                }

                yield $case;
            }
        }

        public static function addInputProvider(): iterable
        {
            yield from self::inputProvider();

            yield [
                'input' => [
                ],
                'result' => false,
                'messages' => [
                    'Invalid plugin directory',
                ],
            ];
        }

        #[DataProvider('addInputProvider')]
        public function testPrepareInputForAdd(array $input, /* array|false */ $result, array $messages = []): void
        {
            $plugin = new Plugin();
            $this->assertEquals($result, $plugin->prepareInputForAdd($input));

            if (count($messages) > 0) {
                $this->hasSessionMessages(ERROR, $messages);
            }
        }

        #[DataProvider('inputProvider')]
        public function testPrepareInputForUpdate(array $input, /* array|false */ $result, array $messages = []): void
        {
            $plugin = new Plugin();
            $this->assertEquals($result, $plugin->prepareInputForAdd($input));

            if (count($messages) > 0) {
                $this->hasSessionMessages(ERROR, $messages);
            }
        }

        /**
         * Test that state checking on a plugin directory.
         *
         * /!\ Each iteration on this method has to be done on a different test method, unless you change
         * the plugin directory on each time. Not doing this will prevent updating the `init` function of
         * the plugin on each test.
         *
         * @param array|null $initial_data Initial data in DB, null for none.
         * @param array|null $setup_informations Information hosted by setup file, null for none.
         * @param array|null $expected_data Expected data in DB, null for none.
         * @param string|null $expected_warning Expected warning message, null for none.
         *
         * @return void
         */
        private function doTestCheckPluginState($initial_data, $setup_informations, $expected_data, $expected_warning = null, $plugin_directory = null)
        {
            $plugin_directory ??= $this->test_plugin_directory;
            $test_plugin_path = $this->getTestPluginPath($plugin_directory);
            $plugin = $this->getPluginMock();

            // Fail if plugin already exists in DB or filesystem, as this is not expected
            $this->assertFalse($plugin->getFromDBByCrit(['directory' => $plugin_directory]));
            $this->assertFileDoesNotExist($test_plugin_path);

            // Create initial state of plugin
            if (null !== $initial_data) {
                $plugin_id = $plugin->add($initial_data);
                $this->assertGreaterThan(0, (int) $plugin_id);
            }

            // Create test plugin files
            $this->createTestPluginFiles(
                withsetup: null !== $setup_informations,
                informations: $setup_informations ?? [],
                directory: $plugin_directory
            );

            // Check state
            if (null !== $expected_warning) {
                $errors = [];
                // PHPUnit won't let us expect errors so we need our own handler
                set_error_handler(static function ($errno, $errstr) use (&$errors) {
                    $errors[] = $errstr;
                }, E_USER_WARNING);

                $plugin->checkPluginState($plugin_directory);
                restore_error_handler();
                $this->assertCount(1, $errors);
                $this->assertEquals($expected_warning, $errors[0]);
            } else {
                $plugin->checkPluginState($plugin_directory, true);
            }

            // Assert that data in DB matches expected
            if (null !== $expected_data) {
                $this->assertTrue($plugin->getFromDBByCrit(['directory' => $plugin_directory]));

                $this->assertEquals($expected_data['directory'], $plugin->fields['directory']);
                $this->assertEquals($expected_data['name'], $plugin->fields['name']);
                $this->assertEquals($expected_data['version'], $plugin->fields['version']);
                $this->assertEquals($expected_data['state'], (int) $plugin->fields['state']);
            } else {
                $this->assertFalse($plugin->getFromDBByCrit(['directory' => $plugin_directory]));
            }
        }

        /**
         * Create test plugin files.
         *
         * @param bool $withsetup Include setup file ?
         * @param array $informations Information to put in setup files.
         * @param null|string $directory Directory where to create files, null to use default location.
         *
         * @return void
         */
        private function createTestPluginFiles($withsetup = true, array $informations = [], $directory = null)
        {
            $directory ??= $this->test_plugin_directory;
            $plugin_path = $this->getTestPluginPath($directory);

            $this->assertTrue(mkdir($plugin_path, 0o700, true));

            if ($withsetup) {
                $informations_str = var_export($informations, true);

                $this->assertNotFalse(
                    file_put_contents(
                        implode(DIRECTORY_SEPARATOR, [$plugin_path, 'setup.php']),
                        <<<PHP
<?php
function plugin_version_{$directory}() {
   return {$informations_str};
}
PHP
                    )
                );
            }
        }

        /**
         * A plugin present in several plugins directories must be booted only once, from the first directory
         * where it is found.
         */
        #[RunInSeparateProcess]
        public function testBootPluginsBootsPluginOnlyOnceWhenFoundInSeveralDirectories(): void
        {
            $directory = $this->getRandomPluginName();

            vfsStream::setup('glpi', null, [
                'marketplace' => [
                    $directory => ['setup.php' => '<?php'],
                ],
                'plugins' => [
                    $directory => ['setup.php' => '<?php'],
                ],
            ]);

            $this->createItem(Plugin::class, [
                'directory' => $directory,
                'name'      => 'Test plugin',
                'version'   => '1.0',
                'state'     => Plugin::ACTIVATED,
            ]);

            $plugin = new class extends Plugin {
                protected static function getPluginDirectories(): array
                {
                    return [
                        vfsStream::url('glpi/marketplace'),
                        vfsStream::url('glpi/plugins'),
                        // keep real directories, to not deactivate the `tester` plugin
                        ...GLPI_PLUGINS_DIRECTORIES,
                    ];
                }
            };

            $plugin->bootPlugins();

            $activated_plugins = Plugin::getPlugins();
            $this->assertCount(1, array_keys($activated_plugins, $directory, true));
            $this->assertSame(array_values(array_unique($activated_plugins)), array_values($activated_plugins));
        }

        /**
         * Returns a real temporary plugins directory (`marketplace` or `plugins`) used by removal tests.
         */
        private function getRemovalPluginsDirectory(string $name): string
        {
            if ($this->removal_root === null) {
                $this->removal_root = GLPI_TMP_DIR . '/plugin_remove_' . bin2hex(random_bytes(8));
                $this->assertTrue(mkdir($this->removal_root . '/marketplace', 0o700, true));
                $this->assertTrue(mkdir($this->removal_root . '/plugins', 0o700, true));
                $this->assertTrue(mkdir($this->removal_root . '/outside', 0o700, true));
            }

            return $this->removal_root . '/' . $name;
        }

        /**
         * Returns a `Plugin` instance that uses the temporary `marketplace` and `plugins` directories.
         *
         * @param Filesystem|null $filesystem     Filesystem used by the removal
         * @param bool            $refuse_delete  Make the deletion of the database entry fail
         */
        private function getPluginForRemoval(?Filesystem $filesystem = null, bool $refuse_delete = false): Plugin
        {
            $plugin = new class extends Plugin {
                /** @var string[] */
                public static array $directories = [];
                public static string $marketplace_directory = '';
                public static ?Filesystem $filesystem = null;
                public static bool $refuse_delete = false;
                public static ?Closure $on_get_php_dir = null;

                protected static function getPluginDirectories(): array
                {
                    return static::$directories;
                }

                public static function getPhpDir(string $plugin_key = "", $full = true)
                {
                    if (static::$on_get_php_dir !== null) {
                        (static::$on_get_php_dir)();
                    }
                    return parent::getPhpDir($plugin_key, $full);
                }

                protected static function getMarketplaceDirectory(): string
                {
                    return static::$marketplace_directory;
                }

                protected function getFilesystem(): Filesystem
                {
                    return static::$filesystem ?? parent::getFilesystem();
                }

                public function pre_deleteItem()
                {
                    return !static::$refuse_delete && parent::pre_deleteItem();
                }
            };
            $plugin::$directories = [
                $this->getRemovalPluginsDirectory('marketplace'),
                $this->getRemovalPluginsDirectory('plugins'),
            ];
            $plugin::$marketplace_directory = $this->getRemovalPluginsDirectory('marketplace');
            $plugin::$filesystem = $filesystem;
            $plugin::$refuse_delete = $refuse_delete;
            $plugin::$on_get_php_dir = null;

            return $plugin;
        }

        /**
         * Creates the plugin files in the given temporary plugins directory and returns the plugin path.
         */
        private function createRemovablePluginFiles(string $plugins_directory, string $key, array $information = []): string
        {
            $plugin_path = $this->getRemovalPluginsDirectory($plugins_directory) . '/' . $key;
            $information += ['name' => 'Plugin ' . $key, 'version' => '1.0.0'];
            $information_str = var_export($information, true);

            $this->assertTrue(mkdir($plugin_path . '/src', 0o700, true));
            $this->assertNotFalse(file_put_contents(
                $plugin_path . '/setup.php',
                <<<PHP
<?php
function plugin_version_{$key}() {
   return {$information_str};
}
PHP
            ));
            $this->assertNotFalse(file_put_contents($plugin_path . '/src/Foo.php', '<?php'));

            return $plugin_path;
        }

        /**
         * Creates the plugin files and its `glpi_plugins` row, returns the row ID.
         */
        private function createRemovablePlugin(string $plugins_directory, string $key, int $state = Plugin::NOTINSTALLED, array $information = []): int
        {
            $this->createRemovablePluginFiles($plugins_directory, $key, $information);

            return $this->createItem(Plugin::class, [
                'directory' => $key,
                'name'      => 'Plugin ' . $key,
                'version'   => '1.0.0',
                'state'     => $state,
            ])->getID();
        }

        private function assertRemovalRefused(Plugin $plugin, int $id, string $key, string $plugin_path): void
        {
            $blockers = $plugin->getRemovalBlockers($key, true);
            $this->assertNotEmpty($blockers);

            $this->assertFalse($plugin->remove($id));
            $this->hasSessionMessages(ERROR, array_map(htmlescape(...), $blockers));

            $this->assertTrue(file_exists($plugin_path . '/setup.php'));
            $this->assertTrue(file_exists($plugin_path . '/src/Foo.php'));
            $this->assertSame(1, countElementsInTable(Plugin::getTable(), ['id' => $id]));
        }

        public static function removablePluginProvider(): iterable
        {
            foreach ([Plugin::ANEW, Plugin::NOTINSTALLED] as $state) {
                yield "state {$state}" => [$state];
            }
        }

        #[DataProvider('removablePluginProvider')]
        public function testRemove(int $state): void
        {
            global $PLUGIN_HOOKS;

            $key = $this->getRandomPluginName();
            $id = $this->createRemovablePlugin('marketplace', $key, $state);
            $plugin = $this->getPluginForRemoval();

            $this->assertTrue($plugin->canBeRemoved($key));
            $this->assertSame([], $plugin->getRemovalBlockers($key, true));

            $hook_calls = [];
            $hooks_backup = $PLUGIN_HOOKS[Hooks::POST_PLUGIN_REMOVE] ?? null;
            $PLUGIN_HOOKS[Hooks::POST_PLUGIN_REMOVE]['tester'] = static function ($param) use (&$hook_calls) {
                $hook_calls[] = $param;
            };

            try {
                $this->assertTrue($plugin->remove($id));
            } finally {
                if ($hooks_backup === null) {
                    unset($PLUGIN_HOOKS[Hooks::POST_PLUGIN_REMOVE]);
                } else {
                    $PLUGIN_HOOKS[Hooks::POST_PLUGIN_REMOVE] = $hooks_backup;
                }
            }

            $base_dir = $this->getRemovalPluginsDirectory('marketplace');
            $this->assertDirectoryDoesNotExist($base_dir . '/' . $key);
            $this->assertSame([], array_values(array_diff(scandir($base_dir), ['.', '..'])), 'No leftover must remain after a successful removal.');
            $this->assertSame(0, countElementsInTable(Plugin::getTable(), ['id' => $id]));
            $this->assertSame([$key], $hook_calls);
            $this->assertSame(1, countElementsInTable('glpi_events', [
                'type'    => Plugin::class,
                'service' => 'setup',
                'message' => ['LIKE', '%' . $key . '%'],
            ]));
        }

        /**
         * A partially deleted tree is not restored, as a surviving `setup.php` would be loaded with missing files.
         */
        public function testRemoveKeepsRowAndHiddenDirectoryWhenDeletionFails(): void
        {
            global $PLUGIN_HOOKS;

            $key = $this->getRandomPluginName();
            $id = $this->createRemovablePlugin('marketplace', $key);
            $base_dir = $this->getRemovalPluginsDirectory('marketplace');
            $plugin = $this->getPluginForRemoval(new class extends Filesystem {
                public function remove(string|iterable $files): void
                {
                    throw new IOException('Simulated failure');
                }
            });

            $hook_calls = [];
            $hooks_backup = $PLUGIN_HOOKS[Hooks::POST_PLUGIN_REMOVE] ?? null;
            $PLUGIN_HOOKS[Hooks::POST_PLUGIN_REMOVE]['tester'] = static function ($param) use (&$hook_calls) {
                $hook_calls[] = $param;
            };

            try {
                $this->assertFalse($plugin->remove($id));
            } finally {
                if ($hooks_backup === null) {
                    unset($PLUGIN_HOOKS[Hooks::POST_PLUGIN_REMOVE]);
                } else {
                    $PLUGIN_HOOKS[Hooks::POST_PLUGIN_REMOVE] = $hooks_backup;
                }
            }

            $this->assertDirectoryDoesNotExist($base_dir . '/' . $key);
            $leftovers = glob($base_dir . '/.' . $key . '.removing-*');
            $this->assertCount(1, $leftovers);
            $this->assertFileExists($leftovers[0] . '/setup.php');
            $this->assertSame(1, countElementsInTable(Plugin::getTable(), ['id' => $id]));
            $this->assertSame([], $hook_calls);
            $this->hasPhpLogRecordThatContains('Simulated failure', LogLevel::WARNING);
            $this->hasSessionMessages(ERROR, [
                htmlescape(sprintf('Unable to delete the files of the "%1$s" plugin, the remaining files are in the "%2$s" directory.', $key, $leftovers[0])),
            ]);
        }

        public function testRemoveReportsFailureWhenDatabaseDeletionFails(): void
        {
            global $PLUGIN_HOOKS;

            $key = $this->getRandomPluginName();
            $id = $this->createRemovablePlugin('marketplace', $key);
            $base_dir = $this->getRemovalPluginsDirectory('marketplace');
            $plugin = $this->getPluginForRemoval(refuse_delete: true);

            $hook_calls = [];
            $hooks_backup = $PLUGIN_HOOKS[Hooks::POST_PLUGIN_REMOVE] ?? null;
            $PLUGIN_HOOKS[Hooks::POST_PLUGIN_REMOVE]['tester'] = static function ($param) use (&$hook_calls) {
                $hook_calls[] = $param;
            };

            try {
                $this->assertFalse($plugin->remove($id));
            } finally {
                if ($hooks_backup === null) {
                    unset($PLUGIN_HOOKS[Hooks::POST_PLUGIN_REMOVE]);
                } else {
                    $PLUGIN_HOOKS[Hooks::POST_PLUGIN_REMOVE] = $hooks_backup;
                }
            }

            $this->assertDirectoryDoesNotExist($base_dir . '/' . $key);
            $this->assertSame(1, countElementsInTable(Plugin::getTable(), ['id' => $id]));
            $this->assertSame([], $hook_calls);
            $this->hasSessionMessages(ERROR, [
                htmlescape(sprintf('The files of the "%s" plugin have been deleted, but its database entry could not be removed; use the "Clean" action.', $key)),
            ]);
        }

        /**
         * The remaining copy keeps the plugin loadable, so the Clean action is not available.
         */
        public function testRemoveDoesNotSuggestCleanWhenAnotherCopyRemains(): void
        {
            $key = $this->getRandomPluginName();
            $id = $this->createRemovablePlugin('marketplace', $key);
            $other_copy = $this->createRemovablePluginFiles('plugins', $key);
            $plugin = $this->getPluginForRemoval(refuse_delete: true);

            $this->assertFalse($plugin->remove($id));

            $this->assertFileExists($other_copy . '/setup.php');
            $this->assertSame(1, countElementsInTable(Plugin::getTable(), ['id' => $id]));
            $this->hasSessionMessages(ERROR, [
                htmlescape(sprintf('The files of the "%s" plugin have been deleted, but its database entry could not be removed.', $key)),
            ]);
        }

        /**
         * The checked copy disappearing after the checks must not lead to the removal of another, unchecked, copy.
         */
        public function testRemoveDoesNotRemoveUncheckedCopy(): void
        {
            $key = $this->getRandomPluginName();
            $id = $this->createRemovablePlugin('marketplace', $key);
            $checked_copy = $this->getRemovalPluginsDirectory('marketplace') . '/' . $key;
            $other_copy = $this->createRemovablePluginFiles('plugins', $key);
            $plugin = $this->getPluginForRemoval();

            $calls = 0;
            $plugin::$on_get_php_dir = static function () use (&$calls, $checked_copy) {
                if (++$calls === 2) {
                    (new Filesystem())->remove($checked_copy);
                }
            };

            $this->assertFalse($plugin->remove($id));
            $this->hasPhpLogRecordThatContains('No such file or directory', LogLevel::WARNING);
            $this->hasSessionMessages(ERROR, [
                htmlescape(sprintf('Unable to remove the "%s" plugin directory.', $checked_copy)),
            ]);

            $this->assertFileExists($other_copy . '/setup.php');
            $this->assertFileExists($other_copy . '/src/Foo.php');
            $this->assertSame(1, countElementsInTable(Plugin::getTable(), ['id' => $id]));
        }

        public static function installedStateProvider(): iterable
        {
            yield 'ACTIVATED' => [Plugin::ACTIVATED];
            yield 'TOBECONFIGURED' => [Plugin::TOBECONFIGURED];
            yield 'NOTACTIVATED' => [Plugin::NOTACTIVATED];
            yield 'NOTUPDATED' => [Plugin::NOTUPDATED];
            yield 'TOBECLEANED' => [Plugin::TOBECLEANED];
        }

        /**
         * Plugins outside `GLPI_MARKETPLACE_DIR` are managed by deployment or packaging.
         */
        public function testRemoveRefusesPluginOutsideMarketplaceDirectory(): void
        {
            $key = $this->getRandomPluginName();
            $id = $this->createRemovablePlugin('plugins', $key);
            $plugin_path = $this->getRemovalPluginsDirectory('plugins') . '/' . $key;
            $plugin = $this->getPluginForRemoval();

            $this->assertFalse($plugin->canBeRemoved($key));
            $this->assertSame(
                [sprintf('"%s" is not located in the marketplace directory.', $plugin_path)],
                $plugin->getRemovalBlockers($key, true)
            );
            $this->assertRemovalRefused($plugin, $id, $key, $plugin_path);
        }

        /**
         * R1: only `ANEW`, `NOTINSTALLED` and `REPLACED` plugins can be removed.
         */
        #[DataProvider('installedStateProvider')]
        public function testRemoveRefusesPluginInState(int $state): void
        {
            $key = $this->getRandomPluginName();
            $id = $this->createRemovablePlugin('marketplace', $key, $state);
            $plugin = $this->getPluginForRemoval();

            $this->assertFalse($plugin->canBeRemoved($key));
            $this->assertCount(1, $plugin->getRemovalBlockers($key, true));
            $this->assertRemovalRefused($plugin, $id, $key, $this->getRemovalPluginsDirectory('marketplace') . '/' . $key);
        }

        /**
         * R1: a `REPLACED` plugin can be removed, the replacing plugin is left untouched.
         */
        public function testRemoveReplacedPlugin(): void
        {
            $old_key = $this->getRandomPluginName();
            $new_key = $this->getRandomPluginName();
            $old_id = $this->createRemovablePlugin('marketplace', $old_key, Plugin::REPLACED);
            $new_id = $this->createRemovablePlugin('marketplace', $new_key, Plugin::NOTINSTALLED, ['oldname' => $old_key]);
            $plugin = $this->getPluginForRemoval();

            $this->assertTrue($plugin->canBeRemoved($old_key));
            $this->assertTrue($plugin->remove($old_id));

            $base_dir = $this->getRemovalPluginsDirectory('marketplace');
            $this->assertDirectoryDoesNotExist($base_dir . '/' . $old_key);
            $this->assertSame(0, countElementsInTable(Plugin::getTable(), ['id' => $old_id]));
            $this->assertFileExists($base_dir . '/' . $new_key . '/setup.php');
            $this->assertSame(1, countElementsInTable(Plugin::getTable(), ['id' => $new_id]));
        }

        /**
         * R2: an invalid plugin key must never be resolved to a path.
         */
        public function testRemoveRefusesInvalidKey(): void
        {
            global $DB;

            $key = '../files';
            // `prepareInputForAdd()` rejects invalid keys, the row is inserted directly to simulate a corrupted DB.
            $this->assertTrue($DB->insert(Plugin::getTable(), [
                'directory' => $key,
                'name'      => 'Invalid',
                'version'   => '1.0.0',
                'state'     => Plugin::NOTINSTALLED,
            ]));
            $id = $DB->insertId();
            $plugin = $this->getPluginForRemoval();

            $this->assertFalse($plugin->canBeRemoved($key));
            $this->assertCount(1, $plugin->getRemovalBlockers($key, true));
            $this->assertFalse($plugin->remove($id));
            $this->hasSessionMessages(ERROR, array_map(htmlescape(...), $plugin->getRemovalBlockers($key, true)));
            $this->assertDirectoryExists(GLPI_VAR_DIR);
            $this->assertSame(1, countElementsInTable(Plugin::getTable(), ['id' => $id]));
        }

        /**
         * R3 and R4: a plugin folder that is a symlink pointing outside the plugins directories is refused,
         * and the link target is left untouched.
         */
        public function testRemoveRefusesSymlinkPointingOutsidePluginsDirectories(): void
        {
            $key = $this->getRandomPluginName();
            $target = $this->createRemovablePluginFiles('outside', $key);
            $link = $this->getRemovalPluginsDirectory('plugins') . '/' . $key;
            $this->assertTrue(symlink($target, $link));
            $id = $this->createItem(Plugin::class, [
                'directory' => $key,
                'name'      => 'Plugin ' . $key,
                'version'   => '1.0.0',
                'state'     => Plugin::NOTINSTALLED,
            ])->getID();
            $plugin = $this->getPluginForRemoval();

            $this->assertFalse($plugin->canBeRemoved($key));
            $this->assertRemovalRefused($plugin, $id, $key, $target);
            $this->assertTrue(is_link($link));
        }

        /**
         * R4: a plugin folder that is a symlink is refused, even when it points inside a plugins directory.
         */
        public function testRemoveRefusesSymlinkedPluginFolder(): void
        {
            $key = $this->getRandomPluginName();
            $target = $this->createRemovablePluginFiles('plugins', $key);
            $link = $this->getRemovalPluginsDirectory('marketplace') . '/' . $key;
            $this->assertTrue(symlink($target, $link));
            $id = $this->createItem(Plugin::class, [
                'directory' => $key,
                'name'      => 'Plugin ' . $key,
                'version'   => '1.0.0',
                'state'     => Plugin::NOTINSTALLED,
            ])->getID();
            $plugin = $this->getPluginForRemoval();

            $this->assertFalse($plugin->canBeRemoved($key));
            $this->assertCount(1, $plugin->getRemovalBlockers($key, true));
            $this->assertRemovalRefused($plugin, $id, $key, $target);
            $this->assertTrue(is_link($link));
        }

        public static function vcsDirectoryProvider(): iterable
        {
            yield '.git' => ['.git'];
            yield '.hg' => ['.hg'];
            yield '.svn' => ['.svn'];
        }

        /**
         * R5: a VCS checkout is refused.
         */
        #[DataProvider('vcsDirectoryProvider')]
        public function testRemoveRefusesVcsCheckout(string $vcs_directory): void
        {
            $key = $this->getRandomPluginName();
            $id = $this->createRemovablePlugin('marketplace', $key);
            $plugin_path = $this->getRemovalPluginsDirectory('marketplace') . '/' . $key;
            $this->assertTrue(mkdir($plugin_path . '/' . $vcs_directory));
            $plugin = $this->getPluginForRemoval();

            $this->assertFalse($plugin->canBeRemoved($key));
            $this->assertCount(1, $plugin->getRemovalBlockers($key, true));
            $this->assertRemovalRefused($plugin, $id, $key, $plugin_path);
            $this->assertDirectoryExists($plugin_path . '/' . $vcs_directory);
        }

        /**
         * R6: a non writable parent directory is detected by the shallow check.
         */
        public function testRemoveRefusesNotWritableParentDirectory(): void
        {
            if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                $this->markTestSkipped('Write permissions are not enforced for root.');
            }

            $key = $this->getRandomPluginName();
            $id = $this->createRemovablePlugin('marketplace', $key);
            $base_dir = $this->getRemovalPluginsDirectory('marketplace');
            $this->assertTrue(chmod($base_dir, 0o500));
            $plugin = $this->getPluginForRemoval();

            $this->assertFalse($plugin->canBeRemoved($key));
            $this->assertCount(1, $plugin->getRemovalBlockers($key, true));
            $this->assertRemovalRefused($plugin, $id, $key, $base_dir . '/' . $key);
        }

        /**
         * R6: a non writable nested directory is only detected by the deep check, which runs on removal.
         */
        public function testRemoveRefusesNotWritableNestedDirectory(): void
        {
            if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                $this->markTestSkipped('Write permissions are not enforced for root.');
            }

            $key = $this->getRandomPluginName();
            $id = $this->createRemovablePlugin('marketplace', $key);
            $plugin_path = $this->getRemovalPluginsDirectory('marketplace') . '/' . $key;
            $this->assertTrue(chmod($plugin_path . '/src', 0o500));
            $plugin = $this->getPluginForRemoval();

            $this->assertTrue($plugin->canBeRemoved($key));
            $blockers = $plugin->getRemovalBlockers($key, true);
            $this->assertCount(1, $blockers);
            $this->assertStringContainsString($plugin_path . '/src', $blockers[0]);
            $this->assertRemovalRefused($plugin, $id, $key, $plugin_path);
        }

        /**
         * R7: removal is refused while plugins execution is suspended.
         */
        public function testRemoveRefusedWhenPluginsExecutionIsSuspended(): void
        {
            $key = $this->getRandomPluginName();
            $id = $this->createRemovablePlugin('marketplace', $key);
            $plugin = $this->getPluginForRemoval();

            $plugin->suspendAllPluginsExecution();
            try {
                $this->assertFalse($plugin->canBeRemoved($key));
                $this->assertSame(
                    ['Plugins execution is suspended. Resume it before removing a plugin.'],
                    $plugin->getRemovalBlockers($key, true)
                );
                $this->assertRemovalRefused($plugin, $id, $key, $this->getRemovalPluginsDirectory('marketplace') . '/' . $key);
            } finally {
                $plugin->resumeAllPluginsExecution();
            }
        }

        /**
         * Only the copy loaded by GLPI is removed, the copy found in a lower priority plugins directory is kept
         * and is listed as not installed afterwards.
         */
        public function testRemoveOnlyRemovesLoadedCopy(): void
        {
            $key = $this->getRandomPluginName();
            $id = $this->createRemovablePlugin('marketplace', $key);
            $other_copy = $this->createRemovablePluginFiles('plugins', $key);
            $plugin = $this->getPluginForRemoval();

            $this->assertTrue($plugin->remove($id));

            $this->assertDirectoryDoesNotExist($this->getRemovalPluginsDirectory('marketplace') . '/' . $key);
            $this->assertFileExists($other_copy . '/setup.php');
            $this->assertSame(0, countElementsInTable(Plugin::getTable(), ['id' => $id]));

            $plugin->checkPluginState($key);
            $this->assertTrue($plugin->getFromDBbyDir($key));
            $this->assertSame(Plugin::NOTINSTALLED, (int) $plugin->fields['state']);
        }

        public static function actionsColumnProvider(): iterable
        {
            yield 'not installed' => [Plugin::NOTINSTALLED, [], true];
            yield 'installed' => [Plugin::NOTACTIVATED, [], false];
            yield 'not installed and incompatible' => [Plugin::NOTINSTALLED, ['requirements' => ['glpi' => ['min' => '99.0.0']]], true];
            yield 'installed and incompatible' => [Plugin::NOTACTIVATED, ['requirements' => ['glpi' => ['min' => '99.0.0']]], false];
        }

        /**
         * The actions column uses the real plugins directories, so the plugin is created in `GLPI_MARKETPLACE_DIR`.
         */
        #[DataProvider('actionsColumnProvider')]
        public function testActionsColumnRemoveButton(int $state, array $information, bool $expected): void
        {
            $key = 'removetest' . bin2hex(random_bytes(6));
            $information += ['name' => 'Plugin ' . $key, 'version' => '1.0.0'];
            $information_str = var_export($information, true);
            $plugin_path = GLPI_MARKETPLACE_DIR . '/' . $key;

            $filesystem = new Filesystem();
            $filesystem->dumpFile(
                $plugin_path . '/setup.php',
                <<<PHP
<?php
function plugin_version_{$key}() {
   return {$information_str};
}
function plugin_{$key}_install() {
   return true;
}
function plugin_{$key}_uninstall() {
   return true;
}
PHP
            );

            try {
                $id = $this->createItem(Plugin::class, [
                    'directory' => $key,
                    'name'      => 'Plugin ' . $key,
                    'version'   => '1.0.0',
                    'state'     => $state,
                ])->getID();

                $output = Plugin::getSpecificValueToDisplay('id', ['id' => $id]);
            } finally {
                $filesystem->remove($plugin_path);
            }

            if ($expected) {
                $this->assertStringContainsString('data-bs-target="#removeModal' . $key . '"', $output);
                $this->assertStringContainsString('&quot;action&quot;:&quot;remove&quot;', $output);
            } else {
                $this->assertStringNotContainsString('removeModal', $output);
            }
        }

        public function testGetRemovalConfirmationMessage(): void
        {
            $key = $this->getRandomPluginName();
            $this->createRemovablePlugin('marketplace', $key);
            $plugin = $this->getPluginForRemoval();

            $this->assertSame(
                sprintf('"Plugin %s" plugin will be permanently deleted from the server and the plugin will no longer be listed. This action cannot be undone.', $key),
                $plugin->getRemovalConfirmationMessage($key)
            );
        }

        public function testGetRemovalConfirmationMessageForReplacedPluginWithOtherCopy(): void
        {
            $old_key = $this->getRandomPluginName();
            $new_key = $this->getRandomPluginName();
            $this->createRemovablePlugin('marketplace', $old_key, Plugin::REPLACED);
            $other_copy = $this->createRemovablePluginFiles('plugins', $old_key);
            $this->createRemovablePluginFiles('marketplace', $new_key, ['name' => 'New plugin', 'oldname' => $old_key]);
            $plugin = $this->getPluginForRemoval();

            $message = $plugin->getRemovalConfirmationMessage($old_key);

            $this->assertStringContainsString('This plugin has been replaced by "New plugin".', $message);
            $this->assertStringContainsString(sprintf('Another copy of this plugin exists in "%s".', $other_copy), $message);
        }

        /**
         * A symlink inside the plugin folder is removed without following it.
         */
        public function testRemoveDoesNotFollowInnerSymlink(): void
        {
            $key = $this->getRandomPluginName();
            $id = $this->createRemovablePlugin('marketplace', $key);
            $target = $this->getRemovalPluginsDirectory('outside') . '/target';
            $this->assertTrue(mkdir($target));
            $this->assertNotFalse(file_put_contents($target . '/keep.txt', 'keep'));
            $this->assertTrue(symlink($target, $this->getRemovalPluginsDirectory('marketplace') . '/' . $key . '/linked'));
            $plugin = $this->getPluginForRemoval();

            $this->assertTrue($plugin->remove($id));

            $this->assertDirectoryDoesNotExist($this->getRemovalPluginsDirectory('marketplace') . '/' . $key);
            $this->assertFileExists($target . '/keep.txt');
        }

        private function getPluginMock(array $options = [])
        {
            $plugin = new class extends Plugin {
                public array $_mock_options;

                public function getGlpiVersion()
                {
                    return $this->_mock_options['_mock_getGlpiVersion'] ?? parent::getGlpiVersion();
                }

                public function getPhpVersion()
                {
                    return $this->_mock_options['_mock_getPhpVersion'] ?? parent::getPhpVersion();
                }

                public function isInstalled($directory)
                {
                    return $this->_mock_options['_mock_isInstalled'] ?? parent::isInstalled($directory);
                }

                public function isActivated($directory)
                {
                    return $this->_mock_options['_mock_isActivated'] ?? parent::isActivated($directory);
                }

                protected static function getPluginDirectories(): array
                {
                    return [vfsStream::url('glpi/plugins')];
                }

                /**
                 * Similar to the parent method but without using `getRealPath` due to vfsStream limitations.
                 * @return array
                 */
                protected function getFilesystemPluginKeys(): array
                {
                    $filesystem_plugin_keys = [];
                    $plugins_directories = new AppendIterator();
                    foreach (static::getPluginDirectories() as $base_dir) {
                        if (!is_dir($base_dir)) {
                            continue;
                        }
                        $plugins_directories->append(new DirectoryIterator($base_dir));
                    }

                    foreach ($plugins_directories as $plugin_directory) {
                        if (
                            str_starts_with($plugin_directory->getFilename(), '.') // ignore hidden files
                            || !$plugin_directory->isDir()
                        ) {
                            continue;
                        }

                        $filesystem_plugin_keys[] = $plugin_directory->getFilename();
                    }

                    return $filesystem_plugin_keys;
                }
            };

            $plugin->_mock_options = $options;

            return $plugin;
        }
    }
}

namespace {
    use tests\units\PluginTest;

    function plugin_test_check_config()
    {
        return PluginTest::$plugin_test_check_config ?? true;
    }

    function plugin_test_check_prerequisites()
    {
        return PluginTest::$plugin_test_check_prerequisites ?? true;
    }
}
