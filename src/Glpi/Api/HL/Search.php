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

namespace Glpi\Api\HL;

use CartridgeItem;
use CommonDBChild;
use CommonDBTM;
use DBConnection;
use DBmysql;
use DBmysqlIterator;
use Entity;
use ExtraVisibilityCriteria;
use Glpi\Api\HL\Doc as Doc;
use Glpi\Api\HL\RSQL\Error;
use Glpi\Api\HL\RSQL\Lexer;
use Glpi\Api\HL\RSQL\Parser;
use Glpi\Api\HL\RSQL\RSQLException;
use Glpi\Api\HL\Search\CursorPagination;
use Glpi\Api\HL\Search\RecordSet;
use Glpi\Api\HL\Search\SearchContext;
use Glpi\Application\Environment;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryFunction;
use Glpi\DBAL\QueryIdentifier;
use Glpi\DBAL\QuerySubQuery;
use Glpi\DBAL\QueryUnion;
use Glpi\Debug\Profiler;
use Glpi\Toolbox\ArrayPathAccessor;
use RuntimeException;
use Session;

use function Safe\hex2bin;
use function Safe\preg_match;
use function Safe\preg_replace;

/**
 * Internal search engine for the High-Level API
 *
 * In contrast with the regular Search engine, this uses specific schemas which represent items rather than search options.
 * The data returned is not configurable and joined items are returned "whole" as defined by the schema rather than individual fields.
 * Filters are defined using RSQL rather than form data parameters.
 *
 *
 * <hr>
 * SQL special character cheatsheet (hex values):
 * <ul>
 *     <li>0x0: Null. Used as a placeholder in grouped data when there is no result.</li>
 *     <li>0x1D: Group separator. Used to separate grouped data from the DB.</li>
 *     <li>
 *         0x1E: Record separator. Used to separate distinct data within a group.
 *         For example, a parent ID and ID during the fetch for the dehydrated result.
 *         Depending on the nesting level for the property, it there may be multiple parent IDs.
 *         Example: Parent ID 1, Parent ID 2, ID.
 *         In the case of a dehydrated result, the ID is the last item in the group and the rest is used like a path to the relevant object when assembling the result.
 *         This allows for the mapping of multiple children inside an array type (arrays ob objects within arrays of objects).
 *     </li>
 *     <li>0x1F: Unit separator. Used as a replacement for '.' in property names (which would be used as a table/column alias).</li>
 * </ul>
 * @phpstan-import-type CursorParams from CursorPagination
 */
final class Search
{
    private Parser $rsql_parser;
    private SearchContext $context;
    private DBmysql $db_read;
    /** @var array<string, string> */
    private array $sql_field_cache = [];
    /**
     * @var CursorParams|null Decoded cursor token for cursor-based pagination
     * @see CursorPagination::decodeCursorToken()
     */
    private ?array $cursor_params = null;

    /**
     * Request parameter holding a mandatory RSQL scope. It is set by the controllers to restrict a
     * sub-resource listing (e.g. the items of a given rack) and is parsed on its own, then ANDed as
     * a separate criteria, so a user `filter` cannot escape it through operator precedence. Being
     * ANDed, it can only ever narrow the results, so an end user setting it cannot widen their access.
     */
    public const MANDATORY_FILTER_PARAM = '_mandatory_filter';

    /**
     * Prefix for the aliases of the selected sort values used to generate cursors
     */
    private const CURSOR_VALUE_ALIAS_PREFIX = '_cursor_value_';

    /**
     * Fields stored in TEXT columns whose values are short enough to be used in cursors
     */
    private const SHORT_TEXT_FIELDS = ['name', 'completename'];

    /**
     * Maximum number of pages in each direction that cursors can be generated for with the cursor_adjacent_pages parameter
     */
    public const MAX_CURSOR_ADJACENT_PAGES = 3;

    public function __construct(array $schema, array $request_params)
    {
        $this->context = new SearchContext($schema, $request_params);
        $this->rsql_parser = new Parser($this);
        $this->db_read = DBConnection::getReadConnection();

        if (isset($request_params['cursor']) && $request_params['cursor'] !== '') {
            $unsupported_reason = $this->getCursorPaginationUnsupportedReason();
            if ($unsupported_reason !== null) {
                throw new APIException(
                    message: $unsupported_reason,
                    user_message: $unsupported_reason,
                    code: 400,
                );
            }
            $this->cursor_params = CursorPagination::decodeCursorToken((string) $request_params['cursor']);
        }
    }

    public function getContext(): SearchContext
    {
        return $this->context;
    }

    public function getRSQLParser(): Parser
    {
        return $this->rsql_parser;
    }

    public function getDBRead(): DBmysql
    {
        return $this->db_read;
    }

    /**
     * @throws APIException
     */
    public function validateIterator(DBmysqlIterator $iterator): void
    {
        if ($iterator->isFailed()) {
            $message = __('An internal error occurred while trying to fetch the data.');
            if ($_SESSION['glpi_use_mode'] === Session::DEBUG_MODE) {
                $message .= ' ' . __('For more information, check the GLPI logs.');
            }
            throw new APIException(
                message: 'A SQL error occurred while trying to get data from the database',
                user_message: $message,
                code: 500,
            );
        }
    }

    public function getSQLFieldForProperty(string $prop_name): string
    {
        if (!isset($this->sql_field_cache[$prop_name]) || Environment::get() === Environment::TESTING) {
            $prop = $this->context->getFlattenedProperties()[$prop_name];
            $is_scalar_join = false;
            $is_join = $this->context->isJoinedProperty($prop_name);
            if (isset($this->context->getJoins()[$prop_name])) {
                // Scalar property whose value exists in another table
                $is_scalar_join = true;
                $sql_field = $prop['x-field'];
            } else {
                $sql_field = $prop['x-field'] ?? $prop_name;
            }
            $is_computed = isset($prop['computation']);

            // Computed fields may be used in HAVING clauses so we have no refer to the fields by the alias
            if ($is_computed) {
                $this->sql_field_cache[$prop_name] = str_replace('.', chr(0x1F), trim($prop_name, '.'));
                return $this->sql_field_cache[$prop_name];
            }

            if (!$is_join) {
                // Only add the _. prefix if it isn't a join. '_' is the table alias for the main item.
                // Still need to replace all except the last '.' with 0x1F in case it is a nested property.
                $sql_field_parts = explode('.', $sql_field);
                $field_name = array_pop($sql_field_parts);
                $this->sql_field_cache[$prop_name] = trim(implode(chr(0x1F), $sql_field_parts) . '.' . $field_name, '.');
                if (!str_contains($this->sql_field_cache[$prop_name], chr(0x1F))) {
                    $this->sql_field_cache[$prop_name] = '_.' . $this->sql_field_cache[$prop_name];
                }
            } else {
                if ($is_scalar_join) {
                    $this->sql_field_cache[$prop_name] = str_replace('.', chr(0x1F), $prop_name) . '.' . $sql_field;
                    return $this->sql_field_cache[$prop_name];
                }
                $join_alias = substr($prop_name, 0, strrpos($prop_name, '.'));
                $sql_field = trim(preg_replace('/^' . preg_quote($join_alias, '/') . '/', '', $sql_field), '.');
                $join_alias = str_replace('.', chr(0x1F), trim($join_alias, '.'));
                $this->sql_field_cache[$prop_name] = "{$join_alias}.{$sql_field}";
            }
        }
        return $this->sql_field_cache[$prop_name];
    }

