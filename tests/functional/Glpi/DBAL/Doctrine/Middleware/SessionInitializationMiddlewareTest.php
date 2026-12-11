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

namespace tests\units\Glpi\DBAL\Doctrine\Middleware;

use DB;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\DriverManager;
use Glpi\DBAL\Doctrine\ConnectionParamsFactory;
use Glpi\DBAL\Doctrine\Middleware\SessionInitializationMiddleware;
use Glpi\Tests\GLPITestCase;
use Psr\Log\LogLevel;

class SessionInitializationMiddlewareTest extends GLPITestCase
{
    public function testSessionIsInitialized(): void
    {
        $connection = DriverManager::getConnection(
            ConnectionParamsFactory::fromConfigClass(DB::class),
            (new Configuration())->setMiddlewares([new SessionInitializationMiddleware()])
        );

        $session = $connection->fetchAssociative('SELECT @@collation_connection AS collation, @@sql_mode AS sql_mode');
        $this->assertIsArray($session);
        $this->assertSame('utf8mb4_unicode_ci', $session['collation']);
        $this->assertStringNotContainsString('ONLY_FULL_GROUP_BY', $session['sql_mode']);

        $connection->close();
    }

    public function testTimezoneIsSetOnEachConnection(): void
    {
        $connection = $this->getConnection(use_timezones: true);

        $php_timezone = date_default_timezone_get();
        try {
            date_default_timezone_set('Europe/Paris');
            $this->assertSame('Europe/Paris', $connection->fetchOne('SELECT @@session.time_zone'));

            // The connection is opened again with the current PHP timezone (e.g. changed by `DBmysql::setTimezone()`).
            $connection->close();
            date_default_timezone_set('America/New_York');
            $this->assertSame('America/New_York', $connection->fetchOne('SELECT @@session.time_zone'));
        } finally {
            date_default_timezone_set($php_timezone);
            $connection->close();
        }
    }

    public function testTimezoneIsNotSetWhenTimezonesAreNotUsed(): void
    {
        $connection = $this->getConnection(use_timezones: false);

        $this->assertSame(
            $connection->fetchOne('SELECT @@global.time_zone'),
            $connection->fetchOne('SELECT @@session.time_zone')
        );

        $connection->close();
    }

    public function testTimezoneInitializationFailureDoesNotBreakConnection(): void
    {
        // Simulates a server without timezone tables.
        $failing_timezone = new class implements Middleware {
            public function wrap(Driver $driver): Driver
            {
                return new class ($driver) extends AbstractDriverMiddleware {
                    public function connect(array $params): DriverConnection
                    {
                        return new class (parent::connect($params)) extends AbstractConnectionMiddleware {
                            public function exec(string $sql): int|string
                            {
                                if (str_starts_with($sql, 'SET SESSION time_zone')) {
                                    throw new class ("Unknown or incorrect time zone: 'Europe/Paris'", 'HY000', 1298) extends AbstractException {};
                                }
                                return parent::exec($sql);
                            }
                        };
                    }
                };
            }
        };
        $connection = $this->getConnection(use_timezones: true, middlewares: [$failing_timezone]);

        $this->assertSame(1, $connection->fetchOne('SELECT 1'));
        $this->hasPhpLogRecordThatContains(
            "Unable to set the database session timezone: Unknown or incorrect time zone: 'Europe/Paris'",
            LogLevel::WARNING
        );

        $connection->close();
    }

    /**
     * @param Middleware[] $middlewares Middlewares wrapped by the session initialization middleware
     */
    private function getConnection(bool $use_timezones, array $middlewares = []): Connection
    {
        return DriverManager::getConnection(
            ['use_timezones' => $use_timezones] + ConnectionParamsFactory::fromConfigClass(DB::class),
            (new Configuration())->setMiddlewares([...$middlewares, new SessionInitializationMiddleware()])
        );
    }
}
