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

namespace tests\units;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result as DriverResult;
use Doctrine\DBAL\Driver\Statement as DriverStatement;
use Doctrine\DBAL\DriverManager;
use Glpi\DBAL\Doctrine\ConnectionParamsFactory;
use Glpi\DBAL\Parts\Select;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryParam;
use Glpi\DBAL\QuerySubQuery;
use Glpi\DBAL\Result;
use Glpi\Debug\Profile;
use Glpi\Exception\Database\QueryException;
use Glpi\Exception\Database\StatementException;
use Glpi\Tests\GLPITestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LogLevel;

/* Test for inc/dbmysql.class.php */

class DBTest extends GLPITestCase
{
    public function testTableExist()
    {
        $instance = new \DB();
        $this->assertTrue($instance->tableExists('glpi_configs'));
        $this->assertFalse($instance->tableExists('fakeTable'));
    }

    public function testSslConnectionIsNeverPlaintext()
    {
        // SSL enabled without any key, certificate, CA, CA path nor cipher.
        $instance = new class extends \DB {
            public $dbssl = true;
            public $dbsslkey = null;
            public $dbsslcert = null;
            public $dbsslca = null;
            public $dbsslcapath = null;
            public $dbsslcacipher = null;
        };

        if (!$instance->connected) {
            // SSL is not available (server without SSL support, Unix socket, ...):
            // the connection must fail rather than fall back to plaintext.
            $this->assertNotEmpty($instance->error());
            return;
        }

        $cipher = $instance->doQuery("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetchRow()[1];
        $this->assertNotEmpty($cipher, 'The connection is not encrypted.');
    }

    public function testFieldExists()
    {
        $instance = new \DB();
        $this->assertTrue($instance->fieldExists('glpi_configs', 'id'));
        $this->assertFalse($instance->fieldExists('glpi_configs', 'ID'));
        $this->assertFalse($instance->fieldExists('glpi_configs', 'fakeField'));
    }

    public function testFieldExistsNoTable()
    {
        $instance = new \DB();
        $this->assertFalse($instance->fieldExists('fakeTable', 'id'));
        $this->hasPhpLogRecordThatContains(
            'Table fakeTable does not exist',
            LogLevel::WARNING
        );
    }

    public function testFieldExistsNoTableNoField()
    {
        $instance = new \DB();
        $this->assertFalse($instance->fieldExists('fakeTable', 'fakeField'));
        $this->hasPhpLogRecordThatContains(
            'Table fakeTable does not exist',
            LogLevel::WARNING
        );
    }

    public function testWarningsRaisedWhileReadingStatementResult(): void
    {
        global $DB;

        // Comparing a numeric column to an empty string produces a warning while the rows are read
        iterator_to_array($DB->request([
            'FROM'  => 'glpi_crontasks',
            'WHERE' => ['frequency' => ''],
        ]));
        $this->hasPhpLogRecordThatContains(
            'Truncated incorrect', // value type differs between MySQL and MariaDB
            LogLevel::WARNING
        );
    }

    public function testWarningsRaisedWhileReadingStatementResultInDebugProfile(): void
    {
        global $DB;

        $use_mode = $_SESSION['glpi_use_mode'];
        $_SESSION['glpi_use_mode'] = \Session::DEBUG_MODE;
        try {
            iterator_to_array($DB->request([
                'FROM'  => 'glpi_crontasks',
                'WHERE' => ['frequency' => ''],
            ]));
        } finally {
            $_SESSION['glpi_use_mode'] = $use_mode;
        }
        $this->hasPhpLogRecordThatContains('Truncated incorrect', LogLevel::WARNING);

        $queries = Profile::getCurrent()->getDebugInfo()['sql']['queries'];
        $query = end($queries);
        $this->assertStringContainsString('`glpi_crontasks`', $query['raw_query']);
        $this->assertStringContainsString('Truncated incorrect', $query['warnings']);
    }

    public static function nameProvider()
    {
        return [
            ['field', '`field`'],
            ['`field`', '`field`'],
            ['*', '*'],
            ['table.field', '`table`.`field`'],
            ['table.*', '`table`.*'],
            ['field AS f', '`field` AS `f`'],
            ['field as f', '`field` AS `f`'],
            ['table.field as f', '`table`.`field` AS `f`'],

            // various spacing around AS
            ['`table`.`field`AS`alias`', '`table`.`field` AS `alias`'],
            ['`table`.`field` AS`alias`', '`table`.`field` AS `alias`'],
            ['`table`.`field`AS `alias`', '`table`.`field` AS `alias`'],
            ['`table`.`field`  AS `alias`', '`table`.`field` AS `alias`'],

            // db.table.name cases
            ['db.table.field', '`db`.`table`.`field`'],
            ['db.table.field as f', '`db`.`table`.`field` AS `f`'],
            ['`db`.`table`.`field` AS alias', '`db`.`table`.`field` AS `alias`'],

            // names containing a backtick
            ['ta`ble', '`ta``ble`'],
            ['ta`ble.f`i`e`l`d', '`ta``ble`.`f``i``e``l``d`'],
        ];
    }

    #[DataProvider('nameProvider')]
    public function testQuoteName($raw, $quoted)
    {
        $this->assertSame($quoted, \DBmysql::quoteName($raw));
    }

    public static function dataValue()
    {
        return [
            ['foo', "'foo'"],
            ['bar', "'bar'"],
            ['42', "'42'"],
            ['+33', "'+33'"],
            [null, 'NULL'],
            ['null', 'NULL'],
            ['NULL', 'NULL'],
            [new QueryExpression('`field`'), '`field`'],
            ['`field', "'`field'"],
            [false, "'0'"],
            [true, "'1'"],
            ['Glpi\Socket', "'Glpi\\\Socket'"],
        ];
    }

    #[DataProvider('dataValue')]
    public function testQuoteValue($raw, $expected)
    {
        $this->assertSame($expected, \DBmysql::quoteValue($raw));
    }

    public static function dataInterpolateParams(): iterable
    {
        yield ['SELECT * FROM `glpi_computers`', null, 'SELECT * FROM `glpi_computers`'];
        yield ['SELECT * FROM `glpi_computers`', [], 'SELECT * FROM `glpi_computers`'];

        // nominal case, several placeholders
        yield [
            'SELECT * FROM `glpi_computers` WHERE `name` = ? AND `id` = ?',
            ['foo', 42],
            'SELECT * FROM `glpi_computers` WHERE `name` = \'foo\' AND `id` = \'42\'',
        ];

        // special values
        yield ['SELECT * FROM `t` WHERE `a` = ?', [null], 'SELECT * FROM `t` WHERE `a` = NULL'];
        yield ['SELECT * FROM `t` WHERE `a` = ?', [true], 'SELECT * FROM `t` WHERE `a` = 1'];
        yield ['SELECT * FROM `t` WHERE `a` = ?', [false], 'SELECT * FROM `t` WHERE `a` = 0'];

        // a value used to be handled as a regex replacement string: `$1` was expanded as a
        // (non existing) capturing group, and silently dropped from the displayed query
        yield [
            'SELECT * FROM `t` WHERE `a` = ?',
            ['$1 and ${2}'],
            'SELECT * FROM `t` WHERE `a` = \'$1 and ${2}\'',
        ];

        // a `?` contained in a value used to be picked as the next placeholder, shifting
        // every remaining parameter
        yield [
            'SELECT * FROM `t` WHERE `a` = ? AND `b` = ?',
            ['what?', 'z'],
            'SELECT * FROM `t` WHERE `a` = \'what?\' AND `b` = \'z\'',
        ];

        // quoting is left untouched
        yield [
            'SELECT * FROM `t` WHERE `a` = ?',
            ["O'Brien"],
            'SELECT * FROM `t` WHERE `a` = \'O\\\'Brien\'',
        ];
        yield [
            'SELECT * FROM `t` WHERE `a` = ?',
            ['back\\slash'],
            'SELECT * FROM `t` WHERE `a` = \'back\\\\slash\'',
        ];

        // keys are ignored, just like when binding
        yield [
            'SELECT * FROM `t` WHERE `a` = ? AND `b` = ?',
            ['a' => 'foo', 'b' => 'bar'],
            'SELECT * FROM `t` WHERE `a` = \'foo\' AND `b` = \'bar\'',
        ];

        // more parameters than placeholders
        yield ['SELECT * FROM `t` WHERE `a` = ?', ['foo', 'bar'], 'SELECT * FROM `t` WHERE `a` = \'foo\''];
        // more placeholders than parameters
        yield [
            'SELECT * FROM `t` WHERE `a` = ? AND `b` = ?',
            ['foo'],
            'SELECT * FROM `t` WHERE `a` = \'foo\' AND `b` = ?',
        ];
    }

    #[DataProvider('dataInterpolateParams')]
    public function testInterpolateParams(string $query, ?array $params, string $expected)
    {
        $instance = new \DB();
        $this->assertSame($expected, $instance->interpolateParams($query, $params));
    }


    public static function dataInsert()
    {
        return [
            [
                'table', [
                    'field'  => 'value',
                    'other'  => 'doe',
                ],
                'INSERT INTO `table` (`field`, `other`) VALUES (?, ?)',
                ['value', 'doe'],
            ], [
                '`table`', [
                    '`field`'  => 'value',
                    '`other`'  => 'doe',
                ],
                'INSERT INTO `table` (`field`, `other`) VALUES (?, ?)',
                ['value', 'doe'],
            ], [
                'table', [
                    'field'  => new QueryParam(),
                    'other'  => new QueryParam(),
                ],
                'INSERT INTO `table` (`field`, `other`) VALUES (?, ?)',
                [],
            ], [
                'table', new QuerySubQuery([
                    'SELECT' => ['id', 'name'],
                    'FROM' => 'other',
                    'WHERE' => ['NOT' => ['name' => null]],
                ]),
                'INSERT INTO `table` (SELECT `id`, `name` FROM `other` WHERE NOT (`name` IS NULL))',
                [],
            ],
        ];
    }

    #[DataProvider('dataInsert')]
    public function testBuildInsert(string $table, array|QuerySubQuery $values, string $expected_sql, array $expected_values)
    {
        $instance = new \DB();
        $insert = $instance->buildInsert($table, $values);
        $this->assertSame($expected_sql, $this->cleanSQL($insert->getQuery()));
        $this->assertSame($expected_values, $insert->getParams());
    }

    public static function dataUpdate()
    {
        return [
            [
                'table', [
                    'field'  => 'value',
                    'other'  => 'doe',
                ], [
                    'id'  => 1,
                ],
                [],
                'UPDATE `table` SET `field` = ?, `other` = ? WHERE `id` = ?',
                ['value', 'doe', 1],
            ], [
                'table', [
                    'field'  => 'value',
                ], [
                    'id'  => [1, 2],
                ],
                [],
                'UPDATE `table` SET `field` = ? WHERE `id` IN (?, ?)',
                ['value', 1, 2],
            ], [
                'table', [
                    'field'  => 'value',
                ], [
                    'NOT'  => ['id' => [1, 2]],
                ],
                [],
                'UPDATE `table` SET `field` = ? WHERE  NOT (`id` IN (?, ?))',
                ['value', 1, 2],
            ], [
                'table', [
                    'field'  => new QueryParam(),
                ], [
                    'NOT' => ['id' => [new QueryParam(), new QueryParam()]],
                ],
                [],
                'UPDATE `table` SET `field` = ? WHERE  NOT (`id` IN (?, ?))',
                [],
            ], [
                'table', [
                    'field'  => new QueryExpression(\DBmysql::quoteName('field') . ' + 1'),
                ], [
                    'id'  => [1, 2],
                ],
                [],
                'UPDATE `table` SET `field` = `field` + 1 WHERE `id` IN (?, ?)',
                [1, 2],
            ], [
                'table', [
                    'field'  => new QueryExpression(\DBmysql::quoteName('field') . ' + 1'),
                ], [
                    'id'  => [1, 2],
                ],
                [],
                'UPDATE `table` SET `field` = `field` + 1 WHERE `id` IN (?, ?)',
                [1, 2],
            ], [
                'table', [
                    'field'  => 'value',
                ], [
                    'id'  => [1, 2],
                ],
                [
                    'LEFT JOIN' => [
                        'another_table' => [
                            'ON' => [
                                'table'         => 'foreign_id',
                                'another_table' => 'id',
                            ],
                        ],
                        'table_3' => [
                            'ON' => [
                                'another_table' => 'some_id',
                                'table_3'       => 'id',
                            ],
                        ],
                    ],
                ],
                'UPDATE `table`'
                . ' LEFT JOIN `another_table` ON (`table`.`foreign_id` = `another_table`.`id`)'
                . ' LEFT JOIN `table_3` ON (`another_table`.`some_id` = `table_3`.`id`)'
                . ' SET `field` = ? WHERE `id` IN (?, ?)',
                ['value', 1, 2],
            ], [
                // JOIN with a placeholder in its ON clause: values must be ordered
                // as they appear in the query (JOIN, then SET, then WHERE).
                'glpi_rulecriterias', [
                    'criteria' => 'name',
                ], [
                    'criteria' => 'servicepack_name',
                ],
                [
                    'INNER JOIN' => [
                        'glpi_rules' => [
                            'FKEY' => [
                                'glpi_rulecriterias' => 'rules_id',
                                'glpi_rules'         => 'id',
                                [
                                    'AND' => ['glpi_rules.sub_type' => 'RuleDictionnaryOperatingSystemServicePack'],
                                ],
                            ],
                        ],
                    ],
                ],
                'UPDATE `glpi_rulecriterias`'
                . ' INNER JOIN `glpi_rules` ON (`glpi_rulecriterias`.`rules_id` = `glpi_rules`.`id`'
                . ' AND `glpi_rules`.`sub_type` = ?)'
                . ' SET `criteria` = ? WHERE `criteria` = ?',
                ['RuleDictionnaryOperatingSystemServicePack', 'name', 'servicepack_name'],
            ],
        ];
    }

    #[DataProvider('dataUpdate')]
    public function testBuildUpdate(string $table, array $values, array $where, array $joins, string $expected_sql, array $expected_values)
    {
        $instance = new \DB();
        $update = $instance->buildUpdate($table, $values, $where, $joins);
        $this->assertSame($expected_sql, $update->getQuery());
        $this->assertSame($expected_values, $update->getParams());
    }

    public function testBuildUpdateWException()
    {
        $instance = new \DB();
        $this->expectExceptionMessage('Cannot run an UPDATE query without WHERE clause!');
        $instance->buildUpdate('table', ['a' => 'b'], []);
    }

    public static function dataDelete()
    {
        return [
            [
                'table', [
                    'id'  => 1,
                ],
                [],
                'DELETE `table` FROM `table` WHERE `id` = ?',
                [1],
            ], [
                'table', [
                    'id'  => [1, 2],
                ],
                [],
                'DELETE `table` FROM `table` WHERE `id` IN (?, ?)',
                [1, 2],
            ], [
                'table', [
                    'NOT'  => ['id' => [1, 2]],
                ],
                [],
                'DELETE `table` FROM `table` WHERE  NOT (`id` IN (?, ?))',
                [1, 2],
            ], [
                'table', [
                    'NOT'  => ['id' => [new QueryParam(), new QueryParam()]],
                ],
                [],
                'DELETE `table` FROM `table` WHERE  NOT (`id` IN (?, ?))',
                [],
            ], [
                'table', [
                    'id'  => 1,
                ],
                [
                    'LEFT JOIN' => [
                        'another_table' => [
                            'ON' => [
                                'table'         => 'foreign_id',
                                'another_table' => 'id',
                            ],
                        ],
                        'table_3' => [
                            'ON' => [
                                'another_table' => 'some_id',
                                'table_3'       => 'id',
                            ],
                        ],
                    ],
                ],
                'DELETE `table` FROM `table`'
                . ' LEFT JOIN `another_table` ON (`table`.`foreign_id` = `another_table`.`id`)'
                . ' LEFT JOIN `table_3` ON (`another_table`.`some_id` = `table_3`.`id`)'
                . ' WHERE `id` = ?',
                [1],
            ],
        ];
    }

    #[DataProvider('dataDelete')]
    public function testBuildDelete(string $table, array $where, array $joins, string $expected_sql, array $expected_values)
    {
        $instance = new \DB();
        $delete = $instance->buildDelete($table, $where, $joins);
        $this->assertSame($expected_sql, $delete->getQuery());
        $this->assertSame($expected_values, $delete->getParams());
    }

    public function testBuildDeleteWException()
    {
        $instance = new \DB();
        $this->expectExceptionMessage('Cannot run an DELETE query without WHERE clause!');
        $instance->buildDelete('table', []);
    }

    /**
     * doQuery() must accept a BasePart instance (as returned by buildInsert(),
     * buildUpdate() and buildDelete()) and run it as a prepared statement, with
     * its parameters bound, instead of sending the raw query - which still holds
     * `?` placeholders - to the server.
     */
    public function testDoQueryWithBasePart()
    {
        $db = new \DB();
        $db->log_deprecation_warnings = false; // Prevent deprecation warning from MySQL server

        $table = sprintf('glpitests_%s', uniqid());
        $db->doQuery(
            sprintf(
                'CREATE TABLE `%s` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `name` VARCHAR(255) NULL) ENGINE=InnoDB',
                $table
            )
        );

        try {
            // INSERT - a value that requires escaping makes sure parameters are
            // actually bound and not concatenated into the query.
            $insert = $db->buildInsert($table, ['name' => "O'Brien"]);
            $this->assertTrue($db->doQuery($insert));
            $this->assertSame(1, $db->getAffectedRows());
            $id = $db->insertId();

            $rows = iterator_to_array($db->request(['FROM' => $table]));
            $this->assertCount(1, $rows);
            $this->assertSame("O'Brien", reset($rows)['name']);

            // UPDATE
            $update = $db->buildUpdate($table, ['name' => 'updated'], ['id' => $id]);
            $this->assertTrue($db->doQuery($update));
            $this->assertSame(1, $db->getAffectedRows());

            $row = $db->request(['FROM' => $table, 'WHERE' => ['id' => $id]])->current();
            $this->assertSame('updated', $row['name']);

            // DELETE
            $delete = $db->buildDelete($table, ['id' => $id]);
            $this->assertTrue($db->doQuery($delete));
            $this->assertSame(1, $db->getAffectedRows());
            $this->assertCount(0, iterator_to_array($db->request(['FROM' => $table])));
        } finally {
            $db->doQuery(sprintf('DROP TABLE `%s`', $table));
        }
    }

    /**
     * A BasePart that produces a result set (a SELECT) must make doQuery()
     * return the corresponding result, with its parameters bound.
     */
    public function testDoQueryWithBasePartReturningResult()
    {
        $db = new \DB();

        $select = (new Select())
            ->setQuery('SELECT ? AS `value`')
            ->setParams([42]);

        $result = $db->doQuery($select);
        $this->assertInstanceOf(Result::class, $result);
        $this->assertSame('42', $result->fetchAssoc()['value']);
    }

    public function testListTables()
    {
        $instance = new \DB();
        $tables = $instance->listTables();
        $this->assertInstanceOf(\DBmysqlIterator::class, $tables);
        $this->assertGreaterThan(100, count($tables));
        $tables = $instance->listTables('glpi_configs');
        $this->assertInstanceOf(\DBmysqlIterator::class, $tables);
        $this->assertCount(1, $tables);
    }

    public function testSchemaChecksOnNonCompliantTables(): void
    {
        $db = new \DB();
        $db->log_deprecation_warnings = false; // Prevent deprecation warning from MySQL server
        // Prevent GLPI warnings about the non-compliant definitions below.
        $db->use_utf8mb4 = true;
        $db->allow_datetime = true;
        $db->allow_signed_keys = true;

        $core_table   = sprintf('glpi_testschemachecks_%s', uniqid());
        $plugin_table = sprintf('glpi_plugin_testschemachecks_%s', uniqid());
        foreach ([$core_table, $plugin_table] as $table) {
            $db->doQuery(
                sprintf(
                    'CREATE TABLE `%s` (
                        `id` int NOT NULL AUTO_INCREMENT,
                        `users_id` int NOT NULL DEFAULT 0,
                        `items_id` int unsigned NOT NULL DEFAULT 0,
                        `date` datetime NULL,
                        `name` varchar(255) CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NULL,
                        PRIMARY KEY (`id`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                    $table
                )
            );
        }

        try {
            foreach ([false, true] as $exclude_plugins) {
                $expected_tables = $exclude_plugins ? [$core_table] : [$core_table, $plugin_table];
                $found_tables = static fn(iterable $rows): array => array_values(array_intersect(
                    [$core_table, $plugin_table],
                    array_column(iterator_to_array($rows, false), 'TABLE_NAME')
                ));

                $this->assertSame($expected_tables, $found_tables($db->getTzIncompatibleTables($exclude_plugins)));
                $this->assertSame($expected_tables, $found_tables($db->getNonUtf8mb4Tables($exclude_plugins)));

                $signed_keys = [];
                foreach ($db->getSignedKeysColumns($exclude_plugins) as $row) {
                    if (in_array($row['TABLE_NAME'], [$core_table, $plugin_table], true)) {
                        $signed_keys[] = $row['TABLE_NAME'] . '.' . $row['COLUMN_NAME'];
                    }
                }
                sort($signed_keys);
                $expected_signed_keys = [];
                foreach ($expected_tables as $table) {
                    $expected_signed_keys[] = $table . '.id';
                    $expected_signed_keys[] = $table . '.users_id';
                }
                sort($expected_signed_keys);
                $this->assertSame($expected_signed_keys, $signed_keys);
            }
        } finally {
            foreach ([$core_table, $plugin_table] as $table) {
                $db->doQuery(sprintf('DROP TABLE `%s`', $table));
            }
        }
    }

    public function testTablesHasItemtype()
    {
        $dbu = new \DbUtils();
        $instance = new \DB();
        $list = $instance->listTables();
        $this->assertInstanceOf(\DBmysqlIterator::class, $list);
        $this->assertGreaterThan(200, count($list));

        // Tables that don't have an itemtype on purpose
        $excluded_tables = [
            'glpi_assets_assets', 'glpi_assets_assetmodels', 'glpi_assets_assettypes',
            'glpi_appliancerelations', 'glpi_dropdowns_dropdowns', 'glpi_oauth_access_tokens', 'glpi_oauth_auth_codes',
            'glpi_oauth_refresh_tokens', 'glpi_stencils', 'glpi_itemtranslations_itemtranslations', 'glpi_itils_validationsteps',
            'glpi_usertokens', 'glpi_users_sessions', 'glpi_users_sessionhistories',
        ];

        //check if each table has a corresponding itemtype
        foreach ($list as $line) {
            $this->assertCount(1, $line);
            $table = $line['TABLE_NAME'];
            if (in_array($table, $excluded_tables, true)) {
                //FIXME temporary hack for unit tests
                continue;
            }
            $type = $dbu->getItemTypeForTable($table);
            $this->assertNotNull($type, 'Cannot find type for table ' . $table);
            $item = $dbu->getItemForItemtype($type);
            $this->assertInstanceOf(\CommonDBTM::class, $item, get_class($item));
            $this->assertSame($type, $item::class);
            $this->assertEquals($table, $dbu->getTableForItemType($type));
        }
    }

    public function testEscape()
    {
        $instance = new \DB();
        $this->assertSame('nothing to do', $instance->escape('nothing to do'));
        $this->assertSame("shoul\\'be escaped", $instance->escape("shoul'be escaped"));
        $this->assertSame("First\\nSecond", $instance->escape("First\nSecond"));
        $this->assertSame("First\\rSecond", $instance->escape("First\rSecond"));
        $this->assertSame('Hi, \\"you\\"', $instance->escape('Hi, "you"'));

        $stringable_object = new class ("L'Appel de Cthulhu") {
            public function __construct(private string $val) {}

            public function __toString()
            {
                return $this->val;
            }
        };
        $this->assertSame("L\'Appel de Cthulhu", $instance->escape($stringable_object));
    }

    public static function commentsProvider()
    {
        return [
            [
                'sql' => "SQL EXPRESSION;
/* Here begins a
   multiline comment */
OTHER EXPRESSION;
",
                'expected'  => "SQL EXPRESSION;
OTHER EXPRESSION;",
            ],
        ];
    }

    #[DataProvider('commentsProvider')]
    public function testRemoveSqlComments($sql, $expected)
    {
        $instance = new \DB();
        $this->assertSame($expected, $instance->removeSqlComments($sql));
    }

    /**
     * Sql expressions provider
     */
    public static function sqlProvider()
    {
        return array_merge([
            [
                'sql'       => "SQL;\n-- comment;\n\nSQL2;",
                'expected'  => "SQL;\n\nSQL2;",
            ],
        ], self::commentsProvider());
    }

    #[DataProvider('sqlProvider')]
    public function testRemoveSqlRemarks($sql, $expected)
    {
        $instance = new \DB();
        $this->assertSame($expected, $instance->removeSqlRemarks($sql));
    }

    public static function tableOptionProvider(): iterable
    {
        yield [
            'sql' => <<<SQL
                CREATE TABLE `%s` (
                    `nameid` varchar(100) NOT NULL,
                    UNIQUE KEY (`nameid`)
                )
SQL,
            'db_properties' => [],
            'warning' => null,
        ];

        // Warnings related to MyISAM usage
        $myisam_declarations = [
            'engine=MyISAM', // without ending `;`
            'engine=MyISAM;', // with ending `;`
            ' Engine =  myisam ', // mixed case
            '   ENGINE  =    MYISAM  ', // uppercase with lots of spaces
            " ENGINE = 'MyISAM'", // surrounded by quotes
            "ROW_FORMAT=DYNAMIC ENGINE=MyISAM", // preceded by another option
            "ENGINE=MyISAM ROW_FORMAT=DYNAMIC", // followed by another option
        ];

        foreach ($myisam_declarations as $table_options) {
            yield [
                'sql' => <<<SQL
                    CREATE TABLE `%s` (
                        `nameid` varchar(100) NOT NULL,
                        UNIQUE KEY (`nameid`)
                    ){$table_options}
SQL,
                'db_properties' => [],
                'warning' => 'Usage of "MyISAM" engine is discouraged, please use "InnoDB" engine.',
            ];
        }

        // Warnings related to datetime fields
        yield [
            'sql' => <<<SQL
                CREATE TABLE `%s` (
                    `nameid` varchar(100) NOT NULL,
                    `date` datetime NOT NULL,
                    UNIQUE KEY (`nameid`)
                )
SQL,
            'db_properties' => [
                'allow_datetime' => true,
            ],
            'warning' => null,
        ];
        yield [
            'sql' => <<<SQL
                CREATE TABLE `%s` (
                    `nameid` varchar(100) NOT NULL,
                    `date` datetime NOT NULL,
                    UNIQUE KEY (`nameid`)
                )
SQL,
            'db_properties' => [
                'allow_datetime' => false,
            ],
            'warning' => 'Usage of "DATETIME" fields is discouraged, please use "TIMESTAMP" fields instead.',
        ];

        // Warnings related to 'utf8mb4' usage when DB not yet migrated to 'utf8mb4'
        yield [
            'sql' => <<<SQL
                CREATE TABLE `%s` (
                    `nameid` varchar(100) NOT NULL,
                    UNIQUE KEY (`nameid`)
                ) ENGINE = InnoDB ROW_FORMAT = DYNAMIC DEFAULT CHARSET = utf8 COLLATE = utf8_unicode_ci
SQL,
            'db_properties' => [
                'use_utf8mb4' => false,
            ],
            'warning' => null,
        ];
        yield [
            'sql' => <<<SQL
                CREATE TABLE `%s` (
                    `nameid` varchar(100) NOT NULL,
                    UNIQUE KEY (`nameid`)
                ) ENGINE = InnoDB ROW_FORMAT = DYNAMIC DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci
SQL,
            'db_properties' => [
                'use_utf8mb4' => false,
            ],
            'warning' => 'Usage of "utf8mb4" charset/collation detected, should be "utf8"',
        ];

        // Warnings related to 'utf8' usage when DB has been migrated to 'utf8mb4'
        yield [
            'sql' => <<<SQL
                CREATE TABLE `%s` (
                    `nameid` varchar(100) NOT NULL,
                    UNIQUE KEY (`nameid`)
                ) ENGINE = InnoDB ROW_FORMAT = DYNAMIC DEFAULT CHARSET = utf8 COLLATE = utf8_unicode_ci
SQL,
            'db_properties' => [
                'use_utf8mb4' => true,
            ],
            'warning' => 'Usage of "utf8" charset/collation detected, should be "utf8mb4"',
        ];
        yield [
            'sql' => <<<SQL
                CREATE TABLE `%s` (
                    `nameid` varchar(100) NOT NULL,
                    UNIQUE KEY (`nameid`)
                ) ENGINE = InnoDB ROW_FORMAT = DYNAMIC DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci
SQL,
            'db_properties' => [
                'use_utf8mb4' => true,
            ],
            'warning' => null,
        ];

        // Warnings related to usage of signed integers in primary/foreign key fields.
        $int_declarations = [
            '`id` int NOT NULL AUTO_INCREMENT, PRIMARY KEY (`id`),' => 'id',
            '`id` int unsigned NOT NULL AUTO_INCREMENT, PRIMARY KEY (`id`),' => null,
            '`users_id` int DEFAULT NULL,' => 'users_id',
            '`users_id` int unsigned DEFAULT NULL,' => null,
            '`users_id_tech` int NOT NULL,' => 'users_id_tech',
            '`users_id_tech` int unsigned NOT NULL,' => null,
            'id int DEFAULT NULL,' => 'id', // field name without backticks
            '`users_id`int         unsigned DEFAULT NULL,' => null, // uncommon whitespaces
            '`unconventionnalid` int DEFAULT NULL,' => null, // not matching naming conventions
            '`id_computer` int DEFAULT NULL,' => null, // not matching naming conventions
        ];
        foreach ($int_declarations as $int_declaration => $warning_field) {
            yield [
                'sql' => <<<SQL
                    CREATE TABLE `%s` (
                        `nameid` varchar(100) NOT NULL,
                        {$int_declaration}
                        UNIQUE KEY (`nameid`)
                    )
SQL,
                'db_properties' => [
                    'allow_signed_keys' => true,
                ],
                'warning' => null, // No warning as we allow signed keys
            ];
            yield [
                'sql' => <<<SQL
                    CREATE TABLE `%s` (
                        `nameid` varchar(100) NOT NULL,
                        {$int_declaration}
                        UNIQUE KEY (`nameid`)
                    )
SQL,
                'db_properties' => [
                    'allow_signed_keys' => false,
                ],
                'warning' => $warning_field !== null
                    ? sprintf('Usage of signed integers in primary or foreign keys is discouraged, please use unsigned integers instead in `{$table}`.`%s`.', $warning_field)
                    : null,
            ];
        }

        // Check table name extracted in warnings
        $table_declarations = [
            'CREATE TEMPORARY TABLE `%s`', // temporary table
            'CREATE TABLE IF NOT EXISTS `%s`', // if not exists
            'CREATE TABLE`%s`', // no space before table name
            'CREATE TABLE %s', // no quotes
            'CREATE   TEMPORARY  TABLE      IF   NOT    EXISTS`%s`', // random spacing
        ];
        foreach ($table_declarations as $table_declaration) {
            yield [
                'sql' => <<<SQL
                    {$table_declaration} (
                        `id` int NOT NULL AUTO_INCREMENT,
                        PRIMARY KEY (`id`)
                    )
SQL,
                'db_properties' => [
                    'allow_signed_keys' => false,
                ],
                'warning' => sprintf('Usage of signed integers in primary or foreign keys is discouraged, please use unsigned integers instead in `{$table}`.`id`.'),
            ];
        }
    }

    #[DataProvider('tableOptionProvider')]
    public function testAlterOrCreateTableWarnings(
        string $sql,
        array $db_properties,
        ?string $warning = null
    ) {
        $db = new \DB();

        $create_query_template = $sql;
        $drop_query_template = 'DROP TABLE `%s`';

        $db->log_deprecation_warnings = false; // Prevent deprecation warning from MySQL server
        foreach ($db_properties as $db_property => $value) {
            $db->$db_property = $value;
        }

        $asserter = $warning === null ? 'notExists' : 'exists';

        $table = sprintf('glpitests_%s', uniqid());
        $db->doQuery(sprintf($create_query_template, $table));
        $db->doQuery(sprintf($drop_query_template, $table));

        if ($warning !== null) {
            $this->hasPhpLogRecordThatContains(
                str_replace(['{$table}'], [$table], $warning),
                LogLevel::WARNING
            );
        }
    }

    public function testRollbackSavepoints()
    {
        global $DB;

        $DB->beginTransaction();

        $computer = new \Computer();
        $DB->beginTransaction();
        $computers_id_0 = $computer->add([
            'name'        => 'computer0',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $computers_id_0);
        $DB->beginTransaction();
        $computers_id_1 = $computer->add([
            'name'        => 'computer1',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $computers_id_1);
        $this->assertTrue($computer->getFromDB($computers_id_1));

        // Inner transaction is rollbacked, the 'computer1' created inside it is
        // deleted.
        $DB->rollBack();
        $this->assertFalse($computer->getFromDB($computers_id_1));
        $this->assertTrue($computer->getFromDB($computers_id_0));

        // Outer transaction is rollbacked, the 'computer0' created inside it is
        // deleted.
        $DB->rollBack();
        $this->assertFalse($computer->getFromDB($computers_id_1));
        $this->assertFalse($computer->getFromDB($computers_id_0));

        // Final manual rollback as this class do not extends DBTestCase
        $DB->rollBack();
    }

    public function testCommitSavepoints()
    {
        global $DB;

        $DB->beginTransaction();

        $computer = new \Computer();
        $DB->beginTransaction();
        $computers_id_0 = $computer->add([
            'name'        => 'computer0',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $computers_id_0);
        $DB->beginTransaction();
        $computers_id_1 = $computer->add([
            'name'        => 'computer1',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $computers_id_1);
        $this->assertTrue($computer->getFromDB($computers_id_1));

        // Inner transaction is commited, no data change from previous state.
        $DB->commit();
        $this->assertTrue($computer->getFromDB($computers_id_1));
        $this->assertTrue($computer->getFromDB($computers_id_0));

        // Outer transaction is commited, no data change from previous state.
        $DB->commit();
        $this->assertTrue($computer->getFromDB($computers_id_1));
        $this->assertTrue($computer->getFromDB($computers_id_0));

        // Final manual rollback as this class do not extends DBTestCase
        $DB->rollBack();
    }

    public function testRollbackThenCommitSavepoints()
    {
        global $DB;

        $DB->beginTransaction();

        $computer = new \Computer();
        $DB->beginTransaction();
        $computers_id_0 = $computer->add([
            'name'        => 'computer0',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $computers_id_0);
        $DB->beginTransaction();
        $computers_id_1 = $computer->add([
            'name'        => 'computer1',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $computers_id_1);
        $this->assertTrue($computer->getFromDB($computers_id_1));

        // Inner transaction is commited, the 'computer1' created inside it is
        // deleted.
        $DB->rollBack();
        $this->assertFalse($computer->getFromDB($computers_id_1));
        $this->assertTrue($computer->getFromDB($computers_id_0));

        // Outer transaction is commited, no data change from previous state.
        $DB->commit();
        $this->assertFalse($computer->getFromDB($computers_id_1));
        $this->assertTrue($computer->getFromDB($computers_id_0));

        // Final manual rollback as this class do not extends DBTestCase
        $DB->rollBack();
    }

    public function testCommitThenRollbackSavepoints()
    {
        global $DB;

        $DB->beginTransaction();

        $computer = new \Computer();
        $DB->beginTransaction();
        $computers_id_0 = $computer->add([
            'name'        => 'computer0',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $computers_id_0);
        $DB->beginTransaction();
        $computers_id_1 = $computer->add([
            'name'        => 'computer1',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $computers_id_1);
        $this->assertTrue($computer->getFromDB($computers_id_1));

        // Inner transaction is commited, both computer still exists
        $DB->commit();
        $this->assertTrue($computer->getFromDB($computers_id_1));
        $this->assertTrue($computer->getFromDB($computers_id_0));

        // Outer transaction is rollbacked, both computers are removed.
        $DB->rollBack();
        $this->assertFalse($computer->getFromDB($computers_id_1));
        $this->assertFalse($computer->getFromDB($computers_id_0));

        // Final manual rollback as this class do not extends DBTestCase
        $DB->rollBack();
    }

    public function testQueryWarningsAreLogged()
    {
        $db = new \DB();

        $db->doQuery('SELECT 1/0');
        $this->hasPhpLogRecordThatContains('1365: Division by 0', LogLevel::WARNING);

        $db->doQuery('SELECT CAST("1a" AS SIGNED), CAST("123b" AS SIGNED)');
        $this->hasPhpLogRecordThatContains(
            '1292: Truncated incorrect INTEGER value: \'1a\'' . "\n" . '1292: Truncated incorrect INTEGER value: \'123b\'',
            LogLevel::WARNING
        );
    }

    public static function fetchResultProvider(): iterable
    {
        foreach (['fetchArray', 'fetchRow', 'fetchAssoc', 'fetchObject'] as $method) {
            // No more results => null.
            yield [
                'method'   => $method,
                'row'      => null,
                'expected' => null,
            ];

            // Data produced by GLPI <= 10.0 XSS cleaning process.
            yield [
                'method'   => $method,
                'row'      => [
                    'id'      => 10,
                    'content' => '&lt;strong&gt;string&lt;/strong&gt;',
                    'extra'   => null,
                ],
                'expected' => [
                    'id'      => 10,
                    'content' => '<strong>string</strong>',
                    'extra'   => null,
                ],
            ];

            // Data produced by GLPI 10.0 XSS cleaning process.
            yield [
                'method'   => $method,
                'row'      => [
                    'id'      => 10,
                    'content' => '&#60;p&#62;HTML containing a code snippet&#60;/p&#62;&#60;pre&#62;&#38;lt;a href=&#38;quot;/test&#38;quot;&#38;gt;link&#38;lt;/a&#38;gt;&#60;/pre&#62;',
                    'extra'   => null,
                ],
                'expected' => [
                    'id'      => 10,
                    'content' => '<p>HTML containing a code snippet</p><pre>&lt;a href=&quot;/test&quot;&gt;link&lt;/a&gt;</pre>',
                    'extra'   => null,
                ],
            ];

            // Data produced by GLPI 11.0.
            yield [
                'method'   => $method,
                'row'      => [
                    'id'      => 10,
                    'content' => '<p>HTML containing a code snippet</p><pre>&lt;a href=&quot;/test&quot;&gt;link&lt;/a&gt;</pre>',
                    'extra'   => null,
                ],
                'expected' => [
                    'id'      => 10,
                    'content' => '<p>HTML containing a code snippet</p><pre>&lt;a href=&quot;/test&quot;&gt;link&lt;/a&gt;</pre>',
                    'extra'   => null,
                ],
            ];
        }
    }

    #[DataProvider('fetchResultProvider')]
    public function testDecodeFetchResult(string $method, ?array $row, ?array $expected)
    {
        $build_result = static fn() => new Result(
            $row === null ? [] : [array_values($row)],
            array_map(static fn(string $name) => ['name' => $name, 'table' => 'glpi_mocks'], array_keys($row ?? []))
        );
        $format = static fn(?array $values) => match (true) {
            $values === null          => null,
            $method === 'fetchArray'  => array_values($values) + $values,
            $method === 'fetchRow'    => array_values($values),
            $method === 'fetchObject' => (object) $values,
            default                   => $values,
        };

        $instance = new \DB();

        $instance->setMustUnsanitizeData(true);
        $this->assertEquals($format($expected), $instance->{$method}($build_result()));

        $instance->setMustUnsanitizeData(false);
        $this->assertEquals($format($row), $instance->{$method}($build_result()));
    }

    public static function dataDrop()
    {
        return [
            [
                'tablename',
                'TABLE',
                false,
                'DROP TABLE `tablename`',
            ], [
                'viewname',
                'VIEW',
                false,
                'DROP VIEW `viewname`',
            ], [
                'tablename',
                'TABLE',
                true,
                'DROP TABLE IF EXISTS `tablename`',
            ], [
                'viewname',
                'VIEW',
                true,
                'DROP VIEW IF EXISTS `viewname`',
            ],
        ];
    }

    #[DataProvider('dataDrop')]
    public function testBuildDrop($name, $type, $exists, $expected)
    {
        $instance = new \DB();
        $this->assertSame($expected, $instance->buildDrop($name, $type, $exists));
    }

    public function testBuildDropWException()
    {
        $instance = new \DB();
        $this->expectExceptionMessage('Unknown type to drop: UNKNOWN');
        $this->assertSame('', $instance->buildDrop('aname', 'UNKNOWN'));
    }

    public function testExecuteStatementValueMismatch()
    {
        $instance = new \DB();
        $stmt = $instance->prepare("SELECT ? AS `a`, 'x?y' AS `b`");

        $this->expectException(StatementException::class);
        $this->expectExceptionMessage('Number of placeholders (1) in SQL statement does not match number of values (2).');
        $instance->executeStatement($stmt, [1, 2]);
    }

    public function testExecuteStatementIgnoresQuotedQuestionMarks(): void
    {
        $instance = new \DB();
        $stmt = $instance->prepare(
            "SELECT ? AS `a?`, 'x?y' AS `b`, 'it''s?' AS `c`, 'back\\'slash?' AS `d`, \"double?\" AS `e`, ? AS `f`"
        );
        $instance->executeStatement($stmt, ['first', 'last']);

        $this->assertSame(
            ['a?' => 'first', 'b' => 'x?y', 'c' => "it's?", 'd' => "back'slash?", 'e' => 'double?', 'f' => 'last'],
            $stmt->getResult()?->fetchAssoc()
        );
    }

    public function testCloseMarksConnectionAsClosed(): void
    {
        $instance = new \DB();
        $this->assertTrue($instance->connected);

        $this->assertTrue($instance->close());
        $this->assertFalse($instance->connected);

        // Error accessors must not reopen the connection.
        $this->assertSame(0, $instance->errno());
        $this->assertSame('', $instance->error());
        $this->assertFalse($instance->close());
    }

    public static function failingQueryProvider(): iterable
    {
        yield 'prepare error' => [
            static fn(\DBmysql $db) => $db->doQuery('SELECT * FROM `glpi_not_a_table`'),
            1146,
        ];
        yield 'execution error' => [
            static fn(\DBmysql $db) => $db->doQuery('SELECT 1 FROM DUAL WHERE 1 = (SELECT 1 UNION SELECT 2)'),
            1242,
        ];
        yield 'execution error with parameters' => [
            static fn(\DBmysql $db) => $db->insert('glpi_configs', ['id' => 1, 'context' => 'core', 'name' => 'test']),
            1062,
        ];
        yield 'execution error with iterator' => [
            static fn(\DBmysql $db) => $db->request([
                'SELECT' => new QueryExpression('(SELECT 1 UNION SELECT 2)'),
                'FROM'   => 'glpi_configs',
            ]),
            1242,
        ];
    }

    #[DataProvider('failingQueryProvider')]
    public function testErrorAccessorsReportLastQueryError(callable $query, int $errno): void
    {
        $instance = new \DB();

        try {
            $query($instance);
            $this->fail('Query should have failed.');
        } catch (QueryException|StatementException) {
            // expected
        }
        $this->assertSame($errno, $instance->errno());
        $this->assertNotSame('', $instance->error());

        // A successful query resets the error.
        $instance->doQuery('SELECT 1');
        $this->assertSame(0, $instance->errno());
        $this->assertSame('', $instance->error());
    }

    public function testSetTimezoneFailureIsReported(): void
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
        $connection = DriverManager::getConnection(
            ConnectionParamsFactory::fromConfigClass(\DB::class),
            (new Configuration())->setMiddlewares([$failing_timezone])
        );
        $instance = new class (null, $connection) extends \DBmysql {
            public $use_timezones = true;
        };

        $php_timezone = date_default_timezone_get();
        try {
            $instance->setTimezone('Europe/Paris');
        } finally {
            date_default_timezone_set($php_timezone);
        }

        // Connection remains usable, the failure is reported.
        $this->assertSame(1, $instance->getConnection()->fetchOne('SELECT 1'));
        $this->hasPhpLogRecordThatContains(
            "Unable to set the database session timezone: An exception occurred while executing a query: Unknown or incorrect time zone: 'Europe/Paris",
            LogLevel::ERROR
        );
    }

    public function testDoQueryUsesTextProtocolForStatementsThatCannotBePrepared(): void
    {
        // MariaDB prepares almost every statement, the error returned by MySQL for
        // statements like `SHOW COUNT(*) WARNINGS` is simulated by a driver middleware.
        $unpreparable = new class implements Middleware {
            public function wrap(Driver $driver): Driver
            {
                return new class ($driver) extends AbstractDriverMiddleware {
                    public function connect(array $params): DriverConnection
                    {
                        return new class (parent::connect($params)) extends AbstractConnectionMiddleware {
                            public function prepare(string $sql): DriverStatement
                            {
                                $this->checkPreparable($sql);
                                return parent::prepare($sql);
                            }

                            public function query(string $sql): DriverResult
                            {
                                // The `mysqli` driver prepares queries executed without parameters too.
                                $this->checkPreparable($sql);
                                return parent::query($sql);
                            }

                            private function checkPreparable(string $sql): void
                            {
                                if (str_starts_with($sql, 'SHOW')) {
                                    throw new class ('This command is not supported in the prepared statement protocol yet', 'HY000', 1295) extends AbstractException {};
                                }
                            }
                        };
                    }
                };
            }
        };
        $connection = DriverManager::getConnection(
            ConnectionParamsFactory::fromConfigClass(\DB::class),
            (new Configuration())->setMiddlewares([$unpreparable])
        );
        $instance = new class (null, $connection) extends \DBmysql {};

        $result = $instance->doQuery("SHOW VARIABLES LIKE 'version'");
        $this->assertInstanceOf(Result::class, $result);
        $this->assertSame(1, $result->numRows());
        $this->assertSame(['Variable_name', 'Value'], array_column($result->getColumns(), 'name'));
        $this->assertSame('version', $result->fetchAssoc()['Variable_name'] ?? null);

        $this->assertTrue($instance->doQuery('SET @glpi_test = 1'));

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/^MySQL query error: .* \\(1064\\) in SQL query "SHOW NOTHING"\\.$/');
        $instance->doQuery('SHOW NOTHING');
    }

    public static function connectionCharsetProvider(): iterable
    {
        yield [true, 'utf8mb4', 'utf8mb4_unicode_ci'];
        yield [false, 'utf8mb3', 'utf8mb3_unicode_ci'];
    }

    #[DataProvider('connectionCharsetProvider')]
    public function testSetConnectionCharset(bool $use_utf8mb4, string $expected_charset, string $expected_collation): void
    {
        $db = new \DB();
        $db->use_utf8mb4 = $use_utf8mb4;
        $db->setConnectionCharset();

        $this->assertSame(
            ['charset' => $expected_charset, 'collation' => $expected_collation],
            $db->getConnection()->fetchAssociative('SELECT @@character_set_connection AS charset, @@collation_connection AS collation')
        );
    }

    public function testGetDbInstanceUsingPropertiesWithoutDatabase(): void
    {
        global $DB;

        $db = \DBConnection::getDbInstanceUsingProperties([
            'dbhost'     => $DB->dbhost,
            'dbuser'     => $DB->dbuser,
            'dbpassword' => $DB->dbpassword,
            'dbdefault'  => '',
        ]);

        $this->assertTrue($db->connected);
        $this->assertNull($db->getConnection()->fetchOne('SELECT DATABASE()'));

        $db->doQuery('USE ' . $db::quoteName($DB->dbdefault));
        $this->assertSame($DB->dbdefault, $db->getConnection()->fetchOne('SELECT DATABASE()'));
    }

    public function testGetDbInstanceUsingPropertiesConnectionFailure(): void
    {
        global $DB;

        $db = \DBConnection::getDbInstanceUsingProperties([
            'dbhost'     => $DB->dbhost,
            'dbuser'     => $DB->dbuser,
            'dbpassword' => rawurlencode('not the ' . rawurldecode($DB->dbpassword)),
            'dbdefault'  => '',
        ]);

        $this->assertFalse($db->connected);
        $this->assertSame(1045, $db->errno());
        $this->assertStringContainsString('Access denied', $db->error());
    }

    public function testGetDbInstanceUsingPropertiesUnknownProperty(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown "foo" property.');

        \DBConnection::getDbInstanceUsingProperties(['foo' => 'bar']);
    }
}
