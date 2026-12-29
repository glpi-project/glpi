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

use Doctrine\DBAL\Query\QueryBuilder;
use Glpi\DBAL\Doctrine\ConnectionFactory;
use Glpi\DBAL\QueryAliasInterface;
use Glpi\DBAL\QueryElementInterface;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryParam;
use Glpi\DBAL\QuerySubQuery;
use Glpi\DBAL\Result;

use function Safe\preg_split;

/**
 *  Database iterator class for Mysql
 * @implements SeekableIterator<int, mixed>
 **/
class DBmysqlIterator implements SeekableIterator, Countable
{
    /**
     * DBmysql object
     */
    private ?DBmysql $conn = null;
    // Current SQL query
    private ?string $sql = null;
    /** @var list<mixed> */
    private array $values = [];
    // Current result
    private ?Result $res = null;

    /**
     * Total number of rows.
     */
    private int $count;

    /**
     * Current row value.
     */
    private mixed $row = null;

    /**
     * Current pointer position.
     */
    private ?int $position = null;

    /**
     * Known query operators
     * @var string[]
     */
    private array $allowed_operators = [
        '=',
        '!=',
        '<',
        '<=',
        '>',
        '>=',
        '<>',
        'LIKE',
        'LIKE BINARY',
        'REGEXP',
        'NOT LIKE',
        'NOT LIKE BINARY',
        'NOT REGEX',
        '&',
        '|',
        'IN',
        'NOT IN',
        'BETWEEN',
    ];

    /**
     * Constructor
     *
     * @param ?DBmysql $dbconnexion Database connection (must be a CommonDBTM object)
     *
     * @return void
     */
    public function __construct($dbconnexion)
    {
        $this->conn = $dbconnexion;
    }

    /**
     * Only the built query state is serializable.
     * Database connection, result, and so on cannot (and must not) be
     * serialized
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return [
            'sql'    => $this->sql,
            'values' => $this->values,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->sql    = $data['sql'] ?? null;
        $this->values = $data['values'] ?? [];
    }

    /**
     * Executes the query
     *
     * @param array<string, mixed> $criteria Query criteria
     *
     * @return DBmysqlIterator
     *
     * @since 11.0.0 The `$debug` parameter has been removed.
     */
    public function execute(array $criteria): self
    {
        $this->values = []; //reset values
        $this->buildQuery($criteria);
        $this->res = null;
        if ($this->conn) {
            $stmt = $this->conn->prepare($this->sql ?? '');
            $this->conn->executeStatement($stmt, $this->values);
            $this->res = $stmt->getResult();
        }
        $this->count = $this->res !== null ? $this->conn->numrows($this->res) : 0;
        $this->setPosition(0);
        return $this;
    }