    /**
     * Get the SQL SELECT criteria required to get the data for the specified property.
     * @param string $prop_name The property name
     * @param bool $distinct_groups Whether to use DISTINCT in GROUP_CONCAT
     * @return QueryExpression|null
     */
    public function getSelectCriteriaForProperty(string $prop_name, bool $distinct_groups = false): ?QueryExpression
    {
        $prop = $this->context->getFlattenedProperties()[$prop_name];
        if ($prop['writeOnly'] ?? false) {
            // Do not expose write-only fields
            return null;
        }

        // if prop is an array, set the params to the items
        if (array_key_exists('type', $prop) && $prop['type'] === Doc\Schema::TYPE_ARRAY) {
            $prop = $prop['items'];
        }
        if (array_key_exists('type', $prop) && $prop['type'] !== Doc\Schema::TYPE_OBJECT) {
            $mapped_from_self = isset($prop['x-mapped-from']) && $prop['x-mapped-from'] === $prop_name;
            if ((isset($prop['x-mapper']) || isset($prop['x-mapped-property'])) && !$mapped_from_self) {
                // Do not select fields mapped after the results are retrieved
                return null;
            }
            if (isset($prop['computation'])) {
                $expression = $prop['computation'];
            } else {
                $sql_field = $this->getSQLFieldForProperty($prop_name);
                $expression = $this->db_read::quoteName($sql_field);
                if (str_contains($sql_field, '.')) {
                    $join_name = $this->context->getJoinNameForProperty($prop_name);
                    // Check if the join property is in an array. If so, we need to concat each result.
                    if (array_key_exists($join_name, $this->context->getJoins())) {
                        $join_def = $this->context->getJoins()[$join_name];
                        if (isset($join_def['join_parent'])) {
                            $parent_join = str_replace(chr(0x1F), '.', $join_def['join_parent']);
                            if (array_key_exists($parent_join, $this->context->getJoins())) {
                                // Need to concat all parent IDs/primary keys + the property desired
                                $parent_keys = [];
                                $current_join_def = $this->context->getJoins()[$parent_join];
                                $current_join_parent = $parent_join;
                                while ($current_join_def !== null) {
                                    $parent_keys[] = new QueryExpression('0x1E');
                                    $primary_key = $this->context->getPrimaryKeyPropertyForJoin($current_join_parent);
                                    // Replace all except last '.' with chr(0x1F) to avoid conflicts with table aliases
                                    $primary_key = implode(chr(0x1F), explode('.', $primary_key, substr_count($primary_key, '.')));


                                    $parent_keys[] = QueryFunction::ifnull(
                                        expression: new QueryIdentifier($primary_key),
                                        value: new QueryExpression('0x0')
                                    );
                                    $current_join_parent = $current_join_def['join_parent'] ?? null;
                                    $current_join_def = $current_join_parent !== null ? ($this->context->getJoins()[$current_join_parent] ?? null) : null;
                                }
                                $parent_keys = array_reverse($parent_keys);
                                $expression = QueryFunction::groupConcat(
                                    expression: QueryFunction::concat([...$parent_keys, QueryFunction::ifnull(new QueryIdentifier($sql_field), new QueryExpression('0x0'))]),
                                    separator: new QueryExpression(chr(0x1D)),
                                );
                            } else {
                                // Probably a nested property
                                $expression = QueryFunction::ifnull(new QueryIdentifier($sql_field), new QueryExpression('0x0'));
                                $expression = QueryFunction::groupConcat($expression, new QueryExpression(chr(0x1D)), $distinct_groups);
                            }
                        } else {
                            $expression = QueryFunction::ifnull(new QueryIdentifier($sql_field), new QueryExpression('0x0'));
                            $expression = QueryFunction::groupConcat($expression, new QueryExpression(chr(0x1D)), $distinct_groups);
                        }
                    }
                }
            }

            $alias = str_replace('.', chr(0x1F), $prop_name);
            return new QueryExpression($expression, $alias);
        }
        return null;
    }

    /**
     * @return array SELECT criteria for all properties
     * @see Doc\Schema::flattenProperties()
     * @see self::getSelectCriteriaForProperty()
     */
    private function getSelectCriteria(): array
    {
        $select = [];

        foreach (array_keys($this->context->getFlattenedProperties()) as $prop_name) {
            $s = $this->getSelectCriteriaForProperty($prop_name);
            if ($s !== null) {
                $select[] = $s;
            }
        }

        return $select;
    }

