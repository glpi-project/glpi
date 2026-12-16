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

use Glpi\Application\View\TemplateRenderer;
use Glpi\DBAL\QueryFunction;
use Glpi\DBAL\QueryParam;
use Glpi\DBAL\QuerySubQuery;
use Glpi\Search\Provider\SQLProvider;

/**
 * Item (e.g. a timeline entry) added to a parent object and not yet read by a user.
 *
 * The parent object (`itemtype_parent`, `items_id_parent`) can be reached
 * through the item; it is stored here to avoid joins when filtering.
 * Supported item types are listed in `$CFG_GLPI['unread_types']`,
 * supported parent types in `$CFG_GLPI['unread_parent_types']`.
 */
class UnreadItem extends CommonDBChild
{
    public static string $itemtype = 'itemtype';
    public static string $items_id = 'items_id';

    public static function getTypeName($nb = 0)
    {
        return _n('Unread item', 'Unread items', $nb);
    }

    /**
     * Item types that can be tracked as unread.
     *
     * @return class-string<CommonDBTM>[]
     */
    public static function getSupportedTypes(): array
    {
        global $CFG_GLPI;

        return $CFG_GLPI['unread_types'];
    }

    /**
     * Parent types that can contain unread items.
     *
     * @return class-string<CommonDBTM>[]
     */
    public static function getSupportedParentTypes(): array
    {
        global $CFG_GLPI;

        return $CFG_GLPI['unread_parent_types'];
    }

    /**
     * @return array{description?: string, parameter?: string}
     */
    public static function cronInfo(string $name): array
    {
        return ['description' => __("Delete old unread items")];
    }

    public static function cronCleanOldItems(CronTask $task): int
    {
        global $DB;

        $DB->delete(self::getTable(), [
            'is_read' => 1,
            'date' => ['<', QueryFunction::dateSub(QueryFunction::now(), 1, 'MONTH')],
        ]);
        $total = $DB->getAffectedRows();

        $DB->delete(self::getTable(), [
            'date' => ['<', QueryFunction::dateSub(QueryFunction::now(), 3, 'MONTH')],
        ]);
        $total += $DB->getAffectedRows();
        $task->addVolume($total);
        return 1;
    }

    /**
     * Delete unread items linked to a purged user, parent object or item.
     */
    public static function cleanForItem(CommonDBTM $item): void
    {
        global $DB;

        if ($item instanceof User) {
            $DB->delete(self::getTable(), [
                'users_id' => $item->getID(),
            ]);
            return;
        }

        if (in_array($item::class, self::getSupportedParentTypes(), true)) {
            $DB->delete(self::getTable(), [
                'itemtype_parent' => $item::class,
                'items_id_parent' => $item->getID(),
            ]);
        }

        if (in_array($item::class, self::getSupportedTypes(), true)) {
            $DB->delete(self::getTable(), [
                'itemtype' => $item::class,
                'items_id' => $item->getID(),
            ]);
        }
    }

