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

namespace Glpi\Api\HL\Search;

use CommonDBTM;
use Glpi\Api\HL\APIException;
use Glpi\Api\HL\Doc as Doc;
use Glpi\Api\HL\RSQL\RSQLException;
use Glpi\Api\HL\Search;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryFunction;
use Glpi\DBAL\QueryIdentifier;
use Glpi\Debug\Profiler;
use Glpi\Toolbox\ArrayPathAccessor;
use Session;

use function Safe\preg_replace;

final class RecordSet
{
    public function __construct(
        private Search $search,
        /** @var array<string, array> */
        private array $records,
        /** Whether there are more records after this set in the direction they were read (backwards when using a previous cursor) */
        private bool $has_more = false,
        /** @var array<int, array<string, mixed>> SQL values of the sort properties keyed by record ID, in result order. Empty if cursor-based pagination isn't supported for the search. */
        private array $cursor_values = []
    ) {}

    private function getJoinNameForFKey(string $fkey): string
    {
        if ($fkey === 'id') {
            return '_';
        }
        return $this->search->getContext()->getJoinNameForProperty($fkey);
    }

    private function getPropertiesToHydrate(string $fkey): array
    {
        if ($fkey === 'id') {
            // Main item
            $props_to_use = array_filter($this->search->getContext()->getFlattenedProperties(), function ($prop_params, $prop_name) {
                if (isset($this->search->getContext()->getJoins()[$prop_name])) {
                    /** Scalar joined properties are fetched directly during {@link self::getMatchingRecords()} */
                    return false;
                }
                $prop_field = $prop_params['x-field'] ?? $prop_name;
                $mapped_from_other = isset($prop_params['x-mapped-property']) || (isset($prop_params['x-mapped-from']) && $prop_params['x-mapped-from'] !== $prop_field);
                // We aren't handling joins or mapped fields here
                $prop_name = str_replace(chr(0x1F), '.', $prop_name);
                $prop_parent = substr($prop_name, 0, strrpos($prop_name, '.'));
                $is_join = count(array_filter($this->search->getContext()->getJoins(), static fn($j_name) => str_starts_with($prop_parent, $j_name), ARRAY_FILTER_USE_KEY)) > 0;
                return !$is_join && !$mapped_from_other;
            }, ARRAY_FILTER_USE_BOTH);
        } else {
            $join_name = $this->getJoinNameForFKey($fkey);
            $props_to_use = array_filter($this->search->getContext()->getFlattenedProperties(), function ($prop_name) use ($join_name) {
                if (isset($this->search->getContext()->getJoins()[$prop_name])) {
                    /** Scalar joined properties are fetched directly during {@link self::getMatchingRecords()} */
                    return false;
                }
                $prop_parent = substr($prop_name, 0, strrpos($prop_name, '.'));
                return $prop_parent === $join_name;
            }, ARRAY_FILTER_USE_KEY);
        }
        return $props_to_use;
    }

    /**
     * Returns the row with only the parts that were already hydrated by the initial {@link Search::getMatchingRecords()} call.
     * @param array $row
     * @return array
     */
    private function getHydratedPartsOfMainRecord(array $row): array
    {
        $hydrated_row = [];
        $context = $this->search->getContext();
        $joins = $context->getJoins();
        foreach ($row as $fkey => $value) {
            if (str_starts_with($fkey, '_')) {
                $hydrated_row[$fkey] = $value;
                continue;
            }
            $join_name = $context->getJoinNameForProperty($fkey);
            if (isset($joins[$join_name])) {
                // This is a joined property
                continue;
            }
            $hydrated_row[$fkey] = $value;
        }
        return $hydrated_row;
    }

