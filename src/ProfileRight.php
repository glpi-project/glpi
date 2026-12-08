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

use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryParam;
use Glpi\DBAL\QuerySubQuery;
use Glpi\Exception\Crud\AddException;
use Glpi\Exception\Crud\CloneException;
use Glpi\Exception\Crud\CrudException;
use Glpi\Exception\Database\StatementException;

/**
 * Profile class
 *
 * @since 0.85
 **/
class ProfileRight extends CommonDBChild
{
    // From CommonDBChild:
    public static string $itemtype = Profile::class;
    public static string $items_id = 'profiles_id'; // Field name
    public bool $dohistory       = true;

    /**
     * {@inheritDoc}
     * @note Unlike the default implementation, this one handles the fact that some or all profile rights
     *       are already in the DB (but set to 0) when the cloned profile is created.
     *       Therefore, we need to use update or insert DB queries rather than `CommonDBTM::add`.
     *       The $clone_as_template parameter is ignored.
     */
    public function clone(array $override_input = [], bool $history = true, bool $clone_as_template = false, bool $clean_mapper = true)
    {
        global $DB;

        if ($DB->isReplica()) {
            throw new CloneException(
                \sprintf('Cannot clone the %s #%s: the database is a read-only replica.', static::class, $this->getID()),
                CrudException::getReadOnlyDatabaseUserMessage()
            );
        }
        $new_item = new static();
        $input = $this->fields;
        $input['profiles_id'] = $override_input['profiles_id'];
        unset($input['id']);

        $input = $new_item->prepareInputForClone($input);
        // Written below without CommonDBTM::add(): apply the same filter as prepareInputForAdd().
        $input['rights'] = self::removeRightsNotHeldByCurrentUser($input['name'], (int) $input['rights'], 0);

        $DB->updateOrInsert(static::getTable(), $input, [
            'name' => $input['name'],
            'profiles_id' => $input['profiles_id'],
        ]);
        $new_item->getFromDBByCrit([
            'name' => $input['name'],
            'profiles_id' => $input['profiles_id'],
        ]);
        $new_item->post_clone($this, $history);

        return $new_item->fields['id'];
    }

    /**
     * Get possible rights
     *
     * @return array
     */
    public static function getAllPossibleRights()
    {
        global $DB, $GLPI_CACHE;

        $rights = $GLPI_CACHE->get('all_possible_rights', []);

        if (count($rights) == 0) {
            $iterator = $DB->request([
                'SELECT'          => 'name',
                'DISTINCT'        => true,
                'FROM'            => self::getTable(),
            ]);
            foreach ($iterator as $right) {
                // By default, all rights are NULL ...
                $rights[$right['name']] = '';
            }
            $GLPI_CACHE->set('all_possible_rights', $rights);
        }

        return $rights;
    }


    /**
     * @return void
     */
    public static function cleanAllPossibleRights()
    {
        global $GLPI_CACHE;
        $GLPI_CACHE->delete('all_possible_rights');
    }

    /**
     * @param int $profiles_id
     * @param array $rights
     *
     * @return array
     */
    public static function getProfileRights($profiles_id, array $rights = [])
    {
        global $DB;

        $query = [
            'FROM'   => 'glpi_profilerights',
            'WHERE'  => ['profiles_id' => $profiles_id],
        ];
        if (count($rights) > 0) {
            $query['WHERE']['name'] = $rights;
        }
        $iterator = $DB->request($query);
        $rights = [];
        foreach ($iterator as $right) {
            $rights[$right['name']] = $right['rights'];
        }
        return $rights;
    }


    /**
     * @param $rights   array
     *
     * @return bool
     **/
    public static function addProfileRights(array $rights)
    {
        global $DB, $GLPI_CACHE;

        $ok = true;
        $GLPI_CACHE->set('all_possible_rights', []);

        $iterator = $DB->request([
            'SELECT'   => ['id'],
            'FROM'     => Profile::getTable(),
        ]);

        foreach ($iterator as $profile) {
            $profiles_id = $profile['id'];
            foreach ($rights as $name) {
                $res = $DB->insert(
                    self::getTable(),
                    [
                        'profiles_id'  => $profiles_id,
                        'name'         => $name,
                    ]
                );
                if (!$res) {
                    $ok = false;
                }
            }
        }
        return $ok;
    }


    /**
     * @param $rights   array
     *
     * @return bool
     **/
    public static function deleteProfileRights(array $rights)
    {
        global $DB, $GLPI_CACHE;

        $GLPI_CACHE->set('all_possible_rights', []);
        $ok = true;
        foreach ($rights as $name) {
            $result = $DB->delete(
                self::getTable(),
                [
                    'name' => $name,
                ]
            );
            if (!$result) {
                $ok = false;
            }
        }
        return $ok;
    }

    /**
     * @param int $profiles_id
     *
     * @return void
     */
    public static function fillProfileRights($profiles_id)
    {
        global $DB;

        $subq = new QuerySubQuery([
            'FROM'   => 'glpi_profilerights AS CURRENT',
            'WHERE'  => [
                'CURRENT.profiles_id'   => $profiles_id,
                'CURRENT.NAME'          => new QueryExpression('POSSIBLE.NAME'),
            ],
        ]);

        $expr = 'NOT EXISTS ' . $subq->getQuery();
        $qexpr = new QueryExpression($expr, values: $subq->getParams());

        $iterator = $DB->request([
            'SELECT'          => 'POSSIBLE.name AS NAME',
            'DISTINCT'        => true,
            'FROM'            => 'glpi_profilerights AS POSSIBLE',
            'WHERE'           => [
                $qexpr,
            ],
        ]);

        if ($iterator->count() === 0) {
            return;
        }

        $query = $DB->buildInsert(
            self::getTable(),
            [
                'profiles_id' => new QueryParam(),
                'name'        => new QueryParam(),
            ]
        );
        $stmt = $DB->prepare($query);
        foreach ($iterator as $right) {
            try {
                $DB->executeStatement($stmt, [$profiles_id, $right['NAME']]);
            } catch (StatementException $e) {
                // Ignore duplicate entry errors (code 1062): a concurrent
                // request may have inserted the same right for this profile
                // between our `NOT EXISTS` check and the insert. The row we
                // wanted already exists, which is the desired end state.
                if ($e->getCode() !== 1062) {
                    throw $e;
                }
            }
        }
    }


