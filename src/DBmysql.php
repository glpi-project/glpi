<?php

/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @copyright 2003-2014 by the INDEPNET Development Team.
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

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Result as DoctrineResult;
use Doctrine\DBAL\SQL\Parser\Visitor;
use Doctrine\DBAL\Statement as DoctrineStatement;
use Glpi\DBAL\Doctrine\ConnectionFactory;
use Glpi\DBAL\Doctrine\ConnectionParamsFactory;
use Glpi\DBAL\Parts\BasePart;
use Glpi\DBAL\Parts\Delete;
use Glpi\DBAL\Parts\Insert;
use Glpi\DBAL\Parts\Update;
use Glpi\DBAL\QueryElementInterface;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryParam;
use Glpi\DBAL\QuerySubQuery;
use Glpi\DBAL\QueryUnion;
use Glpi\DBAL\Result;
use Glpi\DBAL\Statement;
use Glpi\Debug\Profile;
use Glpi\Exception\Database\QueryException;
use Glpi\Exception\Database\StatementException;
use Glpi\System\Requirement\DbTimezones;
use Glpi\Toolbox\SanitizedStringsDecoder;
use Safe\DateTime;

use function Safe\filesize;
use function Safe\fopen;
use function Safe\fread;
use function Safe\preg_match;
use function Safe\preg_replace;
use function Safe\preg_split;

/**
 *  Database class for Mysql
 **/
class DBmysql
{
    /**
     * Database Host - string or Array of string (round-robin)
     *
     * @var string|string[]
     */
    public $dbhost             = "";
    /**
     * Database User
     *
     * @var string
     */
    public $dbuser             = "";
    /**
     * Database Password
     *
     * @var string
     */
    public $dbpassword         = "";
    /**
     * Default Database
     *
     * @var string
     */
    public $dbdefault          = "";

    /**
     * The database connection.
     */
    protected Connection $connection;

    /**
     * Error raised by the last connection attempt, if it failed.
     */
    private ?DBALException $connection_error = null;

    /**
     * Message and code of the error raised by the last query, if it failed.
     * Doctrine DBAL `mysqli` driver prepares every query, and errors raised during the execution of a prepared statement
     * are not always reported by the native connection.
     *
     * @var array{string, int}|null
     */
    private ?array $last_query_error = null;

    /**
     * Whether instances are created only to read their configuration (see {@link self::readConfiguration()}).
     */
    private static bool $reading_configuration = false;

    /**
     * Replica management
     *
     * @var bool
     */
    public $replica            = false;

    /**
     * Defines if connection must use SSL.
     *
     * @var bool
     */
    public $dbssl              = false;

    /**
     * The path name to the key file (used in case of SSL connection).
     *
     * @var ?string
     * @see mysqli::ssl_set()
     */
    public $dbsslkey           = null;

    /**
     * The path name to the certificate file (used in case of SSL connection).
     *
     * @var ?string
     * @see mysqli::ssl_set()
     */
    public $dbsslcert          = null;

    /**
     * The path name to the certificate authority file (used in case of SSL connection).
     *
     * @var ?string
     * @see mysqli::ssl_set()
     */
    public $dbsslca            = null;

    /**
     * The pathname to a directory that contains trusted SSL CA certificates in PEM format
     * (used in case of SSL connection).
     *
     * @var ?string
     * @see mysqli::ssl_set()
     */
    public $dbsslcapath        = null;

    /**
     * A list of allowable ciphers to use for SSL encryption (used in case of SSL connection).
     *
     * @var ?string
     * @see mysqli::ssl_set()
     */
    public $dbsslcacipher      = null;

    /**
     * Determine if timezones should be used for timestamp fields.
     * Defaults to false to keep backward compatibility with old DB.
     *
     * @var bool
     */
    public $use_timezones = false;

    /**
     * Determine if warnings related to MySQL deprecations should be logged too.
     * Defaults to false as this option should only on development/test environment.
     *
     * @var bool
     */
    public $log_deprecation_warnings = false;

    /**
     * Determine if utf8mb4 should be used for DB connection and tables altering operations.
     * Defaults to false to keep backward compatibility with old DB.
     *
     * @var bool
     */
    public $use_utf8mb4 = false;

    /**
     * Determine if datetime fields usage should be allowed for tables creation/altering operations.
     * Defaults to true to keep backward compatibility with old DB.
     *
     * @var bool
     */
    public $allow_datetime = true;

    /**
     * Determine if signed integers in primary/foreign keys usage should be allowed for tables creation/altering operations.
     * Defaults to true to keep backward compatibility with old DB.
     *
     * @var bool
     */
    public $allow_signed_keys = true;


    /** Is it a first connection ?
     * Indicates if the first connection attempt is successful or not
     * if first attempt fail -> display a warning which indicates that glpi is in readonly
     *
     * @var bool
     */
    public bool $first_connection   = true;
    // Is connected to the DB ?
    public bool $connected          = false;

    //to calculate execution time
    public bool|float $execution_time          = false;

    private bool $cache_disabled = false;

    private DBmysqlIterator $iterator;

    /**
     * Cached list fo tables.
     *
     * @see self::tableExists()
     */
    private array $table_cache = [];

    /**
     * Cached list of fields.
     *
     * @see self::listFields()
     */
    private array $field_cache = [];

    /**
     * Indicates whether the data fetched from DB must be unsanitized.
     */
    private bool $must_unsanitize_data = false;
    private int $affected_rows = 0;

    /**
     * MySQL error code returned for statements that cannot be prepared.
     */
    private const ER_UNSUPPORTED_PS = 1295;

    /**
     * DBAL parameter types matching the legacy `mysqli` types.
     */
    private const PARAMETER_TYPES = [
        'i' => ParameterType::INTEGER,
        'd' => ParameterType::STRING,
        's' => ParameterType::STRING,
        'b' => ParameterType::LARGE_OBJECT,
    ];

    /**
     * Get the configuration values of the given database class, without connecting to the database.
     *
     * The class is instantiated, so that values computed by an overridden constructor are taken into account.
     *
     * @param class-string<DBmysql> $class
     *
     * @return array<string, mixed>
     */
    public static function readConfiguration(string $class): array
    {
        if (!is_a($class, self::class, true)) {
            throw new InvalidArgumentException(sprintf('"%s" is not a database configuration class.', $class));
        }

        self::$reading_configuration = true;
        try {
            return get_object_vars(new $class());
        } finally {
            self::$reading_configuration = false;
        }
    }

    /**
     * Constructor / Connect to the MySQL Database
     *
     * @param int         $choice     host number (default NULL)
     * @param ?Connection $connection Connection to use; when not provided, a connection is created from the current settings
     *
     * @return void
     */
    public function __construct($choice = null, ?Connection $connection = null)
    {
        // Handle separate DB instances per worker for unit tests (when enabled)
        // First runner will use the existing `glpi` database
        // Second runner will use `glpi_2`
        // Third runner will use `glpi_3`
        // And so on...
        $test_token = getenv('TEST_TOKEN');
        if ($test_token !== false && $test_token !== '' && $test_token > 1) {
            $this->dbdefault = $this->dbdefault . '_' . $test_token;
        }

        if (self::$reading_configuration) {
            return;
        }

        if ($connection !== null) {
            $this->setConnection($connection);
        } else {
            $this->connect($choice);
        }
    }

    /**
     * Connect using current database settings
     * Use dbhost, dbuser, dbpassword and dbdefault
     *
     * @param int $choice host number (default NULL)
     *
     * @return void
     */
    public function connect($choice = null)
    {
        $this->setConnection(
            ConnectionFactory::create(ConnectionParamsFactory::fromProperties(get_object_vars($this), $choice))
        );
    }

    /**
     * Use the given connection, and establish it.
     */
    private function setConnection(Connection $connection): void
    {
        $this->connection = $connection;
        $this->connection_error = null;
        $this->connected = false;

        try {
            // Connections are lazy, force it to be established to know whether the database is reachable.
            $connection->getNativeConnection();
        } catch (DBALException $e) {
            $this->connection_error = $e;
            return;
        }

        // Session timezone is set by `Glpi\DBAL\Doctrine\Middleware\SessionInitializationDriver`.
        $this->connected = true;
    }

    /**
     * Get the Doctrine DBAL connection.
     */
    public function getConnection(): Connection
    {
        return $this->connection;
    }

    /**
     * Get the native `mysqli` connection, for features that are not provided by Doctrine DBAL.
     */
    private function getNativeConnection(): mysqli
    {
        $native_connection = $this->connection->getNativeConnection();
        if (!$native_connection instanceof mysqli) {
            throw new LogicException('A `mysqli` connection is expected.');
        }
        return $native_connection;
    }

    /**
     * Get the message and the code of the driver error that caused the given exception.
     *
     * @return array{string, int}
     */
    public static function getDriverError(DBALException $exception): array
    {
        $driver_exception = $exception->getPrevious() instanceof DriverException ? $exception->getPrevious() : $exception;
        return [$driver_exception->getMessage(), (int) $driver_exception->getCode()];
    }

