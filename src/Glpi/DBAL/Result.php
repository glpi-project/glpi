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

namespace Glpi\DBAL;

use Closure;
use Doctrine\DBAL\Result as DoctrineResult;
use stdClass;
use Toolbox;

/**
 * Result set of a query.
 *
 * Rows are read on demand from the database driver result, they are not copied into PHP memory,
 * so a large result set does not use more memory than the driver buffer and the current row.
 * The number of rows is known from the start, as the driver buffers the result set.
 * The driver result, and the server side prepared statement it comes from, are released once every row has been read.
 *
 * Fetch methods move an internal cursor and return `null` once every row has been read,
 * like the `mysqli_result` methods they replace.
 *
 * Moving the cursor forward (see {@link self::seek()}) skips rows. Moving it backward is deprecated:
 * driver results can only be read forward, so the query is executed again, and the rows may differ
 * if the data changed in the meantime.
 *
 * @property-read int $num_rows    Deprecated, use {@link self::numRows()}.
 * @property-read int $field_count Deprecated, use {@link self::numFields()}.
 */
final class Result
{
    /**
     * Index of the next row to fetch.
     */
    private int $position = 0;

    /**
     * Number of rows.
     */
    private int $num_rows;

    /**
     * Column names, indexed by column position.
     *
     * @var list<string>
     */
    private array $names;

    /**
     * Whether rows are read on demand from a driver result.
     */
    private bool $on_demand = false;

    /**
     * Driver result, from which rows are read on demand (`null` once every row has been read,
     * and for results built from an array of rows).
     */
    private ?DoctrineResult $driver_result = null;

    /**
     * Callback that executes the query again, to move the cursor backward on a driver result.
     *
     * @var (Closure(): DoctrineResult)|null
     */
    private ?Closure $execute_again = null;

    /**
     * Build a result from an array of rows. Rows are kept in memory and the cursor can move in both directions.
     *
     * Use {@link self::fromDriverResult()} to read rows of a query on demand.
     *
     * @param list<list<mixed>>                        $rows    Rows, each one indexed by column position.
     * @param list<array{name: string, table: string}> $columns Columns metadata, indexed by column position.
     */
    public function __construct(
        private array $rows,
        private readonly array $columns
    ) {
        $this->names = array_column($columns, 'name');
        $this->num_rows = count($rows);
    }

    /**
     * Build a result that reads rows on demand from a Doctrine DBAL result.
     *
     * @param DoctrineResult                  $result        Result of the query, its rows must be buffered by the driver
     *                                                       (so that the rows count is known).
     * @param (Closure(): DoctrineResult)|null $execute_again Callback that executes the query again, used to move the cursor
     *                                                       backward (deprecated). Without it, the cursor can only move forward.
     */
    public static function fromDriverResult(DoctrineResult $result, ?Closure $execute_again = null): self
    {
        $columns = [];
        for ($i = 0; $i < $result->columnCount(); $i++) {
            // Source table is not exposed by Doctrine DBAL.
            $columns[] = ['name' => $result->getColumnName($i), 'table' => ''];
        }

        $instance = new self([], $columns);
        $instance->on_demand = true;
        $instance->driver_result = $result;
        $instance->num_rows = (int) $result->rowCount();
        $instance->execute_again = $execute_again;
        $instance->releaseDriverResultIfRead();

        return $instance;
    }

    /**
     * Number of rows.
     */
    public function numRows(): int
    {
        return $this->num_rows;
    }

    /**
     * Number of columns.
     */
    public function numFields(): int
    {
        return count($this->columns);
    }