    /**
     * Update the rights of a profile
     *
     * @param int $profiles_id
     * @param array $rights
     *
     * @return void
     */
    public static function updateProfileRights($profiles_id, array $rights = [])
    {

        $me = new self();
        foreach ($rights as $name => $right) {
            if (isset($right)) {
                if (
                    $me->getFromDBByCrit(['profiles_id'   => $profiles_id,
                        'name'          => $name,
                    ])
                ) {
                    $input = ['id'          => $me->getID(),
                        'rights'      => $right,
                    ];
                    $me->update($input);
                } else {
                    $input = ['profiles_id' => $profiles_id,
                        'name'        => $name,
                        'rights'      => $right,
                    ];
                    try {
                        $me->add($input);
                    } catch (AddException $e) {
                        // A concurrent request may have inserted this
                        // (profiles_id, name) between our check above and this
                        // insert (e.g. through fillProfileRights(), which only
                        // sets the default rights). Recover from the duplicate
                        // entry error by updating the existing row so it ends up
                        // with the rights value we intended.
                        if (!str_contains($e->getPrevious()?->getMessage() ?? '', '(1062)')) {
                            throw $e;
                        }
                        if ($me->getFromDBByCrit(['profiles_id' => $profiles_id, 'name' => $name])) {
                            $me->update(['id' => $me->getID(), 'rights' => $right]);
                        }
                    }
                }
            }
        }

        // Don't forget to complete the profile rights ...
        self::fillProfileRights($profiles_id);
    }


    public function prepareInputForAdd($input)
    {
        if (isset($input['name'], $input['rights'])) {
            $input['rights'] = self::removeRightsNotHeldByCurrentUser($input['name'], (int) $input['rights'], 0);
        }
        return parent::prepareInputForAdd($input);
    }

    public function prepareInputForUpdate($input)
    {
        // A right entry can't be renamed or moved to another profile.
        unset($input['name'], $input['profiles_id']);

        if (isset($input['rights'])) {
            $input['rights'] = self::removeRightsNotHeldByCurrentUser(
                $this->fields['name'],
                (int) $input['rights'],
                (int) $this->fields['rights']
            );
        }
        return parent::prepareInputForUpdate($input);
    }

    /**
     * Prevent privilege escalation: the current user cannot grant a right they do not hold.
     * Rights already present on the profile are kept, so editing a profile having more rights than
     * the current user does not drop them.
     *
     * @param string $name        Right name
     * @param int    $new_rights  Requested rights
     * @param int    $old_rights  Rights currently stored
     *
     * @return int Requested rights, without the added rights the current user does not hold
     */
    private static function removeRightsNotHeldByCurrentUser(string $name, int $new_rights, int $old_rights): int
    {
        if (
            Session::isRightChecksDisabled()
            || Session::isCron()
            || !isset($_SESSION['glpiactiveprofile'])
            // A `config` UPDATE holder already controls the whole instance.
            || Session::haveRight(Config::$rightname, UPDATE)
        ) {
            return $new_rights;
        }

        $forbidden = $new_rights & ~$old_rights & ~(int) ($_SESSION['glpiactiveprofile'][$name] ?? 0);
        if ($forbidden !== 0) {
            Session::addMessageAfterRedirect(
                __s('You cannot grant rights that you do not have.'),
                true,
                ERROR
            );
        }
        return $new_rights & ~$forbidden;
    }

    /**
     * @param bool $history
     *
     * @return void
     */
    public function post_addItem($history = true)
    {
        // Refresh session rights to avoid log out and login when rights change
        $this->updateProfileLastRightsUpdate($this->fields['profiles_id']);
    }

    public function post_updateItem($history = true)
    {
        // Refresh session rights to avoid log out and login when rights change
        $this->updateProfileLastRightsUpdate($this->fields['profiles_id']);
    }

    /**
     * Update last rights update for given profile.
     *
     * @param int $profile_id
     * @return void
     */
    private function updateProfileLastRightsUpdate(int $profile_id): void
    {
        Profile::getById($profile_id)->update([
            'id'                 => $profile_id,
            'last_rights_update' => Session::getCurrentTime(),
        ]);
    }

    /**
     * @since 085
     *
     * @param $field
     * @param $values
     * @param $options   array
     **/
    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {

        $itemtype = $options['searchopt']['rightclass'];
        if (!($item = getItemForItemtype($itemtype))) {
            return __s('None');
        }
        $rights   = '';
        $prem     = true;
        foreach ($item->getRights() as $val => $name) {
            if (is_numeric($values['rights']) && ((int) $values['rights'] & $val)) {
                if ($prem) {
                    $prem = false;
                } else {
                    $rights .= ", ";
                }
                if (is_array($name)) {
                    $rights .= $name['long'];
                } else {
                    $rights .= $name;
                }
            }
        }
        return htmlescape($rights ?: __('None'));
    }


    /**
     * @since 0.85
     *
     * @see CommonDBTM::getLogTypeID()
     **/
    public function getLogTypeID()
    {
        return ['Profile', $this->fields['profiles_id']];
    }
}