    /**
     * Builds the query
     *
     * @param array<string, mixed> $criteria Query criteria
     *
     * @return void
     *
     * @since 11.0.0 The `$log` parameter has been removed.
     */
    public function buildQuery(array $criteria): void
    {
        $this->sql = null;
        $this->res = null;

        $table = $criteria['FROM'] ?? null;
        unset($criteria['FROM']);

        // Check field, orderby, limit, start in criteria
        $field    = "";
        $distinct = false;
        $for_update = false;
        $orderby  = null;
        $limit    = 0;
        $start    = 0;
        $where    = [];
        $count    = '';
        $join     = [];
        $groupby  = '';
        $having   = [];
        if (count($criteria)) {
            foreach ($criteria as $key => $val) {
                switch ((string) $key) {
                    case 'SELECT':
                    case 'FIELDS':
                        $field = $val;
                        unset($criteria[$key]);
                        break;

                    case 'DISTINCT':
                        if ($val) {
                            $distinct = true;
                        }
                        unset($criteria[$key]);
                        break;

                    case 'FOR UPDATE':
                        $for_update = $val === true;
                        unset($criteria[$key]);
                        break;

                    case 'COUNT':
                        $count = $val;
                        unset($criteria[$key]);
                        break;

                    case 'ORDER':
                    case 'ORDERBY':
                        $orderby = $val;
                        unset($criteria[$key]);
                        break;

                    case 'LIMIT':
                        $limit = $val;
                        unset($criteria[$key]);
                        break;

                    case 'START':
                    case 'OFFSET':
                        $start = $val;
                        unset($criteria[$key]);
                        break;

                    case 'WHERE':
                        $where = $val;
                        unset($criteria[$key]);
                        break;

                    case 'HAVING':
                        $having = $val;
                        unset($criteria[$key]);
                        break;

                    case 'GROUP':
                    case 'GROUPBY':
                        $groupby = $val;
                        unset($criteria[$key]);
                        break;

                    case 'JOIN':
                    case 'LEFT JOIN':
                    case 'RIGHT JOIN':
                    case 'INNER JOIN':
                        $join[$key] = $val;
                        unset($criteria[$key]);
                        break;
                }
            }
        }

        $query_builder = $this->createQueryBuilder();

        // SELECT field list
        $select = [];
        if ($count) {
            $count_expr = 'COUNT(';
            if ($distinct) {
                $count_expr .= 'DISTINCT ';
            }
            if (!empty($field) && !is_array($field)) {
                $count_expr .= DBmysql::quoteName($field);
            } else {
                if ($distinct) {
                    throw new LogicException("With COUNT and DISTINCT, you must specify exactly one field, or use 'COUNT DISTINCT'.");
                }
                $count_expr .= "*";
            }
            $select[] = $count_expr . ") AS $count";
        }
        if (!$count || is_array($field)) {
            if ($distinct && !$count) {
                $query_builder->distinct();
            }
            if (empty($field)) {
                $select[] = '*';
            } else {
                if (!is_array($field)) {
                    $field = [$field];
                }
                foreach ($field as $t => $f) {
                    $select[] = $this->handleFields($t, $f);
                }
            }
        }
        $query_builder->select(...$select);

        // FROM table list
        $from = [];
        if (is_array($table)) {
            if (count($table)) {
                $from = array_map([DBmysql::class, 'quoteName'], array_values($table));
            } else {
                throw new LogicException("Missing table name.");
            }
        } elseif ($table) {
            if ($table instanceof AbstractQuery) {
                $from[] = $table->getQuery();
                $this->values = array_merge($this->values, $table->getParams());
            } elseif ($table instanceof QueryElementInterface) {
                $from[] = $table->getValue();
                $this->values = array_merge($this->values, $table->getParams());
            } else {
                $from[] = DBmysql::quoteName($table);
            }
        } else {
            /*
             * TODO filter with if ($where || !empty($criteria)) {
             * but not useful for now, as we CANNOT write something like "SELECT NOW()"
             */
            throw new LogicException("Missing table name.");
        }

        // JOIN
        // Joins are attached to the last table of the FROM clause, as SQL does with `FROM a, b JOIN c`.
        // They are not registered using the query builder join methods, as they rely on aliases
        // and do not support the criteria syntax (raw joins, joins without alias, ...).
        if ($join !== []) {
            $from[array_key_last($from)] .= $this->analyseJoins($join);
        }
        foreach ($from as $from_expr) {
            $query_builder->from($from_expr);
        }

        // WHERE criteria list
        if ($criteria !== []) {
            $query_builder->where($this->analyseCrit($criteria));
            if ($where) {
                trigger_error(
                    'Criteria found both inside and outside "WHERE" key. Some of them will be ignored',
                    E_USER_WARNING
                );
            }
        } elseif ($where) {
            $query_builder->where($this->analyseCrit($where));
        }

        // GROUP BY field list
        if (is_array($groupby)) {
            if (count($groupby)) {
                $query_builder->groupBy(...$this->handleGroupByFields($groupby));
            } else {
                throw new LogicException("Missing group by field.");
            }
        } elseif ($groupby) {
            $query_builder->groupBy(...$this->handleGroupByFields([$groupby]));
        }

        // HAVING criteria list
        if ($having) {
            $query_builder->having($this->analyseCrit($having));
        }

        // ORDER BY
        if ($orderby !== null) {
            foreach ($this->getOrderByExpressions($orderby) as $order_expr) {
                $query_builder->addOrderBy($order_expr);
            }
        }

        // LIMIT & OFFSET, rendered by the database platform
        if (is_numeric($limit) && $limit > 0) {
            $query_builder->setMaxResults((int) $limit);
            if (is_numeric($start) && $start > 0) {
                $query_builder->setFirstResult((int) $start);
            }
        }

        if ($for_update) {
            $query_builder->forUpdate();
        }

        // Parameters are collected in the order of their placeholders in the generated SQL query.
        $query_builder->setParameters($this->values);

        $this->sql = $query_builder->getSQL();
    }