    public function getHydrationCriteria(string $fkey, string $table, ?string $itemtype, string $schema_name, array $ids_to_fetch): array
    {
        $criteria = [
            'SELECT' => [],
        ];
        $id_field = 'id';
        $join_name = $this->getJoinNameForFKey($fkey);
        $props_to_use = $fkey !== 'id' || $this->search->getContext()->isUnionSearchMode() ? $this->getPropertiesToHydrate($fkey) : [];

        if ($fkey === 'id') {
            $criteria['FROM'] = "$table AS " . $this->search->getDBRead()::quoteName('_');
            if ($this->search->getContext()->isUnionSearchMode()) {
                $criteria['SELECT'][] = new QueryExpression($this->search->getDBRead()::quoteValue($schema_name), '_itemtype');
            }
        } else {
            $criteria['FROM'] = "$table AS " . $this->search->getDBRead()::quoteName(str_replace('.', chr(0x1F), $join_name));
            $id_field = str_replace('.', chr(0x1F), $join_name) . '.id';
        }
        $criteria['WHERE'] = [$id_field => $ids_to_fetch];
        foreach ($props_to_use as $prop_name => $prop) {
            if ($prop['writeOnly'] ?? false) {
                // Property can only be written to, not read. We shouldn't be getting it here.
                continue;
            }

            $trans_alias = null;
            $is_computed = isset($prop['computation']);
            $sql_field = $is_computed ? $prop['computation'] : $this->search->getSQLFieldForProperty($prop_name);
            if (!$is_computed) {
                $field_parts = explode('.', $sql_field);
                $field_only = end($field_parts);
                // Handle translatable fields
                /** @var class-string<CommonDBTM> $itemtype */
                if ($itemtype !== null && Session::haveTranslations($itemtype, $field_only)) {
                    $trans_alias = "{$join_name}__{$field_only}__trans";
                    $trans_alias = hash('xxh3', $trans_alias);
                    if (!isset($criteria['LEFT JOIN'])) {
                        $criteria['LEFT JOIN'] = [];
                    }
                    $criteria['LEFT JOIN']["glpi_dropdowntranslations AS {$trans_alias}"] = [
                        'ON' => [
                            $join_name => 'id',
                            $trans_alias => 'items_id', [
                                'AND' => [
                                    "$trans_alias.language" => Session::getLanguage(),
                                    "$trans_alias.itemtype" => $itemtype,
                                    "$trans_alias.field" => $field_only,
                                ],
                            ],
                        ],
                    ];
                }
            }
            // alias should be prop name relative to current join
            $alias = $prop_name;
            if ($join_name !== '_') {
                $alias = preg_replace('/^' . preg_quote($join_name, '/') . '\./', '', $alias);
            }
            $alias = str_replace('.', chr(0x1F), $alias);
            if (!$is_computed && isset($trans_alias)) {
                // Try to use the translated value, but fall back to the default value if there is no translation
                $criteria['SELECT'][] = QueryFunction::ifnull(
                    expression: new QueryIdentifier("{$trans_alias}.value"),
                    value: new QueryIdentifier($sql_field),
                    alias: $alias
                );
            } else {
                $criteria['SELECT'][] = $sql_field instanceof QueryExpression ? new QueryExpression($sql_field, $alias) : ($sql_field . ' AS ' . $alias);
            }
        }
        return $criteria;
    }