    /**
     * Escapes special characters in a string for use in an SQL statement,
     * taking into account the current charset of the connection
     *
     * @since 0.84
     *
     * @param string $string String to escape
     *
     * @return string escaped string
     */
    public function escape($string)
    {
        return $this->getNativeConnection()->real_escape_string((string) $string);
    }

    /**
     * Execute a query using the text protocol, for statements that cannot be prepared
     * (Doctrine DBAL `mysqli` driver prepares every query).
     *
     * @return true|Result `true` if the query did not produce a result set
     */
    private function executeUnpreparedQuery(string $query): true|Result
    {
        $native_connection = $this->getNativeConnection();
        // Errors are either thrown or returned, depending on the `mysqli` error reporting mode.
        try {
            $result = $native_connection->query($query);
        } catch (mysqli_sql_exception $e) {
            $this->last_query_error = [$e->getMessage(), (int) $e->getCode()];
            throw new QueryException(
                sprintf('MySQL query error: %s (%d) in SQL query "%s".', $e->getMessage(), $e->getCode(), $query),
                previous: $e
            );
        }
        if ($result === false) {
            $this->last_query_error = [$native_connection->error, $native_connection->errno];
            throw new QueryException(
                sprintf('MySQL query error: %s (%d) in SQL query "%s".', $native_connection->error, $native_connection->errno, $query)
            );
        }
        $this->affected_rows = (int) $native_connection->affected_rows;

        if (!$result instanceof mysqli_result) {
            return true;
        }

        $columns = array_map(
            static fn(object $field) => ['name' => $field->name, 'table' => $field->table],
            $result->fetch_fields()
        );
        $rows = [];
        while (($row = $result->fetch_row()) !== null && $row !== false) {
            $rows[] = array_values($row);
        }
        $result->free();

        return new Result($rows, $columns);
    }

    /**
     * Execute a MySQL query
     *
     * @phpstan-impure Results will depend on database content.
     *
     * @param string|BasePart $query Query to execute
     *
     * @return Result|true Returns true for add/delete/update; and Result for select
     */
    public function doQuery(BasePart|string $query): true|Result
    {
        $is_stmt = false;
        if ($query instanceof BasePart) {
            $params = $query->getParams();
            $query = $query->getQuery();
            $is_stmt = true;
        }
        $debug_data = [
            'query' => $query,
            'time' => 0,
            'rows' => 0,
            'errors' => '',
            'warnings' => '',
        ];

        $start_time = microtime(true);
        $this->last_query_error = null;

        $this->checkForDeprecatedTableOptions($query);
        $this->checkForDDLInsideTransaction($query);

        if ($is_stmt) {
            $stmt = $this->prepare($query);
            $this->executeStatement($stmt, $params);
            $this->affected_rows = $stmt->getAffectedRows();

            // There is no result set for queries like add/delete/update.
            $res = $stmt->getResult() ?? true;
        } else {
            try {
                $result = $this->connection->executeQuery($query);
                $this->affected_rows = (int) $result->rowCount();
                $res = $this->buildResult($result, fn() => $this->connection->executeQuery($query)) ?? true;
            } catch (DBALException $e) {
                if (self::getDriverError($e)[1] !== self::ER_UNSUPPORTED_PS) {
                    $this->last_query_error = self::getDriverError($e);
                    throw $this->createQueryException($query, $e);
                }
                // Statement cannot be prepared, execute it using the text protocol.
                $res = $this->executeUnpreparedQuery($query);
            }
        }

        $duration = (microtime(true) - $start_time) * 1000;

        $debug_data['time'] = $duration;
        $debug_data['rows'] = $this->getAffectedRows();

        // Trigger warning errors if any SQL warnings was produced by the query
        // (prepared statements warnings are checked by executeStatement() method, once rows have been read)
        if (!$is_stmt) {
            $debug_data['warnings'] = $this->getSQLWarnings($query);
        }

        //query data for prepared statements are added in executeStatement method
        if (!$is_stmt && isset($_SESSION['glpi_use_mode']) && ($_SESSION['glpi_use_mode'] == Session::DEBUG_MODE)) {
            Profile::getCurrent()->addSQLQueryData(
                $debug_data['query'],
                [],
                $debug_data['time'],
                $debug_data['rows'],
                $debug_data['errors'],
                $debug_data['warnings']
            );
        }

        if ($this->execution_time === true) {
            $this->execution_time = $duration;
        }
        return $res;
    }

    private function createQueryException(string $query, DBALException $exception): QueryException
    {
        [$message, $code] = self::getDriverError($exception);
        return new QueryException(
            sprintf('MySQL query error: %s (%d) in SQL query "%s".', $message, $code, $query),
            previous: $exception
        );
    }

    private function getSQLWarnings(string $query): string
    {
        $sql_warnings = $this->fetchQueryWarnings(); // Ensure that we collect warning after affected rows
        if (count($sql_warnings) > 0) {
            $warnings_string = implode(
                "\n",
                array_map(
                    static fn($warning) => sprintf('%s: %s', $warning['Code'], $warning['Message']),
                    $sql_warnings
                )
            );

            trigger_error(
                sprintf(
                    "MySQL query warnings:\n  SQL: %s\n  Warnings: \n%s",
                    $query,
                    $warnings_string
                ),
                E_USER_WARNING
            );
        }
        return $warnings_string ?? '';
    }

    /**
     * Prepare a MySQL query
     *
     * @param string $query Query to prepare
     *
     * @return Statement
     */
    public function prepare($query)
    {
        $this->last_query_error = null;
        try {
            $statement = $this->connection->prepare($query);
        } catch (DBALException $e) {
            [$message, $code] = $this->last_query_error = self::getDriverError($e);
            throw new StatementException(sprintf('MySQL prepare error: %s (%d) in SQL query "%s".', $message, $code, $query), $code, $e);
        }
        return new Statement($this, $statement, $query);
    }

    /**
     * Wrap a Doctrine DBAL result into a GLPI result, that reads rows on demand.
     *
     * @param (Closure(): DoctrineResult) $execute_again Callback that executes the query again (see {@link Result::seek()})
     *
     * @return ?Result `null` if the query did not produce a result set (add/delete/update)
     */
    private function buildResult(DoctrineResult $res, Closure $execute_again): ?Result
    {
        if ($res->columnCount() === 0) {
            $res->free();
            return null;
        }

        return Result::fromDriverResult($res, $execute_again);
    }

    /**
     * Give result from a SQL result
     *
     * @param Result $result Query result
     * @param int           $i      Row offset to give
     * @param string|int    $field  Field to give
     *
     * @return mixed Value of the Row $i and the Field $field of the Mysql $result
     */
    public function result($result, $i, $field)
    {
        if (
            $result && ($result->seek($i))
            && ($data = $this->fetchArray($result))
            && isset($data[$field])
        ) {
            return $data[$field];
        }
        return null;
    }

    /**
     * Number of rows
     *
     * @param Result $result Query result
     *
     * @return int number of rows
     */
    public function numrows($result)
    {
        return $result->numRows();
    }

    /**
     * Fetch array of the next row of a Mysql query
     * Please prefer fetchRow or fetchAssoc
     *
     * @param Result $result Query result
     *
     * @return string[]|null array results
     */
    public function fetchArray($result)
    {
        return $this->decodeFetchResult($result->fetchArray());
    }

    /**
     * Fetch row of the next row of a Mysql query
     *
     * @param Result $result Query result
     *
     * @return mixed|null result row
     */
    public function fetchRow($result)
    {
        return $this->decodeFetchResult($result->fetchRow());
    }

    /**
     * Fetch assoc of the next row of a Mysql query
     *
     * @param Result $result Query result
     *
     * @return string[]|null result associative array
     */
    public function fetchAssoc($result)
    {
        return $this->decodeFetchResult($result->fetchAssoc());
    }

    /**
     * Fetch object of the next row of an SQL query
     *
     * @param Result $result Query result
     *
     * @return object|null
     */
    public function fetchObject($result)
    {
        return $this->decodeFetchResult($result->fetchObject());
    }

    /**
     * Move current pointer of a Mysql result to the specific row
     *
     * @param Result $result Query result
     * @param int       $num    Row to move current pointer
     *
     * @return bool
     */
    public function dataSeek($result, $num)
    {
        return $result->seek($num);
    }

    /**
     * Give ID of the last inserted item by Mysql
     *
     * @return mixed
     */
    public function insertId()
    {
        try {
            return $this->connection->lastInsertId();
        } catch (DBALException) {
            // See https://www.php.net/manual/en/mysqli.insert-id.php
            // There is no identity value if `INSERT` statement did not change the `AUTO_INCREMENT` value.
            // We have to retrieve it manually via `LAST_INSERT_ID()`.
            return $this->connection->fetchOne('SELECT LAST_INSERT_ID()');
        }
    }

