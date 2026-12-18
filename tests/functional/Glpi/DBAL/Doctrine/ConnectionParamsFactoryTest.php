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

namespace tests\units\Glpi\DBAL\Doctrine;

use DB;
use DBmysql;
use Glpi\DBAL\Doctrine\ConnectionParamsFactory;
use Glpi\Tests\GLPITestCase;
use LogicException;
use PDO;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;

class ConnectionParamsFactoryTest extends GLPITestCase
{
    /**
     * @return iterable<string, array{properties: array<string, mixed>, expected: array<string, mixed>, host_choice?: int}>
     */
    public static function propertiesProvider(): iterable
    {
        $default_options = [
            PDO::ATTR_TIMEOUT            => 5,
            PDO::ATTR_EMULATE_PREPARES   => true,
            Mysql::ATTR_MULTI_STATEMENTS => false,
        ];

        yield 'host only' => [
            'properties' => [
                'dbhost'     => 'db.example.org',
                'dbuser'     => 'glpi',
                'dbpassword' => rawurlencode('p@ss:w/rd'),
                'dbdefault'  => 'glpi',
            ],
            'expected' => [
                'driver'        => 'pdo_mysql',
                'user'          => 'glpi',
                'password'      => 'p@ss:w/rd',
                'dbname'        => 'glpi',
                'charset'       => 'utf8',
                'use_timezones' => false,
                'driverOptions' => $default_options,
                'host'          => 'db.example.org',
            ],
        ];

        yield 'host and port, utf8mb4' => [
            'properties' => [
                'dbhost'      => '127.0.0.1:3307',
                'dbuser'      => 'glpi',
                'dbpassword'  => 'secret',
                'dbdefault'   => 'glpi',
                'use_utf8mb4' => true,
                'use_timezones' => true,
            ],
            'expected' => [
                'driver'        => 'pdo_mysql',
                'user'          => 'glpi',
                'password'      => 'secret',
                'dbname'        => 'glpi',
                'charset'       => 'utf8mb4',
                'use_timezones' => true,
                'driverOptions' => $default_options,
                'host'          => '127.0.0.1',
                'port'          => 3307,
            ],
        ];

        yield 'socket' => [
            'properties' => [
                'dbhost'     => 'localhost:/run/mysqld/mysqld.sock',
                'dbuser'     => 'glpi',
                'dbpassword' => 'secret',
                'dbdefault'  => 'glpi',
            ],
            'expected' => [
                'driver'        => 'pdo_mysql',
                'user'          => 'glpi',
                'password'      => 'secret',
                'dbname'        => 'glpi',
                'charset'       => 'utf8',
                'use_timezones' => false,
                'driverOptions' => $default_options,
                'host'          => 'localhost',
                'unix_socket'   => '/run/mysqld/mysqld.sock',
            ],
        ];

        yield 'round robin with explicit choice' => [
            'properties' => [
                'dbhost'     => ['db1.example.org', 'db2.example.org:3307'],
                'dbuser'     => 'glpi',
                'dbpassword' => 'secret',
                'dbdefault'  => 'glpi',
            ],
            'expected' => [
                'driver'        => 'pdo_mysql',
                'user'          => 'glpi',
                'password'      => 'secret',
                'dbname'        => 'glpi',
                'charset'       => 'utf8',
                'use_timezones' => false,
                'driverOptions' => $default_options,
                'host'          => 'db2.example.org',
                'port'          => 3307,
            ],
            'host_choice' => 1,
        ];

        yield 'round robin with explicit choice and configured keys' => [
            'properties' => [
                'dbhost'     => [1 => 'replica-b.example.org', 0 => 'replica-a.example.org'],
                'dbuser'     => 'glpi',
                'dbpassword' => 'secret',
                'dbdefault'  => 'glpi',
            ],
            'expected' => [
                'driver'        => 'pdo_mysql',
                'user'          => 'glpi',
                'password'      => 'secret',
                'dbname'        => 'glpi',
                'charset'       => 'utf8',
                'use_timezones' => false,
                'driverOptions' => $default_options,
                'host'          => 'replica-b.example.org',
            ],
            'host_choice' => 1,
        ];

        yield 'SSL' => [
            'properties' => [
                'dbhost'     => 'db.example.org',
                'dbuser'     => 'glpi',
                'dbpassword' => 'secret',
                'dbdefault'  => 'glpi',
                'dbssl'      => true,
                'dbsslca'    => '/etc/ssl/ca.pem',
            ],
            'expected' => [
                'driver'        => 'pdo_mysql',
                'user'          => 'glpi',
                'password'      => 'secret',
                'dbname'        => 'glpi',
                'charset'       => 'utf8',
                'use_timezones' => false,
                // The server certificate is verified, as a certificate authority is defined.
                'driverOptions' => $default_options + [Mysql::ATTR_SSL_CA => '/etc/ssl/ca.pem'],
                'host'          => 'db.example.org',
            ],
        ];

        yield 'SSL with client certificate' => [
            'properties' => [
                'dbhost'        => 'db.example.org',
                'dbuser'        => 'glpi',
                'dbpassword'    => 'secret',
                'dbdefault'     => 'glpi',
                'dbssl'         => true,
                'dbsslkey'      => '/etc/ssl/client-key.pem',
                'dbsslcert'     => '/etc/ssl/client-cert.pem',
                'dbsslcacipher' => 'ECDHE-RSA-AES256-GCM-SHA384',
            ],
            'expected' => [
                'driver'        => 'pdo_mysql',
                'user'          => 'glpi',
                'password'      => 'secret',
                'dbname'        => 'glpi',
                'charset'       => 'utf8',
                'use_timezones' => false,
                'driverOptions' => $default_options + [
                    Mysql::ATTR_SSL_KEY                => '/etc/ssl/client-key.pem',
                    Mysql::ATTR_SSL_CERT               => '/etc/ssl/client-cert.pem',
                    Mysql::ATTR_SSL_CIPHER             => 'ECDHE-RSA-AES256-GCM-SHA384',
                    Mysql::ATTR_SSL_VERIFY_SERVER_CERT => false,
                ],
                'host'          => 'db.example.org',
            ],
        ];

        yield 'SSL without any option' => [
            'properties' => [
                'dbhost'     => 'db.example.org',
                'dbuser'     => 'glpi',
                'dbpassword' => 'secret',
                'dbdefault'  => 'glpi',
                'dbssl'      => true,
            ],
            'expected' => [
                'driver'        => 'pdo_mysql',
                'user'          => 'glpi',
                'password'      => 'secret',
                'dbname'        => 'glpi',
                'charset'       => 'utf8',
                'use_timezones' => false,
                // The default cipher list enables SSL, without verifying the server certificate.
                'driverOptions' => $default_options + [
                    Mysql::ATTR_SSL_CIPHER             => 'DEFAULT',
                    Mysql::ATTR_SSL_VERIFY_SERVER_CERT => false,
                ],
                'host'          => 'db.example.org',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $properties
     * @param array<string, mixed> $expected
     */
    #[DataProvider('propertiesProvider')]
    public function testFromProperties(array $properties, array $expected, ?int $host_choice = null): void
    {
        $this->assertEquals($expected, ConnectionParamsFactory::fromProperties($properties, $host_choice));
    }

    public function testFromPropertiesWithRandomHost(): void
    {
        $params = ConnectionParamsFactory::fromProperties([
            'dbhost' => [3 => 'db1.example.org', 7 => 'db2.example.org'],
        ]);
        $this->assertContains($params['host'], ['db1.example.org', 'db2.example.org']);
    }

    public function testFromConfigClass(): void
    {
        global $DB;

        $params = ConnectionParamsFactory::fromConfigClass(DB::class);

        // Running instance has the same database settings, including the `TEST_TOKEN` suffix
        $this->assertSame($DB->dbdefault, $params['dbname']);
        $this->assertSame($DB->dbuser, $params['user']);
        $this->assertSame(rawurldecode($DB->dbpassword), $params['password']);
    }

    public function testFromConfigClassWithComputedValues(): void
    {
        $params = ConnectionParamsFactory::fromConfigClass(ComputedConfigurationDB::class);

        $this->assertSame('db.example.org', $params['host']);
        $this->assertSame('glpi', $params['user']);
        $this->assertSame('computed-password', $params['password']);
    }

    public function testReadConfigurationDoesNotConnect(): void
    {
        $configuration = DBmysql::readConfiguration(ComputedConfigurationDB::class);

        $this->assertSame('computed-password', $configuration['dbpassword']);
        $this->assertFalse($configuration['connected']);

        // The flag is reset: instantiating the class connects again.
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Connection attempted.');
        new ComputedConfigurationDB();
    }
}

/**
 * Database configuration class with a value computed in its constructor.
 */
final class ComputedConfigurationDB extends DBmysql
{
    public $dbhost = 'db.example.org';
    public $dbuser = 'glpi';
    public $dbpassword = '';
    public $dbdefault = 'glpi';

    public function __construct($choice = null)
    {
        $this->dbpassword = 'computed-password';
        parent::__construct($choice);
    }

    public function connect($choice = null)
    {
        throw new LogicException('Connection attempted.');
    }
}