    /**
     * @throws APIException
     */
    public function hydrate(): array
    {
        $hydrated_records = [];
        /** All data retrieved by table */
        $fetched_records = [];
        $itemtype_cache = [];

        foreach ($this->records as $schema_name => $dehydrated_records) {
            // Clear lookup cache between schemas just in case.
            $this->search->getContext()->clearFkeyTablesCache();
            $to_hydrate = [];

            // Collect all IDs to hydrate
            Profiler::getInstance()->start('RecordSet::collectIdsToHydrate', Profiler::CATEGORY_HLAPI);
            foreach ($dehydrated_records as $row) {
                unset($row['_itemtype']);
                // Make sure we have all the needed data
                foreach ($row as $fkey => $record_ids) {
                    if ($record_ids === null || $record_ids === '' || $record_ids === "\0") {
                        continue;
                    }
                    $table = $this->search->getContext()->getTableForFKey($fkey, $schema_name);
                    if ($table === null) {
                        continue;
                    }
                    if (!array_key_exists($table, $itemtype_cache)) {
                        $itemtype = getItemTypeForTable($table);
                        $itemtype_cache[$table] = $itemtype;
                    }
                    $itemtype = $itemtype_cache[$table];

                    // Find which IDs we need to fetch. We will avoid fetching records multiple times.
                    $ids_to_fetch = explode(chr(0x1D), $record_ids);
                    foreach ($ids_to_fetch as &$id) {
                        if (str_contains($id, chr(0x1E))) {
                            $id_parts = explode(chr(0x1E), $id);
                            $id = end($id_parts);
                        }
                    }
                    unset($id);
                    $ids_to_fetch = array_diff($ids_to_fetch, array_keys($fetched_records[$table] ?? []));

                    if ($ids_to_fetch === []) {
                        // Every record needed for this row has already been fetched.
                        continue;
                    }

                    if (!array_key_exists($fkey, $to_hydrate)) {
                        $to_hydrate[$fkey] = [
                            'table' => $table,
                            'itemtype' => $itemtype,
                            'ids' => [],
                        ];
                    }
                    $to_hydrate[$fkey]['ids'] = [...$to_hydrate[$fkey]['ids'], ...$ids_to_fetch];
                }
            }
            Profiler::getInstance()->stop('RecordSet::collectIdsToHydrate');

            // Do the actual requests to fetch the data for the dehydrated records
            foreach ($to_hydrate as $fkey => $info) {
                $table = $info['table'];
                $itemtype = $info['itemtype'];
                $ids_to_fetch = array_values(array_unique($info['ids']));
                if ($ids_to_fetch === []) {
                    continue;
                }
                Profiler::getInstance()->start('RecordSet::getHydrationCriteria', Profiler::CATEGORY_HLAPI);
                $criteria = $this->getHydrationCriteria($fkey, $table, $itemtype, $schema_name, $ids_to_fetch);
                Profiler::getInstance()->stop('RecordSet::getHydrationCriteria');

                Profiler::getInstance()->start('RecordSet::check if nothing to select', Profiler::CATEGORY_HLAPI);
                if (empty($criteria['SELECT'])) {
                    // Nothing to select. Security guard to prevent leaking extra data.
                    $fetched_records[$table] ??= [];
                    // fill fetched records with the hydrated parts of the main records
                    foreach ($dehydrated_records as $row) {
                        $hydrated_row = $this->getHydratedPartsOfMainRecord($row);
                        $needed_ids = explode(chr(0x1D), $row[$fkey] ?? '');
                        $needed_ids = array_filter($needed_ids, static fn($id) => $id !== chr(0x0));
                        if ($needed_ids === []) {
                            continue;
                        }
                        $fetched_records[$table][$needed_ids[0]] = $hydrated_row;
                    }
                    Profiler::getInstance()->stop('RecordSet::check if nothing to select');
                    continue;
                }
                Profiler::getInstance()->stop('RecordSet::check if nothing to select');

                // Fetch the data for the current dehydrated record
                $it = $this->search->getDBRead()->request($criteria);
                $this->search->validateIterator($it);
                Profiler::getInstance()->start('RecordSet::processFetchedData', Profiler::CATEGORY_HLAPI);
                $fkey_local_name = trim(strrchr($fkey, chr(0x1F)) ?: $fkey, chr(0x1F));
                foreach ($it as $data) {
                    $cleaned_data = [];
                    foreach ($data as $k => $v) {
                        ArrayPathAccessor::setElementByArrayPath($cleaned_data, $k, $v);
                    }
                    $fetched_records[$table][$data[$fkey_local_name]] = $cleaned_data;
                }
                Profiler::getInstance()->stop('RecordSet::processFetchedData');
            }

            Profiler::getInstance()->start('RecordSet::assembleHydratedRecordsLoop', Profiler::CATEGORY_HLAPI);
            foreach ($dehydrated_records as $row) {
                $hydrated_records[] = $this->assembleHydratedRecords($row, $schema_name, $fetched_records);
            }
            Profiler::getInstance()->stop('RecordSet::assembleHydratedRecordsLoop');
        }
        return $hydrated_records;
    }

