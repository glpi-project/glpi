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

namespace tests\units\Glpi\Toolbox;

use Glpi\Tests\GLPITestCase;
use Glpi\Toolbox\Filesystem;
use org\bovigo\vfs\vfsStream;
use PHPUnit\Framework\Attributes\DataProvider;

class FilesystemTest extends GLPITestCase
{
    public function testCanWriteFile(): void
    {
        $config_dir = vfsStream::setup('config');

        $instance = new Filesystem();

        // Files can be written when they not exists and directory is writable
        $config_dir->chmod(0o700);
        $this->assertTrue($instance->canWriteFile(vfsStream::url('config/config_db.php')));
        $this->assertTrue($instance->canWriteFile(vfsStream::url('config/whatever.yml')));
        $this->assertTrue($instance->canWriteFiles([vfsStream::url('config/config_db.php'), vfsStream::url('config/whatever.yml')]));

        // Files cannot be written when they not exists and directory is not writable
        $config_dir->chmod(0o500);
        $this->assertFalse($instance->canWriteFile(vfsStream::url('config/config_db.php')));
        $this->assertFalse($instance->canWriteFile(vfsStream::url('config/whatever.yml')));
        $this->assertFalse($instance->canWriteFiles([vfsStream::url('config/config_db.php'), vfsStream::url('config/whatever.yml')]));

        // Files cannot be written when they exist but are not writable (even if directory is writable)
        $config_dir->chmod(0o700);
        $file1 = vfsStream::newFile('config_db.php', 0o400)->at($config_dir)->setContent('<?php //my config file');
        $this->assertFalse($instance->canWriteFile(vfsStream::url('config/config_db.php')));
        $this->assertTrue($instance->canWriteFile(vfsStream::url('config/whatever.yml')));
        $this->assertFalse($instance->canWriteFiles([vfsStream::url('config/config_db.php'), vfsStream::url('config/whatever.yml')]));

        // Files can be written when they exist and are writable (even if directory is not writable)
        $file1->chmod(0o666);
        $this->assertTrue($instance->canWriteFile(vfsStream::url('config/config_db.php')));
        $this->assertTrue($instance->canWriteFile(vfsStream::url('config/whatever.yml')));
        $this->assertTrue($instance->canWriteFiles([vfsStream::url('config/config_db.php'), vfsStream::url('config/whatever.yml')]));
    }

    public static function isFilepathSafeProvider(): iterable
    {
        // Unix paths
        yield [
            'path'                  => '/path/to/whatever/file',
            'restricted_directory'  => null,
            'is_safe'               => true,
        ];
        yield [
            'path'                  => '/path/to/whatever/file',
            'restricted_directory'  => '/path/to/whatever',
            'is_safe'               => true,
        ];
        yield [
            'path'                  => '/path/to/whatever/file/in/a/subdir',
            'restricted_directory'  => '/path/to/whatever',
            'is_safe'               => true,
        ];
        yield [
            'path'                  => '/path/to/whatever_file',
            'restricted_directory'  => '/path/to/whatever',
            'is_safe'               => false,
        ];
        yield [
            'path'                  => '/path/to/whatever/file',
            'restricted_directory'  => '/safedir',
            'is_safe'               => false,
        ];

        // Windows paths (`\` separator)
        yield [
            'path'                  => 'C:\\path\\to\\whatever\\file',
            'restricted_directory'  => null,
            'is_safe'               => true,
        ];
        yield [
            'path'                  => 'C:\\path\\to\\whatever\\file',
            'restricted_directory'  => 'C:\\path\\to\\whatever',
            'is_safe'               => true,
        ];
        yield [
            'path'                  => 'C:\\path\\to\\whatever\\file\\in\\a\\subdir',
            'restricted_directory'  => 'C:\\path\\to\\whatever',
            'is_safe'               => true,
        ];
        yield [
            'path'                  => 'C:\\path\\to\\whatever_file',
            'restricted_directory'  => 'C:\\path\\to\\whatever',
            'is_safe'               => false,
        ];
        yield [
            'path'                  => 'C:\\path\\to\\whatever\\file',
            'restricted_directory'  => 'C:\\safedir',
            'is_safe'               => false,
        ];

        // Streams and remote paths
        foreach (['file', 'ftp', 'http', 'https', 'phar', 'whateverstream'] as $scheme) {
            yield [
                'path'                  => $scheme . '://path/to/whatever/file',
                'restricted_directory'  => null,
                'is_safe'               => false, // path using scheme is never considered to be safe
            ];

            yield [
                'path'                  => $scheme . '://path/to/whatever/file',
                'restricted_directory'  => $scheme . '://path/to/whatever',
                'is_safe'               => false, // path using scheme is never considered to be safe
            ];
        }
    }

    #[DataProvider('isFilepathSafeProvider')]
    public function testIsFilepathSafe(string $path, ?string $restricted_directory, bool $is_safe): void
    {
        $instance = new Filesystem();
        $this->assertSame($is_safe, $instance->isFilepathSafe($path, $restricted_directory));
    }


    public static function getPathIfInsideDirectoryProvider(): iterable
    {
        // Unknown dir
        yield [
            'relative_path' => 'file.txt',
            'directory'     => '/path/to/unkown/',
            'result'        => null,
        ];

        // Unknown file
        yield [
            'relative_path' => 'file.txt',
            'directory'     => GLPI_ROOT,
            'result'        => null,
        ];

        // Outside the directory
        yield [
            'relative_path' => '../composer.json',
            'directory'     => GLPI_ROOT . '/tests',
            'result'        => null,
        ];
        yield [
            'relative_path' => './../composer.json',
            'directory'     => GLPI_ROOT . '/tests',
            'result'        => null,
        ];

        // Inside the directory
        yield [
            'relative_path' => 'config_db.php',
            'directory'     => GLPI_CONFIG_DIR,
            'result'        => GLPI_CONFIG_DIR . '/config_db.php',
        ];
        yield [
            'relative_path' => './config_db.php',
            'directory'     => GLPI_CONFIG_DIR,
            'result'        => GLPI_CONFIG_DIR . '/config_db.php',
        ];
        yield [
            'relative_path' => '../config/config_db.php',
            'directory'     => GLPI_CONFIG_DIR,
            'result'        => GLPI_CONFIG_DIR . '/config_db.php',
        ];
    }

    #[DataProvider('getPathIfInsideDirectoryProvider')]
    public function testGetPathIfInsideDirectory(string $relative_path, string $directory, ?string $result): void
    {
        $this->assertEquals(
            $result,
            Filesystem::getPathIfInsideDirectory($relative_path, $directory)
        );
    }
}
