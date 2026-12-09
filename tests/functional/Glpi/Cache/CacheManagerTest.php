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

namespace tests\units\Glpi\Cache;

use Glpi\Application\Environment;
use Glpi\Cache\CacheManager;
use Glpi\Cache\SimpleCache;
use Glpi\Kernel\Kernel;
use Glpi\Tests\GLPITestCase;
use org\bovigo\vfs\vfsStream;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LogLevel;
use Psr\SimpleCache\CacheInterface;
use ReflectionObject;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\MemcachedAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;

use function Safe\scandir;
use function Safe\touch;

class CacheManagerTest extends GLPITestCase
{
    public static function contextProvider(): iterable
    {
        yield [
            'context'         => 'tempcache',
            'is_valid'        => false,
            'is_configurable' => false,
        ];
        yield [
            'context'         => 'core',
            'is_valid'        => true,
            'is_configurable' => true,
        ];
        yield [
            'context'         => 'translations',
            'is_valid'        => true,
            'is_configurable' => false,
        ];
        yield [
            'context'         => 'plugin:tester',
            'is_valid'        => true,
            'is_configurable' => true,
        ];
    }

    #[DataProvider('contextProvider')]
    public function testIsContextValid(string $context, bool $is_valid, bool $is_configurable): void
    {
        vfsStream::setup('glpi', null, ['config' => [], 'files' => ['_cache' => []]]);

        $instance = new CacheManager(
            vfsStream::url('glpi/config'),
            vfsStream::url('glpi/files/_cache')
        );

        $this->assertEquals($is_valid, $instance->isContextValid($context, false));
        $this->assertEquals($is_valid && $is_configurable, $instance->isContextValid($context, true));

        // Also test argument checks on other methods
        if (!$is_configurable) {
            $exception_msg = sprintf('Invalid or non configurable context: "%s".', $context);
            $this->expectExceptionMessage($exception_msg);
            $instance->setConfiguration($context, 'memcached://localhost');

            $this->expectExceptionMessage($exception_msg);
            $instance->unsetConfiguration($context);
        } else {
            $this->assertTrue($instance->setConfiguration($context, 'memcached://localhost'));
            $this->assertTrue($instance->unsetConfiguration($context));
        }
        if (!$is_valid) {
            $exception_msg = sprintf('Invalid context: "%s".', $context);
            $this->expectExceptionMessage($exception_msg);
            $instance->getCacheInstance($context);
        } else {
            $this->assertInstanceOf(CacheInterface::class, $instance->getCacheInstance($context));
        }
    }


    public function testGetNonConfigurableCache(): void
    {
        vfsStream::setup('glpi', null, ['config' => [], 'files' => ['_cache' => []]]);

        $instance = new CacheManager(
            vfsStream::url('glpi/config'),
            vfsStream::url('glpi/files/_cache')
        );

        // Test 'translations' context
        $this->assertInstanceOf(CacheInterface::class, $instance->getTranslationsCacheInstance());
        $this->assertInstanceOf(CacheInterface::class, $instance->getCacheInstance('translations'));
        $this->assertInstanceOf(FilesystemAdapter::class, $instance->getCacheStorageAdapter('translations'));
    }

    public static function configurationProvider(): iterable
    {
        foreach (['core', 'plugin:tester'] as $context) {
            // Invalid unique DSN
            yield [
                'context'            => $context,
                'dsn'                => 'whoot://invalid',
                'options'            => [],
                'expected_set_error' => 'Invalid DSN: "whoot://invalid".',
                'expected_get_error' => [
                    'level' => LogLevel::WARNING,
                    'message' => sprintf('Invalid configuration for cache context "%s".', $context),
                ],
                'expected_adapter'   => FilesystemAdapter::class, // Fallback adapter
            ];

            // Invalid multiple DSN
            yield [
                'context'            => $context,
                'dsn'                => ['redis://cache1.glpi-project.org', 'redis://cache2.glpi-project.org'],
                'options'            => [],
                'expected_set_error' => 'Invalid DSN: ["redis://cache1.glpi-project.org","redis://cache2.glpi-project.org"].',
                'expected_get_error' => [
                    'level' => LogLevel::WARNING,
                    'message' => sprintf('Invalid configuration for cache context "%s".', $context),
                ],
                'expected_adapter'   => FilesystemAdapter::class, // Fallback adapter
            ];

            if (extension_loaded('memcached')) {
                // Memcached config (unique DSN)
                yield [
                    'context'            => $context,
                    'dsn'                => 'memcached://cache.glpi-project.org',
                    'options'            => [
                        'libketama_compatible' => true,
                    ],
                    'expected_set_error' => null,
                    'expected_get_error' => null,
                    'expected_adapter'   => MemcachedAdapter::class,
                ];

                // Memcached config (multiple DSN)
                yield [
                    'context'          => $context,
                    'dsn'              => ['memcached://cache1.glpi-project.org', 'memcached://cache2.glpi-project.org'],
                    'options'          => [],
                    'expected_set_error' => null,
                    'expected_get_error' => null,
                    'expected_adapter' => MemcachedAdapter::class,
                ];
            }

            if (extension_loaded('redis')) {
                // Redis config
                yield [
                    'context'          => $context,
                    'dsn'              => 'redis://cache.glpi-project.org',
                    'options'          => [
                        'lazy'       => true,
                        'persistent' => 1,
                    ],
                    'expected_set_error' => null,
                    'expected_get_error' => null,
                    'expected_adapter' => RedisAdapter::class,
                ];
            }
        }

        // Not configurable contexts
        $contexts = [
            'translations',
        ];
        foreach ($contexts as $context) {
            yield [
                'context'            => $context,
                'dsn'                => 'whoot://invalid',
                'options'            => [],
                'expected_set_error' => sprintf('Invalid or non configurable context: "%s".', $context),
                'expected_get_error' => [
                    'level' => LogLevel::NOTICE,
                    'message' => sprintf('Invalid or non configurable context: "%s".', $context),
                ],
                'expected_adapter'   => FilesystemAdapter::class, // Fallback adapter
            ];
        }
    }