    /**
     * Columns metadata, indexed by column position.
     *
     * `table` is the table name or alias the column comes from. It is not provided by
     * Doctrine DBAL and is therefore always an empty string.
     *
     * @return list<array{name: string, table: string}>
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /**
     * Move the cursor to the given row.
     *
     * Moving the cursor forward skips the rows in between. Moving it backward on a result read on demand
     * is deprecated, as it executes the query again.
     *
     * @return bool `false` if the row does not exist.
     */
    public function seek(int $position): bool
    {
        if ($position < 0 || $position >= $this->num_rows) {
            return false;
        }

        if (!$this->on_demand || $position === $this->position) {
            $this->position = $position;
            return true;
        }

        if ($position < $this->position) {
            if ($this->execute_again === null) {
                throw new \LogicException('Query result can only be read forward.');
            }
            Toolbox::deprecated(
                'Moving backward in a query result is deprecated, as it requires the query to be executed again. '
                . 'Read the rows once and keep them, or execute the query again explicitly.'
            );
            $this->driver_result?->free();
            $this->driver_result = ($this->execute_again)();
            $this->num_rows = (int) $this->driver_result->rowCount();
            $this->position = 0;
            $this->releaseDriverResultIfRead();
            if ($position >= $this->num_rows) {
                // Rows may have been deleted in the meantime. The cursor is moved to the end,
                // so that next fetches do not return another row.
                $this->position = $this->num_rows;
                $this->releaseDriverResultIfRead();
                return false;
            }
        }

        while ($this->position < $position && $this->fetchRow() !== null) {
            // Skip rows until the requested position is reached.
        }

        return $this->position === $position;
    }

    /**
     * Fetch next row, indexed by column position.
     *
     * @return list<mixed>|null
     */
    public function fetchRow(): ?array
    {
        if (!$this->on_demand) {
            return $this->rows[$this->position++] ?? null;
        }

        if ($this->driver_result === null || $this->position >= $this->num_rows) {
            return null;
        }
        $row = $this->driver_result->fetchNumeric();
        if ($row === false) {
            return null;
        }
        $this->position++;
        $this->releaseDriverResultIfRead();
        return $row;
    }

    /**
     * Release the driver result once every row has been read, so that the server side prepared statement
     * is closed without waiting for the result to be destroyed.
     */
    private function releaseDriverResultIfRead(): void
    {
        if ($this->driver_result !== null && $this->position >= $this->num_rows) {
            $this->driver_result->free();
            $this->driver_result = null;
        }
    }

    /**
     * Fetch next row, indexed by column name.
     *
     * When several columns share a name, the last one wins.
     *
     * @return array<string, mixed>|null
     */
    public function fetchAssoc(): ?array
    {
        $row = $this->fetchRow();
        return $row === null ? null : $this->combine($row);
    }

    /**
     * Fetch next row, indexed by both column position and column name.
     *
     * @return array<int|string, mixed>|null
     */
    public function fetchArray(): ?array
    {
        $row = $this->fetchRow();
        return $row === null ? null : $row + $this->combine($row);
    }

    /**
     * Fetch next row as an object, whose properties are the column names.
     */
    public function fetchObject(): ?stdClass
    {
        $row = $this->fetchAssoc();
        return $row === null ? null : (object) $row;
    }

    /**
     * Fetch every remaining row, indexed by column name.
     *
     * Rows are all loaded into memory, prefer reading them one by one for large result sets.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchAllAssoc(): array
    {
        $rows = [];
        while (($row = $this->fetchAssoc()) !== null) {
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Release the rows.
     */
    public function free(): void
    {
        $this->driver_result?->free();
        $this->driver_result = null;
        $this->execute_again = null;
        $this->rows = [];
        $this->num_rows = 0;
        $this->position = 0;
    }

    /**
     * @param list<mixed> $row
     *
     * @return array<string, mixed>
     */
    private function combine(array $row): array
    {
        $assoc = [];
        foreach ($this->names as $index => $name) {
            $assoc[$name] = $row[$index];
        }
        return $assoc;
    }

    /**
     * @deprecated 13.0.0 Use self::numRows() or self::numFields().
     */
    public function __get(string $name): int
    {
        return match ($name) {
            'num_rows'    => $this->deprecatedProxy('num_rows', 'numRows', $this->numRows(...)),
            'field_count' => $this->deprecatedProxy('field_count', 'numFields', $this->numFields(...)),
            default       => throw new \LogicException(sprintf('Undefined property %s::$%s.', self::class, $name)),
        };
    }