    /**
     * Assemble the hydrated object
     * @param array $dehydrated_row The dehydrated result (just the primary/foreign keys)
     * @param string $schema_name The name of the schema of the object we are building
     * @param array $fetched_records The records fetched from the DB
     * @return array
     */
    private function assembleHydratedRecords(array $dehydrated_row, string $schema_name, array $fetched_records): array
    {
        $dehydrated_refs = array_keys($dehydrated_row);
        $hydrated_record = [];
        $context = $this->search->getContext();
        $joins = $context->getJoins();
        $flattened_properties = $context->getFlattenedProperties();
        foreach ($dehydrated_refs as $dehydrated_ref) {
            if (str_starts_with($dehydrated_ref, '_')) {
                continue;
            }
            $table = $context->getTableForFKey($dehydrated_ref, $schema_name);
            if ($table === null) {
                continue;
            }
            $needed_ids = explode(chr(0x1D), $dehydrated_row[$dehydrated_ref] ?? '');
            $needed_ids = array_filter($needed_ids, static fn($id) => $id !== chr(0x0));
            if ($dehydrated_ref === 'id') {
                // Add the main item fields
                $main_record = $fetched_records[$table][$needed_ids[0]];
                $hydrated_record = [];
                foreach ($main_record as $k => $v) {
                    ArrayPathAccessor::setElementByArrayPath($hydrated_record, $k, $v, chr(0x1F));
                }
            } else {
                // Add the joined item fields
                $join_name = $context->getJoinNameForProperty($dehydrated_ref);
                if (isset($flattened_properties[$join_name])) {
                    continue;
                }
                if (!ArrayPathAccessor::hasElementByArrayPath($hydrated_record, $join_name)) {
                    ArrayPathAccessor::setElementByArrayPath($hydrated_record, $join_name, []);
                }
                foreach ($needed_ids as $id) {
                    [$join_prop_path, $id] = $this->search->getItemRecordPath($join_name, $id, $hydrated_record);
                    if ($id === '' || $id === "\0") {
                        continue;
                    }
                    $matched_record = $fetched_records[$table][(int) $id] ?? null;

                    if (isset($joins[$join_name]['parent_type']) && $joins[$join_name]['parent_type'] === Doc\Schema::TYPE_OBJECT) {
                        ArrayPathAccessor::setElementByArrayPath($hydrated_record, $join_prop_path, $matched_record);
                    } elseif ($matched_record !== null) {
                        ArrayPathAccessor::setElementByArrayPath($hydrated_record, $join_prop_path . '.' . $id, $matched_record);
                    }
                }
            }
        }
        // Add any scalar joined properties that may have been fetched with the dehydrated row
        // Do this last as some scalar joined properties may be nested and have other data added after the main record was built
        foreach ($dehydrated_row as $k => $v) {
            $normalized_k = str_replace(chr(0x1F), '.', $k);
            if (isset($joins[$normalized_k]) && !ArrayPathAccessor::hasElementByArrayPath($hydrated_record, $normalized_k)) {
                $v = explode(chr(0x1E), $v);
                $v = end($v);
                ArrayPathAccessor::setElementByArrayPath($hydrated_record, $normalized_k, $v);
            }
        }
        $this->fixupAssembledRecord($hydrated_record);
        return $hydrated_record;
    }

    /**
     * Fix-up the assembled result record to ensure it matches the expected schema.
     *
     * Steps taken include:
     * - Removing the keys for array typed data. When assembling the record initially, the keys are the IDs of the joined records to allow for easy lookup.
     * - Changing empty array values for object typed data to null. The value was initialized when assembling the record, but we don't know until the end of the process if any data was added to the object.
     *   If we don't do this, these show as arrays when json encoded.
     * @param array $record
     * @return void
     */
    private function fixupAssembledRecord(array &$record): void
    {
        foreach ($this->search->getContext()->getJoins() as $name => $j) {
            if (!array_key_exists('parent_type', $j)) {
                continue;
            }
            if (str_contains($name, '.')) {
                $pattern = str_replace('.', '\.(?:\d+\.)?', $name);
                $paths = ArrayPathAccessor::getArrayPaths($record, "/^{$pattern}$/");
            } else {
                $paths = [$name];
            }

            foreach ($paths as $path) {
                $join_prop = ArrayPathAccessor::getElementByArrayPath($record, $path);
                if ($join_prop === null) {
                    continue;
                }
                if ($j['parent_type'] === Doc\Schema::TYPE_ARRAY) {
                    if (!is_array($join_prop)) {
                        $join_prop = explode(chr(0x1D), $join_prop);
                    }
                    $join_prop = array_values($join_prop);
                } elseif (array_key_exists($name, $this->search->getContext()->getFlattenedProperties())) {
                    // Nothing more to do
                    continue;
                } elseif (empty($join_prop)) {
                    // Object join with no data = null
                    ArrayPathAccessor::setElementByArrayPath($record, $path, null);
                    continue;
                }
                // Remove any empty values
                $join_prop = array_filter($join_prop, static fn($v) => $v !== []);
                ArrayPathAccessor::setElementByArrayPath($record, $path, $join_prop);
            }
        }
    }