    /**
     * Get all JOIN clauses for the specified join definition
     * @param string $join_alias The alias/name for the join
     * @param array{type?: string, 'ref-join'?: array<string, mixed>, table: string, join_parent?: string, field?: string, fkey?: string, condition?: array<string, mixed>} $join_definition The join definition
     * @return array<string, mixed> JOIN clauses in array format used bt {@link \DBmysqlIterator}
     */
    public function getJoins(string $join_alias, array $join_definition): array
    {
        $joins = [];

        $fn_append_join = static function ($join_alias, $join, $parent_type = null) use (&$joins, &$fn_append_join) {
            $join_alias = str_replace('.', chr(0x1F), $join_alias);
            $join_type = ($join['type'] ?? 'LEFT') . ' JOIN';
            if (!isset($joins[$join_type])) {
                $joins[$join_type] = [];
            }
            $join_table = $join['table'] . ' AS ' . $join_alias;
            if (isset($join['ref-join'])) {
                $join_parent = $join['ref-join']['join_parent'] ?? "{$join_alias}_ref";
            } else {
                $join_parent = $join['join_parent'] ?? '_';
            }
            if (isset($join['ref-join'])) {
                $fn_append_join("{$join_alias}_ref", $join['ref-join'], $join['parent_type'] ?? $parent_type);
            }
            $joins[$join_type][$join_table] = [
                'ON' => [
                    $join_alias => $join['field'] ?? 'id',
                    $join_parent => $join['fkey'],
                ],
            ];
            if (isset($join['condition'])) {
                $condition = $join['condition'];
                // recursively inject the join alias into the condition keys in the cases where they don't contain a '.'
                $fn_update_keys = static function ($condition) use (&$fn_update_keys, $join_alias) {
                    $new_condition = [];
                    if (is_callable($condition)) {
                        $condition = $condition();
                    }
                    foreach ($condition as $key => $value) {
                        if (is_array($value)) {
                            $value = $fn_update_keys($value);
                        }
                        $new_condition["{$join_alias}.{$key}"] = $value;
                    }
                    return $new_condition;
                };
                $condition = $fn_update_keys($condition);
                $joins[$join_type][$join_table]['ON'][] = ['AND' => $condition];
            }
        };
        $fn_append_join($join_alias, $join_definition);

        return $joins;
    }

    /**
     * Get the FROM table name and alias for the search, or if in union search mode (multiple top-level item types), the QueryUnion object.
     * @param array $criteria The current search criteria. Used to get the SELECT criteria for the union search.
     * @return QueryUnion|string
     */
    private function getFrom(array $criteria)
    {
        if ($this->context->isUnionSearchMode()) {
            $queries = [];
            foreach ($this->context->getUnionTableNames() as $table) {
                $query = $criteria;
                // Remove join props from the select for now (complex to handle)
                $query['SELECT'] = array_filter($query['SELECT'], function ($select) {
                    $select_str = (string) $select;
                    return str_starts_with($select_str, $this->db_read::quoteName('_.id'));
                });
                //Inject a field for the schema name as the first select
                $schema_name = $this->context->getSchemaNameForUnionTable($table);
                $itemtype_field = new QueryExpression($this->db_read::quoteValue($schema_name), '_itemtype');
                array_unshift($query['SELECT'], $itemtype_field);

                $query['FROM'] = $table . ' AS _';
                unset($query['START'], $query['LIMIT']);
                $queries[] = $query;
            }
            return new QueryUnion($queries, false, '_');
        }

        return $this->context->getSchemaTable() . ' AS _';
    }

    /**
     * Build the search SQL criteria
     * @return array|array[]
     * @throws RSQLException
     */
    public function getSearchCriteria(bool $count_only = false): array
    {
        // Handle fields to return
        $criteria = [
            'SELECT' => $this->getSelectCriteria(),
        ];

        $this->addJoinsCriteria($criteria);
        $this->addRSQLCriteria($criteria);
        $this->addVisibilityCriteria($criteria);
        $this->addPaginationCriteria($criteria, !$count_only);
        $this->addSortingCriteria($criteria, !$this->context->isUnionSearchMode());

        return $criteria;
    }

    /**
     * @param array<string, mixed> $criteria
     * @return void
     */
    public function addJoinsCriteria(array &$criteria): void
    {
        foreach ($this->context->getJoins() as $join_alias => $join_definition) {
            $join_clauses = $this->getJoins($join_alias, $join_definition);
            foreach ($join_clauses as $join_type => $join_tables) {
                if (!isset($criteria[$join_type])) {
                    $criteria[$join_type] = [];
                }
                $criteria[$join_type] = array_merge($criteria[$join_type], $join_tables);
            }
        }
    }

    /**
     * @param array<string, mixed> $criteria
     * @return void
     * @throws RSQLException
     */
    public function addRSQLCriteria(array &$criteria, ?callable $schema_resolver = null): void
    {
        $where = [];
        $having = [];

        // Wrap each parsed filter in its own parentheses before ANDing it in. The RSQL parser
        // only parenthesizes individual comparisons, not the whole expression, so a top-level OR
        // would otherwise escape anything ANDed after it (a mandatory scope, the visibility
        // restriction, ...). A trivial always-true expression ("1") is skipped.
        $add_expression = static function (array &$list, QueryExpression $expression): void {
            $sql = $expression->getValue();
            if ($sql === '' || $sql === '1') {
                return;
            }
            $list[] = new QueryExpression('(' . $sql . ')', values: $expression->getParams());
        };

        if (!empty($this->context->getRequestParameter('filter'))) {
            $filter_result = $this->rsql_parser->parse(Lexer::tokenize($this->context->getRequestParameter('filter')));
            $unknown_properties = array_keys(
                array: array_filter(
                    array: $filter_result->getInvalidFilters(),
                    callback: static fn($error) => $error === Error::UNKNOWN_PROPERTY
                )
            );
            $other_invalid_filters = array_filter($filter_result->getInvalidFilters(), static fn($error) => $error !== Error::UNKNOWN_PROPERTY);
            // Fail the request if any of the filters are invalid
            if ($schema_resolver === null && $other_invalid_filters !== []) {
                throw new RSQLException(
                    message: 'RSQL query has invalid filters',
                    details: array_map(static fn($rsql_error) => $rsql_error->getMessage(), $filter_result->getInvalidFilters())
                );
            } elseif ($schema_resolver !== null && $unknown_properties !== []) {
                // Try to resolve the missing schema parts and retry parsing the RSQL filters
                $schema_resolver($this->getContext(), $unknown_properties);
                $this->addRSQLCriteria(criteria: $criteria, schema_resolver: null);
                return;
            }

            $add_expression($where, $filter_result->getSQLWhereCriteria());
            $add_expression($having, $filter_result->getSQLHavingCriteria());
        }

        $mandatory_filter = $this->context->getRequestParameter(self::MANDATORY_FILTER_PARAM);
        if (!empty($mandatory_filter)) {
            // The mandatory scope is parsed on its own and ANDed as a separate (parenthesized)
            // element so the user `filter` cannot widen it back through operator precedence.
            $scope_result = $this->rsql_parser->parse(Lexer::tokenize($mandatory_filter));
            $add_expression($where, $scope_result->getSQLWhereCriteria());
            $add_expression($having, $scope_result->getSQLHavingCriteria());
        }

        if ($where !== []) {
            $criteria['WHERE'] = $where;
        }
        if ($having !== []) {
            $criteria['HAVING'] = $having;
        }
    }

