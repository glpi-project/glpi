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

namespace Glpi\DBAL\Doctrine\Middleware;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use RuntimeException;
use SensitiveParameter;

final class SessionInitializationDriver extends AbstractDriverMiddleware
{
    /**
     * Collation to use for each supported charset.
     * The driver `charset` parameter defines the charset default collation, which is not the one used by GLPI.
     */
    private const COLLATIONS = [
        'utf8'    => 'utf8_unicode_ci',
        'utf8mb4' => 'utf8mb4_unicode_ci',
    ];

    public function connect(
        #[SensitiveParameter]
        array $params,
    ): Connection {
        $connection = parent::connect($params);

        if (isset($params['charset'])) {
            $collation = self::COLLATIONS[$params['charset']]
                ?? throw new RuntimeException(sprintf('Charset "%s" is not supported.', $params['charset']));
            $connection->exec(sprintf("SET NAMES '%s' COLLATE '%s'", $params['charset'], $collation));
        }

        // Remove ONLY_FULL_GROUP_BY from SQL mode
        $connection->exec("SET SESSION sql_mode = (SELECT REPLACE(@@sql_mode, 'ONLY_FULL_GROUP_BY', ''))");

        // The timezone is set on each connection, as Doctrine DBAL may close and reopen it (e.g. Symfony idle
        // connections listener). PHP timezone is the one defined by `DBmysql::setTimezone()`.
        if ($params['use_timezones'] ?? false) {
            try {
                $connection->exec(sprintf('SET SESSION time_zone = %s', $connection->quote(date_default_timezone_get())));
            } catch (DriverException $e) {
                // The connection remains usable with the server default timezone (e.g. timezone tables not loaded).
                global $PHPLOGGER;
                $PHPLOGGER->error(
                    sprintf('Unable to set the database session timezone: %s', $e->getMessage()),
                    ['exception' => $e]
                );
            }
        }

        return $connection;
    }
}