    /**
     * Give number of fields of a Mysql result
     *
     * @param Result $result Query result
     *
     * @return int number of fields
     */
    public function numFields($result)
    {
        return $result->numFields();
    }

    /**
     * Give name of a field of a Mysql result
     *
     * @param Result $result Query result
     * @param int       $nb     ID of the field
     *
     * @return string name of the field
     */
    public function fieldName($result, $nb)
    {
        return $result->getColumns()[$nb]['name'];
    }


    /**
     * List tables in database
     *
     * @param string $table Table name condition (glpi_% as default to retrieve only glpi tables)
     * @param array  $where Where clause to append
     *
     * @return DBmysqlIterator
     */
    public function listTables($table = 'glpi\_%', array $where = [])
    {
        $iterator = $this->request([
            'SELECT' => 'table_name as TABLE_NAME',
            'FROM'   => 'information_schema.tables',
            'WHERE'  => [
                'table_schema' => $this->dbdefault,
                'table_type'   => 'BASE TABLE',
                'table_name'   => ['LIKE', $table],
            ] + $where,
        ]);
        return $iterator;
    }

    /**
     * Returns tables using "MyIsam" engine.
     *
     * @param bool $exclude_plugins
     *
     * @return DBmysqlIterator
     */
    public function getMyIsamTables(bool $exclude_plugins = false): DBmysqlIterator
    {
        $criteria = [
            'engine' => 'MyIsam',
        ];
        if ($exclude_plugins) {
            $criteria[] = ['NOT' => ['information_schema.tables.table_name' => ['LIKE', 'glpi\_plugin\_%']]];
        }

        $iterator = $this->listTables('glpi\_%', $criteria);

        return $iterator;
    }

    /**
     * Returns tables not using "utf8mb4_*" collation.
     *
     * @param bool $exclude_plugins
     *
     * @return DBmysqlIterator
     */
    public function getNonUtf8mb4Tables(bool $exclude_plugins = false): DBmysqlIterator
    {

        // Find tables that does not use utf8mb4 collation
        $tables_query = [
            'SELECT'     => ['information_schema.tables.table_name as TABLE_NAME'],
            'DISTINCT'   => true,
            'FROM'       => 'information_schema.tables',
            'WHERE'     => [
                'information_schema.tables.table_schema' => $this->dbdefault,
                'information_schema.tables.table_name'   => ['LIKE', 'glpi\_%'],
                'information_schema.tables.table_type'    => 'BASE TABLE',
                ['NOT' => ['information_schema.tables.table_collation' => ['LIKE', 'utf8mb4\_%']]],
            ],
        ];

        // Find columns that does not use utf8mb4 collation
        $columns_query = [
            'SELECT'     => ['information_schema.columns.table_name as TABLE_NAME'],
            'DISTINCT'   => true,
            'FROM'       => 'information_schema.columns',
            'WHERE'     => [
                'information_schema.columns.table_schema' => $this->dbdefault,
                'information_schema.columns.table_name'   => $this->getGlpiTablesNamesSubQuery($exclude_plugins),
                ['NOT' => ['information_schema.columns.collation_name' => null]],
                ['NOT' => ['information_schema.columns.collation_name' => ['LIKE', 'utf8mb4\_%']]],
            ],
        ];

        if ($exclude_plugins) {
            $tables_query['WHERE'][] = ['NOT' => ['information_schema.tables.table_name' => ['LIKE', 'glpi\_plugin\_%']]];
        }

        $iterator = $this->request([
            'SELECT'   => ['TABLE_NAME'],
            'DISTINCT' => true,
            'FROM'     => new QueryUnion([$tables_query, $columns_query], true),
            'ORDER'    => ['TABLE_NAME'],
        ]);

        return $iterator;
    }

    /**
     * Returns tables not compatible with timezone usage, i.e. having "datetime" columns.
     *
     * @param bool $exclude_plugins
     *
     * @return DBmysqlIterator
     *
     * @since 10.0.0
     */
    public function getTzIncompatibleTables(bool $exclude_plugins = false): DBmysqlIterator
    {

        $query = [
            'SELECT'       => ['information_schema.columns.table_name as TABLE_NAME'],
            'DISTINCT'     => true,
            'FROM'         => 'information_schema.columns',
            'WHERE'       => [
                'information_schema.columns.table_schema' => $this->dbdefault,
                'information_schema.columns.table_name'   => $this->getGlpiTablesNamesSubQuery($exclude_plugins),
                'information_schema.columns.data_type'    => 'datetime',
            ],
            'ORDER'       => ['TABLE_NAME'],
        ];

        $iterator = $this->request($query);

        return $iterator;
    }


    /**
     * Returns columns that uses signed integers for primary/foreign keys.
     *
     * @param bool $exclude_plugins
     *
     * @return DBmysqlIterator
     *
     * @since 9.5.7
     */
    public function getSignedKeysColumns(bool $exclude_plugins = false)
    {
        $query = [
            'SELECT'       => [
                'information_schema.columns.table_name as TABLE_NAME',
                'information_schema.columns.column_name as COLUMN_NAME',
                'information_schema.columns.data_type as DATA_TYPE',
                'information_schema.columns.column_default as COLUMN_DEFAULT',
                'information_schema.columns.is_nullable as IS_NULLABLE',
                'information_schema.columns.extra as EXTRA',
            ],
            'FROM'         => 'information_schema.columns',
            'WHERE'       => [
                'information_schema.columns.table_schema' => $this->dbdefault,
                'information_schema.columns.table_name'   => $this->getGlpiTablesNamesSubQuery($exclude_plugins),
                [
                    'OR' => [
                        ['information_schema.columns.column_name' => 'id'],
                        ['information_schema.columns.column_name' => ['LIKE', '%\_id']],
                        ['information_schema.columns.column_name' => ['LIKE', '%\_id\_%']],
                    ],
                ],
                'information_schema.columns.data_type' => ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'],
                ['NOT' => ['information_schema.columns.column_type' => ['LIKE', '%unsigned%']]],
            ],
            'ORDER'       => ['TABLE_NAME'],
        ];

        $iterator = $this->request($query);

        return $iterator;
    }

    /**
     * Returns a subquery that lists the GLPI tables of the current database, to filter
     * `information_schema.columns` on.
     *
     * A join on `information_schema.tables` would make the server read the tables of
     * every database it hosts.
     *
     * @param bool $exclude_plugins
     *
     * @return QuerySubQuery
     */
    private function getGlpiTablesNamesSubQuery(bool $exclude_plugins): QuerySubQuery
    {
        $criteria = [
            'information_schema.tables.table_schema' => $this->dbdefault,
            'information_schema.tables.table_name'   => ['LIKE', 'glpi\_%'],
            'information_schema.tables.table_type'   => 'BASE TABLE',
        ];
        if ($exclude_plugins) {
            $criteria[] = ['NOT' => ['information_schema.tables.table_name' => ['LIKE', 'glpi\_plugin\_%']]];
        }

        return new QuerySubQuery([
            'SELECT' => ['information_schema.tables.table_name'],
            'FROM'   => 'information_schema.tables',
            'WHERE'  => $criteria,
        ]);
    }

    /**
     * Returns foreign keys constraints.
     *
     * @return DBmysqlIterator
     *
     * @since 9.5.7
     */
    public function getForeignKeysContraints()
    {
        $query = [
            'SELECT' => [
                'table_schema as TABLE_SCHEMA',
                'table_name as TABLE_NAME',
                'column_name as COLUMN_NAME',
                'constraint_name as CONSTRAINT_NAME',
                'referenced_table_name as REFERENCED_TABLE_NAME',
                'referenced_column_name as REFERENCED_COLUMN_NAME',
                'ordinal_position as ORDINAL_POSITION',
            ],
            'FROM'   => 'information_schema.key_column_usage',
            'WHERE'  => [
                'referenced_table_schema' => $this->dbdefault,
                'referenced_table_name'   => ['LIKE', 'glpi\_%'],
            ],
            'ORDER'  => ['TABLE_NAME'],
        ];

        $iterator = $this->request($query);

        return $iterator;
    }

    /**
     * List fields of a table
     *
     * @param string  $table    Table name condition
     * @param bool $usecache If use field list cache (default true)
     *
     * @return mixed list of fields
     */
    public function listFields($table, $usecache = true)
    {

        if (!$this->cache_disabled && $usecache && isset($this->field_cache[$table])) {
            return $this->field_cache[$table];
        }
        /** @var Result $result */
        $result = $this->doQuery(sprintf("SHOW COLUMNS FROM %s", self::quoteName($table)));
        if ($this->numrows($result) > 0) {
            $this->field_cache[$table] = [];
            while ($data = $this->fetchAssoc($result)) {
                $this->field_cache[$table][$data["Field"]] = $data;
            }
            return $this->field_cache[$table];
        }
        return [];
    }