    /**
     * @param array<string, mixed> $criteria
     * @return void
     */
    public function addVisibilityCriteria(array &$criteria): void
    {
        if (!$this->context->isUnionSearchMode()) {
            $itemtype = $this->context->getSchemaItemtype(); //should not that use self::getItemFromSchema()?
            /** @var CommonDBTM $item */
            $item = getItemForItemtype($itemtype);
            $entity_restrict = [];
            if ($item instanceof ExtraVisibilityCriteria) {
                $main_table = $item::getTable();
                $visibility_restrict = $item::getVisibilityCriteria();
                $fn_update_keys = static function ($restrict) use (&$fn_update_keys, $main_table) {
                    $new_restrict = [];
                    foreach ($restrict as $key => $value) {
                        $new_key = $key;
                        if ($key === $main_table || str_starts_with($key, $main_table . '.')) {
                            $new_key = str_replace($main_table, '_', $key);
                        }
                        if (is_array($value)) {
                            $value = $fn_update_keys($value);
                        }
                        $new_restrict[$new_key] = $value;
                    }
                    return $new_restrict;
                };
                $visibility_restrict = $fn_update_keys($visibility_restrict);
                $entity_restrict = $visibility_restrict['WHERE'] ?? [];

                $join_types = ['LEFT JOIN', 'INNER JOIN', 'RIGHT JOIN'];
                foreach ($join_types as $join_type) {
                    if (empty($visibility_restrict[$join_type])) {
                        continue;
                    }
                    if (!isset($criteria[$join_type])) {
                        $criteria[$join_type] = [];
                    }
                    $criteria[$join_type] = array_merge($criteria[$join_type], $visibility_restrict[$join_type]);
                }
            }

            // Entity management in GLPI is a mess...
            $entity_assign = $item->isEntityAssign();
            if ($entity_assign && $item->isField('entities_id') && !in_array($itemtype, ['Consumable', 'Cartridge', 'ProblemCost', 'QueuedWebhook'], true)) {
                $entity_restrict[] = getEntitiesRestrictCriteria(table: '_', is_recursive: $item->maybeRecursive() && !($item instanceof Entity));
            } elseif ($entity_assign && $item instanceof CommonDBChild && !str_starts_with($item::$itemtype, 'itemtype')) {
                // need to join the parent item table and apply the entity restrict there
                $parent_item_table = ($item::$itemtype)::getTable();
                $criteria['LEFT JOIN'][$parent_item_table . ' AS parent_item_ent'] = [
                    'ON' => [
                        'parent_item_ent' => 'id',
                        '_' => $item::$items_id,
                    ],
                ];
                $parent_item = getItemForItemtype($item::$itemtype);
                $entity_restrict[] = getEntitiesRestrictCriteria(table: 'parent_item_ent', is_recursive: $parent_item->maybeRecursive());
            } elseif ($itemtype === 'Cartridge') {
                $criteria['LEFT JOIN'][CartridgeItem::getTable() . ' AS parent_item_ent'] = [
                    'ON' => [
                        'parent_item_ent' => 'id',
                        '_' => 'cartridgeitems_id',
                    ],
                ];
            } elseif ($entity_assign) {
                throw new RuntimeException('Itemtype ' . $itemtype . ' is entity assign but has no known way to apply entity restrictions.');
            }

            if ($item instanceof Entity) {
                $entity_restrict = [
                    'OR' => [
                        [$entity_restrict],
                        [getEntitiesRestrictCriteria('_', 'id')],
                    ],
                ];
                // if $entity_restrict has nothing except empty values as leafs, replace with a simple empty array.
                // Expected in root entity when recursive. Having empty arrays will fail the query (thinks it is empty IN).
                $fn_is_empty = static function ($where) use (&$fn_is_empty) {
                    foreach ($where as $where_field => $where_value) {
                        if (is_array($where_value)) {
                            if (!$fn_is_empty($where_value)) {
                                return false;
                            }
                        } elseif (!empty($where_value)) {
                            return false;
                        }
                    }
                    return true;
                };
                if ($fn_is_empty($entity_restrict)) {
                    $entity_restrict = [];
                }
            }
        } else {
            //TODO What if some subtypes are entity assign and some are not?
            $entity_restrict = [getEntitiesRestrictCriteria('_'),];
        }
        if (!empty($entity_restrict) && $entity_restrict !== [0 => []]) {
            $criteria['WHERE'][] = ['AND' => $entity_restrict];
        }
    }

    /**
     * @return CursorPagination::TYPE_*|null The type of the cursor used for this search, or null if no cursor is used.
     */
    public function getCursorType(): ?string
    {
        return $this->cursor_params['type'] ?? null;
    }