    /**
     * @deprecated 13.0.0 Use self::fetchAssoc().
     *
     * @return array<string, mixed>|null
     */
    public function fetch_assoc(): ?array
    {
        return $this->deprecatedProxy('fetch_assoc()', 'fetchAssoc', $this->fetchAssoc(...));
    }

    /**
     * @deprecated 13.0.0 Use self::fetchRow().
     *
     * @return list<mixed>|null
     */
    public function fetch_row(): ?array
    {
        return $this->deprecatedProxy('fetch_row()', 'fetchRow', $this->fetchRow(...));
    }

    /**
     * @deprecated 13.0.0 Use self::fetchArray(), self::fetchAssoc() or self::fetchRow().
     *
     * @param int $mode `MYSQLI_BOTH`, `MYSQLI_ASSOC` or `MYSQLI_NUM`, as for `mysqli_result::fetch_array()`
     *
     * @return array<int|string, mixed>|null
     */
    public function fetch_array(int $mode = MYSQLI_BOTH): ?array
    {
        return $this->deprecatedProxy('fetch_array()', self::getFetchMethod($mode), $this->getFetchCallback($mode));
    }

    /**
     * @deprecated 13.0.0 Use self::fetchObject().
     */
    public function fetch_object(): ?stdClass
    {
        return $this->deprecatedProxy('fetch_object()', 'fetchObject', $this->fetchObject(...));
    }

    /**
     * @deprecated 13.0.0 Use self::fetchAllAssoc(), or loop over self::fetchRow() / self::fetchArray().
     *
     * @param int $mode `MYSQLI_NUM` (default), `MYSQLI_ASSOC` or `MYSQLI_BOTH`, as for `mysqli_result::fetch_all()`
     *
     * @return list<array<int|string, mixed>>
     */
    public function fetch_all(int $mode = MYSQLI_NUM): array
    {
        $fetch = $this->getFetchCallback($mode);
        return $this->deprecatedProxy(
            'fetch_all()',
            $mode === MYSQLI_ASSOC ? 'fetchAllAssoc' : self::getFetchMethod($mode),
            static function () use ($fetch): array {
                $rows = [];
                while (($row = $fetch()) !== null) {
                    $rows[] = $row;
                }
                return $rows;
            }
        );
    }

    /**
     * @deprecated 13.0.0 Use self::seek().
     */
    public function data_seek(int $offset): bool
    {
        return $this->deprecatedProxy('data_seek()', 'seek', fn() => $this->seek($offset));
    }

    /**
     * @deprecated 13.0.0 Use self::getColumns().
     *
     * @return list<object{name: string, table: string}>
     */
    public function fetch_fields(): array
    {
        return $this->deprecatedProxy(
            'fetch_fields()',
            'getColumns',
            fn() => array_map(static fn(array $column) => (object) $column, $this->getColumns())
        );
    }

    /**
     * @deprecated 13.0.0 Use self::free().
     */
    public function close(): void
    {
        $this->deprecatedProxy('close()', 'free', $this->free(...));
    }

    /**
     * Name of the fetch method that corresponds to the given `mysqli` fetch mode.
     */
    private static function getFetchMethod(int $mode): string
    {
        return match ($mode) {
            MYSQLI_ASSOC => 'fetchAssoc',
            MYSQLI_NUM   => 'fetchRow',
            MYSQLI_BOTH  => 'fetchArray',
            default      => throw new \ValueError(sprintf('Invalid fetch mode %d.', $mode)),
        };
    }

    /**
     * Fetch method that corresponds to the given `mysqli` fetch mode.
     *
     * @return callable(): (array<int|string, mixed>|null)
     */
    private function getFetchCallback(int $mode): callable
    {
        return match (self::getFetchMethod($mode)) {
            'fetchAssoc' => $this->fetchAssoc(...),
            'fetchRow'   => $this->fetchRow(...),
            default      => $this->fetchArray(...),
        };
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function deprecatedProxy(string $legacy, string $replacement, callable $callback): mixed
    {
        Toolbox::deprecated(sprintf(
            '`%s::%s` is deprecated, use `%s::%s()` instead.',
            self::class,
            $legacy,
            self::class,
            $replacement
        ));
        return $callback();
    }
}