    /**
     * Get field of a table
     *
     * @param string  $table
     * @param string  $field
     * @param bool $usecache
     *
     * @return array|null Field characteristics
     */
    public function getField(string $table, string $field, $usecache = true): ?array
    {

        $fields = $this->listFields($table, $usecache);
        return $fields[$field] ?? null;
    }

    /**
     * Get number of affected rows in previous MySQL operation
     *
     * @return int number of affected rows on success, and -1 if the last query failed.
     * @deprecated 12
     */
    public function affectedRows()
    {
        Toolbox::deprecated();
        return $this->getAffectedRows();
    }

    /**
     * Get number of affected rows in previous MySQL operation
     * Rely on a class variable since GLPI v12 and statements usage, as the connection affected rows count is not reliable when statements are used.
     *
     * @return int number of affected rows on success, and -1 if the last query failed.
     */
    public function getAffectedRows(): int
    {
        return $this->affected_rows;
    }

    /**
     * Free result memory
     *
     * @param Result $result Query result
     *
     * @return bool
     */
    public function freeResult($result)
    {
        $result->free();
        return true;
    }

    /**
     * Returns the numerical value of the error message from previous MySQL operation
     *
     * @return int error number from the last MySQL function, or 0 (zero) if no error occurred.
     */
    public function errno()
    {
        if (!$this->connected) {
            return $this->connection_error !== null ? self::getDriverError($this->connection_error)[1] : 0;
        }
        return $this->last_query_error[1] ?? 0;
    }

    /**
     * Returns the text of the error message from previous MySQL operation
     *
     * @return string error text from the last MySQL function, or '' (empty string) if no error occurred.
     */
    public function error()
    {
        if (!$this->connected) {
            return $this->connection_error !== null ? self::getDriverError($this->connection_error)[0] : '';
        }
        return $this->last_query_error[0] ?? '';
    }

    /**
     * Close MySQL connection
     *
     * @return bool TRUE on success or FALSE on failure.
     */
    public function close()
    {
        if ($this->connected) {
            $this->connection->close();
            // Prevent status and error accessors to reopen the connection (Doctrine DBAL connections reconnect lazily).
            $this->connected = false;
            return true;
        }
        return false;
    }

    /**
     * is a replica database?
     *
     * @return bool
     */
    public function isReplica(): bool
    {
        //To remove in v13
        if (property_exists($this, 'slave')) {
            return $this->isSlave(); //@phpstan-ignore method.deprecated
        }
        return $this->replica;
    }

    /**
     * is a slave database ?
     *
     * @return bool
     * @deprecated 12 Use $this->isReplica instead.
     */
    public function isSlave()
    {
        Toolbox::deprecated('Use isReplica()');
        return $this->slave ?? false;
    }

    /**
     * Execute all the request in a file
     *
     * @param string $path with file full path
     *
     * @return true
     */
    public function runFile($path)
    {
        $queries = $this->getQueriesFromFile($path);

        foreach ($queries as $query) {
            $this->doQuery($query);
        }

        return true;
    }

    /**
     * @internal
     *
     * @return array<string>
     */
    public function getQueriesFromFile(string $path): array
    {
        $script = fopen($path, 'r');
        $filesize = filesize($path);
        if (!$script || $filesize === 0) {
            return [];
        }
        $sql_query = fread($script, $filesize) . "\n";

        $sql_query = $this->removeSqlRemarks($sql_query);

        $queries = preg_split('/;\s*$/m', $sql_query);

        $queries = array_filter($queries, static fn($query) => \trim($query) !== '');

        return $queries;
    }

    /**
     * Instanciate a Simple DBIterator
     *
     * @param array|QueryUnion  $criteria Query criteria
     *
     * @return DBmysqlIterator
     *
     * @since 11.0.0 The `$debug` parameter has been removed.
     */
    public function request($criteria)
    {
        $iterator = new DBmysqlIterator($this);
        $iterator->execute(...func_get_args()); // pass all args to be compatible with previous signature
        return $iterator;
    }


    /**
     * Get information about DB connection for showSystemInformation
     *
     * @since 0.84
     *
     * @return string[] Array of label / value
     */
    public function getInfo()
    {
        // No translation, used in sysinfo
        $ret = [];
        /** @var Result $req */
        $req = $this->doQuery("SELECT @@sql_mode as mode, @@version AS vers, @@version_comment AS stype");

        if (($data = $req->fetchArray())) {
            if ($data['stype']) {
                $ret['Server Software'] = $data['stype'];
            }
            if ($data['vers']) {
                $ret['Server Version'] = $data['vers'];
            } else {
                $ret['Server Version'] = $this->getNativeConnection()->server_info;
            }
            if ($data['mode']) {
                $ret['Server SQL Mode'] = $data['mode'];
            } else {
                $ret['Server SQL Mode'] = '';
            }
        }
        $ret['Parameters'] = $this->dbuser . "@" . $this->dbhost . "/" . $this->dbdefault;
        $ret['Host info']  = $this->getNativeConnection()->host_info;

        return $ret;
    }

    /**
     * Get a global DB lock
     *
     * @since 0.84
     *
     * @param string $name lock's name
     *
     * @return bool
     */
    public function getLock($name)
    {
        $name          = $this->quote($this->dbdefault . '.' . $name);
        $query         = "SELECT GET_LOCK($name, 0)";
        /** @var Result $result */
        $result        = $this->doQuery($query);
        [$lock_ok] = $this->fetchRow($result);

        return (bool) $lock_ok;
    }

    /**
     * Release a global DB lock
     *
     * @since 0.84
     *
     * @param string $name lock's name
     *
     * @return bool
     */
    public function releaseLock($name)
    {
        $name          = $this->quote($this->dbdefault . '.' . $name);
        $query         = "SELECT RELEASE_LOCK($name)";
        /** @var Result $result */
        $result        = $this->doQuery($query);
        [$lock_ok] = $this->fetchRow($result);

        return $lock_ok;
    }


    /**
     * Check if a table exists
     *
     * @since 9.2
     * @since 9.5 Added $usecache parameter.
     *
     * @param string  $tablename Table name
     * @param bool $usecache  If use table list cache
     *
     * @return bool
     **/
    public function tableExists($tablename, $usecache = true)
    {

        if (!$this->cache_disabled && $usecache && in_array($tablename, $this->table_cache)) {
            return true;
        }

        // Retrieve all tables if cache is empty but enabled, in order to fill cache
        // with all known tables
        $retrieve_all = !$this->cache_disabled && $this->table_cache === [];

        $result = $this->listTables($retrieve_all ? 'glpi\_%' : $tablename);
        $found_tables = [];
        foreach ($result as $data) {
            $found_tables[] = $data['TABLE_NAME'];
        }

        if (!$this->cache_disabled) {
            $this->table_cache = array_unique(array_merge($this->table_cache, $found_tables));
        }

        if (in_array($tablename, $found_tables)) {
            return true;
        }

        return false;
    }

    /**
     * Check if a field exists
     *
     * @since 9.2
     *
     * @param string  $table    Table name for the field we're looking for
     * @param string  $field    Field name
     * @param bool $usecache Use cache; @see DBmysql::listFields(), defaults to true
     *
     * @return bool
     **/
    public function fieldExists($table, $field, $usecache = true)
    {
        if (!$this->tableExists($table, $usecache)) {
            trigger_error("Table $table does not exists", E_USER_WARNING);
            return false;
        }

        if ($fields = $this->listFields($table, $usecache)) {
            if (isset($fields[$field])) {
                return true;
            }
            return false;
        }
        return false;
    }

    /**
     * Disable table cache globally; usefull for migrations
     *
     * @return void
     */
    public function disableTableCaching()
    {
        $this->cache_disabled = true;
    }

    /**
     * Quote field name
     *
     * @since 9.3
     *
     * @param string|QueryElementInterface $name
     *
     * @return string
     *
     * @psalm-taint-escape sql
     */
    public static function quoteName($name)
    {
        // handle verbatim names
        if ($name instanceof QueryElementInterface) {
            return $name->getValue();
        }

        // handle aliases
        $name_matches = [];
        if (preg_match('/^(?<name>.+[\s|`])AS(?<alias>[\s|`].+)$/i', $name, $name_matches) === 1) {
            $name = rtrim($name_matches['name']);
            $alias = ltrim($name_matches['alias']);
            return self::quoteName($name) . ' AS ' . self::quoteName($alias);
        }

        // handle names with multiple chunks (e.g. db.table.field or table.field)
        if (strpos($name, '.')) {
            $names = explode('.', $name);
            return implode('.', array_map([self::class, 'quoteName'], $names));
        }

        // do not quote wildcard (*)
        if ($name === '*') {
            return $name;
        }

        // do not quote already quoted names
        if (preg_match('/^`[^`]+`$/', $name) === 1) {
            return $name;
        }

        // escape backticks by doubling them
        return sprintf(
            '`%s`',
            str_replace('`', '``', $name)
        );
    }