    /**
     * Check if the property's value comes from a one-to-many join, in which case a record may have multiple values for it.
     * @param string $prop_name The property name
     * @return bool
     */
    private function isArrayJoinedProperty(string $prop_name): bool
    {
        $joins = $this->context->getJoins();
        $path = '';
        foreach (explode('.', $prop_name) as $part) {
            $path = $path === '' ? $part : "{$path}.{$part}";
            if (($joins[$path]['parent_type'] ?? null) === Doc\Schema::TYPE_ARRAY) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check if the property is stored in a column which may hold values too long to be sent in a cursor.
     * @param string $prop_name The property name
     * @return bool
     */
    private function isLongTextProperty(string $prop_name): bool
    {
        $sql_field_parts = explode('.', $this->getSQLFieldForProperty($prop_name));
        $field = end($sql_field_parts);
        if (in_array($field, self::SHORT_TEXT_FIELDS, true)) {
            return false;
        }
        $join = $this->context->getJoins()[$this->context->getJoinNameForProperty($prop_name)] ?? null;
        $column = $this->db_read->getField($join['table'] ?? $this->context->getSchemaTable(), $field);
        return in_array(strtolower($column['Type'] ?? ''), ['text', 'mediumtext', 'longtext'], true);
    }

    /**
     * @return string|null The reason cursor-based pagination cannot be used for this search, or null if it can be used.
     * @throws APIException If the sort is invalid
     */
    private function getCursorPaginationUnsupportedReason(): ?string
    {
        if ($this->context->isUnionSearchMode()) {
            // IDs are not unique across the different tables, so there is no stable sort to base a cursor on
            return __('Cursor-based pagination is not supported for this endpoint');
        }
        $flattened_props = $this->context->getFlattenedProperties();
        foreach (array_keys($this->getSortOrder(true)) as $prop_name) {
            if ($flattened_props[$prop_name]['writeOnly'] ?? false) {
                // Write-only values are never hydrated, and the SQL value must not be exposed in a cursor token
                return sprintf(__('Cursor-based pagination is not supported when sorting by %s because it is a write-only property'), $prop_name);
            }
            if (isset($flattened_props[$prop_name]['computation'])) {
                // Computed values only exist as SELECT aliases, which cannot be referenced in the WHERE clause the cursor condition goes in
                return sprintf(__('Cursor-based pagination is not supported when sorting by %s because it is a computed property'), $prop_name);
            }
            if ($this->isArrayJoinedProperty($prop_name)) {
                // There is no single value to compare the position against
                return sprintf(__('Cursor-based pagination is not supported when sorting by %s because items may have multiple values for it'), $prop_name);
            }
            if ($this->isLongTextProperty($prop_name)) {
                // Cursors are sent in headers and URLs, whose size is limited by web servers and proxies
                return sprintf(__('Cursor-based pagination is not supported when sorting by %s because its values may be too long'), $prop_name);
            }
        }
        return null;
    }

    public function supportsCursorPagination(): bool
    {
        return $this->getCursorPaginationUnsupportedReason() === null;
    }

    /**
     * @return int The number of pages in each direction to generate cursors for, between 0 (disabled) and {@link self::MAX_CURSOR_ADJACENT_PAGES}.
     */
    public function getCursorAdjacentPages(): int
    {
        $pages = $this->context->getRequestParameter('cursor_adjacent_pages');
        if (!is_numeric($pages)) {
            return 0;
        }
        return max(0, min((int) $pages, self::MAX_CURSOR_ADJACENT_PAGES));
    }

    /**
     * Get the SQL values of the sort properties for the records following an edge record of a page, in the order they are read for the given cursor type.
     * This is used to generate cursors for pages further away than the previous or next page.
     * @param CursorPagination::TYPE_* $type The direction to read in. 'next' reads the records after the edge record. 'previous' reads the records before it, going backwards.
     * @param array<string, scalar|null> $edge_values The SQL values of the sort properties for the edge record
     * @param int $rows The maximum number of records to read
     * @return list<array<string, scalar|null>> The SQL values of the sort properties keyed by property name for each record
     * @throws APIException
     * @throws RSQLException
     * @internal
     */
    public function getAdjacentCursorValues(string $type, array $edge_values, int $rows): array
    {
        if ($rows <= 0 || !$this->supportsCursorPagination()) {
            return [];
        }

        $sort = [];
        foreach ($this->getSortOrder(true) as $prop_name => $direction) {
            $sort[] = [
                'field' => $prop_name,
                'direction' => $direction,
                'value' => $edge_values[$prop_name] ?? null,
            ];
        }
        // The search with the cursor position of the edge record instead of the one from the request
        $search = clone $this;
        $search->cursor_params = ['type' => $type, 'sort' => $sort];

        $criteria = $search->getSearchCriteria();
        unset($criteria['START']);
        $cursor_select = $search->getCursorValueSelectCriteria();
        if (empty($criteria['HAVING'])) {
            // Only the sort values are needed. Computed fields are kept when used by HAVING because it refers to them by alias.
            $criteria['SELECT'] = ['_.id', ...$cursor_select];
        } else {
            array_push($criteria['SELECT'], ...$cursor_select);
        }
        $criteria['LIMIT'] = $rows;
        $criteria['FROM'] = $search->getFrom($criteria);
        $criteria['GROUPBY'] = ['_.id'];

        try {
            $search->addReadRestrictCriteria($criteria);
            $iterator = $this->db_read->request($criteria);
            $this->validateIterator($iterator);
        } catch (RightConditionNotMetException) {
            return [];
        }

        $values = [];
        foreach ($iterator as $row) {
            $values[] = $search->extractCursorValues($row);
        }
        return $values;
    }

    /**
     * Get the SELECT criteria for the SQL values of the sort properties, which are used to generate cursors for the records at the edges of the page.
     * @return list<QueryExpression>
     * @throws APIException
     */
    private function getCursorValueSelectCriteria(): array
    {
        $select = [];
        foreach (array_keys($this->getSortOrder(true)) as $i => $prop_name) {
            $computation = $this->context->getFlattenedProperties()[$prop_name]['computation'] ?? null;
            $expression = $computation ?? new QueryIdentifier($this->getSQLFieldForProperty($prop_name));
            if (($this->context->getFlattenedProperties()[$prop_name]['type'] ?? null) === Doc\Schema::TYPE_NUMBER) {
                // FLOAT columns are fetched rounded but compared as DOUBLE, so they must be widened to get the value they are compared with
                $expression = "{$expression} + 0e0";
            }
            // Hex-encoded because DBmysql may decode HTML entities in fetched strings, and cursors must hold the exact stored value
            $select[] = new QueryExpression("HEX(CAST({$expression} AS CHAR))", self::CURSOR_VALUE_ALIAS_PREFIX . $i);
        }
        return $select;
    }

    /**
     * Remove the cursor values selected by {@link self::getCursorValueSelectCriteria()} from a row.
     * @param array<string, mixed> $row The row. Will be modified in-place.
     * @return array<string, string|null> The cursor values keyed by property name
     * @throws APIException
     */
    private function extractCursorValues(array &$row): array
    {
        $values = [];
        foreach (array_keys($this->getSortOrder(true)) as $i => $prop_name) {
            $alias = self::CURSOR_VALUE_ALIAS_PREFIX . $i;
            if (array_key_exists($alias, $row)) {
                $values[$prop_name] = $row[$alias] === null ? null : hex2bin($row[$alias]);
                unset($row[$alias]);
            }
        }
        return $values;
    }

    /**
     * @param array<string, mixed> $criteria
     * @param bool $include_cursor Whether to include the cursor criteria (if a cursor is used). The cursor criteria shouldn't be used when counting the total number of results.
     * @return void
     */
    public function addPaginationCriteria(array &$criteria, bool $include_cursor = true): void
    {
        $start = $this->context->getRequestParameter('start');
        $limit = $this->context->getRequestParameter('limit');

        if ($this->cursor_params !== null) {
            // The cursor replaces the offset
            if ($include_cursor) {
                $criteria['WHERE'][] = CursorPagination::getCriteriaFromCursor($this->cursor_params, $this);
            }
        } elseif (is_numeric($start)) {
            $criteria['START'] = (int) $start;
        }
        if (is_numeric($limit)) {
            $criteria['LIMIT'] = (int) $limit;
        }
    }

    /**
     * Get the requested sort order.
     * @param bool $with_tiebreaker Whether to append the ID property as the last sort (if not already sorted on) to guarantee a stable sort.
     * @return array<string, 'ASC'|'DESC'> Sort directions keyed by property name
     * @throws APIException
     */
    public function getSortOrder(bool $with_tiebreaker = false): array
    {
        $sort_order = [];
        $sort = $this->context->getRequestParameter('sort');
        if ($sort !== null) {
            $sorts = array_map(static fn($s) => trim($s), explode(',', (string) $sort));
            foreach ($sorts as $s) {
                if ($s === '') {
                    // Ignore empty sorts. probably a trailing comma.
                    continue;
                }
                $sort_parts = explode(':', $s);
                $property = $sort_parts[0];
                $direction = strtoupper($sort_parts[1] ?? 'ASC') === 'DESC' ? 'DESC' : 'ASC';
                // Verify the property is valid
                if (!isset($this->context->getFlattenedProperties()[$property])) {
                    throw new APIException(
                        message: 'Invalid property for sorting: ' . $property,
                        user_message: 'Invalid property for sorting: ' . $property,
                        code: 400,
                    );
                }
                $sort_order[$property] = $direction;
            }
        }
        if ($with_tiebreaker && !isset($sort_order['id']) && isset($this->context->getFlattenedProperties()['id'])) {
            $sort_order['id'] = 'ASC';
        }
        return $sort_order;
    }

    /**
     * @param array<string, mixed> $criteria
     * @param bool $stable Whether to append the ID as the last sort to guarantee a stable sort. Required for cursor-based pagination.
     * @return void
     * @throws APIException
     */
    public function addSortingCriteria(array &$criteria, bool $stable = false): void
    {
        $sort_order = $this->getSortOrder($stable);
        if ($sort_order === []) {
            return;
        }
        // When reading backwards from a cursor, the sort is reversed. The results get reversed back to the requested order after being fetched.
        $reverse = $this->getCursorType() === CursorPagination::TYPE_PREVIOUS;
        $orderby = [];
        foreach ($sort_order as $property => $direction) {
            if ($reverse) {
                $direction = $direction === 'ASC' ? 'DESC' : 'ASC';
            }
            $sql_field = $this->getSQLFieldForProperty($property);
            $orderby[] = "{$sql_field} {$direction}";
        }
        $criteria['ORDERBY'] = $orderby;
    }

    /**
     * If the schema has a read right condition, add it to the criteria.
     * @param array $criteria The current criteria. Will be modified in-place.
     * @return void
     * @throws RightConditionNotMetException If the read condition check returns false indicating we know the user cannot view any of the resources without needing to check the database.
     */
    public function addReadRestrictCriteria(array &$criteria): void
    {
        $read_right_criteria = $this->context->getSchemaReadRestrictCriteria();
        if (is_callable($read_right_criteria)) {
            $read_right_criteria = $read_right_criteria();
        }
        if ($read_right_criteria === false) {
            throw new RightConditionNotMetException();
        }
        if (!empty($read_right_criteria)) {
            $join_types = ['LEFT JOIN', 'INNER JOIN', 'RIGHT JOIN'];
            foreach ($join_types as $join_type) {
                if (isset($read_right_criteria[$join_type])) {
                    foreach ($read_right_criteria[$join_type] as $join_table => $join_clauses) {
                        if (!isset($criteria[$join_type][$join_table])) {
                            $criteria[$join_type][$join_table] = $join_clauses;
                        }
                    }
                }
            }
            if (isset($read_right_criteria['WHERE'])) {
                if (!isset($criteria['WHERE'])) {
                    $criteria['WHERE'] = [];
                }
                $criteria['WHERE'][] = $read_right_criteria['WHERE'];
            }
        }
    }

    /**
     * Check if the criteria has a filter on joined data.
     * @param array $where The WHERE criteria
     * @return bool
     */
    private function criteriaHasJoinFilter(array $where): bool
    {
        if ($where === []) {
            return false;
        }

        foreach ($where as $where_field => $where_value) {
            if (is_array($where_value) && $this->criteriaHasJoinFilter($where_value)) {
                return true;
            }
            foreach (array_keys($this->context->getJoins()) as $join_alias) {
                if (str_starts_with((string) $where_field, $this->db_read::quoteName($join_alias) . '.')) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param bool $count_only
     * @return RecordSet|int
     * @phpstan-return ($count_only is true ? int : RecordSet)
     * @throws APIException
     * @throws RSQLException
     */
    private function getMatchingRecords(bool $count_only = false): RecordSet|int
    {
        $records = [];

        $criteria = [
            'SELECT' => [],
        ];

        Profiler::getInstance()->start('Build search criteria', Profiler::CATEGORY_HLAPI);
        $criteria = array_merge_recursive($criteria, $this->getSearchCriteria($count_only));

        if ($count_only) {
            unset($criteria['START'], $criteria['LIMIT']);
        }

        $page_limit = null;
        $has_more = false;
        $cursor_values = [];
        $cursors_supported = !$count_only && $this->supportsCursorPagination();
        if (!$count_only && !$this->context->isUnionSearchMode() && isset($criteria['LIMIT']) && $criteria['LIMIT'] > 0) {
            // Fetch one extra record to know if there are more results after this page without needing another query.
            // The extra record is discarded.
            $page_limit = $criteria['LIMIT'];
            $criteria['LIMIT']++;
        }

        $criteria['FROM'] = $this->getFrom($criteria);

        try {
            if ($this->context->isUnionSearchMode()) {
                unset($criteria['LEFT JOIN'], $criteria['INNER JOIN'], $criteria['RIGHT JOIN'], $criteria['WHERE']);
            } else {
                $this->addReadRestrictCriteria($criteria);
            }

            if ($this->context->isUnionSearchMode()) {
                $criteria['SELECT'] = ['_.id'];
                $criteria['SELECT'][] = '_itemtype';
                $criteria['GROUPBY'] = ['_itemtype', '_.id'];
            } else {
                if (!$count_only) {
                    foreach (array_keys($this->context->getJoins()) as $join_alias) {
                        $s = $this->getSelectCriteriaForProperty($this->context->getPrimaryKeyPropertyForJoin($join_alias), true);
                        if ($s !== null) {
                            $criteria['SELECT'][] = $s;
                        }
                    }
                    if ($cursors_supported) {
                        // The values the records were sorted on. The hydrated values cannot be used for cursors because they may be formatted differently or nested in arrays.
                        array_push($criteria['SELECT'], ...$this->getCursorValueSelectCriteria());
                    }
                }
                $criteria['GROUPBY'] = ['_.id'];
            }

            if ($count_only) {
                if (!array_key_exists('HAVING', $criteria) || empty($criteria['HAVING'])) {
                    $table_alias = '_';
                    unset($criteria['GROUPBY'], $criteria['ORDERBY']);
                } else {
                    // Some queries may use HAVING to filter on computed fields so the main query must be done as a subquery and then count that
                    $table_alias = 'subquery_count';
                    $subquery_criteria = new QuerySubQuery($criteria, 'subquery_count');
                    $criteria = [
                        'FROM' => $subquery_criteria,
                    ];
                }
                if ($this->context->isUnionSearchMode()) {
                    $count_select = [QueryFunction::count(QueryFunction::concat([new QueryIdentifier('_itemtype'), new QueryExpression('0x1E'), new QueryIdentifier("$table_alias.id"),]), true, 'count')];
                } else {
                    $count_select = [QueryFunction::count(new QueryIdentifier("$table_alias.id"), true, 'count')];
                }
                $criteria['SELECT'] = $count_select;
            }
            Profiler::getInstance()->stop('Build search criteria');
            // request just to get the ids/union itemtypes
            $iterator = $this->db_read->request($criteria);
            $this->validateIterator($iterator);
        } catch (RightConditionNotMetException) {
            // The read restrict check seems to have returned false indicating that we already know the user cannot view any of these resources
            if ($count_only) {
                return 0;
            }
            global $DB;
            $iterator = new DBmysqlIterator($DB);
            // No validation done because we know the inner result isn't a mysqli result
        }

        if (!$count_only) {
            if ($this->context->isUnionSearchMode()) {
                // group by _itemtype
                foreach ($iterator as $row) {
                    if (!isset($records[$row['_itemtype']])) {
                        $records[$row['_itemtype']] = [];
                    }
                    $records[$row['_itemtype']][$row['id']] = $row;
                }
            } else {
                Profiler::getInstance()->start('Organize search results', Profiler::CATEGORY_HLAPI);
                $schema_itemtype = $this->context->getSchemaItemtype();
                foreach ($iterator as $row) {
                    if ($page_limit !== null && count($records[$schema_itemtype] ?? []) >= $page_limit) {
                        $has_more = true;
                        break;
                    }
                    if ($cursors_supported) {
                        $cursor_values[$row['id']] = $this->extractCursorValues($row);
                    }
                    $records[$schema_itemtype][$row['id']] = $row;
                }
                if (isset($records[$schema_itemtype]) && $this->getCursorType() === CursorPagination::TYPE_PREVIOUS) {
                    // Records were read backwards, so restore the requested order
                    $records[$schema_itemtype] = array_reverse($records[$schema_itemtype], true);
                    $cursor_values = array_reverse($cursor_values, true);
                }
                Profiler::getInstance()->stop('Organize search results');
            }

            Profiler::getInstance()->start('Fetch full records for joined filters', Profiler::CATEGORY_HLAPI);
            if ($this->criteriaHasJoinFilter($criteria['WHERE'] ?? [])) {
                // There was a filter on joined data, so the IDs we got are only the ones that match the filter.
                // We want to get all related items in the result and not just the ones that match the filter.
                $criteria['WHERE'] = [];
                if ($this->context->isUnionSearchMode()) {
                    foreach ($records as $schema_name => $type_records) {
                        if (!isset($criteria['WHERE']['OR'])) {
                            $criteria['WHERE']['OR'] = [];
                        }
                        $criteria['WHERE']['OR'][] = [
                            'id' => array_column($type_records, 'id'),
                            '_itemtype' => $schema_name,
                        ];
                    }
                } else {
                    $type_records = $records[$this->context->getSchemaItemtype()];
                    $criteria['WHERE'] = [
                        '_.id' => array_column($type_records, 'id'),
                    ];
                }
                $iterator = $this->db_read->request($criteria);
                $this->validateIterator($iterator);
                foreach ($iterator as $data) {
                    $itemtype = $this->context->isUnionSearchMode() ? $data['_itemtype'] : $this->context->getSchemaItemtype();
                    if (!isset($records[$itemtype])) {
                        $records[$itemtype] = [];
                    }
                    if ($cursors_supported) {
                        // Already captured from the first request
                        $this->extractCursorValues($data);
                    }
                    $records[$itemtype][$data['id']] = $data;
                }
            }
            Profiler::getInstance()->stop('Fetch full records for joined filters');
        } else {
            // Count only mode
            $row = $iterator->current();
            return (int) $row['count'];
        }

        return new RecordSet($this, $records, $has_more, $cursor_values);
    }

    public function getItemRecordPath(string $join_name, mixed $id, array $hydrated_record): array
    {
        //if the id contains record separators, all but the last one are the parent IDs and need interlaced with the join name to get the actual path.
        if (str_contains($id, chr(0x1E))) {
            $ids_path = explode(chr(0x1E), $id);
            $id = array_pop($ids_path);
            if (empty($id) || $id === "\0") {
                return [$join_name, $id];
            }
            $join_path_parts = explode('.', $join_name);

            $new_path = [];
            // Add placeholder for actual ID. Ensures the ids in the path stop before the last path part.
            $ids_path[] = '';
            // Pad start of ids path array with empty values to match the number of join path parts
            $ids_path = array_pad($ids_path, -count($join_path_parts), '');
            while (count($ids_path) > 0) {
                $new_path[] = array_shift($join_path_parts);
                $current_path = implode('.', $new_path);
                $next_id = array_shift($ids_path);
                // if current path points to an object, we don't need to add the ID to the path
                $path_without_ids = implode('.', array_filter(explode('.', $current_path), static fn($p) => !is_numeric($p)));
                if (!isset($this->context->getJoins()[$path_without_ids]['parent_type']) && $this->context->getJoins()[$path_without_ids]['parent_type'] === Doc\Schema::TYPE_OBJECT) {
                    if (!empty($next_id) && preg_match('/\.\d+/', $current_path)) {
                        $items = ArrayPathAccessor::getElementByArrayPath($hydrated_record, $current_path);
                        // Remove numeric id parts from the path to get the join name
                        $current_join = implode('.', array_filter(explode('.', $current_path), static fn($p) => !is_numeric($p)));
                        $primary_prop = $this->context->getPrimaryKeyPropertyForJoin($current_join);
                        // We just need the last part of the property name (not the full path)
                        $primary_prop = substr($primary_prop, strrpos($primary_prop, '.') + 1);
                        if ($items !== null) {
                            foreach ($items as $item_index => $item) {
                                if (isset($item[$primary_prop])) {
                                    $next_id = $item_index;
                                }
                            }
                        }
                    }
                    $new_path[] = $next_id;
                }
            }
            $new_path = array_filter($new_path, static fn($p) => !empty($p));
            $join_prop_path = implode('.', $new_path);
        }
        return [$join_prop_path ?? $join_name, $id];
    }

    /**
     * Fetch results for the given schema and request parameters.
     * Use {@link ResourceAccessor::getOneBySchema()} or {@link ResourceAccessor::searchBySchema()} instead of suing this directly.
     * @param array $schema
     * @param array $request_params
     * @return array The search results
     * @phpstan-return array{results: array, start: int, limit: int, cursor_used: bool, has_next: bool, prev_cursor: string|null, next_cursor: string|null, adjacent_cursors: array<int|string, string>, total?: int}
     * @throws RSQLException|APIException
     */
    public static function getSearchResultsBySchema(array $schema, array $request_params): array
    {
        // Schema must be an object type
        if ($schema['type'] !== Doc\Schema::TYPE_OBJECT) {
            throw new RuntimeException('Schema must be an object type');
        }
        if (!isset($schema['x-itemtype']) && isset($schema['x-table'])) {
            $schema['x-itemtype'] = getItemTypeForTable($schema['x-table']);
        }
        Profiler::getInstance()->start('Search::getSearchResultsBySchema', Profiler::CATEGORY_HLAPI);
        // Initialize a new search
        $search = new self($schema, $request_params);
        Profiler::getInstance()->start('Get matching records', Profiler::CATEGORY_HLAPI);
        $record_set = $search->getMatchingRecords();
        Profiler::getInstance()->stop('Get matching records');
        Profiler::getInstance()->start('Hydrate matching records', Profiler::CATEGORY_HLAPI);
        $results = $record_set->hydrate();
        $cursors = $record_set->getCursors();
        Profiler::getInstance()->stop('Hydrate matching records');

        $mapped_props = array_filter($search->context->getFlattenedProperties(), static fn($prop) => isset($prop['x-mapper']));

        Profiler::getInstance()->start('Map and cast properties', Profiler::CATEGORY_HLAPI);
        foreach ($results as &$result) {
            // Handle mapped fields
            foreach ($mapped_props as $mapped_prop_name => $mapped_prop) {
                if (ArrayPathAccessor::hasElementByArrayPath($result, $mapped_prop['x-mapped-from'])) {
                    ArrayPathAccessor::setElementByArrayPath(
                        array: $result,
                        path: $mapped_prop_name,
                        value: $mapped_prop['x-mapper'](ArrayPathAccessor::getElementByArrayPath($result, $mapped_prop['x-mapped-from']))
                    );
                }
            }
            // Handle mapped objects
            $mapped_objs = [];
            foreach ($search->context->getFlattenedProperties() as $prop_name => $prop) {
                if (isset($prop['x-mapped-property'])) {
                    $parent_obj_path = substr($prop_name, 0, strrpos($prop_name, '.'));
                    if (isset($mapped_objs[$parent_obj_path])) {
                        // Parent object already mapped
                        continue;
                    }
                    $parent_obj = ArrayPathAccessor::getElementByArrayPath($schema['properties'], $parent_obj_path);
                    if ($parent_obj === null) {
                        continue;
                    }
                    $mapper = $parent_obj['items']['x-mapper'] ?? $parent_obj['x-mapper'];
                    $mapped_from = $parent_obj['items']['x-mapped-from'] ?? $parent_obj['x-mapped-from'];
                    $mapped_objs[$parent_obj_path] = $mapper(ArrayPathAccessor::getElementByArrayPath($result, $mapped_from));
                }
            }
            foreach ($mapped_objs as $path => $data) {
                if ($data === null) {
                    ArrayPathAccessor::setElementByArrayPath($result, $path, null);
                    continue;
                }
                $existing_data = ArrayPathAccessor::getElementByArrayPath($result, $path) ?? [];
                /** @noinspection SlowArrayOperationsInLoopInspection */
                $data = array_merge($existing_data, $data);
                ArrayPathAccessor::setElementByArrayPath($result, $path, $data);
            }
            Doc\Schema::castProperties($result, $search->context->getFlattenedProperties());
        }
        Profiler::getInstance()->stop('Map and cast properties');
        unset($result);

        $cursor_used = $search->getCursorType() !== null;
        $return_result = [
            'results' => array_values($results),
            'start' => (int) ($search->context->getRequestParameter('start') ?? 0),
            'limit' => (int) ($search->context->getRequestParameter('limit') ?? count($results)),
            'cursor_used' => $cursor_used,
            'has_next' => $cursors['has_next'],
            'prev_cursor' => $cursors['prev_cursor'],
            'next_cursor' => $cursors['next_cursor'],
            'adjacent_cursors' => $cursors['adjacent_cursors'],
        ];

        if (!$cursor_used) {
            Profiler::getInstance()->start('Query for the total count', Profiler::CATEGORY_HLAPI);
            // We only need the total count, so we don't need to hydrate the records
            $total = $search->getMatchingRecords(true);
            $return_result['total'] = $total;
            Profiler::getInstance()->stop('Query for the total count');
        }
        Profiler::getInstance()->stop('Search::getSearchResultsBySchema');

        return $return_result;
    }
}