    /**
     * create the unread items of a timeline item for the actors of its ticket change or problem
     * according to the unread items settings of the parent entity. The author is never notified
     */
    public static function createForItem(CommonDBTM $item): void
    {
        global $DB;

        if ($item instanceof CommonITILValidation) {
            // The answer can be changed or reset: the items of the previous answer are always obsolete
            $DB->delete(self::getTable(), [
                'itemtype' => $item::class,
                'items_id' => $item->getID(),
            ]);

            if (!in_array((int) $item->fields['status'], [CommonITILValidation::ACCEPTED, CommonITILValidation::REFUSED], true)) {
                return;
            }
        }

        if ($item instanceof Document_Item) {
            // Inline images are not displayed in the timeline
            if ((int) ($item->fields['timeline_position'] ?? 0) === CommonITILObject::NO_TIMELINE) {
                return;
            }
            $parent = $item->getOnePeer(1);
        } elseif ($item instanceof CommonDBChild || $item instanceof CommonITILTask) {
            $parent = $item->getItem();
        } else {
            $parent = null;
        }
        if (!($parent instanceof CommonITILObject)) {
            return;
        }

        $mode = Entity::getUsedConfig('unread_items_mode', $parent->fields['entities_id']);

        if ($mode === Entity::UNREAD_ITEMS_DISABLED) {
            return;
        }

        if ($item instanceof CommonITILValidation) {
            $author_id = $item->fields['users_id_validate'] ?? null;
        } else {
            $author_id = $item->fields['users_id'] ?? null;
        }

        $users_ids = [];
        $actors = $parent->getITILActors();
        if ($mode === Entity::UNREAD_ITEMS_PER_USER) {
            $actor_types = Entity::getUsedUnreadItemsActorTypes($parent->fields['entities_id']);
            foreach ($actors as $users_id => $types) {
                if (array_intersect($actor_types, $types) !== []) {
                    $users_ids[] = $users_id;
                }
            }
        } elseif ($mode === Entity::UNREAD_ITEMS_GLOBAL) {
            // A requester answering by mail has no helpdesk interface
            if (
                Session::getCurrentInterface() === 'helpdesk'
                || ($author_id > 0 && in_array(CommonITILActor::REQUESTER, $actors[$author_id] ?? [], true))
            ) {
                $users_ids = [0];
            } else {
                foreach ($actors as $users_id => $types) {
                    if (in_array(CommonITILActor::REQUESTER, $types, true)) {
                        $users_ids[] = $users_id;
                    }
                }
            }
        }

        if ((int) ($item->fields['is_private'] ?? 0) === 1 && $users_ids !== []) {
            if ($item instanceof CommonITILTask) {
                $rightname = CommonITILTask::$rightname;
                $right = CommonITILTask::SEEPRIVATE;
            } elseif ($item instanceof Document_Item) {
                $rightname = Document::$rightname;
                $right = Document_Item::SEEPRIVATE;
            } else {
                $rightname = ITILFollowup::$rightname;
                $right = ITILFollowup::SEEPRIVATE;
            }

            $entities_id = (int) $parent->fields['entities_id'];
            $allowed_ids = self::filterUsersWithRight($users_ids, $rightname, $right, $entities_id);

            if ($item instanceof CommonITILTask) {
                $tech_id = (int) ($item->fields['users_id_tech'] ?? 0);
                if (in_array($tech_id, $users_ids, true)) {
                    $allowed_ids[] = $tech_id;
                }

                $groups_id = (int) ($item->fields['groups_id_tech'] ?? 0);
                if ($groups_id > 0) {
                    $members_ids = array_intersect($users_ids, array_column(Group_User::getGroupUsers($groups_id), 'id'));
                    if ($members_ids !== []) {
                        array_push(
                            $allowed_ids,
                            ...self::filterUsersWithRight(array_values($members_ids), $rightname, CommonITILTask::SEEPRIVATEGROUPS, $entities_id)
                        );
                    }
                }
            }

            $users_ids = array_unique($allowed_ids);
        }

        // The author may be stored as 0 (unknown), which must not remove the collective item of global mode
        $excluded_ids = [Session::getLoginUserID()];
        if ($author_id > 0) {
            $excluded_ids[] = $author_id;
        }
        $users_ids = array_diff($users_ids, $excluded_ids);
        if ($users_ids === []) {
            return;
        }

        $stmt = $DB->prepare($DB->buildInsert(self::getTable(), [
            'users_id' => new QueryParam(),
            'itemtype_parent' => new QueryParam(),
            'items_id_parent' => new QueryParam(),
            'itemtype' => new QueryParam(),
            'items_id' => new QueryParam(),
            'date' => new QueryParam(),
        ]));
        foreach ($users_ids as $users_id) {
            $DB->executeStatement(
                $stmt,
                [$users_id, $parent::class, $parent->getID(), $item::class, $item->getID(), Session::getCurrentTime()],
                ['i', 's', 'i', 's', 'i', 's']
            );
        }
    }

    /**
     * Keep the users having a profile with the given right in the entity or a recursive parent
     * @param int[] $users_ids
     * @return int[]
     */
    private static function filterUsersWithRight(array $users_ids, string $rightname, int $right, int $entities_id): array
    {
        global $DB;

        $iterator = $DB->request([
            'SELECT'     => Profile_User::getTableField('users_id'),
            'DISTINCT'   => true,
            'FROM'       => Profile_User::getTable(),
            'INNER JOIN' => [
                ProfileRight::getTable() => [
                    'ON' => [
                        ProfileRight::getTable() => 'profiles_id',
                        Profile_User::getTable() => 'profiles_id',
                    ],
                ],
            ],
            'WHERE'      => [
                Profile_User::getTableField('users_id') => $users_ids,
                ProfileRight::getTableField('name')     => $rightname,
                ProfileRight::getTableField('rights')   => ['&', $right],
            ] + getEntitiesRestrictCriteria(Profile_User::getTable(), 'entities_id', $entities_id, true),
        ]);

        return array_column(iterator_to_array($iterator, false), 'users_id');
    }