    /**
     * Quote value for insert/update
     *
     * @param mixed $value Value
     *
     * @return mixed
     *
     * @psalm-taint-escape sql
     */
    public static function quoteValue($value)
    {
        if ($value instanceof QueryParam || $value instanceof QueryElementInterface) {
            //no quote for query parameters nor query elements
            $value = $value->getValue();
        } elseif ($value === null || $value === 'NULL' || $value === 'null') {
            $value = 'NULL';
        } elseif (is_bool($value)) {
            // transform boolean as int (prevent `false` to be transformed to empty string)
            $value = "'" . (int) $value . "'";
        } elseif (is_int($value) || is_float($value)) {
            $value = "'$value'";
        } else {
            global $DB;
            $value = DBConnection::isDbAvailable() ? $DB->escape($value) : $value;
            $value = "'$value'";
        }
        return $value;
    }

    /**
     * Builds an insert statement
     *
     * @param string $table  Table name
     * @param QuerySubQuery|array<string, mixed>  $params Array of field => value pairs or a QuerySubQuery for INSERT INTO ... SELECT
     * @phpstan-param array<string, mixed>|QuerySubQuery $params
     *
     * @return Insert
     */
    public function buildInsert(string $table, array|QuerySubQuery $params): Insert
    {
        $query = "INSERT INTO " . self::quoteName($table) . ' ';

        if ($params instanceof QuerySubQuery) {
            // INSERT INTO ... SELECT Query where the sub-query returns all columns needed for the insert
            $query .= $params->getQuery();
            $values = $params->getParams();
        } else {
            $fields = [];
            $parameters = [];
            $values = [];
            foreach ($params as $key => $value) {
                $fields[] = static::quoteName($key);
                if ($value instanceof QueryElementInterface) {
                    $parameters[] = $value->getValue();
                    $values = array_merge($values, $value->getParams());
                    unset($params[$key]);
                } elseif ($value instanceof QueryParam) {
                    $parameters[] = $value->getValue();
                } else {
                    $values[] = $value;
                    $parameters[] = '?';
                }
            }
            $query .= "(";
            $query .= implode(', ', $fields);
            $query .= ") VALUES (";
            $query .= implode(', ', $parameters);
            $query .= ")";
        }

        $insert = new Insert();
        return $insert
            ->setQuery($query)
            ->setParams($values);
    }

    /**
     * Insert a row in the database
     *
     * @since 9.3
     *
     * @param string $table  Table name
     * @param QuerySubQuery|array  $params Array of field => value pairs or a QuerySubQuery for INSERT INTO ... SELECT
     *
     * @return true
     */
    public function insert($table, $params)
    {
        $query = $this->buildInsert($table, $params);
        $stmt = $this->prepare($query->getQuery());
        $this->executeStatement($stmt, $query->getParams());
        $this->affected_rows = $stmt->getAffectedRows();
        return true;
    }

    /**
     * Builds an update statement
     *
     * @since 9.3
     *
     * @param string $table   Table name
     * @param array  $params  Query parameters ([field name => field value)
     * @param array  $clauses Clauses to use. If not 'WHERE' key specified, will be the WHERE clause (@see DBmysqlIterator capabilities)
     * @param array  $joins  JOINS criteria array
     *
     * @since 9.4.0 $joins parameter added
     * @return Update
     */
    public function buildUpdate($table, $params, $clauses, array $joins = []): Update
    {
        $values = [];
        //when no explicit "WHERE", we only have a WHERE clause.
        if (!isset($clauses['WHERE'])) {
            $clauses  = ['WHERE' => $clauses];
        } else {
            $known_clauses = ['WHERE', 'ORDER', 'LIMIT', 'START'];
            foreach (array_keys($clauses) as $key) {
                if (!in_array($key, $known_clauses)) {
                    throw new RuntimeException(
                        str_replace(
                            '%clause',
                            $key,
                            'Trying to use an unknown clause (%clause) building update query!'
                        )
                    );
                }
            }
        }

        if (!count($clauses['WHERE'])) {
            throw new RuntimeException('Cannot run an UPDATE query without WHERE clause!');
        }
        if (!count($params)) {
            throw new RuntimeException('Cannot run an UPDATE query without parameters!');
        }

        $query  = "UPDATE " . self::quoteName($table);

        //JOINS
        // track how many values have already been consumed to only fetch the new ones
        // and keep them in the same order as the placeholders in the query.
        $this->iterator = new DBmysqlIterator($this);
        $query .= $this->iterator->analyseJoins($joins);
        // JOIN placeholders come first in the query.
        $values = $this->iterator->getValues();
        $consumed = count($values);

        // SET placeholders come after the JOIN ones; collect them separately
        $set_values = [];
        $query .= " SET ";
        foreach ($params as $field => $value) {
            if ($value instanceof QueryParam) {
                $query .= self::quoteName($field) . " = " . $value->getValue() . ", ";
            } elseif ($value instanceof QueryElementInterface) {
                $qvalues = $value->getParams();
                $query .= self::quoteName($field) . " = " . $value->getValue() . ", ";
                $set_values = array_merge($set_values, $qvalues);
            } elseif ($value === null || $value === 'NULL' || $value === 'null') {
                $query .= self::quoteName($field) . " = ?, ";
                $set_values[] = null;
            } elseif (is_bool($value)) {
                $query .= self::quoteName($field) . " = ?, ";
                // transform boolean as int (prevent `false` to be transformed to empty string)
                $set_values[] = (int) $value;
            } else {
                $query .= self::quoteName($field) . " = ?, ";
                $set_values[] = $value;
            }
        }
        $query = rtrim($query, ', ');
        // append SET values after the JOIN values and before the WHERE ones.
        $values = array_merge($values, $set_values);

        $query .= " WHERE " . $this->iterator->analyseCrit($clauses['WHERE']);

        // ORDER BY
        if (!empty($clauses['ORDER'])) {
            $query .= $this->iterator->handleOrderClause($clauses['ORDER']);
        }

        if (!empty($clauses['LIMIT'])) {
            $offset = (!empty($clauses['START'])) ? $clauses['START'] : null;
            $query .= $this->iterator->handleLimits($clauses['LIMIT'], $offset);
        }

        // WHERE/ORDER/LIMIT placeholders come last: only fetch the values added
        // by the iterator since the JOIN analysis (skip the already consumed ones).
        $values = array_merge($values, array_slice($this->iterator->getValues(), $consumed));

        $update = new Update();
        return $update
            ->setQuery($query)
            ->setParams($values);
    }

    /**
     * Update a row in the database
     *
     * @since 9.3
     *
     * @param string $table  Table name
     * @param array  $params Query parameters ([:field name => field value)
     * @param array  $where  WHERE clause
     * @param array  $joins  JOINS criteria array
     *
     * @since 9.4.0 $joins parameter added
     * @return true
     */
    public function update($table, $params, $where, array $joins = [])
    {
        $query = $this->buildUpdate($table, $params, $where, $joins);
        $stmt = $this->prepare($query->getQuery());
        $this->executeStatement($stmt, $query->getParams());
        $this->affected_rows = $stmt->getAffectedRows();
        return true;
    }

    /**
     * Update a row in the database or insert a new one
     *
     * @since 9.4
     *
     * @param string  $table   Table name
     * @param array   $params  Query parameters ([:field name => field value)
     * @param array   $where   WHERE clause
     * @param bool $onlyone Do the update only one element, defaults to true
     *
     * @return true
     */
    public function updateOrInsert($table, $params, $where, $onlyone = true)
    {
        $query = $this->buildUpdateOrInsert($table, $params, $where, $onlyone);
        $stmt = $this->prepare($query->getQuery());
        $this->executeStatement($stmt, $query->getParams());
        $this->affected_rows = $stmt->getAffectedRows();
        return true;
    }

    /**
     * @param string $table
     * @param array $params
     * @param array $where
     * @param bool $onlyone
     */
    public function buildUpdateOrInsert($table, $params, $where, $onlyone = true): Update|Insert
    {
        $req = $this->request(array_merge(['FROM' => $table], $where));
        $data = array_merge($where, $params);
        if ($req->count() == 0) {
            return $this->buildInsert($table, $data);
        } elseif ($req->count() == 1 || !$onlyone) {
            return $this->buildUpdate($table, $data, $where);
        } else {
            throw new RuntimeException('Update would change too many rows!');
        }
    }

    /**
     * Builds a delete statement
     *
     * @since 9.3
     *
     * @param string $table  Table name
     * @param array  $where  WHERE clause (@see DBmysqlIterator capabilities)
     * @param array  $joins  JOINS criteria array
     *
     * @since 9.4.0 $joins parameter added
     * @return Delete
     */
    public function buildDelete($table, $where, array $joins = [])
    {

        if (!count($where)) {
            throw new RuntimeException('Cannot run an DELETE query without WHERE clause!');
        }

        $query  = "DELETE " . self::quoteName($table) . " FROM " . self::quoteName($table);

        $this->iterator = new DBmysqlIterator($this);
        $query .= $this->iterator->analyseJoins($joins); //TODO: maybe rely on DBAL\LeftJoin
        $query .= " WHERE " . $this->iterator->analyseCrit($where); //TODO: maybe rely on DBAL\Where
        $values = $this->iterator->getValues();

        $delete = new Delete();
        return $delete
            ->setQuery($query)
            ->setParams($values);
    }

