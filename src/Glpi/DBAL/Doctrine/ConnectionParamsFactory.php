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

namespace Glpi\DBAL\Doctrine;

use DBmysql;
use PDO;
use Pdo\Mysql;
use RuntimeException;
use SensitiveParameter;

/**
 * Builds Doctrine DBAL connection parameters from the legacy GLPI database configuration
 * (i.e. the `DB` or `DBReplica` classes declared in the `config_db.php`/`config_db_replica.php` files).
 *
 * @phpstan-type ConnectionParams array{
 *     driver: 'pdo_mysql',
 *     host: string,
 *     port?: int,
 *     unix_socket?: string,
 *     user: string,
 *     password: string,
 *     dbname: string,
 *     charset: 'utf8'|'utf8mb4',
 *     use_timezones: bool,
 *     driverOptions: array<int, bool|int|string>,
 * }
 */
final class ConnectionParamsFactory
{
    /**
     * Connection timeout, in seconds, used to prevent infinite connection attempts.
     */
    private const CONNECT_TIMEOUT = 5;

    /**
     * Build connection parameters from a database configuration class, without connecting to the database.
     *
     * @param class-string<DBmysql> $class
     * @param ?int                  $host_choice Index of the host to use when several hosts are configured (random if null)
     *
     * @return ConnectionParams
     */
    public static function fromConfigClass(string $class, ?int $host_choice = null): array
    {
        return self::fromProperties(DBmysql::readConfiguration($class), $host_choice);
    }

    /**
     * Build connection parameters from the values of the `DBmysql` configuration properties.
     *
     * @param array<string, mixed> $properties
     * @param ?int                 $host_choice Index of the host to use when several hosts are configured (random if null)
     *
     * @return ConnectionParams
     */
    public static function fromProperties(
        #[SensitiveParameter]
        array $properties,
        ?int $host_choice = null
    ): array {
        $params = [
            'driver'        => 'pdo_mysql',
            'user'          => (string) ($properties['dbuser'] ?? ''),
            'password'      => rawurldecode((string) ($properties['dbpassword'] ?? '')),
            'dbname'        => (string) ($properties['dbdefault'] ?? ''),
            'charset'       => ($properties['use_utf8mb4'] ?? false) ? 'utf8mb4' : 'utf8',
            // GLPI specific parameter, see `SessionInitializationDriver`
            'use_timezones' => (bool) ($properties['use_timezones'] ?? false),
            'driverOptions' => [
                PDO::ATTR_TIMEOUT            => self::CONNECT_TIMEOUT,
                // Prepared statements are emulated: queries are sent using the text protocol, with their values
                // escaped by the driver, and no prepared statement is kept on the server side.
                PDO::ATTR_EMULATE_PREPARES   => true,
                // Enabled by default by the driver, it would let an injected query stack other statements.
                Mysql::ATTR_MULTI_STATEMENTS => false,
            ],
        ];

        $params += self::getHostParams($properties['dbhost'] ?? '', $host_choice);

        if ($properties['dbssl'] ?? false) {
            $params['driverOptions'] += self::getSslOptions($properties);
        }

        return $params;
    }

    /**
     * Get the driver options that enable SSL, with the same behavior as the former `mysqli` connection.
     *
     * @param array<string, mixed> $properties
     *
     * @return array<int, bool|string>
     */
    private static function getSslOptions(array $properties): array
    {
        $options = array_filter(
            [
                Mysql::ATTR_SSL_KEY    => (string) ($properties['dbsslkey'] ?? ''),
                Mysql::ATTR_SSL_CERT   => (string) ($properties['dbsslcert'] ?? ''),
                Mysql::ATTR_SSL_CA     => (string) ($properties['dbsslca'] ?? ''),
                Mysql::ATTR_SSL_CAPATH => (string) ($properties['dbsslcapath'] ?? ''),
                Mysql::ATTR_SSL_CIPHER => (string) ($properties['dbsslcacipher'] ?? ''),
            ],
            static fn(string $value): bool => $value !== ''
        );

        if ($options === []) {
            // The driver only enables SSL when a key, a certificate, a certificate authority or a cipher list
            // is defined. The default cipher list of the SSL library is used to enable it.
            $options[Mysql::ATTR_SSL_CIPHER] = 'DEFAULT';
        }

        if (!array_key_exists(Mysql::ATTR_SSL_CA, $options) && !array_key_exists(Mysql::ATTR_SSL_CAPATH, $options)) {
            // The server certificate cannot be verified without certificate authority.
            $options[Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = false;
        }

        return $options;
    }

    /**
     * Get the host related parameters.
     *
     * Host can be defined as `host`, `host:port` or `host:/path/to/socket`.
     * When several hosts are defined (round-robin), one of them is picked.
     *
     * @param string|string[] $dbhost
     *
     * @return array{host: string, port?: int, unix_socket?: string}
     */
    private static function getHostParams(string|array $dbhost, ?int $host_choice): array
    {
        if (is_array($dbhost)) {
            if ($dbhost === []) {
                throw new RuntimeException('No database host is defined.');
            }
            if ($host_choice !== null) {
                // An explicit choice refers to the configured keys (see `DBConnection::getReplicationStatus()`).
                $host = $dbhost[$host_choice]
                    ?? throw new RuntimeException(sprintf('Invalid database host choice "%d".', $host_choice));
            } else {
                // Round robin choice
                $host = $dbhost[array_rand($dbhost)];
            }
        } else {
            $host = $dbhost;
        }

        $hostport = explode(':', $host, 2);
        if (count($hostport) < 2) {
            return ['host' => $host];
        }
        if (intval($hostport[1]) > 0) {
            return ['host' => $hostport[0], 'port' => (int) $hostport[1]];
        }
        return [
            'host'        => $hostport[0],
            'unix_socket' => $hostport[1],
        ];
    }
}