    /**
     * Criteria returning the unread items the current user is allowed to see.
     * @return array<string, mixed>
     */
    public static function getVisibleCriteria(): array
    {
        $users_ids = [Session::getLoginUserID()];
        if (Session::getCurrentInterface() === 'central') {
            $users_ids[] = 0;
        }

        $types_criteria = [];
        foreach (self::getSupportedTypes() as $itemtype) {
            $type_criteria = [self::getTableField('itemtype') => $itemtype];

            // The timeline shows the documents without the right on the documents module
            if ($itemtype !== Document_Item::class && !$itemtype::canView()) {
                $type_criteria[self::getTableField('items_id')] = -1;
            } elseif (is_a($itemtype, CommonITILTask::class, true)) {
                if (!Session::haveRight(CommonITILTask::$rightname, CommonITILTask::SEEPRIVATE)) {
                    $table = $itemtype::getTable();
                    $visible_tasks = [$table . '.is_private' => 0];
                    // Same rules as the timeline: private tasks of the user or their groups are only shown in central
                    if (Session::getCurrentInterface() === 'central') {
                        $visible_tasks[$table . '.users_id'] = Session::getLoginUserID();
                        $visible_tasks[$table . '.users_id_tech'] = Session::getLoginUserID();
                        if (!empty($_SESSION['glpigroups']) && Session::haveRight(CommonITILTask::$rightname, CommonITILTask::SEEPRIVATEGROUPS)) {
                            $visible_tasks[$table . '.groups_id_tech'] = $_SESSION['glpigroups'];
                        }
                    }
                    $type_criteria[self::getTableField('items_id')] = new QuerySubQuery([
                        'SELECT' => $itemtype::getTableField('id'),
                        'FROM'   => $table,
                        'WHERE'  => ['OR' => $visible_tasks],
                    ]);
                }
            } else {
                $default_where = SQLProvider::getDefaultWhereCriteria($itemtype);
                if ($default_where !== []) {
                    $already_link_tables = [];
                    $type_criteria[self::getTableField('items_id')] = new QuerySubQuery([
                        'SELECT' => $itemtype::getTableField('id'),
                        'FROM' => $itemtype::getTable(),
                        'WHERE' => $default_where,
                    ] + SQLProvider::getDefaultJoinCriteria($itemtype, $itemtype::getTable(), $already_link_tables));
                }
            }
            $types_criteria[] = $type_criteria;
        }

        $parents_criteria = [];
        foreach (self::getSupportedParentTypes() as $parent_type) {
            $parent_criteria = [self::getTableField('itemtype_parent') => $parent_type];

            $parent = getItemForItemtype($parent_type);
            if (!$parent_type::canView()) {
                $parent_criteria[self::getTableField('items_id_parent')] = -1;
            } else {
                $parent_where = [];
                $default_where = SQLProvider::getDefaultWhereCriteria($parent_type);
                if ($default_where !== []) {
                    $parent_where[] = $default_where;
                }
                if ($parent->isEntityAssign()) {
                    $parent_where[] = getEntitiesRestrictCriteria($parent_type::getTable(), '', '', $parent->maybeRecursive());
                }
                if ($parent_where !== []) {
                    $already_link_tables = [];
                    $parent_criteria[self::getTableField('items_id_parent')] = new QuerySubQuery([
                        'SELECT' => $parent_type::getTableField('id'),
                        'FROM'   => $parent_type::getTable(),
                        'WHERE'  => $parent_where,
                    ] + SQLProvider::getDefaultJoinCriteria($parent_type, $parent_type::getTable(), $already_link_tables));
                }
            }
            $parents_criteria[] = $parent_criteria;
        }

        return [
            'FROM' => self::getTable(),
            'WHERE' => [
                self::getTableField('users_id') => $users_ids,
                ['OR' => $types_criteria],
                ['OR' => $parents_criteria],
            ],
        ];
    }