    /**
     * Create a query builder using the database connection.
     */
    private function createQueryBuilder(): QueryBuilder
    {
        if ($this->conn !== null) {
            return $this->conn->getConnection()->createQueryBuilder();
        }

        // Iterator may be used only to build SQL queries, without connection.
        static $disconnected_connection = null;
        $disconnected_connection ??= ConnectionFactory::createDisconnected();

        return $disconnected_connection->createQueryBuilder();
    }

    /**
     * Handle "GROUP BY" fields
     *
     * @param array<int, string|QueryExpression> $fields
     *
     * @return array<int, string>
     */
    private function handleGroupByFields(array $fields): array
    {
        $groupby = [];
        foreach ($fields as $field) {
            if ($field instanceof QueryElementInterface) {
                if ($field instanceof QueryAliasInterface) {
                    $field->withAlias(false);
                }
                $this->values = array_merge($this->values, $field->getParams());
                $groupby[] = $field->getValue();
            } else {
                $groupby[] = DBmysql::quoteName($field);
            }
        }
        return $groupby;
    }

    /**
     * Handle "ORDER BY" SQL clause
     *
     * @param string|QueryElementInterface|array<int, string|QueryElementInterface> $clause Clause parameters
     *
     * @return string
     */
    public function handleOrderClause($clause)
    {
        return " ORDER BY " . implode(", ", $this->getOrderByExpressions($clause));
    }

    /**
     * Get the "ORDER BY" SQL clause expressions
     *
     * @param string|QueryElementInterface|array<int, string|QueryElementInterface> $clause Clause parameters
     *
     * @return list<string>
     */
    private function getOrderByExpressions($clause): array
    {
        if (!is_array($clause)) {
            $clause = [$clause];
        }

        $cleanorderby = [];
        foreach ($clause as $o) {
            if (is_string($o) && str_contains($o, ',')) {
                Toolbox::deprecated('Using comma separated list of fields is deprecated in ORDER BY clause.');

                $fields = explode(',', $o);
                foreach ($fields as $field) {
                    $new = '';
                    $tmp = explode(' ', trim($field));
                    $new .= DBmysql::quoteName($tmp[0]);
                    // ASC OR DESC added
                    if (isset($tmp[1]) && in_array($tmp[1], ['ASC', 'DESC'])) {
                        $new .= ' ' . $tmp[1];
                    }
                    $cleanorderby[] = $new;
                }
            } elseif (is_string($o)) {
                $parts = explode(' ', trim($o));
                $name = trim($parts[0]);
                $direction = trim($parts[1] ?? '');

                $cleanorderby[] = DBmysql::quoteName($name)
                    . (in_array($direction, ['ASC', 'DESC']) ? ' ' . $direction : '');

            } elseif ($o instanceof QueryElementInterface) {
                $cleanorderby[] = $o->getValue();
                $this->values = array_merge($this->values, $o->getParams());
            } else {
                throw new LogicException("Invalid order clause.");
            }
        }

        return $cleanorderby;
    }


    /**
     * Handle LIMIT and OFFSET
     *
     * @param int  $limit  SQL LIMIT
     * @param ?int $offset Start OFFSET (defaults to null)
     *
     * @return string
     */
    public function handleLimits($limit, $offset = null)
    {
        $limits = '';
        if (is_numeric($limit) && ($limit > 0)) {
            $limits = " LIMIT $limit";
            if (is_numeric($offset) && ($offset > 0)) {
                $limits .= " OFFSET $offset";
            }
        }
        return $limits;
    }