    /**
     * @return array{has_next: bool, prev_cursor: string|null, next_cursor: string|null, adjacent_cursors: array<int|string, string>}
     * Cursors that can be used to fetch the previous and next page of results based on the search sorts.
     * A cursor is null if there is no page in that direction, or if it would be too long. has_next tells if there is a next page in both cases.
     * If adjacent pages were requested, adjacent_cursors also contains cursors keyed by their page offset relative to the current page ("-2", "-1", "1", "2", etc.).
     * @throws APIException
     * @throws RSQLException
     * @internal
     */
    public function getCursors(): array
    {
        $cursors = [
            'has_next' => false,
            'prev_cursor' => null,
            'next_cursor' => null,
            'adjacent_cursors' => [],
        ];
        if ($this->cursor_values === []) {
            // No results or cursor-based pagination isn't supported for this search
            return $cursors;
        }

        $cursor_type = $this->search->getCursorType();
        if ($cursor_type === CursorPagination::TYPE_PREVIOUS) {
            $has_previous = $this->has_more;
            // We came from a later page
            $has_next = true;
        } else {
            $has_next = $this->has_more;
            $start = $this->search->getContext()->getRequestParameter('start');
            // We came from an earlier page
            $has_previous = $cursor_type === CursorPagination::TYPE_NEXT || (is_numeric($start) && (int) $start > 0);
        }

        $cursors['has_next'] = $has_next;
        $sort = $this->search->getSortOrder(true);
        if ($has_previous) {
            $cursors['prev_cursor'] = $this->getCursorIfShortEnough(CursorPagination::TYPE_PREVIOUS, reset($this->cursor_values), $sort);
        }
        if ($has_next) {
            $cursors['next_cursor'] = $this->getCursorIfShortEnough(CursorPagination::TYPE_NEXT, end($this->cursor_values), $sort);
        }

        $adjacent_pages = $this->search->getCursorAdjacentPages();
        $limit = $this->search->getContext()->getRequestParameter('limit');
        if ($adjacent_pages > 0 && is_numeric($limit) && (int) $limit > 0) {
            $limit = (int) $limit;
            // Ordered from the furthest previous page to the furthest next page
            if ($has_previous) {
                $previous = $this->getAdjacentCursors(CursorPagination::TYPE_PREVIOUS, reset($this->cursor_values), $adjacent_pages, $limit, $sort);
                $previous[-1] = $cursors['prev_cursor'];
                ksort($previous);
                $cursors['adjacent_cursors'] += array_filter($previous, static fn(?string $cursor) => $cursor !== null);
            }
            if ($has_next) {
                $next = $this->getAdjacentCursors(CursorPagination::TYPE_NEXT, end($this->cursor_values), $adjacent_pages, $limit, $sort);
                $next[1] = $cursors['next_cursor'];
                ksort($next);
                $cursors['adjacent_cursors'] += array_filter($next, static fn(?string $cursor) => $cursor !== null);
            }
        }
        return $cursors;
    }

    /**
     * @param CursorPagination::TYPE_* $type The type of cursor to generate
     * @param array<string, scalar|null> $edge_values The sort values of the record at the edge of the page
     * @param array<string, 'ASC'|'DESC'> $sort The sort order
     * @return string|null The cursor, or null if it is too long to be sent in a response header
     */
    private function getCursorIfShortEnough(string $type, array $edge_values, array $sort): ?string
    {
        $cursor = CursorPagination::generateCursorToken($type, $edge_values, $sort);
        return strlen($cursor) <= CursorPagination::MAX_TOKEN_LENGTH ? $cursor : null;
    }

    /**
     * Get the cursors for the pages after the first adjacent page in the given direction.
     * The first record of a page (or last record when going forward) is the position of the cursor for the following page, so those records
     * are read from the database starting at the edge of the current page.
     * @param CursorPagination::TYPE_* $type The direction to generate the cursors for
     * @param array<string, scalar|null> $edge_values The sort values of the record at the edge of the current page in the given direction
     * @param int $adjacent_pages The number of pages to generate cursors for including the one that can be generated without reading more records
     * @param int $limit The page size
     * @param array<string, 'ASC'|'DESC'> $sort The sort order
     * @return array<int, string|null> Cursors keyed by their page offset relative to the current page. Negative for previous pages. Null if too long.
     * @throws APIException
     * @throws RSQLException
     */
    private function getAdjacentCursors(string $type, array $edge_values, int $adjacent_pages, int $limit, array $sort): array
    {
        if ($adjacent_pages < 2) {
            return [];
        }
        // To know if a page exists, there needs to be at least one record on it
        $boundary_values = $this->search->getAdjacentCursorValues($type, $edge_values, ($adjacent_pages - 1) * $limit + 1);
        $cursors = [];
        for ($page = 2; $page <= $adjacent_pages; $page++) {
            $boundary_index = ($page - 1) * $limit - 1;
            if (count($boundary_values) <= $boundary_index + 1) {
                // No records on this page, so it doesn't exist
                break;
            }
            $offset = $type === CursorPagination::TYPE_PREVIOUS ? -$page : $page;
            $cursors[$offset] = $this->getCursorIfShortEnough($type, $boundary_values[$boundary_index], $sort);
        }
        return $cursors;
    }
}
