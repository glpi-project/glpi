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

namespace tests\units\Glpi\DBAL;

use DB;
use Glpi\Tests\GLPITestCase;
use Psr\Log\LogLevel;

class StatementTest extends GLPITestCase
{
    public function testDeprecatedExecuteUsesPreparingInstance(): void
    {
        global $DB;

        $db = new DB();
        $stmt = $db->prepare('SELECT ? AS `value`, CONNECTION_ID() AS `connection_id`');

        // The global instance is not involved, even when it is not defined.
        $global_db = $DB;
        $DB = null;
        try {
            $this->assertTrue($stmt->execute(['foo']));
        } finally {
            $DB = $global_db;
        }
        $this->hasPhpLogRecordThatContains('`Glpi\DBAL\Statement::execute()` is deprecated', LogLevel::INFO);

        $this->assertSame(
            ['value' => 'foo', 'connection_id' => $db->getConnection()->fetchOne('SELECT CONNECTION_ID()')],
            $stmt->getResult()?->fetchAssoc()
        );
    }

    public function testResultReplayUsesParametersBoundByPreviousExecution(): void
    {
        global $DB;

        $stmt = $DB->prepare('SELECT ? AS `value`');
        $DB->executeStatement($stmt, ['foo']);

        // Parameters remain bound for next executions.
        $DB->executeStatement($stmt);
        $result = $stmt->getResult();
        $this->assertSame(['value' => 'foo'], $result?->fetchAssoc());

        // Moving backward executes the query again (deprecated), with the same parameters.
        $this->assertTrue($result->seek(0));
        $this->hasPhpLogRecordThatContains('Moving backward in a query result is deprecated', LogLevel::INFO);
        $this->assertSame(['value' => 'foo'], $result->fetchAssoc());
    }
}