    /**
     * Handle fields
     *
     * @param int|string                            $t Table name or function
     * @param string[]|string|QueryElementInterface $f Field(s) name(s)
     *
     * @return string
     */
    private function handleFields(int|string $t, array|string|QueryElementInterface $f): string
    {
        if (is_numeric($t)) {
            if (is_array($f)) {
                throw new RuntimeException("Invalid field, array not allowed.");
            }

            if ($f instanceof AbstractQuery) {
                $this->values = array_merge($this->values, $f->getParams());
                return $f->getQuery();
            } elseif ($f instanceof QueryElementInterface) {
                $this->values = array_merge($this->values, $f->getParams());
                return $f->getValue();
            } else {
                return DBmysql::quoteName($f);
            }
        } else {
            switch ($t) {
                case 'COUNT DISTINCT':
                case 'DISTINCT COUNT':
                    if (is_array($f)) {
                        $sub_count = [];
                        foreach ($f as $sub_f) {
                            $sub_count[] = $this->handleFieldsAlias("COUNT(DISTINCT", $sub_f, ')');
                        }
                        return implode(", ", $sub_count);
                    } else {
                        return $this->handleFieldsAlias("COUNT(DISTINCT", $f, ')');
                    }
                    // no break
                case 'COUNT':
                case 'SUM':
                case 'AVG':
                case 'MAX':
                case 'MIN':
                    if (is_array($f)) {
                        $sub_aggr = [];
                        foreach ($f as $sub_f) {
                            $sub_aggr[] = $this->handleFields($t, $sub_f);
                        }
                        return implode(", ", $sub_aggr);
                    } else {
                        return $this->handleFieldsAlias($t, $f);
                    }
                    // no break
                default:
                    if (is_array($f)) {
                        $t = DBmysql::quoteName($t);
                        $f = array_map([DBmysql::class, 'quoteName'], $f);
                        return "$t." . implode(", $t.", $f);
                    } else {
                        $t = DBmysql::quoteName($t);
                        $f = ($f == '*' ? $f : DBmysql::quoteName($f));
                        return "$t.$f";
                    }
            }
        }
    }

    /**
     * Handle alias on fields
     *
     * @param string $t      Function name
     * @param string $f      Field name (with alias if any)
     * @param string $suffix Suffix to append, defaults to ''
     *
     * @return string
     */
    private function handleFieldsAlias(string $t, string $f, string $suffix = ''): string
    {
        $names = preg_split('/\s+AS\s+/i', $f);
        $expr  = "$t(" . $this->handleFields(0, $names[0]) . "$suffix)";
        if (isset($names[1])) {
            $expr .= " AS " . DBmysql::quoteName($names[1]);
        }

        return $expr;
    }

    /**
     * Retrieve the SQL statement
     *
     * @since 9.1
     *
     * @return string
     */
    public function getSql()
    {
        return $this->sql ?? '';
    }

    /**
     * @return list<mixed>
     */
    public function getValues(): array
    {
        return $this->values;
    }

    /**
     * Destructor
     *
     * @return void
     */
    public function __destruct()
    {
        if ($this->res !== null) {
            $this->conn->freeResult($this->res);
        }
    }

    /**
     * Generate the SQL statement for a array of criteria
     *
     * @param array<int|string,mixed> $crit Criteria
     * @param string $bool Boolean operator (default AND)
     *
     * @return string
     */
    public function analyseCrit(array $crit, $bool = "AND")
    {
        $ret = "";
        foreach ($crit as $name => $value) {
            if (!empty($ret)) {
                $ret .= " $bool ";
            }
            if (is_numeric($name)) {
                // no key and direct expression
                if ($value instanceof QueryElementInterface) {
                    $this->values = array_merge($this->values, $value->getParams());
                    $ret .= $value->getValue();
                } else {
                    // No Key case => recurse.
                    $ret .= "(" . $this->analyseCrit($value) . ")";
                }
            } elseif (($name === "OR") || ($name === "AND")) {
                // Binary logical operator
                $ret .= "(" . $this->analyseCrit($value, $name) . ")";
            } elseif ($name === "NOT") {
                // Uninary logicial operator
                $ret .= " NOT (" . $this->analyseCrit($value) . ")";
            } elseif ($name === "FKEY" || $name === 'ON') {
                // Foreign Key condition
                $ret .= $this->analyseFkey($value);
            } elseif ($name === 'RAW') {
                $key = key($value);
                $value = current($value);
                $ret .= '((' . $key . ') ' . $this->analyseCriterion($value) . ')';
            } else {
                $ret .= DBmysql::quoteName($name) . ' ' . $this->analyseCriterion($value);
            }
        }
        return $ret;
    }