    /**
     * ids of the unread items of the parent that the current user is allowed to see
     * read them before displaying the parent then pass them to markAsRead : items added
     * by someone else during the display stay unread
     *
     * @return int[]
     */
    public static function getUnreadIdsForParent(CommonDBTM $parent): array
    {
        global $DB;

        $criteria = ['SELECT' => self::getTableField('id')] + self::getUnreadCriteriaForParent($parent);

        return array_map('intval', array_column(iterator_to_array($DB->request($criteria), false), 'id'));
    }

    /**
     * mark the given unread items as read
     *
     * @param int[] $ids
     * @return bool Whether items have been marked as read
     */
    public static function markAsRead(array $ids): bool
    {
        global $DB;

        // nothing can be written on a readonly replica, the parent must still be displayed
        if ($ids === [] || $DB->isReplica()) {
            return false;
        }

        $DB->update(self::getTable(), ['is_read' => 1], ['id' => $ids]);
        return true;
    }

    /**
     * Number of unread items of each given parent, with a single query
     * @param class-string<CommonDBTM> $itemtype
     * @param int[] $ids
     * @return array<int, int> Count per parent id, parents without unread items are left out
     */
    public static function countUnreadForParents(string $itemtype, array $ids): array
    {
        global $DB;

        if ($ids === []) {
            return [];
        }

        $criteria = self::getVisibleCriteria();
        $criteria['SELECT'] = [self::getTableField('items_id_parent')];
        $criteria['COUNT'] = 'unread_count';
        $criteria['GROUPBY'] = [self::getTableField('items_id_parent')];
        $criteria['WHERE'] += [
            self::getTableField('itemtype_parent') => $itemtype,
            self::getTableField('items_id_parent') => $ids,
            self::getTableField('is_read')         => 0,
        ];

        $counts = [];
        foreach ($DB->request($criteria) as $row) {
            $counts[(int) $row['items_id_parent']] = (int) $row['unread_count'];
        }

        return $counts;
    }

    /**
     * Add the unread indicator after the title of the search results rows,
     * with a single count for all the rows of the page
     *
     * @param array<string, mixed> $data Search data, as built by the search provider
     */
    public static function addIndicatorsToSearchData(array &$data): void
    {
        if (
            !in_array((int) $data['display_type'], [Search::HTML_OUTPUT, Search::GLOBAL_SEARCH], true)
            || !in_array($data['itemtype'], self::getSupportedParentTypes(), true)
        ) {
            return;
        }

        $title_key = $data['itemtype'] . '_1';
        $counts = self::countUnreadForParents($data['itemtype'], array_map('intval', array_keys($data['data']['items'])));
        foreach ($counts as $items_id => $count) {
            $row_index = $data['data']['items'][$items_id];
            if (isset($data['data']['rows'][$row_index][$title_key])) {
                $data['data']['rows'][$row_index][$title_key]['displayname'] .= TemplateRenderer::getInstance()->render(
                    'components/itilobject/unread_indicator.html.twig',
                    [
                        'count'    => $count,
                        'itemtype' => $data['itemtype'],
                        'items_id' => $items_id,
                    ]
                );
            }
        }
    }

    /**
     * Keys ("itemtype_id" as in the timeline) of the parent items not read yet by the current user
     * @return string[]
     */
    public static function getUnreadKeysForParent(CommonDBTM $parent): array
    {
        global $DB;

        $criteria = [
            'SELECT' => [self::getTableField('itemtype'), self::getTableField('items_id')],
        ] + self::getUnreadCriteriaForParent($parent);

        $keys = [];
        foreach ($DB->request($criteria) as $row) {
            $keys[] = $row['itemtype'] . '_' . $row['items_id'];
        }

        return $keys;
    }

    /**
     * Criteria returning the unread items of the parent that the current user is allowed to see.
     *
     * @return array<string, mixed>
     */
    private static function getUnreadCriteriaForParent(CommonDBTM $parent): array
    {
        $criteria = self::getVisibleCriteria();
        $criteria['WHERE'] += [
            self::getTableField('itemtype_parent') => $parent::class,
            self::getTableField('items_id_parent') => $parent->getID(),
            self::getTableField('is_read')         => 0,
        ];

        return $criteria;
    }
}
