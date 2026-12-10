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

use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QuerySubQuery;

class Tag_Itemtype extends CommonDBChild
{
    // From CommonDBChild
    public static string $itemtype = Tag::class;
    public static string $items_id = 'tags_id';

    public static function canUpdate(): bool
    {
        return false;
    }

    /**
     * @param array<string, mixed> $input
     * @return false|array<string, mixed>
     */
    public function prepareInputForAdd($input)
    {
        global $CFG_GLPI;

        $input = parent::prepareInputForAdd($input);

        if (!is_array($input)) {
            return false;
        }

        if (!isset($input['itemtype']) || !in_array($input['itemtype'], $CFG_GLPI['taggable_types'], true)) {
            return false;
        }

        return $input;
    }

    /**
     * @param array<string, mixed> $input
     * @return false
     */
    public function prepareInputForUpdate($input)
    {
        return false;
    }

    /**
     * Get itemtypes for a given tag
     *
     * @param Tag  $tag          Tag for which itemtypes must be retrieved
     * @param bool $all_if_empty If true and the tag has no restriction in DB, return all taggable itemtypes instead of an empty list.
     *
     * @return list<class-string<CommonDBTM>>
     */
    public static function getItemtypesByTag(Tag $tag, bool $all_if_empty = true): array
    {
        if ($tag->getID() <= 0) {
            return [];
        }

        $tag_itemtype = new self();
        $itemtypes = array_column($tag_itemtype->find(['tags_id' => $tag->getID()]), 'itemtype');

        if ($all_if_empty && count($itemtypes) === 0) {
            return self::getTaggableItems();
        }

        return $itemtypes;
    }

    /**
     * Get the tags that can be proposed for the given itemtype.
     *
     * @param class-string<CommonGLPI> $itemtype
     * @param int|null $entities_id Entity the tags must be visible from.
     *
     * @return iterable<Tag>
     */
    public static function getTagsByItemtype(string $itemtype, ?int $entities_id = null): iterable
    {
        $tags_ids = self::getTagIdsByItemtype($itemtype, $entities_id, self::getAvailableTagsCriteria());
        if ($tags_ids === []) {
            return [];
        }

        return Tag::getSeveralFromDBByCrit(['id' => $tags_ids]);
    }

    /**
     * Criteria of the tags that can be proposed: active and visible from the active entities.
     *
     * @return array<mixed>
     */
    public static function getAvailableTagsCriteria(): array
    {
        return [
            'is_active' => 1,
            getEntitiesRestrictCriteria(Tag::getTable(), '', '', true),
        ];
    }

    /**
     * Get the IDs of the tags allowed for the given itemtype.
     *
     * @param class-string<CommonGLPI> $itemtype
     * @param int|null $entities_id Entity the tags must be visible from.
     * @param array<mixed> $criteria Additional criteria on the tags.
     *
     * @return list<int>
     */
    public static function getTagIdsByItemtype(string $itemtype, ?int $entities_id = null, array $criteria = []): array
    {
        global $DB;

        if (!self::isTaggableItemtype($itemtype)) {
            return [];
        }

        $tag_table = Tag::getTable();

        $criteria[] = [
            'OR' => [
                ['itemtype' => $itemtype],
                ['itemtype' => null],
            ],
        ];
        if ($entities_id !== null) {
            $criteria[] = getEntitiesRestrictCriteria($tag_table, '', $entities_id, true);
        }

        $ids = [];
        foreach ($DB->request([
            'SELECT' => [$tag_table . '.id'],
            'FROM' => $tag_table,
            'LEFT JOIN' => [
                self::getTable() => [
                    'ON' => [
                        $tag_table => 'id',
                        self::getTable() => 'tags_id',
                    ],
                ],
            ],
            'WHERE' => $criteria,
        ]) as $row) {
            $ids[] = (int) $row['id'];
        }

        return $ids;
    }

    /**
     * Get tags allowed to be attached to items of ALL the given itemtypes (intersection).
     *
     * @param list<class-string<CommonGLPI>> $itemtypes
     *
     * @return iterable<Tag>
     */
    public static function getTagsByItemtypes(array $itemtypes): iterable
    {
        $itemtypes = array_values(array_unique($itemtypes));
        if ($itemtypes === []) {
            return [];
        }

        $tag_table = Tag::getTable();
        $link_table = self::getTable();

        $tags_ids_with_a_restriction = new QuerySubQuery([
            'SELECT' => ['tags_id'],
            'FROM' => $link_table,
        ]);

        // Tags restricted to a set of itemtypes that covers every requested itemtype.
        $tags_covering_all_itemtypes = new QuerySubQuery([
            'SELECT' => ['tags_id'],
            'FROM' => $link_table,
            'WHERE' => ['itemtype' => $itemtypes],
            'GROUPBY' => ['tags_id'],
            'HAVING' => [
                new QueryExpression(
                    'COUNT(DISTINCT `itemtype`) = ?',
                    values: [count($itemtypes)]
                ),
            ],
        ]);

        return Tag::getSeveralFromDBByCrit([
            ...self::getAvailableTagsCriteria(),
            'OR' => [
                [$tag_table . '.id' => ['NOT IN', $tags_ids_with_a_restriction]],
                [$tag_table . '.id' => $tags_covering_all_itemtypes],
            ],
        ]);
    }

    /**
     * Remove all tag associations for a plugin's itemtypes.
     *
     * @param string $plugin_directory  plugin directory for which all tag associations must be removed
     *
     * @return void
     */
    public static function deleteForItemtype(string $plugin_directory): void
    {
        global $DB;

        $tag_itemtype = new self();
        $legacy_prefix = 'Plugin' . ucfirst($plugin_directory);
        $namespace_prefix = 'GlpiPlugin\\' . ucfirst($plugin_directory) . '\\';

        $iterator = $DB->request([
            'SELECT' => ['id', 'itemtype'],
            'FROM'   => self::getTable(),
            'WHERE'  => [
                'OR' => [
                    ['itemtype'  => ['LIKE', '%' . $legacy_prefix . '%']],
                    ['itemtype'  => ['LIKE', 'GlpiPlugin\\\\' . ucfirst($plugin_directory) . '\\\\%']],
                ],
            ],
        ]);

        foreach ($iterator as $row) {
            $itemtype = $row['itemtype'];

            // Check if the itemtype is a legacy plugin class or a namespaced plugin class
            $is_legacy_class = str_starts_with($itemtype, $legacy_prefix)
                && ctype_upper($itemtype[strlen($legacy_prefix)]);
            $is_namespace = str_starts_with($itemtype, $namespace_prefix);

            if ($is_legacy_class || $is_namespace) {
                $tag_itemtype->delete([
                    'id' => $row['id'],
                ], true);
            }
        }
    }

    /**
     * Check if an itemtype is allowed to be tagged.
     *
     * @param string $itemtype The itemtype to check.
     *
     * @return bool True if the itemtype is allowed to be tagged, false otherwise.
     */
    public static function isTaggableItemtype(string $itemtype): bool
    {
        return in_array($itemtype, self::getTaggableItems(), true);
    }

    /**
     * Get all itemtypes that can be tagged, regardless of any per-tag restriction.
     *
     * @return list<class-string<CommonDBTM>>
     */
    public static function getTaggableItems(): array
    {
        global $CFG_GLPI;

        return $CFG_GLPI['taggable_types'];
    }
}
