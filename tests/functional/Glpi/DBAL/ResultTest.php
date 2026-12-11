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

use Glpi\DBAL\Result;
use Glpi\Tests\GLPITestCase;
use Psr\Log\LogLevel;

class ResultTest extends GLPITestCase
{
    private function getResult(): Result
    {
        return new Result(
            [
                [1, 'first', null],
                [2, 'second', 4.2],
            ],
            [
                ['name' => 'id', 'table' => 'glpi_mocks'],
                ['name' => 'name', 'table' => 'glpi_mocks'],
                ['name' => 'value', 'table' => ''],
            ]
        );
    }

    public function testCounts(): void
    {
        $result = $this->getResult();

        $this->assertSame(2, $result->numRows());
        $this->assertSame(3, $result->numFields());
        $this->assertSame(
            [
                ['name' => 'id', 'table' => 'glpi_mocks'],
                ['name' => 'name', 'table' => 'glpi_mocks'],
                ['name' => 'value', 'table' => ''],
            ],
            $result->getColumns()
        );
    }

    public function testFetchModes(): void
    {
        $result = $this->getResult();

        $this->assertSame(['id' => 1, 'name' => 'first', 'value' => null], $result->fetchAssoc());
        $this->assertSame([2, 'second', 4.2], $result->fetchRow());
        $this->assertNull($result->fetchAssoc());
        $this->assertNull($result->fetchRow());
        $this->assertNull($result->fetchArray());
        $this->assertNull($result->fetchObject());

        $this->assertTrue($result->seek(0));
        $this->assertSame(
            [0 => 1, 1 => 'first', 2 => null, 'id' => 1, 'name' => 'first', 'value' => null],
            $result->fetchArray()
        );
        $this->assertEquals((object) ['id' => 2, 'name' => 'second', 'value' => 4.2], $result->fetchObject());
    }

    public function testFetchAllAssoc(): void
    {
        $result = $this->getResult();

        $result->fetchRow();
        $this->assertSame(
            [['id' => 2, 'name' => 'second', 'value' => 4.2]],
            $result->fetchAllAssoc()
        );
        $this->assertSame([], $result->fetchAllAssoc());
    }

    public function testSeek(): void
    {
        $result = $this->getResult();

        $this->assertTrue($result->seek(1));
        $this->assertSame(2, $result->fetchAssoc()['id']);

        $this->assertFalse($result->seek(2));
        $this->assertFalse($result->seek(-1));
        $this->assertNull($result->fetchAssoc());
    }

    public function testDuplicatedColumnNames(): void
    {
        $result = new Result(
            [[1, 2]],
            [
                ['name' => 'id', 'table' => 'glpi_a'],
                ['name' => 'id', 'table' => 'glpi_b'],
            ]
        );

        $this->assertSame(['id' => 2], $result->fetchAssoc());
        $result->seek(0);
        $this->assertSame([1, 2], $result->fetchRow());
    }

    public function testFree(): void
    {
        $result = $this->getResult();
        $result->free();

        $this->assertSame(0, $result->numRows());
        $this->assertNull($result->fetchAssoc());
    }

    public function testDeprecatedMysqliApi(): void
    {
        $result = $this->getResult();

        $this->assertSame(2, $result->num_rows);
        $this->hasPhpLogRecordThatContains('`Glpi\DBAL\Result::num_rows` is deprecated', LogLevel::INFO);

        $this->assertSame(3, $result->field_count);
        $this->hasPhpLogRecordThatContains('`Glpi\DBAL\Result::field_count` is deprecated', LogLevel::INFO);

        $this->assertSame(['id' => 1, 'name' => 'first', 'value' => null], $result->fetch_assoc());
        $this->hasPhpLogRecordThatContains('`Glpi\DBAL\Result::fetch_assoc()` is deprecated', LogLevel::INFO);

        $this->assertTrue($result->data_seek(1));
        $this->hasPhpLogRecordThatContains('`Glpi\DBAL\Result::data_seek()` is deprecated', LogLevel::INFO);

        $this->assertSame([2, 'second', 4.2], $result->fetch_row());
        $this->hasPhpLogRecordThatContains('`Glpi\DBAL\Result::fetch_row()` is deprecated', LogLevel::INFO);

        $this->assertEquals(
            [(object) ['name' => 'id', 'table' => 'glpi_mocks'], (object) ['name' => 'name', 'table' => 'glpi_mocks'], (object) ['name' => 'value', 'table' => '']],
            $result->fetch_fields()
        );
        $this->hasPhpLogRecordThatContains('`Glpi\DBAL\Result::fetch_fields()` is deprecated', LogLevel::INFO);
    }