    /**
     * Analyze a criterion
     *
     * @since 9.3.1
     *
     * @param mixed $value Value to analyse
     *
     * @return string
     */
    private function analyseCriterion($value): string
    {
        $criterion = null;

        if (is_null($value) || (is_string($value) && strtolower($value) === 'null')) {
            // NULL condition
            $criterion = 'IS NULL';
        } else {
            if (is_array($value)) {
                if (count($value) == 2 && isset($value[0]) && $this->isOperator($value[0])) {
                    /**
                     * Is a safe operator.
                     * @psalm-taint-escape sql
                     */
                    $comparison = $value[0];

                    $criterion_value = $value[1];
                } else {
                    if (!count($value)) {
                        throw new RuntimeException('Empty IN are not allowed');
                    }
                    // Array of Values
                    return "IN " . $this->analyseCriterionValue($value);
                }
            } else {
                $comparison = ($value instanceof AbstractQuery ? 'IN' : '=');
                $criterion_value = $value;
            }
            $criterion = "$comparison " . $this->getCriterionValue($criterion_value);
        }

        return $criterion;
    }

    /**
     * Handle a criterion value
     *
     * @since 9.5.0
     *
     * @param mixed $value The value to handle. This may be:
     *                      - an instance of AbstractQuery
     *                      - a QueryExpression, a QueryIdentifier or any other query element
     *                      - a value quoted as a name in the db engine
     *                      - a QueryParam
     *                      - a value or an array of values
     *
     * @return string
     */
    private function getCriterionValue($value): string
    {
        switch (true) {
            case $value instanceof AbstractQuery:
                $this->values = array_merge($this->values, $value->getParams());
                return $value->getQuery();
            case $value instanceof QueryElementInterface:
                $this->values = array_merge($this->values, $value->getParams());
                return $value->getValue();
            case $value instanceof QueryParam:
                return $value->getValue();
            default:
                return $this->analyseCriterionValue($value);
        }
    }

    /**
     * @param mixed $value
     *
     * @return string
     */
    private function analyseCriterionValue($value)
    {
        if (is_array($value)) {
            $crit_value = '(' . str_repeat('?, ', count($value) - 1) . '?)';
            foreach ($value as $v) {
                if (!($v instanceof QueryParam)) {
                    $this->values[] = $v;
                }
            }
        } else {
            $crit_value = '?';
            $this->values[] = $value;
        }
        return $crit_value;
    }

    /**
     * Analyze an array of joins criteria
     *
     * @since 9.4.0
     *
     * @param array<string,array<string,mixed>> $joinarray Array of joins to analyze
     *       [jointype => [table => criteria]]
     *
     * @return string
     */
    public function analyseJoins(array $joinarray)
    {
        $query = '';
        foreach ($joinarray as $jointype => $jointables) {
            if (!in_array($jointype, ['JOIN', 'LEFT JOIN', 'INNER JOIN', 'RIGHT JOIN'])) {
                throw new LogicException(sprintf('Invalid JOIN type `%s`.', $jointype));
            }

            if ($jointype == 'JOIN') {
                $jointype = 'LEFT JOIN';
            }

            if (!is_array($jointables)) {
                throw new LogicException("BAD JOIN, value must be [ table => criteria ].");
            }

            foreach ($jointables as $jointablekey => $jointablecrit) {
                // QueryExpression support, can be removed once Search::getDefaultJoin no longer returns raw SQL
                if ($jointablecrit instanceof QueryExpression) {
                    $query .= $jointablecrit->getValue();
                    $this->values = array_merge($this->values, $jointablecrit->getParams());
                    continue;
                }

                if (isset($jointablecrit['TABLE'])) {
                    //not a "simple" FKEY
                    $jointablekey = $jointablecrit['TABLE'];
                    unset($jointablecrit['TABLE']);
                } elseif (is_numeric($jointablekey) || $jointablekey == 'FKEY' || $jointablekey == 'ON') {
                    throw new LogicException('BAD JOIN');
                }

                if ($jointablekey instanceof QuerySubQuery) {
                    $this->values = array_merge($this->values, $jointablekey->getParams());
                    $jointablekey = $jointablekey->getQuery();
                } else {
                    $jointablekey = DBmysql::quoteName($jointablekey);
                }

                $query .= " $jointype $jointablekey ON (" . $this->analyseCrit($jointablecrit) . ")";
            }
        }
        return $query;
    }