    #[DataProvider('configurationProvider')]
    public function testSetConfiguration(
        string $context,
        $dsn,
        array $options,
        ?string $expected_set_error,
        ?array $expected_get_error,
        ?string $expected_adapter
    ): void {

        vfsStream::setup('glpi', null, ['config' => [], 'files' => ['_cache' => []]]);

        $instance = new CacheManager(
            vfsStream::url('glpi/config'),
            vfsStream::url('glpi/files/_cache')
        );

        if ($expected_set_error !== null) {
            $this->expectExceptionMessage($expected_set_error);
            $instance->setConfiguration($context, $dsn, $options);
            return;
        }

        $this->assertTrue($instance->setConfiguration($context, $dsn, $options));

        $config_file = vfsStream::url('glpi/config/' . CacheManager::CONFIG_FILENAME);
        $expected_config = [
            'contexts' => [
                $context => [
                    'dsn'       => $dsn,
                    'options'   => $options,
                ],
            ],
        ];

        $this->assertTrue(file_exists($config_file));
        $this->assertEquals($expected_config, include($config_file));
    }

    public function testUnsetConfiguration(): void
    {
        $config_filename = CacheManager::CONFIG_FILENAME;

        $expected_config = [
            'contexts' => [
                'core' => [
                    'dsn'       => 'memcached://localhost',
                ],
                'plugin:tester' => [
                    'dsn'       => 'redis://cache.glpi-project.org/glpi',
                    'options'   => ['lazy' => true],
                ],
                'plugin:another' => [
                    'dsn'       => 'redis://cache.glpi-project.org/glpi',
                    'options'   => [],
                ],
            ],
        ];

        vfsStream::setup(
            'glpi',
            null,
            [
                'config' => [
                    $config_filename => '<?php' . "\n" . 'return ' . var_export($expected_config, true) . ';',
                ],
                'files' => ['_cache' => []],
            ]
        );

        $config_file = vfsStream::url('glpi/config/' . $config_filename);

        $instance = new CacheManager(
            vfsStream::url('glpi/config'),
            vfsStream::url('glpi/files/_cache')
        );

        // Unsetting an invalid context does not alter config file
        $this->expectExceptionMessage('Invalid or non configurable context: "notavalidcontext".');
        $instance->unsetConfiguration('notavalidcontext');

        $this->assertTrue(file_exists($config_file));
        $this->assertEquals($expected_config, include($config_file));

        // Unsetting core config only removes core entry in config file
        $this->assertTrue($instance->unsetConfiguration('core'));
        unset($expected_config['contexts']['core']);
        $this->assertTrue(file_exists($config_file));
        $this->assertEquals($expected_config, include($config_file));

        // Unsetting a plugin config only removes this plugin entry in config file
        $this->assertTrue($instance->unsetConfiguration('plugin:tester'));
        unset($expected_config['contexts']['plugin:tester']);
        $this->assertTrue(file_exists($config_file));
        $this->assertEquals($expected_config, include($config_file));
    }