    /**
     * Delete rows in the database
     *
     * @since 9.3
     *
     * @param string $table  Table name
     * @param array  $where  WHERE clause
     * @param array  $joins  JOINS criteria array
     *
     * @since 9.4.0 $joins parameter added
     * @return true
     */
    public function delete($table, $where, array $joins = [])
    {
        $query = $this->buildDelete($table, $where, $joins);
        $stmt = $this->prepare($query->getQuery());
        $this->executeStatement($stmt, $query->getParams());
        $this->affected_rows = $stmt->getAffectedRows();
        return true;
    }

    /**
     * Drops a table
     *
     * @param string $name   Table name
     * @param bool   $exists Add IF EXISTS clause
     *
     * @return true
     */
    public function dropTable(string $name, bool $exists = false)
    {
        $this->doQuery(
            $this->buildDrop(
                $name,
                'TABLE',
                $exists
            )
        );
        return true;
    }

    /**
     * Drops a view
     *
     * @param string $name   View name
     * @param bool   $exists Add IF EXISTS clause
     *
     * @return true
     */
    public function dropView(string $name, bool $exists = false)
    {
        $this->doQuery(
            $this->buildDrop(
                $name,
                'VIEW',
                $exists
            )
        );
        return true;
    }

    /**
     * Builds a DROP query
     *
     * @param string $name   Name to drop
     * @param string $type   Type to drop
     * @param bool   $exists Add IF EXISTS clause
     *
     * @return string
     */
    public function buildDrop(string $name, string $type, bool $exists = false): string
    {
        $known_types = [
            'TABLE',
            'VIEW',
            'INDEX',
            'FOREIGN KEY',
            'FIELD',
        ];
        if (!in_array($type, $known_types)) {
            throw new InvalidArgumentException('Unknown type to drop: ' . $type);
        }

        $name = $this::quoteName($name);
        $query = 'DROP';
        if ($type != 'FIELD') {
            $query .= " $type";
        }
        if ($exists) {
            $query .= ' IF EXISTS';
        }
        $query .= " $name";
        return $query;
    }

    /**
     * Get database raw version
     *
     * @return string
     */
    public function getVersion()
    {
        /** @var Result $res */
        $res = $this->doQuery('SELECT version()');
        /** @var array<string,mixed> $req */
        $req = $res->fetchArray();
        $raw = $req['version()'];
        return $raw;
    }

    /**
     * Get database raw version and server name
     *
     * @return array<string, string>
     */
    public function getVersionAndServer(): array
    {
        $version_string = $this->getVersion();
        $server  = preg_match('/-MariaDB/', $version_string) ? 'MariaDB' : 'MySQL';
        $version = preg_replace('/^((\d+\.?)+).*$/', '$1', $version_string);
        return [
            'version' => $version,
            'server' => $server,
        ];
    }

    private function isInTransaction(): bool
    {
        return $this->connection->isTransactionActive();
    }

    /**
     * Starts a transaction.
     *
     * Nested transactions are handled by Doctrine DBAL, using savepoints.
     */
    public function beginTransaction(): void
    {
        try {
            $this->connection->beginTransaction();
        } catch (DBALException $e) {
            throw new RuntimeException("Failed to start transaction.", 0, $e);
        }
    }

    /**
     * Commits a transaction
     */
    public function commit(): void
    {
        if (!$this->isInTransaction()) {
            throw new RuntimeException("Not in a transaction.");
        }

        try {
            $this->connection->commit();
        } catch (DBALException $e) {
            $exception = new RuntimeException("Failed to commit transaction.", 0, $e);

            // Error is logged here since it is likely to caught and silented by the caller.
            // It may result in being logged twice, but it is probalby preferable than risking having it not logged
            // at all for a few specific cases.
            global $PHPLOGGER;
            $PHPLOGGER->error(
                'An error occurred during DB transaction commit.',
                ['exception' => $exception]
            );

            throw $exception;
        }
    }

    /**
     * Rollbacks a transaction completely or to a specified savepoint
     */
    public function rollBack(): void
    {
        if (!$this->isInTransaction()) {
            throw new RuntimeException("Not in a transaction.");
        }

        try {
            $this->connection->rollBack();
        } catch (DBALException $e) {
            $exception = new RuntimeException("Failed to rollback transaction.", 0, $e);

            // Error is logged here since it is likely to caught and silented by the caller.
            // It may result in being logged twice, but it is probalby preferable than risking having it not logged
            // at all for a few specific cases.
            global $PHPLOGGER;
            $PHPLOGGER->error(
                'An error occurred during DB transaction rollback.',
                ['exception' => $exception]
            );

            throw $exception;
        }
    }

    public function setTimezoneForUser(User $user): void
    {
        if (!empty($user->fields['timezone']) && 'null' !== strtolower($user->fields['timezone'])) {
            $this->setTimezone($user->fields['timezone']);
        }
    }

    /**
     * Defines timezone to use.
     *
     * @param string $timezone
     *
     * @return DBmysql
     */
    public function setTimezone($timezone)
    {
        //setup timezone
        if ($this->use_timezones) {
            date_default_timezone_set($timezone);
            try {
                $this->connection->executeStatement(sprintf("SET SESSION time_zone = %s", $this->quote($timezone)));
            } catch (DBALException $e) {
                // The connection remains usable with its current timezone (e.g. timezone tables not loaded),
                // as it was the case before the move to Doctrine DBAL (the failure was silently ignored).
                global $PHPLOGGER;
                $PHPLOGGER->error(
                    sprintf('Unable to set the database session timezone: %s', $e->getMessage()),
                    ['exception' => $e]
                );
            }
            $_SESSION['glpi_currenttime'] = date("Y-m-d H:i:s");
        }
        return $this;
    }

    /**
     * Returns list of available timezones.
     *
     * @return string[]
     *
     * @since 9.5.0
     */
    public function getTimezones()
    {
        global $GLPI_CACHE;

        $list = [];

        if (!$GLPI_CACHE->has('timezones')) {
            $timezones = DateTimeZone::listIdentifiers();
            $iterator = $this->request([
                'SELECT' => [
                    'tz.name',
                    new QueryExpression('CONVERT_TZ(' . self::quoteValue('2000-01-01 00:00:00') . ', ' . self::quoteValue('GMT') . ', tz.name) AS ' . self::quoteName('value')),
                ],
                'FROM' => new QueryExpression(
                    '(SELECT ' . implode(' UNION ALL SELECT ', array_map(fn($tz) => self::quoteValue($tz) . ' AS name', $timezones)) . ') AS tz'
                ),
                'HAVING' => [
                    ['NOT' => ['value' => null]],
                ],
            ]);

            foreach ($iterator as $row) {
                $now = new DateTime();
                $now->setTimezone(new DateTimeZone($row['name']));
                $list[$row['name']] = $row['name'] . $now->format(" (T P)");
            }
            if ($list !== []) {
                // Only cache if there are some timezones. This method may be called before timezones are properly setup, and we don't want to cache an empty list.
                $GLPI_CACHE->set('timezones', $list);
            }
        } else {
            $list = $GLPI_CACHE->get('timezones');
        }

        return $list;
    }

    /**
     * Clear cached schema information.
     *
     * @return void
     */
    public function clearSchemaCache()
    {
        $this->table_cache = [];
        $this->field_cache = [];
    }

    /**
     * Quote a value for a specified type
     * Should be used for PDO, but this will prevent heavy
     * replacements in the source code in the future.
     *
     * @param mixed   $value Value to quote
     * @param int $type  Value type, defaults to PDO::PARAM_STR
     *
     * @return mixed
     *
     * @since 9.5.0
     */
    public function quote($value, int $type = 2/*\PDO::PARAM_STR*/)
    {
        return $this->connection->quote((string) $value);
    }

    /**
     * Get character used to quote names for current database engine
     *
     * @return string
     *
     * @since 9.5.0
     */
    public static function getQuoteNameChar(): string
    {
        return '`';
    }

    /**
     * Is value quoted as database field/expression?
     *
     * @param string|QueryExpression $value Value to check
     *
     * @return bool
     *
     * @since 9.5.0
     */
    public static function isNameQuoted($value): bool
    {
        $quote = static::getQuoteNameChar();
        return is_string($value) && trim($value, $quote) != $value;
    }

