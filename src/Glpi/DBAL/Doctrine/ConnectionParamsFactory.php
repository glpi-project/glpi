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
use Doctrine\DBAL\Driver\Mysqli\Connection as MysqliConnection;
use RuntimeException;
use SensitiveParameter;

use function Safe\ini_get;

/**
 * Builds Doctrine DBAL connection parameters from the legacy GLPI database configuration
 * (i.e. the `DB` or `DBReplica` classes declared in the `config_db.php`/`config_db_replica.php` files).
 *
 * @phpstan-type ConnectionParams array{
 *     driver: 'mysqli',
 *     host: string,
 *     port?: int,
 *     unix_socket?: string,
 *     user: string,
 *     password: string,
 *     dbname: string,
 *     charset: 'utf8'|'utf8mb4',
 *     use_timezones: bool,
 *     ssl_key?: string,
 *     ssl_cert?: string,
 *     ssl_ca?: string,
 *     ssl_capath?: string,
 *     ssl_cipher?: string,
 *     driverOptions: array<int|string, int>,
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
            'driver'        => 'mysqli',
            'user'          => (string) ($properties['dbuser'] ?? ''),
            'password'      => rawurldecode((string) ($properties['dbpassword'] ?? '')),
            'dbname'        => (string) ($properties['dbdefault'] ?? ''),
            'charset'       => ($properties['use_utf8mb4'] ?? false) ? 'utf8mb4' : 'utf8',
            // GLPI specific parameter, see `SessionInitializationDriver`
            'use_timezones' => (bool) ($properties['use_timezones'] ?? false),
            'driverOptions' => [
                MYSQLI_OPT_CONNECT_TIMEOUT      => self::CONNECT_TIMEOUT,
                // force mysqlnd to return int and float types correctly (not as strings)
                MYSQLI_OPT_INT_AND_FLOAT_NATIVE => 1,
            ],
        ];

        $params += self::getHostParams($properties['dbhost'] ?? '', $host_choice);

        if ($properties['dbssl'] ?? false) {
            $ssl_params = [
                'ssl_key'    => $properties['dbsslkey'] ?? null,
                'ssl_cert'   => $properties['dbsslcert'] ?? null,
                'ssl_ca'     => $properties['dbsslca'] ?? null,
                'ssl_capath' => $properties['dbsslcapath'] ?? null,
                'ssl_cipher' => $properties['dbsslcacipher'] ?? null,
            ];
            // An empty string is passed for unset values, so that SSL is enabled even when no SSL option is defined.
            foreach ($ssl_params as $key => $value) {
                $params[$key] = (string) $value;
            }
            // `ssl_set()` alone only enables SSL when at least one of its parameters is set,
            // `MYSQLI_CLIENT_SSL` must be passed to `real_connect()` to enforce it.
            $params['driverOptions'][MysqliConnection::OPTION_FLAGS] = MYSQLI_CLIENT_SSL;
        }

        return $params;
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
            'port'        => (int) ini_get('mysqli.default_port'),
            'unix_socket' => $hostport[1],
        ];
    }
}