    #[DataProvider('configurationProvider')]
    public function testGetConfigurableCache(
        string $context,
        $dsn,
        array $options,
        ?string $expected_set_error,
        ?array $expected_get_error,
        ?string $expected_adapter
    ): void {

        $config = [
            'contexts' => [
                $context => [
                    'dsn'       => $dsn,
                    'options'   => $options,
                ],
            ],
        ];

        vfsStream::setup(
            'glpi',
            null,
            [
                'config' => [
                    CacheManager::CONFIG_FILENAME => '<?php' . "\n" . 'return ' . var_export($config, true) . ';',
                ],
                'files' => ['_cache' => []],
            ]
        );

        $instance = new CacheManager(
            vfsStream::url('glpi/config'),
            vfsStream::url('glpi/files/_cache')
        );

        if ($expected_get_error !== null) {
            $this->assertInstanceOf(SimpleCache::class, $instance->getCacheInstance($context));
            $this->hasPhpLogRecordThatContains($expected_get_error['message'], $expected_get_error['level']);
            return;
        }

        $this->assertInstanceOf(CacheInterface::class, $instance->getCacheInstance($context));
        $this->assertInstanceOf($expected_adapter, $instance->getCacheStorageAdapter($context));

        if ($context === 'core') {
            // test CacheManager::getCoreCacheInstance()
            $this->assertInstanceOf(CacheInterface::class, $instance->getCoreCacheInstance());
        }
    }

    #[DataProvider('contextProvider')]
    public function testGetCacheInstanceDefault(string $context, bool $is_valid, bool $is_configurable): void
    {
        if (!$is_valid) {
            //phpunit is not happy when no assertions are run.
            $this->assertTrue(true);
            return;
        }

        vfsStream::setup('glpi', null, ['config' => [], 'files' => ['_cache' => []]]);

        $instance = new CacheManager(
            vfsStream::url('glpi/config'),
            vfsStream::url('glpi/files/_cache')
        );

        $this->assertInstanceOf(CacheInterface::class, $instance->getCacheInstance($context));

        $this->assertInstanceOf(FilesystemAdapter::class, $instance->getCacheStorageAdapter($context));

        if ($context === 'core') {
            $this->assertInstanceOf(CacheInterface::class, $instance->getCoreCacheInstance());
        }
        if ($context === 'translations') {
            $this->assertInstanceOf(CacheInterface::class, $instance->getTranslationsCacheInstance());
        }
    }

    public static function dsnProvider(): iterable
    {
        yield [
            'dsn'      => 'memcached://user:pass@127.0.0.1:1015?weight=20',
            'is_valid' => true,
            'scheme'   => 'memcached',
        ];
        yield [
            'dsn'      => ['memcached://user:pass@127.0.0.1:1015?weight=20', 'memcached://user:pass@127.0.0.1:1016?weight=30'],
            'is_valid' => true,
            'scheme'   => 'memcached',
        ];
        yield [
            'dsn'      => 'redis://localhost/glpi',
            'is_valid' => true,
            'scheme'   => 'redis',
        ];
        yield [
            'dsn'      => 'rediss://192.168.0.15',
            'is_valid' => true,
            'scheme'   => 'rediss',
        ];
        yield [
            'dsn'      => 'memcached:/localhost', // missing /
            'is_valid' => false,
            'scheme'   => null,
        ];
        yield [
            'dsn'      => 'donotknowit://127.0.0.1', // unknown scheme
            'is_valid' => false,
            'scheme'   => null,
        ];
        yield [
            'dsn'      => ['redis:///tmp/cache', 'redis://localhost/glpi'], // invalid multiple DSN
            'is_valid' => false,
            'scheme'   => null,
        ];
    }

    #[DataProvider('dsnProvider')]
    public function testIsDsnValid($dsn, bool $is_valid, ?string $scheme = null): void
    {

        vfsStream::setup('glpi', null, ['config' => [], 'files' => ['_cache' => []]]);

        $instance = new CacheManager(
            vfsStream::url('glpi/config'),
            vfsStream::url('glpi/files/_cache')
        );

        $this->assertSame($is_valid, $instance->isDsnValid($dsn));
    }

    #[DataProvider('dsnProvider')]
    public function testExtractScheme($dsn, bool $is_valid, ?string $scheme = null): void
    {

        vfsStream::setup('glpi', null, ['config' => [], 'files' => ['_cache' => []]]);

        $instance = new CacheManager(
            vfsStream::url('glpi/config'),
            vfsStream::url('glpi/files/_cache')
        );

        $this->assertSame($scheme, $instance->extractScheme($dsn));
    }