    /**
     * Remove SQL comments
     * © 2011 PHPBB Group
     *
     * @param string $output SQL statements
     *
     * @return string
     */
    public function removeSqlComments($output)
    {
        $lines = explode("\n", $output);
        $output = "";

        // try to keep mem. use down
        $linecount = count($lines);

        $in_comment = false;
        for ($i = 0; $i < $linecount; $i++) {
            if (preg_match("/^\/\*/", $lines[$i])) {
                $in_comment = true;
            }

            if (!$in_comment) {
                $output .= $lines[$i] . "\n";
            }

            if (preg_match("/\*\/$/", preg_quote($lines[$i]))) {
                $in_comment = false;
            }
        }

        unset($lines);
        return trim($output);
    }

    /**
     * Remove remarks and comments from SQL
     * @see DBmysql::removeSqlComments()
     * © 2011 PHPBB Group
     *
     * @param string $sql SQL statements
     *
     * @return string
     */
    public function removeSqlRemarks($sql)
    {
        $lines = explode("\n", $sql);

        $linecount = count($lines);
        $output = "";

        for ($i = 0; $i < $linecount; $i++) {
            if (($i != ($linecount - 1)) || ($lines[$i] !== '')) {
                if (isset($lines[$i][0])) {
                    if ($lines[$i][0] != "#" && !str_starts_with($lines[$i], "--")) {
                        $output .= $lines[$i] . "\n";
                    } else {
                        $output .= "\n";
                    }
                }
                // Trading a bit of speed for lower mem. use here.
                $lines[$i] = "";
            }
        }
        return trim($this->removeSqlComments($output));
    }

    /**
     * Fetch warnings from last query.
     *
     * @return array
     */
    private function fetchQueryWarnings(): array
    {
        $warnings = [];

        $native_connection = $this->getNativeConnection();
        if ($native_connection->warning_count > 0 && $warnings_result = $native_connection->query('SHOW WARNINGS')) {
            // Warnings to exclude
            $excludes = [];

            if (!$this->use_utf8mb4 || !$this->log_deprecation_warnings) {
                // Exclude warnings related to usage of "utf8mb3" charset, as database has not been migrated yet.
                $excludes[] = 1287; // 'utf8mb3' is deprecated and will be removed in a future release. Please use utf8mb4 instead.
                $excludes[] = 3719; // 'utf8' is currently an alias for the character set UTF8MB3, but will be an alias for UTF8MB4 in a future release. Please consider using UTF8MB4 in order to be unambiguous.
                $excludes[] = 3778; // 'utf8_unicode_ci' is a collation of the deprecated character set UTF8MB3. Please consider using UTF8MB4 with an appropriate collation instead.
            }
            if (!$this->log_deprecation_warnings) {
                // Mute deprecations related to elements that are heavily used in old migrations and in plugins
                // as it may require a lot of work to fix them.
                $excludes[] = 1681; // Integer display width is deprecated and will be removed in a future release.
            }

            /** @var mysqli_result $warnings_result */
            while ($warning = $warnings_result->fetch_assoc()) {
                if ($warning['Level'] === 'Note' || in_array($warning['Code'], $excludes)) {
                    continue;
                }
                $warnings[] = $warning;
            }
        }

        return $warnings;
    }

    /**
     * Set charset to use for DB connection.
     *
     * @return void
     */
    public function setConnectionCharset(): void
    {
        // A collation is given, as the charset default collation is not the one used by GLPI.
        $this->doQuery(
            $this->use_utf8mb4
                ? "SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci'"
                : "SET NAMES 'utf8' COLLATE 'utf8_unicode_ci'"
        );
    }

    /**
     * Binds parameters to a prepared statement
     *
     * @param DoctrineStatement $stmt   Statement to bind parameters to
     * @param string $query  SQL query of the statement
     * @param array<int|string, mixed> $params Parameters to bind
     * @param string|list<'i'|'d'|'s'|'b'>|null $types  Types array (e.g. ['i', 's', 's', 'd']), or null for all types as string
     *
     * @return void
     */
    private function bindStatementParams(DoctrineStatement $stmt, string $query, array $params, string|array|null $types = null): void
    {
        $placeholders_count = $this->countPositionalParameters($query);
        if ($placeholders_count !== count($params)) {
            throw new StatementException(
                sprintf(
                    'Number of placeholders (%d) in SQL statement does not match number of values (%d). SQL: %s',
                    $placeholders_count,
                    count($params),
                    $query
                )
            );
        }

        if (is_string($types)) {
            $types = str_split($types);
        }

        foreach (array_values($params) as $index => $param) {
            if ($param === false) {
                $param = 0;
            }
            $type = $types[$index] ?? 's';
            $stmt->bindValue(
                $index + 1,
                $param,
                self::PARAMETER_TYPES[$type] ?? throw new StatementException(sprintf('Invalid parameter type "%s".', $type))
            );
        }
    }

    /**
     * Count the positional parameters (`?`) of a query.
     * Question marks that are part of a string literal or of an identifier are not counted.
     */
    private function countPositionalParameters(string $query): int
    {
        $visitor = new class implements Visitor {
            public int $count = 0;

            public function acceptPositionalParameter(string $sql): void
            {
                $this->count++;
            }

            public function acceptNamedParameter(string $sql): void {}

            public function acceptOther(string $sql): void {}
        };
        $this->connection->getDatabasePlatform()->createSQLParser()->parse($query, $visitor);

        return $visitor->count;
    }

    /**
     * Executes a prepared statement
     *
     * Its result set, if any, is then available through {@link Statement::getResult()}.
     *
     * @param Statement $stmt Statement to execute
     * @param ?array<int|string, mixed> $params Parameters to bind
     * @param list<'i'|'d'|'s'>|null $types Types array (e.g. ['i', 's', 's', 'd']), or null for all types as string
     *
     * @return void
     */
    public function executeStatement(Statement $stmt, ?array $params = null, ?array $types = null): void
    {
        $query = $stmt->getQuery();
        $handle = $stmt->getHandle();
        $debug_data = [
            'query' => $query,
            'time' => 0,
            'rows' => 0,
            'errors' => '',
            'warnings' => '',
        ];

        $start_time = microtime(true);
        $this->last_query_error = null;

        if ($params !== null) {
            $this->bindStatementParams($handle, $query, $params, $types);
            $stmt->setParameters($params, $types);
        } else {
            // Parameters bound by a previous execution remain bound to the statement.
            [$params, $types] = $stmt->getParameters();
        }
        try {
            $res = $handle->executeQuery();
        } catch (DBALException $e) {
            [$message, $code] = $this->last_query_error = self::getDriverError($e);
            throw new StatementException(
                sprintf('MySQL statement error: %s (%d) in SQL query "%s".', $message, $code, $query),
                $code,
                $e
            );
        }

        $affected_rows = (int) $res->rowCount();
        $stmt->setExecutionState(
            $this->buildResult(
                $res,
                function () use ($query, $params, $types): DoctrineResult {
                    // The query is prepared again, so that the result does not keep the statement (and the server
                    // side prepared statement) open once its rows have been read.
                    $handle = $this->connection->prepare($query);
                    if ($params !== null) {
                        $this->bindStatementParams($handle, $query, $params, $types);
                    }
                    return $handle->executeQuery();
                }
            ),
            $affected_rows
        );

        $duration = (microtime(true) - $start_time) * 1000;
        $debug_data['time'] = $duration;
        $debug_data['rows'] = $affected_rows;
        $debug_data['warnings'] = $this->getSQLWarnings($query);

        if (isset($_SESSION['glpi_use_mode']) && ($_SESSION['glpi_use_mode'] == Session::DEBUG_MODE)) {
            Profile::getCurrent()->addSQLQueryData(
                $debug_data['query'],
                $params,
                $debug_data['time'],
                $debug_data['rows'],
                $debug_data['errors'],
                $debug_data['warnings']
            );
        }
    }

    /**
     * Get the result set of an executed prepared statement.
     *
     * Rows are buffered by the database driver when the statement is executed, and SQL warnings they produced
     * are checked at that time.
     *
     * @param Statement $stmt Executed statement
     *
     * @return Result|false A result for queries that produce a result set (e.g. SELECT), false otherwise
     */
    public function getStatementResult(Statement $stmt): Result|false
    {
        return $stmt->getResult() ?? false;
    }

    /**
     * Inlines parameter values into a prepared statement query, for debug display only.
     *
     * The result is never executed; it just rebuilds the final query the debug bar
     * used to show before queries were turned into prepared statements. Placeholders
     * are filled left-to-right; keys are ignored, just like self::bindStatementParams()
     * does. This is only an approximation of what the server executed: values are
     * rendered the way they read best, not the way the driver coerces them.
     *
     * Values are appended to an output buffer instead of being substituted in place, so
     * a `?` inside a value can never be mistaken for the next placeholder.
     *
     * @param string $query  Query string with `?` placeholders
     * @param ?array<int|string, mixed> $params Parameters bound to the query
     *
     * @return string
     */
    public function interpolateParams(string $query, ?array $params): string
    {
        if (empty($params)) {
            return $query;
        }
        $result = '';
        $offset = 0;
        foreach ($params as $param) {
            $pos = strpos($query, '?', $offset);
            if ($pos === false) {
                //more parameters than placeholders
                break;
            }
            if ($param === null) {
                $value = 'NULL';
            } elseif (is_bool($param)) {
                $value = $param ? '1' : '0';
            } else {
                $value = $this->quote($param);
            }
            $result .= substr($query, $offset, $pos - $offset) . $value;
            $offset = $pos + 1;
        }
        return $result . substr($query, $offset);
    }