    /**
     * Analyze foreign keys
     *
     * @param mixed $values Values for Foreign keys
     *
     * @return string
     */
    private function analyseFkey($values): string
    {
        if (is_array($values)) {
            $keys = array_keys($values);
            if (count($values) == 2) {
                $t1 = $keys[0];
                $f1 = $values[$t1];
                $left_value = $f1 instanceof QueryElementInterface
                    ? (string) $f1
                    : (is_numeric($t1) ? DBmysql::quoteName($f1) : DBmysql::quoteName($t1) . '.' . DBmysql::quoteName($f1));
                if ($f1 instanceof QueryElementInterface) {
                    $this->values = array_merge($this->values, $f1->getParams());
                }

                $t2 = $keys[1];
                $f2 = $values[$t2];
                $right_value = $f2 instanceof QueryElementInterface
                    ? (string) $f2
                    : (is_numeric($t2) ? DBmysql::quoteName($f2) : DBmysql::quoteName($t2) . '.' . DBmysql::quoteName($f2));
                if ($f2 instanceof QueryElementInterface) {
                    $this->values = array_merge($this->values, $f2->getParams());
                }

                return $left_value . ' = ' . $right_value;
            } elseif (count($values) == 3) {
                $real_values = [];
                foreach ($values as $k => $v) {
                    if (is_array($v)) {
                        $condition = $v;
                    } else {
                        $real_values[$k] = $v;
                    }
                }

                if (!isset($condition)) {
                    //in theory, should never happen
                    $condition = array_pop($real_values);
                }

                $fkey = $this->analyseFkey($real_values);
                $condition_value = $this->analyseCrit(current($condition));
                if (!empty(trim($condition_value))) {
                    return $fkey . ' ' . key($condition) . ' ' . $condition_value;
                }
                return $fkey;
            }
        } elseif ($values instanceof QueryElementInterface) {
            $this->values = array_merge($this->values, $values->getParams());
            return $values->getValue();
        }
        throw new LogicException('BAD FOREIGN KEY, should be [ table1 => key1, table2 => key2 ] or [ table1 => key1, table2 => key2, [criteria]].');
    }

    /**
     * Rewind the Iterator to the first element
     *
     * @return void
     */
    public function rewind(): void
    {
        $this->setPosition(0);
    }

    /**
     * Return the current element
     *
     * @return mixed
     */
    public function current(): mixed
    {
        return $this->row;
    }

    /**
     * Return the key of the current element
     *
     * @return mixed
     */
    public function key(): mixed
    {
        return $this->row !== null ? ($this->row["id"] ?? $this->position) : null;
    }

    /**
     * Move forward to next element
     *
     * @return void
     */
    public function next(): void
    {
        $this->setPosition($this->position + 1);
    }

    /**
     * Checks if current position is valid
     *
     * @return bool
     */
    public function valid(): bool
    {
        return !$this->isFailed() && $this->position < $this->count;
    }

    /**
     * Check if there is no current result, indicating a failure.
     * @return bool
     */
    public function isFailed(): bool
    {
        return $this->res === null;
    }

    /**
     * Number of rows on a result
     *
     * @return int
     */
    public function numrows()
    {
        return $this->count;
    }

    /**
     * Number of rows on a result
     *
     * @since 9.2
     *
     * @return int
     */
    public function count(): int
    {
        return $this->count;
    }

    public function seek($position): void
    {
        if ($position < 0 || $position + 1 > $this->count) {
            throw new OutOfBoundsException();
        }
        $this->setPosition($position);
    }

    /**
     * Change pointer position, and fetch corresponding row value.
     *
     * @param int $position
     *
     * @return void
     */
    private function setPosition(int $position): void
    {
        if ($this->res === null) {
            // Result is not valid, nothing to do.
            return;
        }

        if ($position === $this->position) {
            // Position does not changed, nothing to do
            return;
        }

        if ($position === 0 && $this->position !== null || $position !== $this->position + 1) {
            //    position is set to 0 and was set previously (rewind case)
            // OR position is not moved to next element
            // => seek to requested position
            $this->conn->dataSeek($this->res, $position);
        }

        $this->position = $position;

        $data = $this->conn->fetchAssoc($this->res);

        $this->row = $data;
    }

    /**
     * Do we have an operator?
     *
     * @param string $value Value to check
     *
     * @return bool
     */
    public function isOperator($value)
    {
        return in_array($value, $this->allowed_operators, true);
    }

    /**
     * Columns metadata of the result, as objects (like `mysqli_result::fetch_fields()`).
     *
     * Only the `name` and `table` properties are provided, and `table` is always empty
     * as it is not exposed by Doctrine DBAL.
     *
     * @return list<object{name: string, table: string}>
     */
    public function fetchFields(): array
    {
        return array_map(
            static fn(array $column) => (object) $column,
            $this->res?->getColumns() ?? []
        );
    }
}