    public function testGetKnownContexts()
    {

        $vfs_structure = vfsStream::setup('glpi', null, ['config' => [], 'files' => ['_cache' => []]]);

        $instance = new CacheManager(
            vfsStream::url('glpi/config'),
            vfsStream::url('glpi/files/_cache')
        );

        // Check base contexts
        $expected_contexts = [
            'core',
            'translations',
        ];
        $this->assertSame($expected_contexts, $instance->getKnownContexts());

        // Check context extracted from config file
        foreach (['plugin:a', 'plugin:b'] as $context) {
            $instance->setConfiguration($context, 'memcached://localhost');
            $expected_contexts[] = $context;
        }
        $this->assertSame($expected_contexts, $instance->getKnownContexts());

        // Check contexts extracted from existing directories
        vfsStream::create(
            [
                'files' => [
                    '_cache' => [
                        'plugin_c' => [],
                        'plugin_d' => [],
                        'not_a_valid_directory' => [], // Should be ignored
                        'templates' => [], // Should be ignored
                    ],
                ],
            ],
            $vfs_structure
        );
        $expected_contexts[] = 'plugin:c';
        $expected_contexts[] = 'plugin:d';
        $this->assertSame($expected_contexts, $instance->getKnownContexts());
    }

    public function testSetNamespacePrefix()
    {

        vfsStream::setup('glpi', null, ['config' => [], 'files' => ['_cache' => []]]);

        $instance = new CacheManager(
            vfsStream::url('glpi/config'),
            vfsStream::url('glpi/files/_cache')
        );

        $config_file = vfsStream::url('glpi/config/' . CacheManager::CONFIG_FILENAME);

        // Defines a non empty namespace
        $this->assertTrue($instance->setNamespacePrefix('my-instance'));

        $expected_config = [
            'namespace_prefix' => 'my-instance',
            'contexts' => [],
        ];

        $this->assertTrue(file_exists($config_file));
        $this->assertEquals($expected_config, include($config_file));

        // Defines an empty namespace, should be saved as null
        $this->assertTrue($instance->setNamespacePrefix(''));

        $expected_config = [
            'namespace_prefix' => null,
            'contexts' => [],
        ];

        $this->assertTrue(file_exists($config_file));
        $this->assertEquals($expected_config, include($config_file));
    }

    public function testResetAllCachesDoesNotWarmupSymfonyContainer(): void
    {
        /** @var Kernel $kernel */
        global $kernel;

        $container_reflection = new ReflectionObject($kernel->getContainer());

        // The container loader file is located at the root of the build dir, it is named after the container class.
        $container_loader_file = $kernel->getBuildDir() . '/' . $container_reflection->getShortName() . '.php';
        $this->assertFileExists($container_loader_file);

        // Ensure the container class file is older than the request, to not match the Symfony "fresh cache" case.
        $container_class_file = $container_reflection->getFileName();
        $this->assertIsString($container_class_file);
        touch($container_class_file, $_SERVER['REQUEST_TIME'] - 1);

        $this->assertTrue((new CacheManager())->resetAllCaches());

        // The Symfony `cache:clear` command dispatches console events that are traced by the debug event dispatcher.
        $this->hasPhpLogRecordThatContains('Notified event "{event}" to listener "{listener}".', LogLevel::DEBUG);

        // The container must not be compiled in the current process, as plugins autoloaders may be registered.
        // It will be compiled during the next kernel boot.
        $this->assertFileDoesNotExist($container_loader_file);
    }

    public function testClearObsoleteCacheDirectories(): void
    {
        $current = Environment::get()->getCacheVersion();

        vfsStream::setup(
            'glpi',
            null,
            [
                'config' => [],
                'files'  => [
                    '_cache' => [
                        // Current version, for any environment: preserved
                        $current . '-production'  => ['app' => ['container.php' => '']],
                        $current . '-development' => [],
                        // Other versions/revisions: removed
                        '11.0.14-dev-00000000-production'              => ['app' => ['container.php' => '']],
                        '11.0.14-dev-00000000-0123456789ab-production' => [],
                        '12.0.0-rc1-1a2b3c4d-e2e_testing'              => [],
                        // Not a cache directory: preserved
                        'phpstan'                  => ['cache.php' => ''],
                        '11.0.14-dev-00000000-foo' => [],
                        '11.0.14-production'       => 'not a directory',
                    ],
                ],
            ]
        );

        $instance = new CacheManager(
            vfsStream::url('glpi/config'),
            vfsStream::url('glpi/files/_cache/' . $current . '-production')
        );

        $root_dir = vfsStream::url('glpi/files/_cache');
        $this->assertSame(
            [
                $root_dir . '/11.0.14-dev-00000000-0123456789ab-production' => true,
                $root_dir . '/11.0.14-dev-00000000-production'              => true,
                $root_dir . '/12.0.0-rc1-1a2b3c4d-e2e_testing'              => true,
            ],
            $instance->clearObsoleteCacheDirectories()
        );

        $remaining = \array_values(\array_diff(scandir($root_dir), ['.', '..']));
        \sort($remaining);
        $expected = [
            $current . '-development',
            $current . '-production',
            '11.0.14-dev-00000000-foo',
            '11.0.14-production',
            'phpstan',
        ];
        \sort($expected);
        $this->assertSame($expected, $remaining);
    }
}