    private function getDriverResult(?\Closure $execute_again = null): Result
    {
        global $DB;

        return Result::fromDriverResult(
            $DB->getConnection()->executeQuery(self::DRIVER_RESULT_QUERY),
            $execute_again
        );
    }

    private const DRIVER_RESULT_QUERY = "SELECT 1 AS `id`, 'first' AS `name` UNION ALL SELECT 2, 'second' UNION ALL SELECT 3, 'third'";

    public function testDriverResult(): void
    {
        $result = $this->getDriverResult();

        $this->assertSame(3, $result->numRows());
        $this->assertSame(2, $result->numFields());
        $this->assertSame([['name' => 'id', 'table' => ''], ['name' => 'name', 'table' => '']], $result->getColumns());

        $this->assertSame([1, 'first'], $result->fetchRow());
        $this->assertSame(['id' => 2, 'name' => 'second'], $result->fetchAssoc());
        $this->assertEquals((object) ['id' => 3, 'name' => 'third'], $result->fetchObject());
        $this->assertNull($result->fetchRow());
        $this->assertNull($result->fetchAssoc());
    }

    public function testDriverResultForwardSeek(): void
    {
        $result = $this->getDriverResult(static fn() => throw new \LogicException('Query must not be executed again.'));

        $this->assertTrue($result->seek(0));
        $this->assertTrue($result->seek(2));
        $this->assertSame([3, 'third'], $result->fetchRow());
        $this->assertFalse($result->seek(3));
        $this->assertFalse($result->seek(-1));
    }

    public function testDriverResultBackwardSeek(): void
    {
        global $DB;

        $executions = 0;
        $result = $this->getDriverResult(static function () use ($DB, &$executions) {
            $executions++;
            return $DB->getConnection()->executeQuery(self::DRIVER_RESULT_QUERY);
        });

        $this->assertSame([1, 'first'], $result->fetchRow());
        $this->assertSame([2, 'second'], $result->fetchRow());

        $this->assertTrue($result->seek(1));
        $this->assertSame(1, $executions);
        $this->hasPhpLogRecordThatContains('Moving backward in a query result is deprecated', LogLevel::INFO);
        $this->assertSame([2, 'second'], $result->fetchRow());

        $this->assertTrue($result->seek(0));
        $this->assertSame(2, $executions);
        $this->hasPhpLogRecordThatContains('Moving backward in a query result is deprecated', LogLevel::INFO);
        $this->assertSame([1, 'first'], $result->fetchRow());
    }

    public function testDriverResultBackwardSeekToRemovedRow(): void
    {
        global $DB;

        // Rows have been removed when the query is executed again.
        $result = $this->getDriverResult(
            static fn() => $DB->getConnection()->executeQuery(self::DRIVER_RESULT_QUERY . ' LIMIT 0')
        );
        $result->fetchRow();

        $this->assertFalse($result->seek(0));
        $this->hasPhpLogRecordThatContains('Moving backward in a query result is deprecated', LogLevel::INFO);
        $this->assertSame(0, $result->numRows());
        $this->assertNull($result->fetchRow());
    }

    public function testDriverResultBackwardSeekToRemovedRowOfNonEmptyResult(): void
    {
        global $DB;

        // Some rows have been removed when the query is executed again.
        $result = $this->getDriverResult(
            static fn() => $DB->getConnection()->executeQuery(self::DRIVER_RESULT_QUERY . ' LIMIT 1')
        );
        while ($result->fetchRow() !== null) {
            // Read every row.
        }

        $this->assertFalse($result->seek(2));
        $this->hasPhpLogRecordThatContains('Moving backward in a query result is deprecated', LogLevel::INFO);
        $this->assertSame(1, $result->numRows());
        // The cursor does not point to another row.
        $this->assertNull($result->fetchRow());
    }