    /**
     * Check for deprecated table options during ALTER/CREATE TABLE queries.
     *
     * @param string $query
     *
     * @return void
     */
    private function checkForDeprecatedTableOptions(string $query): void
    {
        $table_matches = [];
        $table_pattern = '/'
            . '(ALTER|CREATE)'
            . '(\s+TEMPORARY)?'
            . '\s+TABLE'
            . '(\s+IF\s+NOT\s+EXISTS)?'
            . '\s*(\s|`)(?<table>[^`\s]+)(\s|`)'
            . '/i';
        if (preg_match($table_pattern, $query, $table_matches) !== 1) {
            return;
        }

        // Wrong UTF8 charset/collation
        $charset_matches = [];
        if ($this->use_utf8mb4 && preg_match('/(?<invalid>(utf8(_[^\';\s]+)?))([\';\s]|$)/', $query, $charset_matches)) {
            trigger_error(
                sprintf(
                    'Usage of "%s" charset/collation detected, should be "%s"',
                    $charset_matches['invalid'],
                    str_replace('utf8', 'utf8mb4', $charset_matches['invalid'])
                ),
                E_USER_WARNING
            );
        } elseif (!$this->use_utf8mb4 && preg_match('/(?<invalid>(utf8mb4(_[^\';\s]+)?))([\';\s]|$)/', $query, $charset_matches)) {
            trigger_error(
                sprintf(
                    'Usage of "%s" charset/collation detected, should be "%s"',
                    $charset_matches['invalid'],
                    str_replace('utf8mb4', 'utf8', $charset_matches['invalid'])
                ),
                E_USER_WARNING
            );
        }

        // Usage of MyISAM
        if (preg_match('/[)\s]engine\s*=\s*\'?myisam([\';\s]|$)/i', $query)) {
            trigger_error('Usage of "MyISAM" engine is discouraged, please use "InnoDB" engine.', E_USER_WARNING);
        }

        // Usage of datetime
        if (!$this->allow_datetime && preg_match('/ datetime /i', $query)) {
            trigger_error('Usage of "DATETIME" fields is discouraged, please use "TIMESTAMP" fields instead.', E_USER_WARNING);
        }

        // Usage of signed integers in primary/foreign keys
        $pattern = '/'
            . '(\s|`)(?<field>id|[^`\s]+_id|[^`\s]+_id_[^`\s]+)(\s|`)' // `id`, `xxx_id` or `xxx_id_yyy` field
            . '\s*'
            . '(tiny|small|medium|big)?int' // with int type
            . '(?!\s+unsigned)' // not unsigned
            . '/i';
        $field_matches = [];
        if (!$this->allow_signed_keys && preg_match($pattern, $query, $field_matches)) {
            trigger_error(
                sprintf(
                    'Usage of signed integers in primary or foreign keys is discouraged, please use unsigned integers instead in `%s`.`%s`.',
                    $table_matches['table'],
                    $field_matches['field']
                ),
                E_USER_WARNING
            );
        }
    }

    /**
     * Block DDL statement execution inside an active transaction.
     *
     * DDL statements (ALTER, CREATE, DROP, RENAME, TRUNCATE) cause an implicit
     * commit in MySQL/MariaDB, which silently invalidates all open savepoints.
     * Running such a statement inside a transaction is almost certainly a bug.
     */
    private function checkForDDLInsideTransaction(string $query): void
    {
        if (!$this->isInTransaction()) {
            return;
        }

        if (preg_match('/^\s*(ALTER|CREATE|DROP|RENAME|TRUNCATE)\s+/i', $query)) {
            throw new RuntimeException(
                sprintf(
                    'DDL statement executed inside a transaction will cause an implicit commit: "%s".',
                    substr($query, 0, 200)
                )
            );
        }
    }

    /**
     * Return configuration boolean properties computed using current state of tables.
     *
     * @return array
     */
    public function getComputedConfigBooleanFlags(): array
    {
        $config_flags = [];

        if ($this->getTzIncompatibleTables(true)->count() === 0) {
            // Disallow datetime if there is no core table still using this field type.
            $config_flags[DBConnection::PROPERTY_ALLOW_DATETIME] = false;

            $timezones_requirement = new DbTimezones($this);
            if ($timezones_requirement->isValidated()) {
                // Activate timezone usage if timezones are available and all tables are already migrated.
                $config_flags[DBConnection::PROPERTY_USE_TIMEZONES] = true;
            }
        }

        if ($this->getNonUtf8mb4Tables(true)->count() === 0) {
            // Use utf8mb4 charset for update process if there all core table are using this charset.
            $config_flags[DBConnection::PROPERTY_USE_UTF8MB4] = true;
        }

        if ($this->getSignedKeysColumns(true)->count() === 0) {
            // Disallow MyISAM if there is no core table still using this engine.
            $config_flags[DBConnection::PROPERTY_ALLOW_SIGNED_KEYS] = false;
        }

        return $config_flags;
    }

    public function setMustUnsanitizeData(bool $must_unsanitize_data): void
    {
        $this->must_unsanitize_data = $must_unsanitize_data;
    }

    /**
     * Decode HTML special chars on fetch operation result.
     */
    private function decodeFetchResult(array|object|false|null $values): array|object|false|null
    {
        if ($this->must_unsanitize_data === false) {
            return $values;
        }

        if ($values === null || $values === false) {
            // No more results or error on fetch operation.
            return $values;
        }

        foreach ($values as $key => $value) {
            if (!is_string($value)) {
                continue;
            }

            $decoder = new SanitizedStringsDecoder();

            if ($key === 'completename') {
                $value = $decoder->decodeHtmlSpecialCharsInCompletename($value);
            } else {
                $value = $decoder->decodeHtmlSpecialChars($value);
            }

            if (is_object($values)) {
                $values->{$key} = $value;
            } else {
                $values[$key] = $value;
            }
        }

        return $values;
    }

    /**
     * Get global variables values as an associative array.
     *
     * @param array $variables List of variables to get
     *
     * @return array
     */
    final public function getGlobalVariables(array $variables): array
    {
        $query = sprintf(
            'SHOW GLOBAL VARIABLES WHERE %s IN (%s)',
            static::quoteName('Variable_name'),
            implode(', ', array_map([$this, 'quote'], $variables))
        );
        /** @var Result $result */
        $result = $this->doQuery($query);
        $values = [];
        while ($row = $result->fetchAssoc()) {
            $values[$row['Variable_name']] = $row['Value'];
        }
        return $values;
    }

    /**
     * Get binary log status query, in regard of the MySQL/MariaDB version.
     *
     * @return string
     */
    public function getBinaryLogStatusQuery(): string
    {
        $info = $this->getVersionAndServer();

        if ($info['server'] === 'MySQL' && version_compare($info['version'], '8.4', '>=')) {
            return "SHOW BINARY LOG STATUS";
        }

        if ($info['server'] === 'MariaDB') {
            return "SHOW BINLOG STATUS";
        }

        return "SHOW MASTER STATUS";
    }

    /**
     * Get replica status query, in regard of the MySQL/MariaDB version.
     *
     * @return string
     */
    public function getReplicaStatusQuery(): string
    {
        $info = $this->getVersionAndServer();

        if ($info['server'] === 'MySQL' && version_compare($info['version'], '8.4', '>=')) {
            return "SHOW REPLICA STATUS";
        }

        return "SHOW SLAVE STATUS";
    }

    /**
     * Get replica status variables, in regard of the MySQL/MariaDB version.
     *
     * @return array<string, string>
     */
    public function getReplicaStatusVars(): array
    {
        $info = $this->getVersionAndServer();

        if ($info['server'] === 'MySQL' && version_compare($info['version'], '8.4', '>=')) {
            return [
                'io_running'            => 'Replica_IO_Running',
                'sql_running'           => 'Replica_SQL_Running',
                'source_log_file'       => 'Source_Log_File',
                'source_log_pos'        => 'Read_Source_Log_Pos',
                'seconds_behind_source' => 'Seconds_Behind_Source',
                'last_io_error'         => 'Last_IO_Error',
                'last_sql_error'        => 'Last_SQL_Error',
            ];
        }

        return [
            'io_running'            => 'Slave_IO_Running',
            'sql_running'           => 'Slave_SQL_Running',
            'source_log_file'       => 'Master_Log_File',
            'source_log_pos'        => 'Read_Master_Log_Pos',
            'seconds_behind_source' => 'Seconds_Behind_Master',
            'last_io_error'         => 'Last_IO_Error',
            'last_sql_error'        => 'Last_SQL_Error',
        ];
    }
}