    public function testDriverResultBackwardSeekWithoutExecutionCallback(): void
    {
        $result = $this->getDriverResult();
        $result->fetchRow();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Query result can only be read forward.');
        $result->seek(0);
    }

    public function testDriverResultFree(): void
    {
        $result = $this->getDriverResult();
        $result->free();

        $this->assertSame(0, $result->numRows());
        $this->assertNull($result->fetchRow());
        $this->assertFalse($result->seek(0));
    }

    public function testDeprecatedFetchAllModes(): void
    {
        // `mysqli_result::fetch_all()` returns rows indexed by column position by default.
        $this->assertSame([[1, 'first', null], [2, 'second', 4.2]], $this->getResult()->fetch_all());
        $this->hasPhpLogRecordThatContains(
            '`Glpi\DBAL\Result::fetch_all()` is deprecated, use `Glpi\DBAL\Result::fetchRow()` instead.',
            LogLevel::INFO
        );

        $this->assertSame([[1, 'first', null], [2, 'second', 4.2]], $this->getResult()->fetch_all(MYSQLI_NUM));
        $this->hasPhpLogRecordThatContains(
            '`Glpi\DBAL\Result::fetch_all()` is deprecated, use `Glpi\DBAL\Result::fetchRow()` instead.',
            LogLevel::INFO
        );

        $this->assertSame(
            [['id' => 1, 'name' => 'first', 'value' => null], ['id' => 2, 'name' => 'second', 'value' => 4.2]],
            $this->getResult()->fetch_all(MYSQLI_ASSOC)
        );
        $this->hasPhpLogRecordThatContains(
            '`Glpi\DBAL\Result::fetch_all()` is deprecated, use `Glpi\DBAL\Result::fetchAllAssoc()` instead.',
            LogLevel::INFO
        );

        $this->assertSame(
            [
                [0 => 1, 1 => 'first', 2 => null, 'id' => 1, 'name' => 'first', 'value' => null],
                [0 => 2, 1 => 'second', 2 => 4.2, 'id' => 2, 'name' => 'second', 'value' => 4.2],
            ],
            $this->getResult()->fetch_all(MYSQLI_BOTH)
        );
        $this->hasPhpLogRecordThatContains(
            '`Glpi\DBAL\Result::fetch_all()` is deprecated, use `Glpi\DBAL\Result::fetchArray()` instead.',
            LogLevel::INFO
        );
    }

    public function testDeprecatedFetchArrayModes(): void
    {
        // `mysqli_result::fetch_array()` returns both column positions and names by default.
        $this->assertSame(
            [0 => 1, 1 => 'first', 2 => null, 'id' => 1, 'name' => 'first', 'value' => null],
            $this->getResult()->fetch_array()
        );
        $this->hasPhpLogRecordThatContains(
            '`Glpi\DBAL\Result::fetch_array()` is deprecated, use `Glpi\DBAL\Result::fetchArray()` instead.',
            LogLevel::INFO
        );

        $this->assertSame(['id' => 1, 'name' => 'first', 'value' => null], $this->getResult()->fetch_array(MYSQLI_ASSOC));
        $this->hasPhpLogRecordThatContains(
            '`Glpi\DBAL\Result::fetch_array()` is deprecated, use `Glpi\DBAL\Result::fetchAssoc()` instead.',
            LogLevel::INFO
        );

        $this->assertSame([1, 'first', null], $this->getResult()->fetch_array(MYSQLI_NUM));
        $this->hasPhpLogRecordThatContains(
            '`Glpi\DBAL\Result::fetch_array()` is deprecated, use `Glpi\DBAL\Result::fetchRow()` instead.',
            LogLevel::INFO
        );

        $result = $this->getResult();
        $this->assertTrue($result->seek(1));
        $this->assertSame([2, 'second', 4.2], $result->fetch_array(MYSQLI_NUM));
        $this->assertNull($result->fetch_array(MYSQLI_ASSOC));
        $this->hasPhpLogRecordThatContains('use `Glpi\DBAL\Result::fetchRow()` instead', LogLevel::INFO);
        $this->hasPhpLogRecordThatContains('use `Glpi\DBAL\Result::fetchAssoc()` instead', LogLevel::INFO);
    }
}
